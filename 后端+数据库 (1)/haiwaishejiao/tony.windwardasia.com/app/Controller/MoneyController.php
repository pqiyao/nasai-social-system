<?php

declare(strict_types=1);

namespace App\Controller;

use App\Extend\CropayPayment;
use App\Middleware\Auth\TokenMiddleware;
use App\Model\User;
use App\Service\GlobalConfigService;
use App\Service\PaymentOutboxService;
use Hyperf\Context\Context;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\AutoController;
use Hyperf\HttpServer\Annotation\Middlewares;
use Hyperf\HttpServer\Contract\RequestInterface;
use Hyperf\HttpServer\Response;
use Hyperf\Redis\Redis;

#[AutoController]
#[Middlewares([TokenMiddleware::class])]
class MoneyController extends AbstractController
{
    private const PAY_TYPE_CROPAY = 'cropay';
    private const PAY_TYPE_PAYPAL = 'paypal';
    private const ORDER_TYPE_VIP = 'VI';
    private const ORDER_TYPE_RECHARGE = 'RE';
    private const PAYPAL_CURRENCY = 'USD';
    private const PAYPAL_SANDBOX_API = 'https://api-m.sandbox.paypal.com';
    private const PAYPAL_LIVE_API = 'https://api-m.paypal.com';
    private const PAYPAL_EVENT_ORDER_APPROVED = 'CHECKOUT.ORDER.APPROVED';
    private const PAYPAL_EVENT_CAPTURE_COMPLETED = 'PAYMENT.CAPTURE.COMPLETED';
    private const PAYPAL_EVENT_APPROVAL_REVERSED = 'CHECKOUT.PAYMENT-APPROVAL.REVERSED';

    #[Inject]
    private Redis $redis;

    #[Inject]
    private CropayPayment $cropayPayment;

    #[Inject]
    private GlobalConfigService $globalConfig;

    #[Inject]
    private PaymentOutboxService $paymentOutbox;

    public function pay(RequestInterface $req)
    {
        try {
            $currentUserId = $this->getCurrentUserId();
            $orderSn = trim((string) $req->input('order_sn', ''));
            $payType = trim((string) $req->input('pay_type', ''));
            $orderData = $this->validateOrder($orderSn, $currentUserId);

            if ($payType === self::PAY_TYPE_PAYPAL) {
                return $this->handlePaypalPay($orderSn, $orderData['money'], $orderData['type'], $req);
            }

            if ($payType !== self::PAY_TYPE_CROPAY) {
                throw new \Exception('Unsupported payment type');
            }

            $guid = trim((string) $req->input('guid', ''));
            $ip = trim((string) $req->input('ip', ''));
            $urlReferrerDomain = trim((string) $req->input('url_referrer_domain', ''));
            $language = trim((string) $req->input('language', ''));

            if (!$guid || !$ip || !$urlReferrerDomain || !$language) {
                throw new \Exception('Missing payment risk-control params');
            }

            $billInfo = [
                'name' => $req->input('bill_name', ''),
                'address' => $req->input('bill_address', ''),
                'country' => $req->input('bill_country', ''),
                'province' => $req->input('bill_province', ''),
                'city' => $req->input('bill_city', ''),
                'email' => $req->input('real_email', ''),
                'phone' => $req->input('real_phone', ''),
                'post' => $req->input('bill_post', ''),
            ];

            $deliveryInfo = [
                'name' => $req->input('delivery_name', ''),
                'address' => $req->input('delivery_address', ''),
                'country' => $req->input('delivery_country', ''),
                'province' => $req->input('delivery_province', ''),
                'city' => $req->input('delivery_city', ''),
                'email' => $req->input('delivery_email', ''),
                'phone' => $req->input('delivery_phone', ''),
                'post' => $req->input('delivery_post', ''),
            ];

            $this->validateCropayInputs($billInfo, $deliveryInfo);

            return $this->handleCropayPay(
                $orderSn,
                $orderData['money'],
                $orderData['type'],
                $billInfo,
                $deliveryInfo,
                $guid,
                $urlReferrerDomain,
                $ip,
                $language
            );
        } catch (\Exception $e) {
            return error($e->getMessage(), null, $e->getCode() ?: '0');
        }
    }

    public function notify_paypal(RequestInterface $request, Response $response)
    {
        $successUrl = $this->buildGwResultUrl($request, 'payment.html');
        $errorUrl = $this->buildGwResultUrl($request, 'payments.html');

        try {
            $paypalToken = trim((string) $request->input('token', ''));
            if ($paypalToken === '') {
                throw new \Exception('Missing PayPal token');
            }

            $callbackOrderSn = trim((string) $request->input('order_sn', ''));
            $orderData = $this->findOrderByPaypalToken($paypalToken);
            if (!$orderData && $callbackOrderSn !== '') {
                $orderData = $this->findOrderByOrderSn($callbackOrderSn);
            }
            if (!$orderData) {
                throw new \Exception('PayPal order not found');
            }

            $order = $orderData['info'];
            $orderSn = (string) $this->rowValue($order, 'order_sn', '');
            $expectedMoney = (float) $this->rowValue(
                $order,
                $orderData['type'] === self::ORDER_TYPE_VIP ? 'price' : 'amount',
                0
            );

            if ((string) $this->rowValue($order, 'status', '0') === '1') {
                return $response->redirect($successUrl);
            }

            $capture = $this->capturePaypalOrder($paypalToken, $orderSn);
            $captureInfo = $this->extractPaypalCaptureInfo($capture);
            $this->assertPaypalCaptureMatchesOrder($captureInfo, $orderSn, $expectedMoney);

            $this->finalizeOrder(
                $orderSn,
                self::PAY_TYPE_PAYPAL,
                $captureInfo['capture_id'],
                (float) $captureInfo['amount']
            );

            $this->writePaymentLog('paypal_callback', [
                'order_sn' => $orderSn,
                'paypal_order_id' => $paypalToken,
                'capture_id' => $captureInfo['capture_id'],
                'status' => $captureInfo['status'],
            ]);

            return $response->redirect($successUrl);
        } catch (\Exception $e) {
            $this->writePaymentLog('paypal_callback_error', [
                'token' => isset($paypalToken) ? $paypalToken : '',
                'error' => $e->getMessage(),
            ]);

            if (isset($paypalToken) && $paypalToken !== '' && $this->isPaypalLocalOrderPaid($paypalToken, $callbackOrderSn ?? '')) {
                return $response->redirect($successUrl);
            }

            return $response->redirect($errorUrl);
        }
    }

