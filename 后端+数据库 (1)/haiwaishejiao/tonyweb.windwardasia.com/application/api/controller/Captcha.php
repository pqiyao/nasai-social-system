<?php

namespace app\api\controller;

use app\common\controller\Api;
use think\Db;

class captcha extends Api
{


    protected $noNeedLogin = ['*'];

    protected $num;
    protected $w;
    protected $h;

    /**
     * 获取验证码
     * @param $codeLength
     * @param $width
     * @param $height
     * @return string
     */
    public function getCode($codeLength = 4, $width = 150, $height = 50)
    {
        /*session_start();*/
        $code = '';
        for ($i = 0; $i < $codeLength; $i++) {
            $code .= rand(0, 9); // 生成数字
            /*  $code .= chr(rand(65, 90)); // 如果需要大写字母，取消注释这行
              $code .= chr(rand(97, 122)); // 如果需要小写字母，取消注释这行*/
        }
        // 将验证码写入 session
        /* $_SESSION['captcha'] = $code;*/
        // 创建图像资源
        $im = imagecreatetruecolor($width, $height);
        // 设置背景色
        $bg = imagecolorallocate($im, 255, 255, 255);
        // 填充背景
        imagefilledrectangle($im, 0, 0, $width, $height, $bg);
        // 设置验证码颜色
        $textColor = imagecolorallocate($im, 0, 0, 255); // 蓝色验证码
        // 随机生成干扰线
        for ($i = 0; $i < 5; $i++) {
            $lineColor = imagecolorallocate($im, rand(0, 255), rand(0, 255), rand(0, 255));
            imageline($im, rand(0, $width), rand(0, $height), rand(0, $width), rand(0, $height), $lineColor);
        }
        // 添加随机的小黑点
        for ($i = 0; $i < 50; $i++) {
            $pixel = imagecolorallocate($im, 0, 0, 0);
            imagesetpixel($im, rand(0, $width), rand(0, $height), $pixel);
        }
        // 将验证码绘制到图像上
        $fontSize = 20;
        $x        = 20;
        $y        = $height / 2 + $fontSize / 2 - 5;
        for ($i = 0; $i < strlen($code); $i++) {
            imagettftext($im, $fontSize, 0, $x, $y, $textColor, ROOT_PATH . 'public/assets/fonts/verdana.ttf', $code[$i]);
            $x += $fontSize + 10;
        }
        /*// 输出图片
                header('Content-Type: image/png');
                imagepng($im);
        // 释放图像资源
                imagedestroy($im);*/
        $url      = '/uploads/captcha/' . date('Ymdhis') . rand(1111, 9999) . '.png';
        $savePath = ROOT_PATH . 'public' . $url;
        imagepng($im, $savePath);
        $data             = ['code' => $code, 'code_url' => $url];
        $codeId           = Db::name('captcha')->insertGetId($data);
        $data['code_id']  = $codeId;
        $data['code_url'] = $this->request->domain() . $data['code_url'];
        return json_encode($data, JSON_UNESCAPED_UNICODE);
    }
}


