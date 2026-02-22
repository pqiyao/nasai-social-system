<?php

namespace app\welopay\controller;
use app\common\controller\Frontend;
use think\Exception;
use think\Env;
class Pay extends Frontend
{
    protected $noNeedLogin = '*';
    protected $noNeedRight = '*';


    /**
     * @param Welopay $pay
     */
    public function pay()
    {
        $this->error('invalid payment endpoint');
        $this->view->assign('data', ['url' => Env::get('welopay.url')]);
        return $this->view->fetch();
    }

}
