<?php

namespace app\pay\controller;
use app\common\controller\Frontend;
use app\pay\common\Lxpay;
use think\Exception;

class Pay extends Frontend
{
    protected $noNeedLogin = '*';
    protected $noNeedRight = '*';


    /**
     * @param Lxpay $pay
     * @return string
     * @throws Exception @支付的form表单
     */
    public function pay(Lxpay $pay): string
    {
        $pay_config = $pay->config['payConfig'];
        $this->view->assign('data', ['url' => $pay_config['url'],]);
        return $this->view->fetch();
    }


    /**
     * @param Lxpay $pay
     * @return string
     * @throws Exception @用户取消订单退款  未使用
     */
    public function close(Lxpay $pay): string
    {
        $pay_config = $pay->config['payConfig'];
        $this->view->assign('data', ['url' => $pay_config['url_close'],]);
        return $this->view->fetch();
    }

}