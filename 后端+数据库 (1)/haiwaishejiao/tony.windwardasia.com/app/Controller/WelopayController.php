<?php
declare(strict_types=1);

namespace App\Controller;

use Hyperf\HttpServer\Contract\RequestInterface;
use Hyperf\Utils\ApplicationContext;
use Hyperf\DbConnection\Db;
use Hyperf\HttpServer\Annotation\Middleware;
use Hyperf\HttpServer\Annotation\Middlewares;
use App\Middleware\Auth\TokenMiddleware;
use Hyperf\Context\Context;
use Hyperf\Guzzle\ClientFactory;
use Hyperf\Logger\LoggerFactory;
#[Middlewares([TokenMiddleware::class])]
class WelopayController extends AbstractController
{
    /**
     * @RequestMapping(path="index", methods="GET")
     */
    public function index(RequestInterface $req)
    {
        $this->assertLegacyFeatureEnabled('ENABLE_LEGACY_WELOPAY_API');
        $logger = \Hyperf\Utils\ApplicationContext::getContainer()->get(LoggerFactory::class)->get('log', 'default');
        $logger->info('进入Welopay_index接口', [
            'params' => $req->all()
        ]);
        return success('Welopay index ok');
    }

    public function welopay(RequestInterface $req)
    {
        $this->assertLegacyFeatureEnabled('ENABLE_LEGACY_WELOPAY_API');
        // 获取HTTP请求参数
        $params = $req->all();
        // 签名加密
        $params['merchant_id'] = env('welopay_merchant_id');
        $params['account_id'] = env('welopay_account_id');
        $params['payment_method'] = 'PAYPAL';
        $params['currency'] = 'USD';
        $params['items'] = '虚拟金币#,#001#,#'.$params['amount'].'#,#1#,#0';
        $sign_key = env('welopay_key'); // 签名密钥
        $encryption_data = hash('sha256', $params['merchant_id'].$params['account_id'].$params['order_no'].$params['currency'].$params['amount'].$params['return_url'].$sign_key); // 加密数据
        // 创建请求数据
        $data = array_merge($params, ['encryption_data' => $encryption_data]);
        $logger = \Hyperf\Utils\ApplicationContext::getContainer()->get(LoggerFactory::class)->get('log', 'default');
        $logger->info('进入welopay接口', [
            'params' => $req->all()
        ]);
        // 处理响应
        if ($data) {
            return success('ok',env('url').'web/pay.html?'.http_build_query($data));
        } else {
            return error('请求失败');
        }
    }
         /**
     * 支付回调
     * @ApiMethod (POST)
     * @ApiRoute  (/api/callback/notify)
     */
    public function welopay_notify(RequestInterface $req)
    {
        $this->assertLegacyFeatureEnabled('ENABLE_LEGACY_WELOPAY_API');
        $logger = \Hyperf\Utils\ApplicationContext::getContainer()->get(LoggerFactory::class)->get('log', 'default');
        $logger->info('进入welopay_notify接口', [
            'params' => $req->all()
        ]);
        $params = $req->all();
        // 定义商户的签名密钥
        $sign_key = env('welopay_key'); // 签名密钥
        // 验证请求参数是否完整
        $required_params = [
            'merchant_id', 'account_id', 'transaction_id', 'order_no', 'amount',
            'currency', 'order_status', 'result_info', 'encryption_data'
        ];
        foreach ($required_params as $param) {
            if (!isset($params[$param])) {
                return error("缺少参数: $param");
            }
        }
  
        // 处理订单状态
        if ($params['order_status'] == '1') {
            $out_order_no = $params['order_no'];
            $amount = $params['amount'];
            $order_no = $params['transaction_id'];
            $data      = compact('out_order_no', 'amount', 'order_no');
            $url       = env('url') . 'money/notify_welo_pay?';
            // $result = Http::post($url,$data);
            $clientFactory = ApplicationContext::getContainer()->get(ClientFactory::class);
            $client = $clientFactory->create();
            $response = $client->post($url, ['form_params' => $data]);
            $logger->info('回调接口返回', [
            'params' => $response
        ]);
            $result = $response->getBody()->getContents();
            if ($result == 'SUCCESS') {
                return 'SUCCESS';
            } else {
                return 'FAIL';
            }
        } else {
            return 'FAIL';
        }
    }
    
    public function welopay_paypal(RequestInterface $req)
    {
        $this->assertLegacyFeatureEnabled('ENABLE_LEGACY_WELOPAY_API');
        // 获取HTTP请求参数
        $params = $req->all();
        // 签名加密
        $params['merchant_id'] = env('welopay_merchant_id');
        $params['account_id'] = env('welopay_account_pro_id');
        $params['payment_method'] = 'PAYPAL';
        $params['currency'] = 'USD';
        $params['items'] = '虚拟金币#,#001#,#'.$params['amount'].'#,#1#,#0';
        $sign_key = env('welopay_pro_key'); // 签名密钥
        $encryption_data = hash('sha256', $params['merchant_id'].$params['account_id'].$params['order_no'].$params['currency'].$params['amount'].$params['return_url'].$sign_key); // 加密数据
        // 创建请求数据
        $data = array_merge($params, ['encryption_data' => $encryption_data]);
        $logger = \Hyperf\Utils\ApplicationContext::getContainer()->get(LoggerFactory::class)->get('log', 'default');
        $logger->info('进入welopay_paypal接口', [
            'params' => $req->all()
        ]);
        // 处理响应
        if ($data) {
            return success('ok',env('url').'web/pay.html?'.http_build_query($data));
        } else {
            return error('请求失败');
        }
    }

