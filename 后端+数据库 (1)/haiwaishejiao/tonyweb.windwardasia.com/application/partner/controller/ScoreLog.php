<?php

namespace app\partner\controller;

use app\common\controller\PartnerBase;

/**
 * 会员积分变动管理
 *
 * @icon fa fa-circle-o
 */
class ScoreLog extends PartnerBase
{

    /**
     * ScoreLogs模型对象
     * @var \app\admin\model\ScoreLogs
     */
    protected $model = null;

    public function _initialize()
    {
        parent::_initialize();
        $this->model = new \app\partner\model\ScoreLog;

    }



    /**
     * 默认生成的控制器所继承的父类中有index/add/edit/del/multi五个基础方法、destroy/restore/recyclebin三个回收站方法
     * 因此在当前控制器中可不用编写增删改查的代码,除非需要自己控制这部分逻辑
     * 需要将application/admin/library/traits/Backend.php中对应的方法复制到当前控制器,然后进行修改
     */


    /**
     * 查看
     */
    public function index()
    {
        //当前是否为关联查询
        $this->relationSearch = true;
        //设置过滤方法
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            //如果发送的来源是Selectpage，则转发到Selectpage
            if ($this->request->request('keyField')) {
                return $this->selectpage();
            }
            list($where, $sort, $order, $offset, $limit) = $this->buildparams();
            $user_id = $this->request->param('user_id');

            $list = $this->model
                ->with(['user'])
                ->where(function($sql)use($user_id){
                    if($user_id){$sql->where('user_id',$user_id);}else{
                        $sql->where('user_id',$this->auth->id);
                    }
                })
                ->where($where)
                ->order($sort, $order)
                ->paginate($limit);

            foreach ($list as $row) {
                $row->visible(['id','score','before','after','memo','createtime']);
                $row->visible(['user']);
				$row->getRelation('user')->visible(['nickname']);
            }

            $result = array("total" => $list->total(), "rows" => $list->items());

            return json($result);
        }
        return $this->view->fetch();
    }

}