    public function webhook_paypal(RequestInterface $request, Response $response)
    {
        $event = $this->parsePaypalWebhookEvent($request);
        $eventId = is_array($event) ? (string) ($event['id'] ?? '') : '';
        $eventType = is_array($event) ? strtoupper((string) ($event['event_type'] ?? '')) : '';
        $eventRegistered = false;

        try {
            if (!is_array($event) || !$event) {
                throw new \Exception('PayPal webhook payload invalid');
            }
            if ($eventId === '' || $eventType === '') {
                throw new \Exception('PayPal webhook identity missing');
            }

            $this->verifyPaypalWebhookSignature($request, $event);

            if (!$this->registerPaypalWebhookEvent($eventId, $eventType, $event)) {
                return $response->json(success('OK', ['duplicate' => 1]));
            }
            $eventRegistered = true;

            $this->handlePaypalWebhookEvent($eventType, $event);
            $this->completePaypalWebhookEvent($eventId, $this->paypalWebhookResultStatus($eventType));

            return $response->json(success('OK'));
        } catch (\Exception $e) {
            if ($eventRegistered) {
                $this->completePaypalWebhookEvent($eventId, 'failed', $e->getMessage());
            }
            $this->writePaymentLog('paypal_webhook_error', [
                'event_id' => $eventId,
                'event_type' => $eventType,
                'error' => $e->getMessage(),
            ]);

            return $response->json(error($e->getMessage()))->withStatus(500);
        }
    }

    private function parsePaypalWebhookEvent(RequestInterface $request): array
    {
        $rawBody = (string) $request->getBody()->getContents();
        if ($rawBody !== '') {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return $request->all();
    }

    public function notify_cropay(RequestInterface $request)
    {
        try {
            $notifyData = $request->post() ?: [];
            $this->writePaymentLog('cropay_callback', array_intersect_key($notifyData, array_flip([
                'merchant_id',
                'merch_order_id',
                'price_currency',
                'price_amount',
                'order_id',
                'status',
            ])));

            if (!$this->cropayPayment->verifyNotifySignature($notifyData)) {
                return 'SIGNATURE_INVALID';
            }

            if (strtoupper((string)($notifyData['price_currency'] ?? '')) !== self::PAYPAL_CURRENCY) {
                throw new \Exception('Cropay currency mismatch');
            }

            if ((string)($notifyData['merchant_id'] ?? '') !== (string)$this->cropayPayment->getTransformedMerchantId()) {
                throw new \Exception('Cropay merchant mismatch');
            }

            if (($notifyData['status'] ?? '') === 'Y') {
                $this->finalizeOrder(
                    (string) $notifyData['merch_order_id'],
                    self::PAY_TYPE_CROPAY,
                    (string) $notifyData['order_id'],
                    (float) $notifyData['price_amount']
                );
            }

            return 'ISRESPONSION';
        } catch (\Exception $e) {
            $this->writePaymentLog('cropay_callback_error', ['error' => $e->getMessage()]);
            return 'ERROR';
        }
    }

    private function handlePaypalPay(string $orderSn, float $money, string $orderType, RequestInterface $request): array
    {
        $callbackUrl = $this->buildPaypalCallbackBaseUrl($request);
        $paypalOrder = $this->createPaypalOrder(
            $orderSn,
            $money,
            $orderType,
            $callbackUrl . 'money/notify_paypal?order_sn=' . rawurlencode($orderSn),
            $this->buildGwResultUrl($request, 'payments.html')
        );

        $paypalOrderId = (string) ($paypalOrder['id'] ?? '');
        $payUrl = $this->getPaypalApprovalUrl($paypalOrder);

        if ($paypalOrderId === '' || $payUrl === '') {
            throw new \Exception('PayPal order creation failed');
        }

        $table = $orderType === self::ORDER_TYPE_VIP ? 'vip_order' : 'recharge_order';
        $updated = Db::table($table)
            ->where('order_sn', $orderSn)
            ->where('status', '0')
            ->update(['paypal_token' => $paypalOrderId]);
        $currentOrder = $updated === 1 ? null : Db::table($table)->where('order_sn', $orderSn)->first();
        if ($updated !== 1 && (
            !$currentOrder
            || (string)$this->rowValue($currentOrder, 'status', '') !== '0'
            || (string)$this->rowValue($currentOrder, 'paypal_token', '') !== $paypalOrderId
        )) {
            throw new \RuntimeException('Local order state changed during PayPal creation');
        }

        return success('PayPal order created', [
            'pay_url' => $payUrl,
            'paypal_token' => $paypalOrderId,
            'merch_order_id' => $orderSn,
        ]);
    }

    private function handleCropayPay(
        string $orderSn,
        float $money,
        string $orderType,
        array $billInfo,
        array $deliveryInfo,
        string $guid,
        string $urlReferrerDomain,
        string $ip,
        string $language
    ): array {
        $appUrl = rtrim((string) env('url', ''), '/') . '/';
        $productName = $orderType === self::ORDER_TYPE_VIP ? 'upgrade' : 'recharge';

        $payResult = $this->cropayPayment->createUnifiedPayment([
            'merch_order_id' => $orderSn,
            'merch_order_ori_id' => $orderSn,
            'merch_order_date' => date('YmdHis'),
            'price_currency' => self::PAYPAL_CURRENCY,
            'price_amount' => $money,
            'order_remark' => $productName,
            'gw_version' => 'php(J8.2)',
            'url_sync' => $appUrl . 'money/notify_cropay',
            'url_succ_back' => $this->appendKefuQuery($appUrl . 'gw/payment.html'),
            'url_fail_back' => $this->appendKefuQuery($appUrl . 'gw/payments.html'),
            'guid' => $guid,
            'ip' => $ip,
            'url_referrer_domain' => $urlReferrerDomain,
            'language' => $language,
            'bill_info' => $billInfo,
            'delivery_info' => $deliveryInfo,
            'product_info' => [
                'name' => $productName,
                'sn' => 'PROD_' . $orderSn,
                'quantity' => 1,
                'unit' => $money,
            ],
        ]);

        if (($payResult['status'] ?? '') === 'T' && empty($payResult['payment_url'])) {
            throw new \Exception('Payment URL not returned');
        }

        return success('Payment order created', [
            'pay_url' => $payResult['payment_url'] ?? '',
            'system_order_id' => $payResult['order_id'] ?? '',
            'merch_order_id' => $orderSn,
        ]);
    }

    private function validateOrder(string $orderSn, int $currentUserId): array
    {
        if ($orderSn === '') {
            throw new \Exception('Missing order number');
        }

        $type = substr($orderSn, 0, 2);
        if ($type === self::ORDER_TYPE_VIP) {
            $info = Db::table('vip_order')->where('order_sn', $orderSn)->first();
            $moneyField = 'price';
        } elseif ($type === self::ORDER_TYPE_RECHARGE) {
            $info = Db::table('recharge_order')->where('order_sn', $orderSn)->first();
            $moneyField = 'amount';
        } else {
            throw new \Exception('Invalid order number');
        }

        if (!$info || (string) $this->rowValue($info, 'status') === '2') {
            throw new \Exception('Order is invalid or expired');
        }

        $ownerId = $type === self::ORDER_TYPE_VIP
            ? (int)$this->rowValue($info, 'other_id', $this->rowValue($info, 'user_id', 0))
            : (int)$this->rowValue($info, 'user_id', 0);
        if ($ownerId <= 0 || $ownerId !== $currentUserId) {
            throw new \Exception('Order does not belong to current user');
        }

        if ((string) $this->rowValue($info, 'status') === '1') {
            throw new \Exception('Order is already paid');
        }

        $money = (float) $this->rowValue($info, $moneyField, 0);
        if ($money <= 0) {
            throw new \Exception('Order amount invalid');
        }

        return [
            'info' => $info,
            'money' => $money,
            'type' => $type,
        ];
    }

    private function validateCropayInputs(array $billInfo, array $deliveryInfo): void
    {
        foreach (['email', 'phone'] as $field) {
            if (empty($billInfo[$field])) {
                throw new \Exception("Missing bill {$field}");
            }
            if (empty($deliveryInfo[$field])) {
                throw new \Exception("Missing delivery {$field}");
            }
        }

        if (!filter_var($billInfo['email'], FILTER_VALIDATE_EMAIL) || !filter_var($deliveryInfo['email'], FILTER_VALIDATE_EMAIL)) {
            throw new \Exception('Invalid email');
        }
    }

    private function createPaypalOrder(
        string $orderSn,
        float $money,
        string $orderType,
        string $returnUrl,
        string $cancelUrl
    ): array {
        $accessToken = $this->getPaypalAccessToken();
        $productName = $orderType === self::ORDER_TYPE_VIP ? 'VIP' : 'Recharge';
        $experienceContext = [
            'payment_method_preference' => 'IMMEDIATE_PAYMENT_REQUIRED',
            'landing_page' => 'LOGIN',
            'shipping_preference' => 'NO_SHIPPING',
            'user_action' => 'PAY_NOW',
            'return_url' => $returnUrl,
            'cancel_url' => $cancelUrl,
        ];
        $brandName = trim($this->globalConfig->get('paypal_brand_name', ''));
        if ($brandName !== '') {
            $experienceContext['brand_name'] = $brandName;
        }

        return $this->paypalRequest('POST', '/v2/checkout/orders', [
            'intent' => 'CAPTURE',
            'payment_source' => [
                'paypal' => [
                    'experience_context' => $experienceContext,
                ],
            ],
            'purchase_units' => [
                [
                    'reference_id' => $orderSn,
                    'custom_id' => $orderSn,
                    'invoice_id' => $orderSn,
                    'description' => $productName,
                    'amount' => [
                        'currency_code' => self::PAYPAL_CURRENCY,
                        'value' => $this->formatMoney($money),
                    ],
                ],
            ],
        ], [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $accessToken,
            'PayPal-Request-Id: create_' . $orderSn,
        ]);
    }

    private function capturePaypalOrder(string $paypalOrderId, string $orderSn): array
    {
        $accessToken = $this->getPaypalAccessToken();

        return $this->paypalRequest('POST', '/v2/checkout/orders/' . rawurlencode($paypalOrderId) . '/capture', new \stdClass(), [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $accessToken,
            'PayPal-Request-Id: capture_' . $orderSn,
        ]);
    }

    private function getPaypalAccessToken(): string
    {
        $clientId = trim($this->globalConfig->get('paypal_client_id', ''));
        $secret = trim($this->globalConfig->get('paypal_secret', ''));

        if ($clientId === '' || $secret === '') {
            throw new \Exception('PayPal config missing');
        }

        $response = $this->paypalRequest('POST', '/v1/oauth2/token', [
            'grant_type' => 'client_credentials',
        ], [
            'Accept: application/json',
            'Accept-Language: en_US',
            'Content-Type: application/x-www-form-urlencoded',
            'Authorization: Basic ' . base64_encode($clientId . ':' . $secret),
        ]);

        $accessToken = (string) ($response['access_token'] ?? '');
        if ($accessToken === '') {
            throw new \Exception('PayPal access token failed');
        }

        return $accessToken;
    }

    private function verifyPaypalWebhookSignature(RequestInterface $request, array $event): void
    {
        $webhookId = trim($this->globalConfig->get('paypal_webhook_id', ''));
        if ($webhookId === '') {
            throw new \Exception('PayPal webhook id missing');
        }

        $payload = [
            'auth_algo' => $request->getHeaderLine('PAYPAL-AUTH-ALGO'),
            'cert_url' => $request->getHeaderLine('PAYPAL-CERT-URL'),
            'transmission_id' => $request->getHeaderLine('PAYPAL-TRANSMISSION-ID'),
            'transmission_sig' => $request->getHeaderLine('PAYPAL-TRANSMISSION-SIG'),
            'transmission_time' => $request->getHeaderLine('PAYPAL-TRANSMISSION-TIME'),
            'webhook_id' => $webhookId,
            'webhook_event' => $event,
        ];

        foreach (['auth_algo', 'cert_url', 'transmission_id', 'transmission_sig', 'transmission_time'] as $field) {
            if (trim((string) $payload[$field]) === '') {
                throw new \Exception('PayPal webhook signature header missing: ' . $field);
            }
        }

        $result = $this->paypalRequest('POST', '/v1/notifications/verify-webhook-signature', $payload, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->getPaypalAccessToken(),
        ]);

        if (strtoupper((string) ($result['verification_status'] ?? '')) !== 'SUCCESS') {
            throw new \Exception('PayPal webhook signature invalid');
        }
    }

