<?php

namespace app\admin\model;

use think\Model;


class Greeting extends Model
{

    

    

    // 表名
    protected $name = 'greeting';
    
    // 自动写入时间戳字段
    protected $autoWriteTimestamp = false;

    // 定义时间戳字段名
    protected $createTime = false;
    protected $updateTime = false;
    protected $deleteTime = false;

    // 追加属性
    protected $append = [
        'status_text',
        'on_switch_text'
    ];
    

    
    public function getStatusList()
    {
        /*return ['1' => __('Status 1'), '2' => __('Status 2'), '3' => __('Status 3')];*/
        return ['1' => __('Status 1'), '2' => __('Status 2')];
    }

    public function getOnSwitchList()
    {
        return ['1' => __('On_switch 1'), '0' => __('On_switch 0')];
    }


    public function getStatusTextAttr($value, $data)
    {
        $value = $value ? $value : (isset($data['status']) ? $data['status'] : '');
        $list = $this->getStatusList();
        return isset($list[$value]) ? $list[$value] : '';
    }


    public function getOnSwitchTextAttr($value, $data)
    {
        $value = $value ? $value : (isset($data['on_switch']) ? $data['on_switch'] : '');
        $list = $this->getOnSwitchList();
        return isset($list[$value]) ? $list[$value] : '';
    }




}
