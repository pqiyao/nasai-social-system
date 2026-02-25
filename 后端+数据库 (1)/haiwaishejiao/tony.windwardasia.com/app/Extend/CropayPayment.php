<?php

declare(strict_types=1);

namespace App\Extend;

use Hyperf\Guzzle\ClientFactory;
use Hyperf\Logger\LoggerFactory;
use Psr\Log\LoggerInterface;

/**
 * Cropay支付系统接口封装类（修复方法缺失+参数匹配）
 */
class CropayPayment
{
    /**
     * 统一收单接口网关地址（官方文档指定）
     */
    const UNIFIED_PAY_URL = 'https://gateway.sslonlinepay.com/Api/payOrder.aspx';

    /**
     * 订单类型常量（仅保留跳转支付，其他冗余已删除）
     */
    const ORDER_TYPE_REDIRECT = 0;      // 跳转支付（你固定用的类型）

    private LoggerFactory $loggerFactory;
    private ClientFactory $clientFactory;
    private LoggerInterface $logger;
    private string $merchantId;       // 原始商户号（签名用）
    private string $merchantKey;      // 商户交易证书（order_hash）

    public function __construct(LoggerFactory $loggerFactory, ClientFactory $clientFactory)
    {
        $this->loggerFactory = $loggerFactory;
        $this->clientFactory = $clientFactory;
        $this->logger = $loggerFactory->get('cropay');
        $this->merchantId = env('CROPAY_MERCHANT_ID', '');
        $this->merchantKey = env('CROPAY_MERCHANT_KEY', '');

    }
    
    private function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * 新增：获取转换后的商户号（解决方法不存在错误）
     * @return int 转换后的值（原始商户号×818+5201314）
     */
    public function getTransformedMerchantId(): int
    {
        return (int)$this->merchantId * 818 + 5201314;
    }

    /**
     * 统一收单接口（核心方法，修复参数键名匹配）
     */
    public function createUnifiedPayment(array $orderData): array
    {
        try {
            if (empty($this->merchantId) || empty($this->merchantKey)) {
                throw new \RuntimeException('CROPAY_MERCHANT_ID or CROPAY_MERCHANT_KEY not configured');
            }

            $params = $this->buildUnifiedPayParams($orderData);
            $this->getLogger()->info('Cropay请求参数', ['params' => $params]);

            // 发送POST请求
            $client = $this->clientFactory->create();
            $response = $client->post(self::UNIFIED_PAY_URL, [
                'form_params' => $params,
                'timeout' => 30,
                'verify' => true,
            ]);

            // 解析XML响应
            $result = $response->getBody()->getContents();
            $this->getLogger()->info('Cropay响应原始数据', ['response' => $result]);
            $parsedResult = $this->parseResponse($result);

            // 校验状态
            $status = $parsedResult['status'] ?? '';
            $message = $parsedResult['message'] ?? '';
            if ($status === 'N' || $status === 'E') {
                throw new \Exception("支付失败({$status})：{$message}");
            } elseif (!in_array($status, ['Y', 'T'])) {
                throw new \Exception("未知状态：{$status}");
            }

            // 解码支付链接
            $parsedResult = $this->processPaymentUrl($parsedResult);
            return $parsedResult;
        } catch (\Exception $e) {
            $this->getLogger()->error('Cropay错误', ['error' => $e->getMessage(), 'orderData' => $orderData]);
            throw new \Exception('支付请求失败：' . $e->getMessage());
        }
    }

    /**
     * 验证回调签名（无需修改）
     */
    public function verifyNotifySignature(array $notifyData): bool
    {
        $requiredFields = ['merchant_id', 'merch_order_id', 'price_currency', 'price_amount', 'order_id', 'status', 'signature'];
        foreach ($requiredFields as $field) {
            if (empty($notifyData[$field])) {
                $this->getLogger()->warning('回调缺少字段', ['field' => $field]);
                return false;
            }
        }

        $signString = sprintf(
            '%s%s%s%s%s%s%s',
            $this->merchantKey,
            $notifyData['merchant_id'],
            $notifyData['merch_order_id'],
            $notifyData['price_currency'],
            $notifyData['price_amount'],
            $notifyData['order_id'],
            $notifyData['status']
        );
        $expectedSign = md5($signString);
        return hash_equals($expectedSign, (string)$notifyData['signature']);
    }