         /**
     * 支付回调
     * @ApiMethod (POST)
     * @ApiRoute  (/api/callback/notify)
     */
    public function welopay_paypal_notify(RequestInterface $req)
    {
        $this->assertLegacyFeatureEnabled('ENABLE_LEGACY_WELOPAY_API');
        $logger = \Hyperf\Utils\ApplicationContext::getContainer()->get(LoggerFactory::class)->get('log', 'default');
        $logger->info('进入welopay_paypal_notify接口', [
            'params' => $req->all()
        ]);
        $params = $req->all();
        // 定义商户的签名密钥
        $sign_key = env('welopay_pro_key'); // 签名密钥
        // 验证请求参数是否完整
        $required_params = [
            'merchant_id', 'account_id', 'transaction_id', 'order_no', 'amount',
            'currency', 'order_status', 'result_info', 'encryption_data'
        ];
        foreach ($required_params as $param) {
            if (!isset($params[$param])) {
                return error("缺少参数: $param");
            }
        }
  
        // 处理订单状态
        if ($params['order_status'] == '1') {
            $out_order_no = $params['order_no'];
            $amount = $params['amount'];
            $order_no = $params['transaction_id'];
            $pay_type = 'welopay_paypal';
            $data      = compact('out_order_no', 'amount', 'order_no','pay_type');
            $url       = env('url') . 'money/notify_welo_pay?';
            // $result = Http::post($url,$data);
            $clientFactory = ApplicationContext::getContainer()->get(ClientFactory::class);
            $client = $clientFactory->create();
            $response = $client->post($url, ['form_params' => $data]);
            $logger->info('回调接口返回', [
            'params' => $response
        ]);
            $result = $response->getBody()->getContents();
            if ($result == 'SUCCESS') {
                return 'SUCCESS';
            } else {
                return 'FAIL';
            }
        } else {
            return 'FAIL';
        }
    }

    /**
     * @RequestMapping(path="error", methods="POST")
     */
    public function error(RequestInterface $req)
    {
        $this->assertLegacyFeatureEnabled('ENABLE_LEGACY_WELOPAY_API');
        $html = $this->getErrorPageHtml();
        return $this->response->raw($html)->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * 获取错误页面HTML
     */
    private function getErrorPageHtml(): string
    {
        return '<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Error</title>
    <style lang="css">
        * { margin: 0; padding: 0; }
        body {
            font-family: Arial, sans-serif;
            text-align: center;
            padding: 20px;
        }
        svg { margin: 10vh 0 10px; }
        h2 {
            color: #f76260;
            margin-bottom: 10px;
        }
        p {
            font-size: 14px;
            margin-bottom: 40px;
            color: #666;
        }
        button {
            max-width: 200px;
            color: #0984e3;
            text-decoration: none;
            border: 0;
            width: 50%;
            margin: 0 auto;
            height: 40px;
            border-radius: 999px;
            background-color: #fff;
        }
        .button {
            display: inline-block;
            height: 40px;
            background-color: #3498db;
            color: #fff;
            border: none;
            border-radius: 5px;
            font-size: 14px;
            line-height: 40px;
            font-weight: bold;
            text-decoration: none;
            text-transform: uppercase;
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
            transition: all 0.3s ease;
        }
        .button:active {
            background-color: #2980b9;
            box-shadow: 0 6px 12px rgba(0, 0, 0, 0.2);
        }
    </style>
</head>
<body>
    <svg t="1695345415196" class="icon" viewBox="0 0 1024 1024" version="1.1" xmlns="http://www.w3.org/2000/svg" p-id="8261" width="80" height="80">
        <path d="M512 0C229.376 0 0 229.376 0 512s229.376 512 512 512 512-229.376 512-512S794.624 0 512 0z m-2.048 794.624c-29.184 0-53.248-23.552-53.248-53.248 0-29.184 23.552-53.248 53.248-53.248 29.184 0 53.248 23.552 53.248 53.248 0 29.184-23.552 53.248-53.248 53.248z m37.888-166.912H472.064l-15.36-370.688c0-13.312 10.752-24.064 24.064-24.064h58.368c13.312 0 24.064 10.752 24.064 24.064l-15.36 370.688z" fill="#F76260" p-id="8262"></path>
    </svg>
    <h2>Error!</h2>
    <button class="button" onclick="onRechargeFailedClick()">Ok</button>
</body>
<script>
function onRechargeFailedClick() {
    window.location.href = "https://www.tomeetr.com/web/index.html#/";
}
</script>
</html>';
    }
}
?>
