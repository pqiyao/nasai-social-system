<?php

namespace app\admin\model;

use think\Model;


class Chat extends Model
{


    // 表名
    protected $name = 'chat_log';
    
    // 自动写入时间戳字段
    protected $autoWriteTimestamp = 'integer';

    // 定义时间戳字段名
    protected $createTime = 'createtime';
    protected $updateTime = false;
    protected $deleteTime = false;

    // 追加属性
    protected $append = [

    ];


    public function getStatusList()
    {
        return ['0' => __('未读'), '1' => __('已读')];
    }



}
