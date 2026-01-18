<?php

declare(strict_types=1);

namespace App\Model;

use Psr\Http\Message\RequestInterface;
//require dirname(__FILE__, 2) . '/vendor/autoload.php';
use Qcloud\Cos\Client;
class Signature {
    
    public static function get_url($url){
        $secretId = ""; //替换为用户的 secretId，请登录访问管理控制台进行查看和管理，https://console.cloud.tencent.com/cam/capi
        $secretKey = ""; //替换为用户的 secretKey，请登录访问管理控制台进行查看和管理，https://console.cloud.tencent.com/cam/capi
        $region = "ap-nanjing"; //替换为用户的 region，已创建桶归属的region可以在控制台查看，https://console.cloud.tencent.com/cos5/bucket
        $cosClient = new Client(//Qcloud\Cos\
            array(
                'region' => $region,
                'schema' => 'https', //协议头部，默认为http
                'credentials' => array(
                    'secretId' => $secretId,
                    'secretKey' => $secretKey
                )
            )
        );
        //$local_path = "/data/exampleobject";
        
        try {//mixun-img-1259035129.cos.ap-nanjing.myqcloud.com
            $bucket = '';//"examplebucket-1250000000"; //存储桶，存储桶名称，由BucketName-Appid 组成，可以在COS控制台查看 https://console.cloud.tencent.com/cos5/bucket
            $key = $url;//"exampleobject"; //对象在存储桶中的位置，即对象键
            $signedUrl = $cosClient->getObjectUrl(
                $bucket,
                $key,
                '+10 minutes', //签名的有效时间
                [
                    'ResponseContentDisposition' => 'inline',
                    'Params' => [ // Params中可以传自定义querystring
                    //ci-process=snapshot&time=1&format=jpg
                        'ci-process' => 'snapshot',
                        'time' => '1',
                        'format'=>'png'
                    ],
                ]
            );
            // 请求成功
            return $signedUrl;
        } catch (\Exception $e) {
            // 请求失败
            return '';
        }
    }
        
}