    private function paypalRequest(string $method, string $path, $data, array $headers): array
    {
        $url = $this->paypalApiBaseUrl() . $path;
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        if ($data !== null) {
            $isForm = in_array('Content-Type: application/x-www-form-urlencoded', $headers, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $isForm ? http_build_query($data) : json_encode($data));
        }

        if ($headers) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $raw = curl_exec($ch);
        $error = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            throw new \Exception('PayPal request failed: ' . $error);
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new \Exception('PayPal response invalid');
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            $message = $decoded['message'] ?? $decoded['error_description'] ?? $decoded['name'] ?? 'PayPal request error';
            throw new \Exception('PayPal request error: ' . $message);
        }

        return $decoded;
    }

    private function handlePaypalWebhookEvent(string $eventType, array $event): void
    {
        if ($eventType === self::PAYPAL_EVENT_ORDER_APPROVED) {
            $this->handlePaypalOrderApprovedWebhook($event);
            return;
        }

        if ($eventType === self::PAYPAL_EVENT_CAPTURE_COMPLETED) {
            $this->handlePaypalCaptureCompletedWebhook($event);
            return;
        }

        if ($this->paypalWebhookNeedsReview($eventType)) {
            $this->freezePaypalOrderForReview($eventType, $event);
            $this->writePaymentLog('paypal_webhook_review', [
                'event_id' => $event['id'] ?? '',
                'event_type' => $eventType,
                'resource' => $event['resource'] ?? [],
            ]);
            return;
        }

        $this->writePaymentLog('paypal_webhook_ignored', [
            'event_id' => $event['id'] ?? '',
            'event_type' => $eventType,
        ]);
    }

    private function freezePaypalOrderForReview(string $eventType, array $event): void
    {
        $orderData = $this->findPaypalReviewOrder($event);
        if (!$orderData) {
            throw new \RuntimeException('PayPal review order not found');
        }

        $order = (array)$orderData['info'];
        $orderSn = (string)($order['order_sn'] ?? '');
        $riskUserId = $orderData['type'] === self::ORDER_TYPE_VIP
            ? (int)(($order['other_id'] ?? 0) ?: ($order['user_id'] ?? 0))
            : (int)($order['user_id'] ?? 0);
        if ($orderSn === '' || $riskUserId <= 0) {
            throw new \RuntimeException('PayPal review order identity missing');
        }
        if ((string)($order['status'] ?? '0') !== '1') {
            return;
        }

        Db::transaction(function () use ($eventType, $event, $orderData, $orderSn, $riskUserId) {
            $user = Db::table('user')->where('id', $riskUserId)->lockForUpdate()->first();
            if (!$user) {
                throw new \RuntimeException('PayPal review user not found');
            }

            $existingHold = Db::table('payment_risk_hold')->where('order_sn', $orderSn)->lockForUpdate()->first();
            if (!$existingHold) {
                Db::table('payment_risk_hold')->insert([
                    'order_sn' => $orderSn,
                    'user_id' => $riskUserId,
                    'event_type' => $eventType,
                    'previous_user_status' => (string)$this->rowValue($user, 'status', 'normal'),
                    'status' => 'open',
                    'createtime' => time(),
                    'updatetime' => time(),
                ]);
            } else {
                Db::table('payment_risk_hold')->where('order_sn', $orderSn)->update([
                    'event_type' => $eventType,
                    'updatetime' => time(),
                ]);
            }

            if ($this->paypalDisputeResolvedForSeller($eventType, $event)) {
                $hold = $existingHold ? (array)$existingHold : [];
                $previousStatus = (string)($hold['previous_user_status'] ?? $this->rowValue($user, 'status', 'normal'));
                Db::table('user')->where('id', $riskUserId)->update(['status' => $previousStatus]);
                Db::table('payment_risk_hold')->where('order_sn', $orderSn)->update([
                    'status' => 'won',
                    'updatetime' => time(),
                ]);
                return;
            }

            Db::table('user')->where('id', $riskUserId)->update(['status' => 'hidden']);

            if ($this->paypalEventRequiresReversal($eventType, $event, $orderData)) {
                $fullyReversed = $this->reversePaymentAssets($orderSn);
                if ($fullyReversed) {
                    $table = $orderData['type'] === self::ORDER_TYPE_VIP ? 'vip_order' : 'recharge_order';
                    Db::table($table)->where('order_sn', $orderSn)->where('status', '1')->update(['status' => '2']);
                }
                Db::table('payment_risk_hold')->where('order_sn', $orderSn)->update([
                    'status' => $fullyReversed ? 'lost' : 'manual_review',
                    'updatetime' => time(),
                ]);
            }
        });

        TokenController::clear($riskUserId);
    }

    private function findPaypalReviewOrder(array $event): ?array
    {
        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
        $orderSn = $this->normalizePaypalOrderSn((string)($resource['custom_id'] ?? $resource['invoice_id'] ?? ''));
        if ($orderSn !== '') {
            $order = $this->findOrderByOrderSn($orderSn);
            if ($order) {
                return $order;
            }
        }

        $relatedIds = is_array($resource['supplementary_data']['related_ids'] ?? null)
            ? $resource['supplementary_data']['related_ids']
            : [];
        $paypalOrderId = trim((string)($relatedIds['order_id'] ?? ''));
        if ($paypalOrderId !== '') {
            $order = $this->findOrderByPaypalToken($paypalOrderId);
            if ($order) {
                return $order;
            }
        }

        $externalIds = array_filter([
            trim((string)($relatedIds['capture_id'] ?? '')),
            trim((string)($resource['seller_transaction_id'] ?? '')),
            trim((string)($resource['disputed_transactions'][0]['seller_transaction_id'] ?? '')),
        ]);
        foreach ($externalIds as $externalId) {
            $vipOrder = Db::table('vip_order')->where('out_sn', $externalId)->first();
            if ($vipOrder) {
                return ['type' => self::ORDER_TYPE_VIP, 'info' => $vipOrder];
            }
            $rechargeOrder = Db::table('recharge_order')->where('out_sn', $externalId)->first();
            if ($rechargeOrder) {
                return ['type' => self::ORDER_TYPE_RECHARGE, 'info' => $rechargeOrder];
            }
        }

        return null;
    }

    private function paypalEventRequiresReversal(string $eventType, array $event, array $orderData): bool
    {
        if ($eventType === 'CUSTOMER.DISPUTE.RESOLVED') {
            $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
            $outcome = strtoupper((string)($resource['dispute_outcome']['outcome_code'] ?? ''));
            return in_array($outcome, ['RESOLVED_BUYER_FAVOUR', 'ACCEPTED'], true);
        }

        if ($eventType === 'PAYMENT.CAPTURE.REFUNDED') {
            return $this->isFullPaypalRefund($event, $orderData);
        }

        return in_array($eventType, [
            self::PAYPAL_EVENT_APPROVAL_REVERSED,
            'PAYMENT.CAPTURE.REVERSED',
            'PAYMENT.CAPTURE.DENIED',
        ], true);
    }

    private function paypalDisputeResolvedForSeller(string $eventType, array $event): bool
    {
        if ($eventType !== 'CUSTOMER.DISPUTE.RESOLVED') {
            return false;
        }
        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
        $outcome = strtoupper((string)($resource['dispute_outcome']['outcome_code'] ?? ''));
        return in_array($outcome, ['RESOLVED_SELLER_FAVOUR', 'CANCELED_BY_BUYER'], true);
    }

    private function isFullPaypalRefund(array $event, array $orderData): bool
    {
        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
        $amountData = is_array($resource['amount'] ?? null) ? $resource['amount'] : [];
        $refundAmount = (float)($amountData['value'] ?? 0);
        $order = $orderData['info'];
        $orderAmount = (float)$this->rowValue(
            $order,
            $orderData['type'] === self::ORDER_TYPE_VIP ? 'payamount' : 'payamount',
            0
        );
        if ($orderAmount <= 0) {
            $orderAmount = (float)$this->rowValue(
                $order,
                $orderData['type'] === self::ORDER_TYPE_VIP ? 'price' : 'amount',
                0
            );
        }

        return $refundAmount > 0 && $orderAmount > 0 && $refundAmount + 0.01 >= $orderAmount;
    }

    private function handlePaypalOrderApprovedWebhook(array $event): void
    {
        $paypalOrderId = $this->extractPaypalOrderIdFromWebhook($event);
        if ($paypalOrderId === '') {
            throw new \Exception('PayPal webhook order id missing');
        }

        $orderData = $this->findOrderByPaypalToken($paypalOrderId);
        if (!$orderData) {
            throw new \Exception('PayPal webhook local order not found');
        }

        $order = $orderData['info'];
        $orderSn = (string) $this->rowValue($order, 'order_sn', '');
        $expectedMoney = (float) $this->rowValue(
            $order,
            $orderData['type'] === self::ORDER_TYPE_VIP ? 'price' : 'amount',
            0
        );

        if ((string) $this->rowValue($order, 'status', '0') === '1') {
            return;
        }

        $capture = $this->capturePaypalOrder($paypalOrderId, $orderSn);
        $captureInfo = $this->extractPaypalCaptureInfo($capture);
        $this->assertPaypalCaptureMatchesOrder($captureInfo, $orderSn, $expectedMoney);

        $this->finalizeOrder(
            $orderSn,
            self::PAY_TYPE_PAYPAL,
            $captureInfo['capture_id'],
            (float) $captureInfo['amount']
        );

        $this->writePaymentLog('paypal_webhook_capture', [
            'event_id' => $event['id'] ?? '',
            'order_sn' => $orderSn,
            'paypal_order_id' => $paypalOrderId,
            'capture_id' => $captureInfo['capture_id'],
        ]);
    }

    private function handlePaypalCaptureCompletedWebhook(array $event): void
    {
        $captureInfo = $this->extractPaypalCaptureWebhookInfo($event);
        $orderData = null;

        if ($captureInfo['paypal_order_id'] !== '') {
            $orderData = $this->findOrderByPaypalToken($captureInfo['paypal_order_id']);
        }
        if (!$orderData && $captureInfo['order_sn'] !== '') {
            $orderData = $this->findOrderByOrderSn($captureInfo['order_sn']);
        }
        if (!$orderData) {
            throw new \Exception('PayPal capture webhook local order not found');
        }

        $order = $orderData['info'];
        $orderSn = (string) $this->rowValue($order, 'order_sn', '');
        $expectedMoney = (float) $this->rowValue(
            $order,
            $orderData['type'] === self::ORDER_TYPE_VIP ? 'price' : 'amount',
            0
        );

        if ((string) $this->rowValue($order, 'status', '0') === '1') {
            return;
        }

        $captureInfo['order_sn'] = $captureInfo['order_sn'] ?: $orderSn;
        $this->assertPaypalCaptureMatchesOrder($captureInfo, $orderSn, $expectedMoney);

        $this->finalizeOrder(
            $orderSn,
            self::PAY_TYPE_PAYPAL,
            $captureInfo['capture_id'],
            (float) $captureInfo['amount']
        );

        $this->writePaymentLog('paypal_webhook_completed', [
            'event_id' => $event['id'] ?? '',
            'order_sn' => $orderSn,
            'capture_id' => $captureInfo['capture_id'],
        ]);
    }

    private function paypalApiBaseUrl(): string
    {
        $customUrl = trim((string) env('paypal_api_url', ''));
        if ($customUrl !== '') {
            if (!str_starts_with(strtolower($customUrl), 'https://')) {
                throw new \RuntimeException('PayPal API URL must use HTTPS');
            }
            return rtrim($customUrl, '/');
        }

        return $this->globalConfig->resolvePaypalMode() === 'live'
            ? self::PAYPAL_LIVE_API
            : self::PAYPAL_SANDBOX_API;
    }

    private function getPaypalApprovalUrl(array $paypalOrder): string
    {
        foreach (($paypalOrder['links'] ?? []) as $link) {
            if (!is_array($link)) {
                continue;
            }
            if (in_array($link['rel'] ?? '', ['payer-action', 'approve'], true)) {
                return (string) ($link['href'] ?? '');
            }
        }

        return '';
    }

    private function extractPaypalOrderIdFromWebhook(array $event): string
    {
        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
        $orderId = (string) ($resource['id'] ?? '');
        if ($orderId !== '') {
            return $orderId;
        }

        return (string) ($resource['supplementary_data']['related_ids']['order_id'] ?? '');
    }

    private function extractPaypalCaptureWebhookInfo(array $event): array
    {
        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
        $amount = is_array($resource['amount'] ?? null) ? $resource['amount'] : [];
        $rawOrderSn = (string) ($resource['custom_id'] ?? $resource['invoice_id'] ?? '');

        return [
            'status' => strtoupper((string) ($resource['status'] ?? '')),
            'capture_id' => (string) ($resource['id'] ?? ''),
            'amount' => (string) ($amount['value'] ?? ''),
            'currency' => strtoupper((string) ($amount['currency_code'] ?? '')),
            'order_sn' => $this->normalizePaypalOrderSn($rawOrderSn),
            'paypal_order_id' => (string) ($resource['supplementary_data']['related_ids']['order_id'] ?? ''),
        ];
    }

    private function normalizePaypalOrderSn(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^(VI|RE)\d+/i', $value, $matches)) {
            $prefixLength = strpos($value, '_');
            return $prefixLength === false ? $value : substr($value, 0, $prefixLength);
        }

        return '';
    }

    private function extractPaypalCaptureInfo(array $capture): array
    {
        $purchaseUnit = $capture['purchase_units'][0] ?? [];
        $paymentCapture = $purchaseUnit['payments']['captures'][0] ?? [];
        $amount = $paymentCapture['amount'] ?? [];

        return [
            'status' => strtoupper((string) ($paymentCapture['status'] ?? $capture['status'] ?? '')),
            'capture_id' => (string) ($paymentCapture['id'] ?? $capture['id'] ?? ''),
            'amount' => (string) ($amount['value'] ?? ''),
            'currency' => strtoupper((string) ($amount['currency_code'] ?? '')),
            'order_sn' => (string) ($purchaseUnit['custom_id'] ?? $purchaseUnit['reference_id'] ?? ''),
        ];
    }

    private function assertPaypalCaptureMatchesOrder(array $captureInfo, string $orderSn, float $expectedMoney): void
    {
        if ($captureInfo['status'] !== 'COMPLETED') {
            throw new \Exception('PayPal payment is not completed');
        }

        if ($captureInfo['capture_id'] === '') {
            throw new \Exception('PayPal capture id missing');
        }

        if ($captureInfo['currency'] !== self::PAYPAL_CURRENCY) {
            throw new \Exception('PayPal currency mismatch');
        }

        if ($captureInfo['order_sn'] !== $orderSn) {
            throw new \Exception('PayPal order mismatch');
        }

        if (!$this->moneyEquals((float) $captureInfo['amount'], $expectedMoney)) {
            throw new \Exception('PayPal amount mismatch');
        }
    }

    private function findOrderByPaypalToken(string $paypalToken): ?array
    {
        $vipOrder = Db::table('vip_order')->where('paypal_token', $paypalToken)->first();
        if ($vipOrder) {
            return ['type' => self::ORDER_TYPE_VIP, 'info' => $vipOrder];
        }

        $rechargeOrder = Db::table('recharge_order')->where('paypal_token', $paypalToken)->first();
        if ($rechargeOrder) {
            return ['type' => self::ORDER_TYPE_RECHARGE, 'info' => $rechargeOrder];
        }

        return null;
    }

    private function findOrderByOrderSn(string $orderSn): ?array
    {
        $type = substr($orderSn, 0, 2);
        if ($type === self::ORDER_TYPE_VIP) {
            $vipOrder = Db::table('vip_order')->where('order_sn', $orderSn)->first();
            return $vipOrder ? ['type' => self::ORDER_TYPE_VIP, 'info' => $vipOrder] : null;
        }

        if ($type === self::ORDER_TYPE_RECHARGE) {
            $rechargeOrder = Db::table('recharge_order')->where('order_sn', $orderSn)->first();
            return $rechargeOrder ? ['type' => self::ORDER_TYPE_RECHARGE, 'info' => $rechargeOrder] : null;
        }

        return null;
    }

    private function isPaypalLocalOrderPaid(string $paypalToken, string $orderSn = ''): bool
    {
        $orderData = $this->findOrderByPaypalToken($paypalToken);
        if (!$orderData && $orderSn !== '') {
            $orderData = $this->findOrderByOrderSn($orderSn);
        }
        if (!$orderData) {
            return false;
        }

        return (string) $this->rowValue($orderData['info'], 'status', '0') === '1';
    }

    private function finalizeOrder(string $orderSn, string $payType, string $outSn, float $money): void
    {
        $type = substr($orderSn, 0, 2);

        Db::transaction(function () use ($type, $orderSn, $payType, $outSn, $money) {
            if ($type === self::ORDER_TYPE_VIP) {
                $this->finalizeVipOrder($orderSn, $payType, $outSn, $money);
                return;
            }

            if ($type === self::ORDER_TYPE_RECHARGE) {
                $this->finalizeRechargeOrder($orderSn, $payType, $outSn, $money);
                return;
            }

            throw new \Exception('Invalid order number');
        });

        $this->dispatchPaymentOutbox($orderSn);
    }

    private function finalizeVipOrder(string $orderSn, string $payType, string $outSn, float $money): void
    {
        $order = Db::table('vip_order')
            ->where('order_sn', $orderSn)
            ->lockForUpdate()
            ->first();

        if (!$order || (string) $this->rowValue($order, 'status') !== '0') {
            return;
        }

        if (!$this->moneyEquals($money, (float) $this->rowValue($order, 'price', 0))) {
            throw new \Exception('Payment amount mismatch');
        }

        Db::table('vip_order')->where('id', $this->rowValue($order, 'id'))->update([
            'status' => '1',
            'pay_type' => $payType,
            'pay_time' => time(),
            'out_sn' => $outSn,
            'payamount' => $money,
        ]);

        $vip = Db::table('vip')->where('id', $this->rowValue($order, 'vip_id'))->first();
        if (!$vip) {
            throw new \Exception('VIP product missing');
        }

        $userId = (int)$this->rowValue($order, 'user_id');
        $beforeUser = Db::table('user')->where('id', $userId)->lockForUpdate()->first();
        if (!$beforeUser) {
            throw new \Exception('User missing');
        }
        $beforeSnapshot = $this->vipAssetSnapshot($beforeUser);

        $this->applyVipToUser(
            $userId,
            (int) $this->rowValue($order, 'month'),
            (string) $this->rowValue($order, 'unit', 'month'),
            (int) $this->rowValue($vip, 'translation', 0),
            (string) $this->rowValue($vip, 'status', '1')
        );

        $this->applyVipUnlockBenefits($userId);
        $afterUser = Db::table('user')->where('id', $userId)->first();
        $this->recordPaymentAsset($orderSn, 'vip', $userId, 0, [
            'before' => $beforeSnapshot,
            'after' => $this->vipAssetSnapshot($afterUser),
        ]);
        $this->markEffectiveInvite($userId);
        $this->queueCommission($orderSn, $userId, $money, 'buy_vip');
    }

    private function finalizeRechargeOrder(string $orderSn, string $payType, string $outSn, float $money): void
    {
        $order = Db::table('recharge_order')
            ->where('order_sn', $orderSn)
            ->lockForUpdate()
            ->first();

        if (!$order || (string) $this->rowValue($order, 'status') !== '0') {
            return;
        }

        if (!$this->moneyEquals($money, (float) $this->rowValue($order, 'amount', 0))) {
            throw new \Exception('Payment amount mismatch');
        }

        Db::table('recharge_order')->where('id', $this->rowValue($order, 'id'))->update([
            'status' => '1',
            'paytype' => $payType,
            'paytime' => time(),
            'updatetime' => time(),
            'out_sn' => $outSn,
            'payamount' => $money,
        ]);

        $logId = User::score(
            (int) $this->rowValue($order, 'diamond', 0),
            (int) $this->rowValue($order, 'user_id'),
            \Hyperf\Translation\trans('params.rechargeDiamond'),
            3
        );

        if (!$logId) {
            throw new \Exception('Recharge user score failed');
        }
        $this->recordPaymentAsset(
            $orderSn,
            'diamond',
            (int)$this->rowValue($order, 'user_id'),
            (float)$this->rowValue($order, 'diamond', 0),
            ['score_log_id' => (int)$logId]
        );

        Db::table('user')
            ->where('id', $this->rowValue($order, 'user_id'))
            ->where('first_recharge', '0')
            ->update(['first_recharge' => '1']);

        $this->queueCommission($orderSn, (int) $this->rowValue($order, 'user_id'), $money, 'recharge');
    }

    private function applyVipToUser(int $userId, int $month, string $unit, int $translation, string $vipType): void
    {
        $user = Db::table('user')->where('id', $userId)->lockForUpdate()->first();
        if (!$user) {
            throw new \Exception('User missing');
        }

        if ((string) $this->rowValue($user, 'is_vip', '') === 'two') {
            return;
        }

        $currentVipEnd = (int) $this->rowValue($user, 'vip_end_time', 0);
        $startTime = $currentVipEnd > time() ? $currentVipEnd : time();
        $isForeverVip = $month >= 1200 && $unit === 'month';
        $newVipEnd = ($month >= 1200 && $unit === 'month')
            ? 0
            : ($unit === 'month' ? strtotime('+' . $month . ' month', $startTime) : strtotime('+' . $month . ' day', $startTime));
        $translationDelta = $isForeverVip ? 0 : max(0, $translation);

        Db::table('user')->where('id', $userId)->update([
            'is_vip' => $isForeverVip ? 'two' : 'one',
            'vip_type' => $vipType,
            'vip_end_time' => $newVipEnd,
            'translation_num' => Db::raw('COALESCE(translation_num, 0) + ' . $translationDelta),
        ]);
    }

    private function applyVipUnlockBenefits(int $userId): void
    {
        Db::table('user')->where('id', $userId)->update([
            'unlock_chat' => (int)$this->globalConfig->get('unlock_chat_num', '0'),
            'unlock_weixin' => (int)$this->globalConfig->get('unlock_weixin_num', '0'),
            'unlock_chatup' => (int)$this->globalConfig->get('unlock_chatup_vip', '0'),
        ]);
    }

    private function vipAssetSnapshot($user): array
    {
        $fields = ['is_vip', 'vip_type', 'vip_end_time', 'translation_num', 'unlock_chat', 'unlock_weixin', 'unlock_chatup'];
        $snapshot = [];
        foreach ($fields as $field) {
            $snapshot[$field] = $this->rowValue($user, $field, 0);
        }
        return $snapshot;
    }

    private function recordPaymentAsset(string $orderSn, string $assetType, int $userId, float $amount, array $snapshot): void
    {
        Db::table('payment_asset_ledger')->insert([
            'order_sn' => $orderSn,
            'asset_type' => $assetType,
            'user_id' => $userId,
            'amount' => $amount,
            'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => 'granted',
            'createtime' => time(),
            'reversed_at' => 0,
        ]);
    }

    private function reversePaymentAssets(string $orderSn): bool
    {
        Db::table('payment_outbox')
            ->where('order_sn', $orderSn)
            ->whereIn('status', ['pending', 'failed'])
            ->update(['status' => 'cancelled', 'last_error' => 'payment reversed', 'updatetime' => time()]);

        $assets = Db::table('payment_asset_ledger')
            ->where('order_sn', $orderSn)
            ->where('status', 'granted')
            ->lockForUpdate()
            ->get()
            ->toArray();
        if (!$assets) {
            return false;
        }
        $fullyReversed = true;

        foreach ($assets as $assetRow) {
            $asset = (array)$assetRow;
            $ledgerId = (int)$asset['id'];
            $assetType = (string)$asset['asset_type'];
            $userId = (int)$asset['user_id'];
            $amount = (string)$asset['amount'];
            $snapshot = json_decode((string)($asset['snapshot'] ?? ''), true);
            $snapshot = is_array($snapshot) ? $snapshot : [];

            if ($assetType === 'diamond') {
                if (!$this->reverseDiamondAsset($userId, $amount, $orderSn)) {
                    $fullyReversed = false;
                    Db::table('payment_asset_ledger')->where('id', $ledgerId)->update([
                        'status' => 'manual_review',
                        'reversed_at' => time(),
                    ]);
                    continue;
                }
            } elseif ($assetType === 'commission') {
                if (!$this->reverseCommissionAsset($userId, $amount, $orderSn)) {
                    $fullyReversed = false;
                    Db::table('payment_asset_ledger')->where('id', $ledgerId)->update([
                        'status' => 'manual_review',
                        'reversed_at' => time(),
                    ]);
                    continue;
                }
            } elseif ($assetType === 'vip' && !$this->reverseVipAsset($userId, $snapshot)) {
                $fullyReversed = false;
                Db::table('payment_asset_ledger')->where('id', $ledgerId)->update([
                    'status' => 'manual_review',
                    'reversed_at' => time(),
                ]);
                continue;
            }

            Db::table('payment_asset_ledger')->where('id', $ledgerId)->where('status', 'granted')->update([
                'status' => 'reversed',
                'reversed_at' => time(),
            ]);
        }

        return $fullyReversed;
    }

    private function reverseDiamondAsset(int $userId, string $amount, string $orderSn): bool
    {
        $user = Db::table('user')->where('id', $userId)->lockForUpdate()->first();
        if (!$user) {
            return false;
        }
        $before = (int)$this->rowValue($user, 'score', 0);
        $delta = (int)$amount;
        if ($delta <= 0 || $before < $delta) {
            return false;
        }
        $after = $before - $delta;
        Db::table('user')->where('id', $userId)->update(['score' => $after]);
        Db::table('user_score_log')->insert([
            'user_id' => $userId, 'score' => -$delta, 'before' => $before, 'after' => $after,
            'memo' => '支付退款冲正-' . $orderSn, 'createtime' => time(), 'type' => 3,
            'endtime' => 0, 'is_jubao' => 2, 'from_uid' => 0, 'log_id' => 0, 'is_ice' => 1,
        ]);
        return true;
    }

    private function reverseCommissionAsset(int $userId, string $amount, string $orderSn): bool
    {
        $user = Db::table('user')->where('id', $userId)->lockForUpdate()->first();
        if (!$user) {
            return false;
        }
        $before = (string)$this->rowValue($user, 'money', '0');
        if (bccomp($before, $amount, 2) < 0 || bccomp($amount, '0', 2) <= 0) {
            return false;
        }
        $after = bcsub($before, $amount, 2);
        $sonMoney = max(0, (float)bcsub((string)$this->rowValue($user, 'son_money', '0'), $amount, 2));
        Db::table('user')->where('id', $userId)->update(['money' => $after, 'son_money' => $sonMoney]);
        Db::table('user_money_log')->insert([
            'user_id' => $userId, 'money' => '-' . ltrim($amount, '-'), 'before' => $before,
            'after' => $after, 'memo' => '支付退款分佣冲正-' . $orderSn, 'status' => '1', 'createtime' => time(),
        ]);
        return true;
    }

    private function reverseVipAsset(int $userId, array $snapshot): bool
    {
        $before = is_array($snapshot['before'] ?? null) ? $snapshot['before'] : [];
        $after = is_array($snapshot['after'] ?? null) ? $snapshot['after'] : [];
        $user = Db::table('user')->where('id', $userId)->lockForUpdate()->first();
        if (!$user || !$before || !$after) {
            return false;
        }

        foreach (['is_vip', 'vip_type', 'vip_end_time'] as $field) {
            if ((string)$this->rowValue($user, $field, '') !== (string)($after[$field] ?? '')) {
                return false;
            }
        }

        $updates = [
            'is_vip' => $before['is_vip'],
            'vip_type' => $before['vip_type'],
            'vip_end_time' => $before['vip_end_time'],
        ];
        foreach (['translation_num', 'unlock_chat', 'unlock_weixin', 'unlock_chatup'] as $field) {
            $delta = (int)($after[$field] ?? 0) - (int)($before[$field] ?? 0);
            $updates[$field] = max(0, (int)$this->rowValue($user, $field, 0) - max(0, $delta));
        }
        Db::table('user')->where('id', $userId)->update($updates);
        return true;
    }

    private function markEffectiveInvite(int $userId): void
    {
        $user = Db::table('user')->where('id', $userId)->select('id', 'p_user', 'if_effective')->first();
        $parentId = (int) $this->rowValue($user, 'p_user', 0);

        if ($parentId > 0 && (string) $this->rowValue($user, 'if_effective', '0') === '0') {
            Db::table('user')->where('id', $userId)->update(['if_effective' => '1']);
            Db::table('user')->where('id', $parentId)->increment('son_num', 1);
        }
    }

    private function queueCommission(string $orderSn, int $userId, float $money, string $type): void
    {
        $moneyRate = (float)$this->globalConfig->get('money_rate', '0');
        $total = $moneyRate > 0 ? $money * 100 / $moneyRate : 0;
        if ($total <= 0) {
            return;
        }

        $dedupeKey = 'commission:' . $orderSn;
        $this->paymentOutbox->enqueue($dedupeKey, $orderSn, 'commission', 'money', [
            'event_id' => $dedupeKey,
            'action' => 'parent_get_money',
            'user_id' => $userId,
            'num' => $total,
            'type' => $type,
        ]);
    }

    private function dispatchPaymentOutbox(string $orderSn): void
    {
        $result = $this->paymentOutbox->dispatch($orderSn, 20);
        if (($result['failed'] ?? 0) > 0) {
            $this->writePaymentLog('commission_publish_error', [
                'order_sn' => $orderSn,
                'failed' => $result['failed'],
            ]);
        }
    }

    private function getCurrentUserId(): int
    {
        $userId = Context::get('user_id', 0);
        if (!$userId) {
            throw new \Exception('Login expired', 10001);
        }
        return (int) $userId;
    }

    private function getRedisPrefix(): string
    {
        return (string) env('redis_prefix', '');
    }

    private function registerPaypalWebhookEvent(string $eventId, string $eventType, array $event): bool
    {
        $existing = Db::table('payment_event_log')
            ->where('provider', self::PAY_TYPE_PAYPAL)
            ->where('event_id', $eventId)
            ->first();
        if ($existing) {
            $status = (string)$this->rowValue($existing, 'status', '');
            $updatedAt = (int)$this->rowValue($existing, 'updatetime', 0);
            $retryable = $status === 'failed' || ($status === 'processing' && $updatedAt < time() - 300);
            if (!$retryable) {
                return false;
            }

            $query = Db::table('payment_event_log')->where('id', $this->rowValue($existing, 'id'));
            if ($status === 'failed') {
                $query->where('status', 'failed');
            } else {
                $query->where('status', 'processing')->where('updatetime', $updatedAt);
            }
            return $query->update([
                'status' => 'processing',
                'error_message' => '',
                'processed_at' => 0,
                'updatetime' => time(),
            ]) === 1;
        }

        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
        $orderSn = $this->normalizePaypalOrderSn((string)($resource['custom_id'] ?? $resource['invoice_id'] ?? ''));
        $externalId = (string)($resource['id'] ?? $resource['supplementary_data']['related_ids']['order_id'] ?? '');
        try {
            Db::table('payment_event_log')->insert([
                'provider' => self::PAY_TYPE_PAYPAL,
                'event_id' => $eventId,
                'event_type' => $eventType,
                'order_sn' => $orderSn,
                'external_id' => $externalId,
                'status' => 'processing',
                'error_message' => '',
                'payload' => json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'received_at' => time(),
                'processed_at' => 0,
                'createtime' => time(),
                'updatetime' => time(),
            ]);
            return true;
        } catch (\Throwable $e) {
            if (Db::table('payment_event_log')
                ->where('provider', self::PAY_TYPE_PAYPAL)
                ->where('event_id', $eventId)
                ->exists()) {
                return false;
            }
            throw $e;
        }
    }

    private function completePaypalWebhookEvent(string $eventId, string $status, string $error = ''): void
    {
        Db::table('payment_event_log')
            ->where('provider', self::PAY_TYPE_PAYPAL)
            ->where('event_id', $eventId)
            ->update([
                'status' => $status,
                'error_message' => mb_substr($error, 0, 1000, 'UTF-8'),
                'processed_at' => time(),
                'updatetime' => time(),
            ]);
    }

    private function paypalWebhookNeedsReview(string $eventType): bool
    {
        return in_array($eventType, [
            self::PAYPAL_EVENT_APPROVAL_REVERSED,
            'PAYMENT.CAPTURE.REFUNDED',
            'PAYMENT.CAPTURE.REVERSED',
            'PAYMENT.CAPTURE.DENIED',
            'CUSTOMER.DISPUTE.CREATED',
            'CUSTOMER.DISPUTE.UPDATED',
            'CUSTOMER.DISPUTE.RESOLVED',
        ], true);
    }

    private function paypalWebhookResultStatus(string $eventType): string
    {
        if ($this->paypalWebhookNeedsReview($eventType)) {
            return 'review';
        }
        if (!in_array($eventType, [self::PAYPAL_EVENT_ORDER_APPROVED, self::PAYPAL_EVENT_CAPTURE_COMPLETED], true)) {
            return 'ignored';
        }
        return 'processed';
    }

    private function buildPaypalCallbackBaseUrl(RequestInterface $request): string
    {
        $envUrl = trim($this->globalConfig->get('paypal_callback_url', ''));
        if ($envUrl !== '') {
            return rtrim($envUrl, '/') . '/';
        }

        [$scheme, $host] = $this->externalSchemeAndHost($request);

        $prefix = trim((string) env('paypal_return_path_prefix', ''), '/');
        if ($prefix === '' && str_starts_with($request->getUri()->getPath(), '/api/')) {
            $prefix = 'api';
        }
        if ($prefix === '' && $this->isLocalDevHost($host)) {
            $prefix = 'api';
        }

        return $scheme . '://' . $host . '/' . ($prefix !== '' ? $prefix . '/' : '');
    }

    private function buildFrontendBaseUrl(RequestInterface $request): string
    {
        $envUrl = trim($this->globalConfig->get('frontend_url', ''));
        if ($envUrl !== '') {
            $envUrl = preg_replace('#/api/?$#', '/', rtrim($envUrl, '/')) ?: $envUrl;
            return rtrim($envUrl, '/') . '/';
        }

        [$scheme, $host] = $this->externalSchemeAndHost($request);
        return $scheme . '://' . $host . '/';
    }

    private function buildGwResultUrl(RequestInterface $request, string $page): string
    {
        return $this->appendKefuQuery($this->buildFrontendBaseUrl($request) . 'gw/' . ltrim($page, '/'));
    }

    private function appendKefuQuery(string $url): string
    {
        $kefuId = trim($this->globalConfig->get('set_customer_service', ''));
        if ($kefuId === '') {
            return $url;
        }

        $separator = str_contains($url, '?') ? '&' : '?';
        return $url . $separator . 'kefu=' . rawurlencode($kefuId);
    }

    private function externalSchemeAndHost(RequestInterface $request): array
    {
        $uri = $request->getUri();
        $scheme = trim(explode(',', $request->getHeaderLine('x-forwarded-proto'))[0]) ?: ($uri->getScheme() ?: 'http');
        $host = trim(explode(',', $request->getHeaderLine('x-forwarded-host'))[0]) ?: ($request->getHeaderLine('host') ?: $uri->getHost());

        if (preg_match('#^(127\.0\.0\.1|localhost):9501$#', $host)) {
            $host = 'localhost:8080';
        }

        return [$scheme, $host];
    }

    private function isLocalDevHost(string $host): bool
    {
        return str_starts_with($host, 'localhost') || str_starts_with($host, '127.0.0.1');
    }

    private function formatMoney(float $money): string
    {
        return sprintf('%.2f', $money);
    }

    private function moneyEquals(float $left, float $right): bool
    {
        return $this->formatMoney($left) === $this->formatMoney($right);
    }

    private function rowValue($row, string $key, $default = null)
    {
        if (is_array($row)) {
            return $row[$key] ?? $default;
        }

        if (is_object($row)) {
            return $row->{$key} ?? $default;
        }

        return $default;
    }

    private function writePaymentLog(string $file, array $context): void
    {
        $logFile = BASE_PATH . '/runtime/logs/' . $file . '.log';
        file_put_contents(
            $logFile,
            date('Y-m-d H:i:s') . ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) . PHP_EOL,
            FILE_APPEND
        );
    }
}
