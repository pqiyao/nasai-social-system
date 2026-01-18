<?php

declare(strict_types=1);

use Yansongda\Pay\Pay;

return [
    'alipay' => [
        'default' => [
            // 必填-支付宝分配的 app_id
            'app_id' => env('ALIPAY_APP_ID', ''),
            // 必填-应用私钥 字符串或路径
            'app_secret_cert' => env('ALIPAY_APP_PRIVATE_KEY', ''),
            // 必填-应用公钥证书 路径
            'app_public_cert_path' => env('ALIPAY_APP_PUBLIC_CERT_PATH', BASE_PATH . '/certs/appCertPublicKey.crt'),
            // 必填-支付宝公钥证书 路径
            'alipay_public_cert_path' => env('ALIPAY_PUBLIC_CERT_PATH', BASE_PATH . '/certs/alipayCertPublicKey_RSA2.crt'),
            // 必填-支付宝根证书 路径
            'alipay_root_cert_path' => env('ALIPAY_ROOT_CERT_PATH', BASE_PATH . '/certs/alipayRootCert.crt'),
            'return_url' => env('ALIPAY_RETURN_URL', ''),
            'notify_url' => env('url').'money/notify_alipay',
            // 选填-服务商模式下的服务商 id，当 mode 为 Pay::MODE_SERVICE 时使用该参数
            'service_provider_id' => '',
            // 选填-默认为正常模式。可选为： MODE_NORMAL, MODE_SANDBOX, MODE_SERVICE
            'mode' => Pay::MODE_NORMAL,
        ],
    ],
    'wechat' => [
        'default' => [
            // 必填-商户号，服务商模式下为服务商商户号
            'mch_id' => env('WECHAT_MCH_ID', ''),
            // 必填-商户秘钥
            'mch_secret_key' => env('WECHAT_MCH_SECRET_KEY', ''),
            // 必填-商户私钥 字符串或路径
            'mch_secret_cert' => env('WECHAT_MCH_PRIVATE_KEY_PATH', BASE_PATH . '/certs/apiclient_key.pem'),
            // 必填-商户公钥证书路径
            'mch_public_cert_path' => env('WECHAT_MCH_CERT_PATH', BASE_PATH . '/certs/apiclient_cert.pem'),
            // 必填
            'notify_url' => env('url').'money/notify_wxpay',
            'return_url' => env('WECHAT_RETURN_URL', ''),
            // 选填-公众号 的 app_id
            'mp_app_id' => env('WECHAT_MP_APP_ID', ''),
            // 选填-小程序 的 app_id
            'mini_app_id' => '',
            // 选填-app 的 app_id
            'app_id' => env('WECHAT_APP_ID', ''),
            // 选填-合单 app_id
            'combine_app_id' => '',
            // 选填-合单商户号
            'combine_mch_id' => '',
            // 选填-服务商模式下，子公众号 的 app_id
            'sub_mp_app_id' => '',
            // 选填-服务商模式下，子 app 的 app_id
            'sub_app_id' => '',
            // 选填-服务商模式下，子小程序 的 app_id
            'sub_mini_app_id' => '',
            // 选填-服务商模式下，子商户id
            'sub_mch_id' => '',
            // 选填-微信公钥证书路径, optional，强烈建议 php-fpm 模式下配置此参数
            'wechat_public_cert_path' => [
                '' => '',
            ],
            // 选填-默认为正常模式。可选为： MODE_NORMAL, MODE_SERVICE
            'mode' => Pay::MODE_NORMAL,
        ],
    ],
    'unipay' => [
        'default' => [
            // 必填-商户号
            'mch_id' => '',
            // 必填-商户公私钥
            'mch_cert_path' => '',
            // 必填-商户公私钥密码
            'mch_cert_password' => '000000',
            // 必填-银联公钥证书路径
            'unipay_public_cert_path' => '',
            // 必填
            'return_url' => '',
            // 必填
            'notify_url' => '',
            // 选填-默认为正常模式。可选为： MODE_NORMAL, MODE_SANDBOX
            'mode' => Pay::MODE_NORMAL,
        ],
    ],
    'http' => [ // optional
        'timeout' => 5.0,
        'connect_timeout' => 5.0,
        // 更多配置项请参考 [Guzzle](https://guzzle-cn.readthedocs.io/zh_CN/latest/request-options.html)
    ],
    'logger' => [
        'enable' => false,
        'config' => 'default',
    ],
];
