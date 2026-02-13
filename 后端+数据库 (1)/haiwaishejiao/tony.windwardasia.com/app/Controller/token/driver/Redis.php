<?php

namespace App\Controller\token\driver;

use App\Controller\token\Driver;
// use Hyperf\Utils\ApplicationContext;
use App\Service\TokenServer;

use Hyperf\Di\Annotation\Inject;
use Hyperf\Redis\RedisFactory;
use Hyperf\Context\ApplicationContext;

use Hyperf\Nsq\Nsq;

/**
 * Token操作类
 */
class Redis extends Driver
{
    #[Inject]
    private Nsq $nsq;

    protected $options = [
        'host'        => '127.0.0.1',
        'port'        => 6379,
        'password'    => '',
        'select'      => 0,
        'timeout'     => 0,
        'expire'      => 0,
        'persistent'  => false,
        'userprefix'  => 'app_up:',
        'tokenprefix' => 'app_tp:',
        'expire'   => 604800
    ];

    /**
     * 构造函数
     * @param array $options 缓存参数
     * @throws \BadFunctionCallException
     * @access public
     */
    public function __construct($options = []){
        if (!empty($options)) {
            $this->options = array_merge($this->options, $options);
        }
        //redis
        // $container = ApplicationContext::getContainer();
        // $this->handler = $container->get(\Hyperf\Redis\Redis::class);
        // $this->handler->select(0);
        
        $container = ApplicationContext::getContainer();
        // 通过 DI 容器获取或直接注入 RedisFactory 类
        $this->handler = $container->get(RedisFactory::class)->get('default');
        $this->handler->select(0);
    }

    /**
     * 获取加密后的Token
     * @param string $token Token标识
     * @return string
     */
    protected function getEncryptedToken($token){
        $config = Driver::$config;
        return $this->options['tokenprefix'] . hash_hmac($config['hashalgo'], $token, $config['key']);
    }

    /**
     * 获取会员的key
     * @param $user_id
     * @return string
     */
    protected function getUserKey($user_id)
    {   
        return $this->options['userprefix'] . $user_id;
    }

    /**
     * 存储Token
     * @param   string $token   Token
     * @param   int    $user_id 会员ID
     * @param   int    $expire  过期时长,0表示无限,单位秒
     * @return bool
     */
    public function set($token, $user_id, $expire = 0)
    {   
        // $this->clear($user_id);
        if (is_null($expire)) {
            $expire = $this->options['expire'];
        }
        if ($expire instanceof \DateTime) {
            $expire = $expire->getTimestamp() - time();
        }
        $this->handler->select(0);
        $key = $this->getEncryptedToken($token);
        if ($expire) {
            $result = $this->handler->setex($key, $expire, $user_id);
        } else {
            $result = $this->handler->set($key, $user_id);
        }
        //写入会员关联的token
        $this->handler->sAdd($this->getUserKey($user_id), $key);
        $this->on_line($user_id);
        return $result;
    }

    /**
     * 获取Token内的信息
     * @param   string $token
     * @return  array
     */
    public function get($token)
    {
        $key = $this->getEncryptedToken($token);
        $this->handler->select(0);
        $value = $this->handler->get($key);
        if (is_null($value) || false === $value) {
            return [];
        }
        //获取有效期
        $expire = $this->handler->ttl($key);
        $expire = $expire < 0 ? 7 * 86400 : $expire;
        $expiretime = time() + $expire;
        //解决使用redis方式储存token时api接口Token刷新与检测因expires_in拼写错误报错的BUG
        $result = ['token' => $token, 'user_id' => $value, 'expiretime' => $expiretime, 'expires_in' => $expire];
        $this->on_line($value);
        return $result;
    }

    /**
     * 判断Token是否可用
     * @param   string $token   Token
     * @param   int    $user_id 会员ID
     * @return  boolean
     */
    public function check($token, $user_id)
    {
        $data = self::get($token);
        return $data && $data['user_id'] == $user_id ? true : false;
    }

    /**
     * 删除Token
     * @param   string $token
     * @return  boolean
     */
    public function delete($token)
    {   
        $data = $this->get($token);
        if ($data) {
            $key = $this->getEncryptedToken($token);
            $user_id = $data['user_id'];
            $this->handler->select(0);
            $this->handler->del($key);
            $this->handler->sRem($this->getUserKey($user_id), $key);
            $this->handler->del('on_line_'.$user_id);
        }
        return true;

    }

    /**
     * 删除指定用户的所有Token
     * @param   int $user_id
     * @return  boolean
     */
    public function clear($user_id)
    {   $this->handler->select(0);
        $keys = $this->handler->sMembers($this->getUserKey($user_id));
        $this->handler->del($this->getUserKey($user_id));
        $this->handler->del($keys);
        return true;
    }
    
    public function on_line($user_id){
        $this->nsq->publish('token', json_encode(['action'=>'on_line','user_id'=>$user_id]));
    }
    
    
    /**
     * @var TokenServer
     */
    //#[Inject]
    // protected $service;
    // public function on_line($user_id){
    //     $this->service->on_line($user_id);
    // }
        // $this->handler->select(0);
        // $this->handler->hset('global_online',strval($user_id),strval(time()));
        // $this->handler->setex('on_line_'.$user_id,300,1);
}
