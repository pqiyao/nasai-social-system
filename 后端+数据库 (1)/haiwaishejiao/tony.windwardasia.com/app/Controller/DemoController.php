<?php
declare(strict_types=1);

namespace App\Controller;

use Hyperf\HttpServer\Contract\RequestInterface;
use Hyperf\HttpServer\Contract\ResponseInterface;
use Psr\Http\Message\ResponseInterface as Psr7ResponseInterface;
use Hyperf\HttpMessage\Cookie\Cookie;
use Hyperf\DbConnection\Db;
//use Hyperf\Utils\ApplicationContext;


use Hyperf\Utils\Coroutine;
use Hyperf\Utils\ApplicationContext;

use App\Task\AnnotationTask;

class DemoController extends AbstractController{

    public function index(RequestInterface $request, ResponseInterface $response): Psr7ResponseInterface
    {
        $this->assertLegacyFeatureEnabled('ENABLE_DEMO_ENDPOINTS');
        // 从请求中获得 id 参数
        $id = $request->input('id', 1);
        $uid = $request->query('uid', 0);
        $cookie = $request->cookie('name');
        $cookies = $request->getCookieParams();
        $all = $request->all();

        $cookie = new Cookie('uid', $uid);
        return $response->withCookie($cookie)->withContent('Hello Hyperf.');
    }
    
    public function user(RequestInterface $request, ResponseInterface $response)
    {
        $this->assertLegacyFeatureEnabled('ENABLE_DEMO_ENDPOINTS');
        // 从请求中获得 id 参数
        $id = $request->input('id', 1);
        $uid = $request->query('uid', 0);
        $cookie = $request->cookie('name');
        $cookies = $request->getCookieParams();
        $all = $request->all();
        $info = Db::table('user')->select('id','mobile')->where('id',$uid)->get();
        $container = ApplicationContext::getContainer();

        $redis = $container->get(\Hyperf\Redis\Redis::class);
        $result = $redis->set('user_'.$uid,json_encode($info));
        return ['id'=>(string)$id,'uid'=>$uid,'cookie'=>$cookie,'cookies'=>$cookies,'all'=>$all,'info'=>$info];
        
        
    }
    
    public function redis_user(RequestInterface $request, ResponseInterface $response)
    {
        $this->assertLegacyFeatureEnabled('ENABLE_DEMO_ENDPOINTS');
        
        $container = ApplicationContext::getContainer();
        $uid = $request->query('uid', 0);
        $redis = $container->get(\Hyperf\Redis\Redis::class);
        $result = $redis->get('user_'.$uid);
        return ['info'=>$result];
    }
    
    
    public function task_index(){
        $this->assertLegacyFeatureEnabled('ENABLE_DEMO_ENDPOINTS');
        $container = ApplicationContext::getContainer();
        $task = $container->get(AnnotationTask::class);
        $result = $task->handle(Coroutine::id());
    }
}
