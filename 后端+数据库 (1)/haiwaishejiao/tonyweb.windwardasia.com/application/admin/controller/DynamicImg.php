<?php

namespace app\admin\controller;

use app\common\controller\Backend;
use think\Request;
/**
 * 动态图
 *
 * @icon fa fa-circle-o
 */
class DynamicImg extends Backend
{

    /**
     * DynamicImg模型对象
     * @var \app\admin\model\DynamicImg
     */
    protected $model = null;

    public function _initialize()
    {
        parent::_initialize();
        $this->model = new \app\admin\model\DynamicImg;
        $this->view->assign("sourceTypeList", $this->model->getSourceTypeList());
        $this->view->assign("isQualifiedList", $this->model->getIsQualifiedList());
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
        
        $dynamic_id = Request::instance()->param('dynamic_id');

        //当前是否为关联查询
        $this->relationSearch = false;
        //设置过滤方法
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            //如果发送的来源是Selectpage，则转发到Selectpage
            if ($this->request->request('keyField')) {
                return $this->selectpage();
            }
            list($where, $sort, $order, $offset, $limit) = $this->buildparams();

            $list = $this->model
                    ->where(function($sql)use($dynamic_id){
                        if($dynamic_id){$sql->where('dynamic_id',$dynamic_id);}
                        return $sql;
                    })
                    ->where($where)
                    ->order($sort, $order)
                    ->paginate($limit);

            foreach ($list as $row) {
                $row->visible(['id','image','source_type']);
                $path = parse_url($row->image, PHP_URL_PATH) ?: $row->image;
                $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
				$row->ext = $ext;
				$row->image = cdnurl($row->image,true);
            }

            $result = array("total" => $list->total(), "rows" => $list->items());

            return json($result);
        }
        return $this->view->fetch();
    }

}
