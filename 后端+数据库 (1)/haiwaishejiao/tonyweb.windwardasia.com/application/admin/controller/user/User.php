<?php

namespace app\admin\controller\user;

use app\common\controller\Backend;
use app\common\library\Auth;
use think\Db;
use think\exception\PDOException;
use think\exception\ValidateException;
use Exception;
use app\common\library\Redis;
use think\Env;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Csv;


/**
 * 会员管理
 *
 * @icon fa fa-user
 */
class User extends Backend
{

    protected $relationSearch = true;
    protected $searchFields = 'id,username,nickname';

    /**
     * @var \app\admin\model\User
     */
    protected $model = null;

    public function _initialize()
    {
        parent::_initialize();
        $this->model = model('User');
        $this->assignconfig('detail', $this->auth->check('user/user/detail'));
        $this->assignconfig('data', $this->auth->check('user/user/data'));
        $this->assignconfig('user_son', $this->auth->check('user/user_son/index'));
        $this->assignconfig('edit_partner', $this->auth->check('user/user/edit_partner'));
        $this->assignconfig('insert_pic', $this->auth->check('user/user/insert_pic'));
        $this->assignconfig('edit_vip', $this->auth->check('user/user/edit_vip'));
        $this->assignconfig('edit_account', $this->auth->check('user/user/edit_account'));
        $this->assignconfig('edit_auth', $this->auth->check('user/user/edit_auth'));
        $this->assignconfig('edit_base', $this->auth->check('user/user/edit_base'));
        $this->assignconfig('edit_money', $this->auth->check('user/user/edit_money'));
        $this->assignconfig('edit_times', $this->auth->check('user/user/edit_times'));
        $this->assignconfig('follow', $this->auth->check('follow/index'));
        $this->assignconfig('forbid_user', $this->auth->check('forbid_user/index'));
        $this->assignconfig('unlock_chat', $this->auth->check('unlock_chat/index'));
        $this->assignconfig('unlock_weixin', $this->auth->check('unlock_weixin/index'));
        $this->assignconfig('dynamic', $this->auth->check('dynamic/index'));
        $this->assignconfig('photo', $this->auth->check('photo/index'));
        $this->view->assign("genderList", $this->model->getGenderList());
        $this->view->assign("isVipList", $this->model->getIsVipList());
        $this->view->assign("isAuthList", $this->model->getIsAuthList());
        $this->view->assign("firstRechargeList", $this->model->getFirstRechargeList());
        $this->view->assign("brandNewList", $this->model->getBrandNewList());
        $this->view->assign("girlSwitchList", $this->model->getGirlSwitchList());
        $this->view->assign("topSwitchList", $this->model->getTopSwitchList());
        $this->view->assign("nearbyHideList", $this->model->getNearbyHideList());
        $this->view->assign("distanceHideList", $this->model->getDistanceHideList());
        $this->view->assign("haveExitList", $this->model->getHaveExitList());
        $this->view->assign("imgAuthList", $this->model->getImgAuthList());
        $this->view->assign("videoAuthList", $this->model->getVideoAuthList());
        $this->view->assign("foreverOnList", $this->model->getForeverOnList());
        $this->view->assign("partnerStatusList", $this->model->getPartnerStatusList());
        $this->view->assign("isPartnerList", $this->model->getIsPartnerList());
    }

