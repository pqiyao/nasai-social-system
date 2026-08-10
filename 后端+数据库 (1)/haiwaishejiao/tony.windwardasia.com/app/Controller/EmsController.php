<?php

declare(strict_types=1);

namespace App\Controller;

use Hyperf\HttpServer\Annotation\AutoController;
use Hyperf\HttpServer\Contract\RequestInterface;
use Hyperf\Guzzle\ClientFactory;
use Hyperf\Logger\LoggerFactory;
use Psr\Log\LoggerInterface;
use App\Model\User;
use App\Model\Ems;



/**
 * 邮箱验证码接口
 */
#[AutoController]
class EmsController extends AbstractController{

    private ClientFactory $clientFactory;
    private LoggerInterface $logger;

    public function __construct(ClientFactory $clientFactory, LoggerFactory $loggerFactory)
    {
        $this->clientFactory = $clientFactory;
        $this->logger = $loggerFactory->get('email');
    }

    /**
     * 发送验证码
     *
     * @ApiMethod (POST)
     * @param string $mobile 手机号
     * @param string $event 事件名称
     */
    public function send(RequestInterface $req)
    {
        $email = $req->input("email",'');
        $event = $req->input("event",'register');

        if (!$email || !preg_match("/^[a-zA-Z0-9_.+-]+@[a-zA-Z0-9-]+\.[a-zA-Z0-9-.]+$/",$email )) {
            return error('邮箱格式不正确');
        }

        $last = Ems::query()->where('email',$email)->where('event',$event)->orderBy('id', 'DESC')->first();
        if ($last && time() - $last['createtime'] < 60) {
            return error('发送频繁');
        }
        if ($event) {
            $userinfo = User::query()->where('email',$email)->first();
            if (($event == 'register'  ) && $userinfo) {//|| $event ==
                //已被注册
                return error('已被注册');
            } elseif (in_array($event, ['changeemail']) && $userinfo) {
                //被占用
                return error('已被占用');
            } elseif (in_array($event, ['changepwd', 'resetpwd']) && !$userinfo) {
                //未注册
                return error('未注册');
            }
        }
        $baseUri = trim((string)env('uri', ''));
        if ($baseUri === '') {
            $this->logger->error('邮箱验证码服务地址未配置');
            return error('发送失败');
        }

        try {
            $client = $this->clientFactory->create();
            $response = $client->get(rtrim($baseUri, '/') . '/api/ems/send', [
                'query' => [
                    'email' => $email,
                    'event' => $event,
                ],
                'connect_timeout' => 3.0,
                'timeout' => 15.0,
                'http_errors' => false,
            ]);

            if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
                $this->logger->warning('邮箱验证码服务响应异常', [
                    'event' => $event,
                    'status' => $response->getStatusCode(),
                ]);
                return error('发送失败');
            }

            $result = json_decode((string)$response->getBody(), true);
            if (!is_array($result) || (string)($result['code'] ?? '') !== '1') {
                $this->logger->warning('邮箱验证码服务返回失败', ['event' => $event]);
                return error('发送失败');
            }
        } catch (\Throwable $e) {
            $this->logger->error('邮箱验证码服务请求失败', [
                'event' => $event,
                'error' => $e->getMessage(),
            ]);
            return error('发送失败');
        }

        return success('发送成功');
    }

    /**
     * 检测验证码
     *
     * @ApiMethod (POST)
     * @param string $email 手机号
     * @param string $event 事件名称
     * @param string $captcha 验证码
     */
    public function check(RequestInterface $req)
    {//return success('成功');
        $email = $req->input("email");
        $event = $req->input("event");
        $event = $event ? $event : 'register';
        $captcha = $req->input("captcha");

        if (!$email || !preg_match("/^[a-zA-Z0-9_.+-]+@[a-zA-Z0-9-]+\.[a-zA-Z0-9-.]+$/",$email )) {
            return error('邮箱格式不正确');
        }

        if ($event) {
            $userinfo = User::query()->where('email',$email)->first();
            if ($event == 'register' && $userinfo) {
                //已被注册
                return error('已被注册');
            } elseif (in_array($event, ['changemobile']) && $userinfo) {
                //被占用
                return error('已被占用');
            } elseif (in_array($event, ['changepwd', 'resetpwd']) && !$userinfo) {
                //未注册
                return error('未注册');
            }
        }
        $ret = Ems::check($email, $captcha, $event);
        if ($ret) {
            return success('成功');
        } else {
            return error('验证码不正确');
        }
    }
}
