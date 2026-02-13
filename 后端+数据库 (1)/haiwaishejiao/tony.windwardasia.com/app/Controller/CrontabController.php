<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\User;
use Hyperf\HttpServer\Contract\RequestInterface;
//use Hyperf\HttpServer\Contract\ResponseInterface;
use Hyperf\DbConnection\Db;

use Hyperf\View\RenderInterface;
use Hyperf\Utils\ApplicationContext;

use Hyperf\Di\Annotation\Inject;
use Hyperf\Redis\Redis;
use Hyperf\Nsq\Nsq;

use GuzzleHttp\Client;
use Hyperf\Guzzle\CoroutineHandler;
use GuzzleHttp\HandlerStack;

use App\Model\User as UserModel;

class CrontabController extends AbstractController
{

    #[Inject]
    private Nsq $nsq;
    #[Inject]
    private Redis $redis;



    //机器人百分之四十的在线率
    //方案1

    public function online_rate_1(){
        //所有机器人
        $ids = Db::table('user')->where('forever_on','1')->pluck('id');
        if(!empty($ids)){
            foreach($ids as $user_id){
                $if = mt_rand(1,100);
                if($if<=40){
                    $this->nsq->publish('token', json_encode(['action'=>'on_line','user_id'=>$user_id]));
                }else{
                    continue;
                }
            }
        } 
    }
    
    //方案2
    public function online_rate(){
        //所有城市
        $citys = Db::table('user')->where('forever_on','1')->groupBy('point_city')->pluck('point_city');
        if(!empty($citys)){
            foreach($citys as $point_city){
                $uids = Db::table('user')->where('forever_on','1')->where('point_city',$point_city)->inRandomOrder()->pluck('id');
                if(!$uids->isEmpty()){
                    $uids = $uids->toArray();
                    $num = count($uids);
                    $need_num = ceil($num*0.4);
                    $start = $num-$need_num;
                    if($start>=0){
                        $ids = array_slice($uids,intval($start));
                        if(!empty($ids)){
                            foreach($ids as $user_id){
                                $this->nsq->publish('token', json_encode(['action'=>'on_line','user_id'=>$user_id]));
                            }
                        }
                    }
                }
                    
            }
        }
    }
    
    //定时发动态
    public function dynamic_warehouse(){
        //$redis->rpush($prefix.'crontab_dynamic_warehouse_doing',$key);
        $time = time();
        $prefix = env('redis_prefix');
        $list = $this->redis->lRange($prefix.'crontab_dynamic_warehouse',0,-1);
        $num = 0;
        if ($list) $num = count($list);
        for ($i = 0;$i<$num;$i++){
            $item_key = $this->redis->lpop($prefix.'crontab_dynamic_warehouse');//删，移除并返回列表key的头元素,[被删元素 | false]
            if($item_key!==false){
                $info = $this->redis->hgetall($prefix.$item_key);

                if ($info){
                    $this->redis->del($prefix.$item_key);
                    $city_name = $info['location'];
                    $lng_lat = get_city_lnglat($city_name);
                    $add = [
                        'action'=>'dynamic_add',
                        'content'=>$info['content'],
                        'location'=>$info['location'],
                        'lng'=>$lng_lat['lng'],
                        'lat'=>$lng_lat['lat'],
                        'imgs'=>$info['imgs']
                    ];
                    $start = strtotime($info['date']);
                    if($start==false){$start = time();}
                    $end = $start+86400;
                    $times = $info['times'];
                    if($times==false){$times = 1;}
                    $arr = rand_time_point($start,$end,$times);

                    if(!empty($arr)){
                        foreach($arr as $unix_time){

                            $add['createtime'] = $unix_time;
                            if($unix_time<=$time){
                                $this->nsq->publish('dynamic', json_encode($add));
                            }else{
                                $diff = $unix_time-$time;
                                $this->nsq->publish('dynamic', json_encode($add),$diff);
                            }

                        }
                    }
                    $i ++;
                }

            }
        }
    }
    