    /**
     * 查看
     */
    public function index()
    {
        $p_user = $this->request->param('p_user');
        //设置过滤方法
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            //如果发送的来源是Selectpage，则转发到Selectpage
            if ($this->request->request('keyField')) {
                return $this->selectpage();
            }

            list($where, $sort, $order, $offset, $limit) = $this->buildparams();
            $sort = 'user.createtime';
            $list = $this->model
                ->with('group')
                ->where(function ($sql) use ($p_user) {
                    if ($p_user) {
                        $sql->where('p_user', $p_user);
                    }
                    return $sql;
                })
                ->where($where)
                ->order($sort, $order)
                ->paginate($limit);
            $li   = Db::name('partner_level')->column('id,name,rate');
            foreach ($list as $k => &$v) {
                $avatar = trim((string)$v->avatar);
                $v->avatar = ($avatar && $avatar !== '0' && preg_match('/(\/uploads\/|\/assets\/|^https?:\/\/|^data:image\/)/i', $avatar))
                    ? cdnurl($avatar, true)
                    : letter_avatar($v->nickname);
                $v->hidden(['password', 'salt']);
                if ($v->p_user) {
                    $v->p_user_nickname = $this->model->where('id', $v->p_user)->value('nickname');
                } else {
                    $v->p_user_nickname = '';
                }
                if ($v->auth_image == false) {
                    $v->auth_image = '';
                }
                if ($v->auth_file == false) {
                    $v->auth_file = '';
                }
                if ($v->partner_id) {
                    if (isset($li[$v->partner_id])) {
                        $v->partner_name = $li[$v->partner_id]['name'];
                        $v->partner_rate = $li[$v->partner_id]['rate'];
                    } else {
                        $v->partner_name = '';
                        $v->partner_rate = '';
                    }
                } else {
                    $v->partner_name = '';
                    $v->partner_rate = '';
                }
            }
            $result = array("total" => $list->total(), "rows" => $list->items());

            return json($result);
        }
        $this->view->assign('p_user', $p_user);
        return $this->view->fetch();
    }

    /**
     * 添加
     */
    public function add()
    {
        if ($this->request->isPost()) {
            $this->token();
        }
        return parent::add();
    }

    /**
     * 编辑
     */
    public function edit($ids = null)
    {
        if ($this->request->isPost()) {
            $this->token();
        }
        $row                 = $this->model->get($ids);
        $this->modelValidate = true;
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        $this->view->assign('groupList', build_select('row[group_id]', \app\admin\model\UserGroup::column('id,name'), $row['group_id'], ['class' => 'form-control selectpicker']));
        // return parent::edit($ids);
        return $this->treu_edit($ids);
    }


    /**
     * 编辑
     *
     * @param $ids
     * @return string
     * @throws DbException
     * @throws \think\Exception
     */
    public function treu_edit($ids = null)
    {
        $row         = $this->model->get($ids);
        $yuan_status = $row->status;
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        $adminIds = $this->getDataLimitAdminIds();

        if (is_array($adminIds) && !in_array($row[$this->dataLimitField], $adminIds)) {
            $this->error(__('You have no permission'));
        }
        if (false === $this->request->isPost()) {
            $this->view->assign('row', $row);
            return $this->view->fetch();
        }
        $params = $this->request->post('row/a');
        if (empty($params)) {
            $this->error(__('Parameter %s can not be empty', ''));
        }
        $params = $this->preExcludeFields($params);
        $result = false;
        Db::startTrans();
        try {
            //是否采用模型验证
            if ($this->modelValidate) {
                $name     = str_replace("\\model\\", "\\validate\\", get_class($this->model));
                $validate = is_bool($this->modelValidate) ? ($this->modelSceneValidate ? $name . '.edit' : $name) : $this->modelValidate;
                $row->validateFailException()->validate($validate);
            }
            $result = $row->allowField(true)->save($params);
            Db::commit();
        } catch (ValidateException|PDOException|Exception $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }
        if (false === $result) {
            $this->error(__('No rows were updated'));
        } else {
            // user表,normal,hidden
            if ($yuan_status != $params['status'] && $params['status'] == 'hidden') {
                (new \app\common\library\token\driver\Redis())->clear($ids);
            }
        }
        $this->success();
    }

    public function change_permit_tx($ids, $is_permit_tx)
    {
        if (!$ids) {
            $this->error('参数错误');
        }
        if ($is_permit_tx != 0 && $is_permit_tx != 1) {
            $this->error('参数错误');
        }
        $R = Db::name('user')->where('id', $ids)->update(['permit_tx' => $is_permit_tx]);
        if ($R !== false) {
            $this->success('修改成功');
        } else {
            $this->error('修改失败');
        }
    }

    public function forever_on($ids, $forever_on)
    {
        if (!$ids) {
            $this->error('参数错误');
        }
        if ($forever_on != 0 && $forever_on != 1) {
            $this->error('参数错误');
        }
        $R = Db::name('user')->where('id', $ids)->update(['forever_on' => $forever_on]);
        if ($R !== false) {
            $this->success('修改成功');
        } else {
            $this->error('修改失败');
        }
    }

    public function is_ls($ids, $is_ls)
    {
        if (!$ids) {
            $this->error('参数错误');
        }
        if ($is_ls != 0 && $is_ls != 1) {
            $this->error('参数错误');
        }
        $R = Db::name('user')->where('id', $ids)->update(['is_ls' => $is_ls]);
        if ($R !== false) {
            $this->success('修改成功');
        } else {
            $this->error('修改失败');
        }
    }

    /**
     * 删除
     */
    public function del($ids = "")
    {
        if (!$this->request->isPost()) {
            $this->error(__("Invalid parameters"));
        }
        $ids                 = $ids ? $ids : $this->request->post("ids");
        $row                 = $this->model->get($ids);
        $this->modelValidate = true;
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        Auth::instance()->delete($row['id']);
        $is_p_user = \app\admin\model\User::get(['p_user' => $row['id']]);
        if ($is_p_user) {
            (new \app\admin\model\User)->where('id', $is_p_user)->update(['p_user' => 0]);
        }
        $this->success();
    }


    /**
     * 详情
     */
    public function detail($ids)
    {
        $row = $this->model
            ->field('id,nickname,mobile,gender,birthday,bio,score,money,son_num,p_user,son_money,forever_on,wx_id,height,weight,master_city,point_city,is_vip,vip_end_time,is_auth,first_recharge,brand_new,girl_switch,characters,relation,occupation,label,nearby_hide,distance_hide,unlock_chat,unlock_weixin,unlock_chatup,txy_times,need_edit,true_name,true_code,wechat_name,alipay_name,wechat,alipay,wx_openid,img_auth,video_auth,video_failure,successions,maxsuccessions,prevtime,logintime,loginip,loginfailure,joinip,jointime,createtime,updatetime,top_switch,exit_time,have_exit')
            ->where(['id' => $ids])->find();
        if (!$row) {
            $this->error(__('No Results were found'));
        } else {
            $row  = $row->toArray();
            $row2 = [];

            $prefix = Env::get('redis.redis_prefix');
            $redis  = (new Redis())->handler;
            $data   = $redis->hgetall("{$prefix}global_select_code");

            foreach ($row as $x => &$y) {
                $x = str_replace('_text', '', $x);
                if (in_array($x, ['characters', 'relation', 'occupation', 'label'])) {
                    if ($y == false) {
                        $y = '';
                    } else {
                        $y = strtr($y, $data);
                    }
                } elseif (in_array($x, ['createtime', 'updatetime'])) {
                    $y = date('Y-m-d H:i:s', $y);
                }
                $row2[$x] = $y;
            }

            $row = $row2;
        }
        $this->view->assign("row", $row);
        return $this->view->fetch();
    }


    /**
     * 详情
     */
    public function data($ids)
    {
        $this->view->assign("id", $ids);
        return $this->view->fetch();
    }


    public function edit_account($id = null)
    {
        $field = ['alipay', 'alipay_name', 'wechat', 'wechat_name', 'a.id', 'nickname', 'partner_id', 'is_partner', 'p_user'];//,'b.name partner_name'
        $row   = Db::name('user')->alias('a')
            // ->join('partner_level b','b.id=a.partner_id','left')
            ->field($field)->where('a.id', $id)->find();
        // if($row){
        //     if($row['is_partner']=='0'){
        //         $row['is_partner_attr'] = '普通';
        //     }elseif($row['is_partner']=='1'){
        //         $row['is_partner_attr'] = '推广人';
        //     }
        // }
        // $li = Db::name('partner_level')->field('id,name,rate')->select();
        // // foreach ($li as $x=>$y){
        // //     $l[$x] = $y['name'].' '.$y['rate'].'%';
        // $li = [0=>['id'=>'0','name'=>'无分佣率','rate'=>'']]+$li;
        if (false === $this->request->isPost()) {
            $this->view->assign('row', $row);
            // $this->view->assign('partner_list', $li);
            return $this->view->fetch();
        }

        $params = $this->request->post('row/a');
        unset($params['id']);
        unset($params['nickname']);
        $result = false;
        Db::startTrans();
        try {
            $result = Db::name('user')->where('id', $id)->update($params);
            Db::commit();
        } catch (ValidateException|PDOException|Exception $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }
        if (false === $result) {
            $this->error(__('No rows were updated'));
        }
        $this->success();
    }

    public function edit_vip($id = null)
    {
        $field = ['alipay', 'translation_num', 'alipay_name', 'wechat', 'wechat_name', 'a.id', 'nickname', 'partner_id', 'is_partner', 'p_user', 'is_vip', 'vip_end_time', 'vip_type'];//,'b.name partner_name'
        $row   = Db::name('user')->alias('a')
            // ->join('partner_level b','b.id=a.partner_id','left')
            ->field($field)->where('a.id', $id)->find();
        // if($row){
        //     if($row['is_partner']=='0'){
        //         $row['is_partner_attr'] = '普通';
        //     }elseif($row['is_partner']=='1'){
        //         $row['is_partner_attr'] = '推广人';
        //     }
        // }
        // $li = Db::name('partner_level')->field('id,name,rate')->select();
        // // foreach ($li as $x=>$y){
        // //     $l[$x] = $y['name'].' '.$y['rate'].'%';
        // $li = [0=>['id'=>'0','name'=>'无分佣率','rate'=>'']]+$li;
        if (false === $this->request->isPost()) {
            $this->view->assign('row', $row);
            // $this->view->assign('partner_list', $li);
            return $this->view->fetch();
        }

        $params = $this->request->post('row/a');
        unset($params['id']);
        unset($params['nickname']);
        $result = false;
        Db::startTrans();
        try {
            $params['vip_end_time'] = strtotime($params['vip_end_time']);
            if ($params['is_vip'] == 'three') {
                $params['vip_type'] = 0;
            }
            if ($params['is_vip'] == 'one') {
                $params['vip_type'] = 1;
            }
            $result = Db::name('user')->where('id', $id)->update($params);
            Db::commit();
        } catch (ValidateException|PDOException|Exception $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }
        if (false === $result) {
            $this->error(__('No rows were updated'));
        }
        $this->success();
    }


    public function chat($ids)
    {

    }

    public function edit_partner($id = null)
    {
        $field = 'a.id,p_user,partner_id,is_partner,partner_status';
        $row   = Db::name('user')->alias('a')
            ->join('partner_level b', 'b.id=a.partner_id', 'left')
            ->field($field)->where('a.id', $id)->find();
        if ($row) {
            if ($row['is_partner'] == '0') {
                $row['is_partner_attr'] = '普通';
            } elseif ($row['is_partner'] == '1') {
                $row['is_partner_attr'] = '推广人';
            }
        }
        $li = Db::name('partner_level')->field('id,name,rate')->select();
        // foreach ($li as $x=>$y){
        //     $l[$x] = $y['name'].' '.$y['rate'].'%';
        $li = [0 => ['id' => '0', 'name' => '无分佣率', 'rate' => '']] + $li;
        if (false === $this->request->isPost()) {
            $this->view->assign('row', $row);
            $this->view->assign('partner_list', $li);
            return $this->view->fetch();
        }

        $params = $this->request->post('row/a');
        unset($params['id']);
        $result = false;

        // if($row['is_partner']!=$params['is_partner'] && $params['is_partner']=='1' ){//&& $params['partner_status']=='2'//$row['partner_id']!=$params['partner_id'] || 
        //     $params['partner_status'] = '2';
        //     $params['is_partner_time'] = time();
        // }elseif($row['is_partner']!=$params['is_partner'] && $params['is_partner']=='0' ){//&& $params['partner_status']=='2'//$row['partner_id']!=$params['partner_id'] || 
        //     $params['partner_status'] = '0';
        //     $params['is_partner_time'] = 0;
        // }

        if (!$params['partner_id']) $this->error('推广人等级不能为空');
        if ($params['is_partner'] == 1) {
            $params['is_partner']      = 1;
            $params['is_partner_time'] = time();
            $params['partner_id']      = $params['partner_id'];
            $params['partner_status']  = 2;
        } else {
            $params['is_partner']      = 0;
            $params['is_partner_time'] = 0;
            $params['partner_id']      = 0;
            $params['partner_status']  = 0;
        }

        Db::startTrans();
        try {
            $result = Db::name('user')->where('id', $id)->update($params);
            Db::commit();
        } catch (ValidateException|PDOException|Exception $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }
        if (false === $result) {
            $this->error(__('No rows were updated'));
        }
        $this->success();
    }


    public function edit_auth($id = null)
    {
        $field = ['avatar', 'true_name', 'true_code', 'auth_image', 'img_auth', 'auth_file', 'video_auth', 'video_failure', 'id', 'nickname', 'is_auth', 'unlock_chatup', 'unlock_chat', 'unlock_weixin', 'gender', 'parent_return', 'similar_rate', 'status'];
        $row   = $this->model->field($field)->where('id', $id)->find();

        if (false === $this->request->isPost()) {
            $this->view->assign('row', $row);
            return $this->view->fetch();
        }

        $params = $this->request->post('row/a');
        unset($params['id']);
        unset($params['nickname']);

        if ($row->is_auth != 1 && ($params['img_auth'] == '1' && $params['video_auth'] == '1')) {
            $params['is_auth']       = '1';
            $params['status']        = 'normal';
            $params['video_failure'] = '';
            $prefix                  = Env::get('redis.redis_prefix');
            $Redis                   = (new Redis())->handler;
            $li                      = $Redis->hmget($prefix . 'global_config', ['unlock_weixin_num_x', 'unlock_chat_num_x', 'unlock_chatup_x', 'x_parent_timeleng']);
            $params['unlock_chat']   = $li['unlock_chat_num_x'] + $row->unlock_chat;
            $params['unlock_weixin'] = $li['unlock_weixin_num_x'] + $row->unlock_weixin;
            $params['unlock_chatup'] = $li['unlock_chatup_x'] + $row->unlock_chatup;
            if ($row->gender == 2 && $row->parent_return == '0') {
                $params['parent_return'] = '1';
                $params['return_time']   = strtotime('+' . $li['x_parent_timeleng'] . ' hours');
            }
        } elseif ($row->is_auth == 1 && ($params['img_auth'] != '1' || $params['video_auth'] != '1')) {
            $params['is_auth'] = '0';
            if ($row->gender == 2) {
                $params['status'] = 'hidden';
            }
        } elseif ($params['img_auth'] == '1' && $params['video_auth'] == '1') {
            $params['is_auth']       = '1';
            $params['status']        = 'normal';
            $params['video_failure'] = '';
        } elseif ($row->gender == 2) {
            $params['is_auth'] = '0';
            $params['status'] = 'hidden';
        }
        $result = false;
        Db::startTrans();
        try {
            $result = Db::name('user')->where('id', $id)->update($params);
            Db::commit();
        } catch (ValidateException|PDOException|Exception $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }
        if (false === $result) {
            $this->error(__('No rows were updated'));
        }
        $this->success();
    }


    public function edit_base($id = null)
    {
        $field = 'id,nickname,gender,birthday,wx_id,height,weight,master_city,point_city,girl_switch,nearby_hide,distance_hide,forever_on,lng,lat,unlock_chat,unlock_weixin,unlock_chatup';
        $row   = $this->model->field($field)->where('id', $id)->find();

        if (false === $this->request->isPost()) {
            $this->view->assign('row', $row);
            return $this->view->fetch();
        }

        $params = $this->request->post('row/a');
        unset($params['id']);

        if ($row->girl_switch != 1 && $params['girl_switch'] == 1) {
            $params['girl_switch']   = 1;
            $prefix                  = Env::get('redis.redis_prefix');
            $Redis                   = (new Redis())->handler;
            $li                      = $Redis->hmget($prefix . 'global_config', ['unlock_chatup_girl', 'unlock_chat_num_girl', 'unlock_weixin_num_girl']);
            $params['unlock_chat']   = $li['unlock_chat_num_girl'] + $row->unlock_chat;
            $params['unlock_weixin'] = $li['unlock_weixin_num_girl'] + $row->unlock_weixin;
            $params['unlock_chatup'] = $li['unlock_chatup_girl'] + $row->unlock_chatup;
        }

        $result = false;
        Db::startTrans();
        try {
            $result = Db::name('user')->where('id', $id)->update($params);
            Db::commit();
        } catch (ValidateException|PDOException|Exception $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }
        if (false === $result) {
            $this->error(__('No rows were updated'));
        }
        $this->success();
    }

    public function edit_money($id = null)
    {
        $field = 'id,nickname,money,score';
        $row   = $this->model->field($field)->where('id', $id)->find();

        if (false === $this->request->isPost()) {
            $this->view->assign('row', $row);
            return $this->view->fetch();
        }

        $params = $this->request->post('row/a');

        unset($params['id']);
        unset($params['nickname']);
        unset($params['money']);
        unset($params['score']);

        $result = true;
        if ($params['inc_money'] || $params['inc_score']) {
            Db::startTrans();
            try {
                // $result = Db::name('user')->where('id',$id)->update($params);
                if ($params['inc_money']) {
                    if (!$params['money_content']) throw new Exception('请输入佣金变更备注');
                    \app\common\model\User::money($params['inc_money'], $id, $params['money_content']);
                }
                if ($params['inc_score']) {
                    if (!$params['score_content']) throw new Exception('请输入天使币变更备注');
                    \app\common\model\User::score($params['inc_score'], $id, $params['score_content']);
                }
                Db::commit();
            } catch (ValidateException|PDOException|Exception $e) {
                Db::rollback();
                $this->error($e->getMessage());
            }
        }
        if (false === $result) {
            $this->error(__('No rows were updated'));
        }

        $this->success();
    }

    public function insert_pic($user_id = null)
    {
        $field = 'id,nickname';
        $row   = $this->model->field($field)->where('id', $user_id)->find();
        if (false === $this->request->isPost()) {
            $this->view->assign('row', $row);
            return $this->view->fetch();
        }

        $params        = $this->request->post('row/a');
        $result        = true;
        $detail_images = $params['detail_images'];
        if ($detail_images == '') {
            $this->error('未上传图片');
        }
        $images_arr = explode(',', $detail_images);
        Db::startTrans();
        try {
            $add = [];
            foreach ($images_arr as $x => $y) {
                $add[] = [
                    'user_id'   => $user_id,
                    'file_type' => '1',
                    'image'     => $y,
                    'status'    => '2'
                ];
            }
            $result = Db::name('photo')->insertAll($add);

            Db::commit();
        } catch (ValidateException|PDOException|Exception $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }

        if (false === $result) {
            $this->error(__('No rows were updated'));
        }

        $this->success();
    }


    public function edit_times($id = null)
    {
        $field = 'id,nickname,unlock_chat,unlock_weixin,unlock_chatup,txy_times';
        $row   = $this->model->field($field)->where('id', $id)->find();

        if (false === $this->request->isPost()) {
            $this->view->assign('row', $row);
            return $this->view->fetch();
        }

        $params = $this->request->post('row/a');
        unset($params['id']);
        unset($params['nickname']);

        $result = false;
        Db::startTrans();
        try {
            $result = Db::name('user')->where('id', $id)->update($params);
            Db::commit();
        } catch (ValidateException|PDOException|Exception $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }
        if (false === $result) {
            $this->error(__('No rows were updated'));
        }
        $this->success();
    }


    public function index_all()
    {
        //设置过滤方法
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            //如果发送的来源是Selectpage，则转发到Selectpage
            if ($this->request->request('keyField')) {//
                $arr            = $this->selectpage()->getContent();
                $arr            = json_decode($arr, true);
                $array['list']  = [['id' => 0, 'nickname' => '所有人', 'pid' => 0]] + $arr['list'];
                $array['total'] = $arr['total'];
                return json($array);
            }
            list($where, $sort, $order, $offset, $limit) = $this->buildparams();
            $list = $this->model
                ->with('group')
                ->where($where)
                ->order($sort, $order)
                ->paginate($limit);
            foreach ($list as $k => $v) {
                $v->avatar = $v->avatar ? cdnurl($v->avatar, true) : letter_avatar($v->nickname);
                $v->hidden(['password', 'salt']);
            }
            $result = array("total" => ($list->total()) + 1, "rows" => ['id' => 0, 'nickname' => '所有人'] + $list->items());

            return json($result);
        }
        return $this->view->fetch();
    }


      public function import()
    {
        ini_set('memory_limit', -1); //没有内存限制
        $file = $this->request->request('file');
        if (!$file) {
            $this->error(__('Parameter %s can not be empty', 'file'));
        }
        $imageFilePath = RUNTIME_PATH . 'imports' . DS . date('Ymd') . DS;
        if (!file_exists($imageFilePath)) {
            mkdir($imageFilePath, 0777, true);
        }
        //加载打开文件 $file
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx');
        //这一行不要写，写了这个是获取不到图片这些数据的
        //$reader->setReadDataOnly(TRUE);
        $spreadsheet  = $reader->load('.' . $file);
        $objWorksheet = $spreadsheet->getSheet(0);
        $data         = $objWorksheet->toArray();
        // $UPOBj = new \addons\qiniu\controller\Upl();
        //遍历
        foreach ($objWorksheet->getDrawingCollection() as &$drawing) {
            list($startColumn, $startRow) = Coordinate::coordinateFromString($drawing->getCoordinates());
            $extension = strtolower($drawing->getExtension());
            $extension = $extension === 'jpeg' ? 'jpg' : $extension;
            $imageFileName = $drawing->getCoordinates() . mt_rand(10000, 99999) . '_' . time() . '.' . $extension;
            $localImage = $imageFilePath . $imageFileName;

            switch ($extension) {
                case 'jpg':
                    $source = imagecreatefromjpeg($drawing->getPath());
                    imagejpeg($source, $localImage);
                    $source = null;
                    break;
                case 'gif':
                    $source = imagecreatefromgif($drawing->getPath());
                    imagegif($source, $localImage);
                    $source = null;
                    break;
                case 'png':
                    $source = imagecreatefrompng($drawing->getPath());
                    imagepng($source, $localImage);
                    $source = null;
                    break;
                case 'webp':
                    $source = imagecreatefromwebp($drawing->getPath());
                    imagewebp($source, $localImage);
                    $source = null;
                    break;
                default:
                    continue 2;
            }

            $startColumn = ABC2decimal($startColumn);
            try {
                $uploaded = upload_local_image_to_alioss($localImage, $imageFileName);
            } catch (\Exception $e) {
                $this->error('Excel image OSS upload failed: ' . $e->getMessage());
            }
                        $data[$startRow - 1][$startColumn] = $uploaded['fullurl'];
            $drawing = $source = $imageFileName = null;
        }
        // unset($drawing);
        $num  = count($data);
        $half = ceil($num / 2);
        foreach ($data as $k => $v) {
            if ($k == 0) {
                continue;
            }
            $master_city = $v[0];
            $gender      = ($v[1] == '男') ? 1 : 2;
            $nickname    = $v[2];
            $email       = $v[3];
//            $mobile      = $v[3];
            $birthday   = $v[4];
            $height     = $v[5];
            $weight     = $v[6];
            $occupation = $v[7];
//            $wx_id       = $v[8];
            $bio = $v[8];
            if ($v[9] != '#NAME?' && $v[9] != '') {
                $avatar = $v[9];
            } else {
                $avatar = '/assets/img/avatar.png';
            }
            $imgs_arr = [];
            if ($v[10]) {
                $imgs_arr[] = $v[10];
            }
            if ($v[11]) {
                $imgs_arr[] = $v[11];
            }
//            if($v[13]){$imgs_arr[] = $v[13];}
            if (!empty($imgs_arr)) {
                $imgs = implode(',', $imgs_arr);
            } else {
                $imgs = '';
            }
            $girl_switch = $v[count($v) - 1];
            // $url = "https://tangx.py.js.cn/index/import_user?mobile={$mobile}&nickname={$nickname}&master_city={$master_city}&birthday={$birthday}
            // &avatar={$avatar}&bio={$bio}&wx_id={$wx_id}&height={$height}&weight={$weight}&occupation={$ occupation}&imgs={$imgs}";
            // file_get_contents($url);
            $url                 = Env::get('url.url').'/index/import_user';
            $data                = [
//                'mobile'       => $mobile,
                'gender'       => $gender,
                'email'       => $email,
                'nickname'     => $nickname,
                'master_city'  => $master_city,
                'birthday'     => $birthday,
                'avatar'       => $avatar,
                'bio'          => $bio,
//                'wx_id'        => $wx_id,
                'height'       => $height,
                'weight'       => $weight,
                'occupation'   => $occupation,
                'imgs'         => $imgs,
                'similar_rate' => mt_rand(75, 95),
            ];
            $data['is_auth']     = '1';
            $data['img_auth']    = '1';
            $data['forever_on']  = '1';
            $data['video_auth']  = '1';
            $data['girl_switch'] = $girl_switch;
            $R                   = \fast\Http::post($url, $data);
        }
        $this->success('导入成功');
    }

}
