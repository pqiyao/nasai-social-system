<?php

namespace app\pay\common;

use think\Env;

/**
 * 蓝新金流支付
 */
class Lxpay
{
    public $config = [];

    public function __construct($option = [])
    {
        $payConfig = [
            'Hash_iv'     => Env::get('lx.Hash_iv'), #iv
            'Hash_key'    => Env::get('lx.Hash_key'), #key
            'Merchant_id' => Env::get('lx.Merchant_id'), #商户号
            #生产环境
//            'url'         => 'https://ccore.newebpay.com/MPG/mpg_gateway',  //支付请求接口
//            'url_close'   => 'https://ccore.newebpay.com/API/CreditCard/Close' //取消订单退款请求接口
            #测试环境
            'url'         => 'https://ccore.newebpay.com/MPG/mpg_gateway',  //支付请求接口
            'url_close'   => 'https://ccore.newebpay.com/API/CreditCard/Close' //取消订单退款请求接口
        ];
        $config    = [
            'TimeStamp'   => time(),
            'Version'     => '2.0',
            'RespondType' => 'JSON',
            'ALIPAY'      => '0', //退款規則
            'UNIONPAY'    => '0', //银行卡支付
            'CVS'         => '0', //超商代碼繳費啟用 1启用
            'LoginType'   => '0',  //蓝新金流会员 0不需要登陆
            'CREDIT'      => '1', //一次付清啟用 1启用
            'InstFlag'    => '1', //分期付款啟用  0不启用
        ];
        return $this->config = compact('payConfig', 'config');
    }


    /**
     * @param string $no 订单编号
     * @param int $amt 金额
     * @param string $notifyUrl 支付成功回调方法
     * @param string $desc 说明
     */
    public function payment(string $no, int $amt, string $notifyUrl, string $desc)
    {
        $key                                       = $this->config['payConfig']['Hash_key'];
        $iv                                        = $this->config['payConfig']['Hash_iv'];
        $mid                                       = $this->config['payConfig']['Merchant_id'];
        $this->config['config']['MerchantOrderNo'] = $no;
        $this->config['config']['Amt']             = round($amt); //取整数
        $this->config['config']['ItemDesc']        = $desc;
        $this->config['config']['MerchantID']      = $mid;
        $this->config['config']['NotifyURL']       = $notifyUrl; //支付通知網址
//        $this->config['config']['ReturnURL']       = Env::get('url.url') . 'h5/pages/user/user?type=1';
        $this->config['config']['ClientBackURL']   = Env::get('url.url') . 'h5/pages/user/user';
        $data                                      = http_build_query($this->config['config']);
        //支付数据加密
        $tradeInfo = bin2hex(openssl_encrypt($data, "AES-256-CBC", $key, OPENSSL_RAW_DATA, $iv));
        //加密
        $hash     = "HashKey=" . $key . "&" . $tradeInfo . "&HashIV=" . $iv;
        $tradeSha = strtoupper(hash("sha256", $hash));
        # 支付form表单地址
        $pay_from = Env::get('url.uri') . "pay/pay/pay.html";
        # 数据整合
        return [
            'MerchantID' => $mid,
            'TradeInfo'  => $tradeInfo,
            'TradeSha'   => $tradeSha,
            'Version'    => $this->config['config']['Version'],
            'pay_from'   => $pay_from,
            'url'        => $this->config['payConfig']['url']
        ];
    }


    /**
     * @取消订单退款
     */
    public function closePay(string $no, int $amt, string $notifyUrl)
    {
        $key      = $this->config['payConfig']['Hash_key'];
        $iv       = $this->config['payConfig']['Hash_iv'];
        $mid      = $this->config['payConfig']['Merchant_id'];
        $data     = http_build_query(array(
            'RespondType'     => 'JSON',
            'Version'         => '1.1',
            'Amt'             => round($amt),
            'MerchantOrderNo' => $no,
            'TimeStamp'       => time(),
            'IndexType'       => '1', //MerNO, or TradeNo
            'CloseType'       => '1', //1 for fund, 2 for refund
            'NotifyURL'       => $notifyUrl, //取消订单
        ));
        $postData = bin2hex(openssl_encrypt($data, "AES-256-CBC", $key, OPENSSL_RAW_DATA, $iv));
        # 取消订单请求页面
        $pay_from = Env::get('url.uri') . "pay/pay/close.html"; //TODO 未使用
        return [
            'MerchantID_' => $mid,
            'PostData_'   => $postData,
            'pay_from'    => $pay_from,
        ];
    }


    /**
     * 解密
     * @param $param
     * @return array|mixed
     */
    public function decrypt($param)
    {
        if (!$param) return [];
        $result_arr = $param;
        if (!isset($result_arr['Status']) || $param['Status'] != 'SUCCESS') return [];
        $string = $result_arr['TradeInfo'];
        $key    = $this->config['payConfig']['Hash_key'];
        $iv     = $this->config['payConfig']['Hash_iv'];
        $data   = $this->strippadding(openssl_decrypt(hex2bin($string), "AES-256-CBC", $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv));
        return json_decode($data, true);
    }


    /**
     * 解密数据预处理
     * @param $string
     * @return false|string
     */
    function strippadding($string)
    {
        $slast  = ord(substr($string, -1));
        $slastc = chr($slast);
        $pcheck = substr($string, -$slast);
        if (preg_match("/$slastc{" . $slast . "}/", $string)) {
            $string = substr($string, 0, strlen($string) - $slast);
            return $string;
        } else {
            return false;
        }
    }


    /**
     * @取消支付form 使用cURL发送POST请求
     */
    public function get_refund($data = null, $url = null)
    {
        if ($data == null || $url == null) {
            return null;
        }
        // 创建一个cURL句柄
        $ch = curl_init();
        // 设置cURL选项
        curl_setopt($ch, CURLOPT_URL, $url); // 实际的外部链接
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, [ //表单字段和值
            'MerchantID_' => $data['MerchantID_'],
            'PostData_'   => $data['PostData_'],
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        // 执行cURL请求并获取响应
        $response = curl_exec($ch);
        // 检查是否有错误
        if (curl_errno($ch)) {
            echo 'cURL错误: ' . curl_error($ch);
        }
        // 关闭cURL句柄
        curl_close($ch);
        return json_decode($response, true);
    }
}