    //点赞慢增
    public function dynamic_great_inc(){

//        $time = time();
        $prefix = env('redis_prefix');
        $dynamic_great_start_time = $this->redis->hget($prefix.'global_config','dynamic_great_start_time');
        $dynamic_great_end_time = $this->redis->hget($prefix.'global_config','dynamic_great_end_time');
        $dynamic_cmt_start_num = $this->redis->hget($prefix.'global_config','dynamic_great_start_num');
        $dynamic_cmt_end_num = $this->redis->hget($prefix.'global_config','dynamic_great_end_num');
        if (!$dynamic_great_start_time){
            $time = time();
        }else{
            $dates = date('Y-m-d')." ".$dynamic_great_start_time;
            $time = strtotime($dates);
        }
        if (!$dynamic_great_end_time){
            $end_time = $time + 86400;
        }else{
            $dates = date('Y-m-d')." ".$dynamic_great_end_time;
            $end_time = strtotime($dates);
        }
        if (!$dynamic_cmt_start_num){
            $begin = 200;
        }else{
            $begin = $dynamic_cmt_start_num;
        }
        if (!$dynamic_cmt_end_num){
            $end_num = 700;
        }else{
            $end_num = $dynamic_cmt_end_num;
        }

        do{
            $dynamic_id = $this->redis->lpop($prefix.'crontab_dynamic_great');
            if($dynamic_id!==false){
                $user_id = Db::table('dynamic')->where('id',$dynamic_id)->value('user_id');
                $start = $time;
                $end = $end_time;
                $times = mt_rand((int)$begin,(int)$end_num);
                $arr = rand_time_point($start,$end,$times);
                sort($arr);
                $queue_key = 'dynamic_great_time_list_'.$dynamic_id;
                foreach($arr as $k=>$unix_time){
                    switch ($k) {
                        case 0:case 1:case 2:case 3:case 4:
                            $diff = $unix_time-$time;
                            $add = ['action'=>'dynamic_great','dynamic_id'=>$dynamic_id,'user_id'=>$user_id];
                            $this->nsq->publish('dynamic', json_encode($add),$diff);
                            break;
                        default:
                            $this->redis->rpush($prefix.$queue_key,"{$unix_time}");
                            break;
                    }
                }
            }
        }while($dynamic_id!==false);
        return success('1');
    }
    
    // 自动评论
    public function dynamic_cmt_inc(){
        $prefix = env('redis_prefix');
        $dynamic_great_start_time = $this->redis->hget($prefix.'global_config','dynamic_cmt_start_time');
        $dynamic_great_end_time = $this->redis->hget($prefix.'global_config','dynamic_cmt_end_time');
        $dynamic_cmt_start_num = $this->redis->hget($prefix.'global_config','dynamic_cmt_start_num');
        $dynamic_cmt_end_num = $this->redis->hget($prefix.'global_config','dynamic_cmt_end_num');
        if (!$dynamic_great_start_time){
            $time = time();
        }else{
            $dates = date('Y-m-d')." ".$dynamic_great_start_time;
            $time = strtotime($dates);
        }
        if (!$dynamic_great_end_time){
            $end_time = $time + 86400;
        }else{
            $dates = date('Y-m-d')." ".$dynamic_great_end_time;
            $end_time = strtotime($dates);
        }
        if (!$dynamic_cmt_start_num){
            $begin = 200;
        }else{
            $begin = $dynamic_cmt_start_num;
        }
        if (!$dynamic_cmt_end_num){
            $end_num = 700;
        }else{
            $end_num = $dynamic_cmt_end_num;
        }

        do{
            $dynamic_id = $this->redis->lpop($prefix.'crontab_dynamic_cmt');
            if($dynamic_id!==false){
                $user_id = Db::table('dynamic')->where('id',$dynamic_id)->value('user_id');
                $gender = Db::table('user')->where('id',$user_id)->value('gender');
                $gender = $gender=='2'?'1':'2';
                $start = $time;
                $end = $end_time;
                $times = mt_rand((int)$begin,(int)$end_num);
                $arr = rand_time_point($start,$end,$times);
                sort($arr);
                $queue_key = 'dynamic_cmt_time_list_'.$dynamic_id;
                foreach($arr as $k=>$unix_time){
                    switch ($k) {
                        case 0:case 1:case 2:case 3:case 4:
                            $diff = $unix_time-$time;
                            $add = ['action'=>'dynamic_cmt','dynamic_id'=>$dynamic_id,'user_id'=>$user_id,'gender'=>$gender];
                            $this->nsq->publish('dynamic', json_encode($add),$diff);
                            break;
                        default:
                            $this->redis->rpush($prefix.$queue_key,"{$unix_time}");
                            break;
                    }
                }
            }
        }while($dynamic_id!==false);
        return success('1');
    }
    
    //访客保证每个用户每日在20人左右 同城访问
    public function visit_user(){
        //查询所有用户
        $uids = UserModel::query()->where('forever_on','0')->select('id','gender','point_city')->get();
        if(!$uids->isEmpty()){
            //循环
            foreach ($uids as $y){
                //根据每个用户的性别，查询单个同城非同性用户
                if ($y->gender == 1){
                    $from = UserModel::query()->where('point_city',$y->point_city)->where('gender',2)->select('id')->inRandomOrder()->first();
                }else{
                    $from = UserModel::query()->where('point_city',$y->point_city)->where('gender',1)->select('id')->inRandomOrder()->first();
                }

                if($from!=null){
                    $add = ['action'=>'visit_user','from_id'=>$from->id,'to_id'=>$y->id];
                    $this->nsq->publish('users', json_encode($add),mt_rand(1,3600));
                }
            }
        }
        return 1;
    }
    

}