    /**
     * 构建请求参数（关键修复：账单/收货信息键名匹配）
     */
    private function buildUnifiedPayParams(array $orderData): array
    {
        // 1. 校验必选参数（键名与MoneyController组装的一致）
        $requiredFields = [
            'merch_order_id', 'merch_order_ori_id', 'price_amount',
            'url_sync', 'url_succ_back', 'url_fail_back',
            'bill_info', 'delivery_info', 'product_info',
            'guid', 'ip', 'url_referrer_domain'
        ];
        foreach ($requiredFields as $field) {
            if (empty($orderData[$field])) {
                throw new \Exception("缺失必选参数：{$field}");
            }
        }

        // 2. 基础参数处理
        $orderType = self::ORDER_TYPE_REDIRECT; // 固定跳转支付
        $transformedMerchantId = $this->getTransformedMerchantId();
        // $priceAmount = number_format((float)$orderData['price_amount'], 2, '.', '');
        $merchOrderDate = $orderData['merch_order_date'] ?? date('YmdHis');

        // 3. 组装参数（键名严格匹配，与MoneyController的cropayParams对应）
        $params = [
            // 插件参数
            'guid' => $orderData['guid'],
            'language' => $orderData['language'] ?? 'zh-cn',
            'ip' => $orderData['ip'],
            'url_referrer_domain' => $orderData['url_referrer_domain'],

            // 基础信息
            'merchant_id' => $transformedMerchantId,
            'order_type' => $orderType,
            'gw_version' => $orderData['gw_version'] ?? 'php(1.0)',
            'merch_order_ori_id' => $orderData['merch_order_ori_id'], // 修复默认值，不再依赖merchant_order_id
            'merch_order_id' => $orderData['merch_order_id'],
            'merch_order_date' => $merchOrderDate,
            'price_currency' => $orderData['price_currency'] ?? 'USD',
            'price_amount' => $orderData['price_amount'],
            'url_sync' => $orderData['url_sync'],
            'url_succ_back' => $orderData['url_succ_back'],
            'url_fail_back' => $orderData['url_fail_back'],
            'order_remark' => $orderData['order_remark'] ?? '',

            // 账单信息（键名与MoneyController的bill_info一致：name/address/country等）
            'bill_name' => $orderData['bill_info']['name'] ?? '',
            'bill_address' => $orderData['bill_info']['address'] ?? '',
            'bill_country' => $orderData['bill_info']['country'] ?? '',
            'bill_province' => $orderData['bill_info']['province'] ?? '',
            'bill_city' => $orderData['bill_info']['city'] ?? '',
            'bill_email' => $orderData['bill_info']['email'] ?? '',
            'bill_phone' => $orderData['bill_info']['phone'] ?? '',
            'bill_post' => $orderData['bill_info']['post'] ?? '',

            // 收货信息（键名与MoneyController的delivery_info一致）
            'delivery_name' => $orderData['delivery_info']['name'] ?? '',
            'delivery_address' => $orderData['delivery_info']['address'] ?? '',
            'delivery_country' => $orderData['delivery_info']['country'] ?? '',
            'delivery_province' => $orderData['delivery_info']['province'] ?? '',
            'delivery_city' => $orderData['delivery_info']['city'] ?? '',
            'delivery_email' => $orderData['delivery_info']['email'] ?? '',
            'delivery_phone' => $orderData['delivery_info']['phone'] ?? '',
            'delivery_post' => $orderData['delivery_info']['post'] ?? '',

            // 购物信息
            'product_name' => $orderData['product_info']['name'] ?? '',
            'product_sn' => $orderData['product_info']['sn'] ?? '',
            'quantity' => $orderData['product_info']['quantity'] ?? 1,
            'unit' => $orderData['product_info']['unit'] ?? $orderData['price_amount'],
        ];
        // 4. 生成签名（按文档规则）
        $signString = sprintf(
            '%s%s%s%s%s',
            $this->merchantKey,
            $this->merchantId, // 原始商户号
            $params['merch_order_id'],
            $params['price_currency'],
            $params['price_amount']
        );
        $params['signature'] = md5($signString);

        // 过滤空值
        return array_filter($params, function ($value) {
            return $value !== '' && $value !== null;
        });
    }

    /**
     * 解析XML响应（无需修改）
     */
    private function parseResponse(string $response): array
    {
        if (str_contains($response, '<payments>')) {
            libxml_disable_entity_loader(true);
            $xmlObj = simplexml_load_string($response, 'SimpleXMLElement', LIBXML_NOCDATA);
            if ($xmlObj === false) {
                throw new \Exception('XML解析失败：' . $response);
            }
            return json_decode(json_encode($xmlObj), true);
        }
        throw new \Exception('不支持的响应格式：' . $response);
    }

    /**
     * 解码支付链接（无需修改）
     */
    private function processPaymentUrl(array $parsedResult): array
    {
        if (empty($parsedResult['payment_url'])) {
            return $parsedResult;
        }
        $encodedUrl = $parsedResult['payment_url'];
        $decodedUrl = base64_decode($encodedUrl, true);
        if ($decodedUrl !== false && filter_var($decodedUrl, FILTER_VALIDATE_URL)) {
            $parsedResult['payment_url'] = $decodedUrl;
            $this->getLogger()->info('支付链接解码成功', ['decoded' => $decodedUrl]);
        } else {
            $this->getLogger()->warning('支付链接解码失败', ['encoded' => $encodedUrl]);
        }
        return $parsedResult;
    }
}
