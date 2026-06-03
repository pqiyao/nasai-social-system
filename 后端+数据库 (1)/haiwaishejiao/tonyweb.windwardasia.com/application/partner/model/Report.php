<?php

namespace app\partner\model;

use think\Model;


class Report extends Model
{

    

    

    // 表名
    protected $name = 'report';
    
    // 自动写入时间戳字段
    protected $autoWriteTimestamp = 'integer';

    // 定义时间戳字段名
    protected $createTime = 'createtime';
    protected $updateTime = false;
    protected $deleteTime = false;

    // 追加属性
    protected $append = [

    ];
    

    







    public function user(){
        return $this->belongsTo('User', 'user_id', 'id', [], 'LEFT')->setEagerlyType(0);
    }
    public function beuser(){
        return $this->belongsTo('User', 'beuser_id', 'id', [], 'LEFT')->setEagerlyType(0);
    }
}
