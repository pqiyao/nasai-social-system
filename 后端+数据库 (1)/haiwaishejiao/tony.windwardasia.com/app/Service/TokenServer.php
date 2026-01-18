<?php

declare(strict_types=1);

namespace App\Service;

use Hyperf\AsyncQueue\Annotation\AsyncQueueMessage;

use Hyperf\DbConnection\Db;
use Hyperf\Utils\ApplicationContext;

class TokenServer
{
    #[AsyncQueueMessage]
    public function on_line($user_id){
        $prefix = env('redis_prefix');
        $container = ApplicationContext::getContainer();
        $redis = $container->get(\Hyperf\Redis\Redis::class);
        $redis->hset($prefix.'global_online',strval($user_id),strval(time()));
        $redis->setex($prefix.'on_line_'.$user_id,180,1);
        $if = $redis->get($prefix.'online_time_'.$user_id);
        if($if==false){
            Db::table('user')->where('id',$user_id)->update(['online_time'=>time()]);
            $redis->setex($prefix.'online_time_'.$user_id,180,'1');
        }
        return;
    }

    
    
    
}