<?php

namespace app\admin\controller;

use app\common\controller\Backend;
use think\Db;
use think\exception\PDOException;
use think\exception\ValidateException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use Exception;
use app\common\library\Redis;
use think\Env;
use think\Queue;
use think\Request;


/**
 * 帖子动态
 *
 * @icon fa fa-circle-o
 */
class Dynamic extends Backend
{

    /**
     * Dynamic模型对象
     * @var \app\admin\model\Dynamic
     */
    protected $model = null;

    public function _initialize()
    {
        parent::_initialize();
        $this->model = new \app\admin\model\Dynamic;
        $this->view->assign("isHotList", $this->model->getIsHotList());
        $this->view->assign("haveSourceList", $this->model->getHaveSourceList());
        $this->view->assign("statusList", $this->model->getStatusList());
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
        $req = Request::instance();
        $user_id = $req->param('user_id','');
        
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

            $list = $this->model
                    ->with(['user'])
                    ->where(function($sql)use($user_id){
                        if($user_id){
                            $sql->where('user_id',$user_id);
                        }
                        return $sql;
                    })
                    ->where($where)
                    ->order($sort, $order)
                    ->paginate($limit);
            $prefix = Env::get('redis.redis_prefix');
            try {
                $redis = (new Redis())->handler;
            } catch (\Throwable $e) {
                $redis = null;
            }
            foreach ($list as $row) {
                $row->visible(['id','content','createtime','great_num','look_num','comments_num','location','status','have_source']);
                $row->visible(['user']);
                $user = $row->getRelation('user');
                if ($user) {
                    $user->visible(['nickname']);
                }
				$great_exist = $redis ? $redis->get($prefix.'dynamic_greating_'.$row->id) : '0';
				$cmt_exist = $redis ? $redis->get($prefix.'dynamic_cmting_'.$row->id) : '0';
				if($great_exist=='1'){$row->dynamic_greating = 1;}else{$row->dynamic_greating = 0;}
				if($cmt_exist=='1'){$row->dynamic_cmting = 1;}else{$row->dynamic_cmting = 0;}
            }

            $result = array("total" => $list->total(), "rows" => $list->items());

            return json($result);
        }
        return $this->view->fetch();
    }
    
    
    public function del($ids = null)
    {
        if (false === $this->request->isPost()) {
            $this->error(__("Invalid parameters"));
        }
        $ids = $ids ?: $this->request->post("ids");
        if (empty($ids)) {
            $this->error(__('Parameter %s can not be empty', 'ids'));
        }
        $pk = $this->model->getPk();
        $adminIds = $this->getDataLimitAdminIds();
        if (is_array($adminIds)) {
            $this->model->where($this->dataLimitField, 'in', $adminIds);
        }
        $list = $this->model->where($pk, 'in', $ids)->select();

        $count = 0;
        Db::startTrans();
        try {
            foreach ($list as $item) {
                $count += $item->delete();
                Db::name('dynamic_comments')->where('dynamic_id',$item->id)->delete();
                Db::name('dynamic_great')->where('dynamic_id',$item->id)->delete();
                Db::name('dynamic_img')->where('dynamic_id',$item->id)->delete();
                Db::name('user_base')->where('user_id',$item->user_id)
                ->dec('great_num',$item->great_num)->dec('comment_num',$item->comments_num)
                ->dec('dynamic_num',1)->update();
            }
            Db::commit();
        } catch (PDOException|Exception $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }
        if ($count) {
            
            $this->success();
        }
        $this->error(__('No rows were deleted'));
    }
    
    
    public function import(){
        // ini_set('memory_limit','128M');
        ini_set('memory_limit',-1); //没有内存限制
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
        $spreadsheet = $reader->load('.'.$file);
        $objWorksheet = $spreadsheet->getSheet(0);
        $data = $objWorksheet->toArray();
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
        
        $prefix = Env::get('redis.redis_prefix');
        $redis = (new Redis())->handler;
        $time = time();
        $imgs = '';
        foreach($data as $k=>$v){
            if($k==0){continue;}
            $location = $v[0];
            $date = $v[1];
            $times = $v[2];
            $content = $v[3];

            $imgs_arr = [];
            for ($imgIndex = 4; $imgIndex <= 12; $imgIndex++) {
                if (!empty($v[$imgIndex])) {
                    $imgValue = trim((string)$v[$imgIndex]);
                    if (strpos($imgValue, '.') === 0) {
                        $imgValue = substr($imgValue, 1);
                    }
                    $imgs_arr[] = $imgValue;
                }
            }
            $img_url = $imgs_arr;
            $arr = ['lng'=>'','lat'=>''];
            $info = \fast\Http::get("https://restapi.amap.com/v3/geocode/geo?address={$location}&key=e16a5f8e63362910e0005c54a50eba12");
            $city = json_decode($info,true);
            if ($city && isset($city['status']) && $city['status'] == 1 && isset($city['geocodes']) && $city['geocodes']){
                $locations = $city['geocodes'][0]['location'];
                $str_arr = explode(',',$locations);
                $arr = ['lng'=>$str_arr[0],'lat'=>$str_arr[1]];
            }
            $img_url = implode(',',$img_url);
            $data = [
                'location'=>$location,
                'content'=>$content,
                'lng'=>$arr['lng'],
                'lat'=>$arr['lat'],
                'date'=>$date,
                'times'=>$times,
                'imgs'=>$img_url,
            ];
            $start = strtotime($date);
            if($start==false){$start = time();}
            $end = $start+86400;
            if($times==false){$times = 1;}
            $arr = rand_time_point($start,$end,$times);
            $job =\app\api\job\Dynamic::class;
            if(!empty($arr)){
                foreach($arr as $unix_time){

                    $data['createtime'] = $unix_time;
                    if($unix_time<=$time){//立即发布
                        Queue::push($job,['data'=>$data]);
                    }else{//延时发布
                        $diff = $unix_time-$time;
                        Queue::later($diff,$job,['data'=>$data]);
                    }

                }
            }
            /*$key = 'dynamic_warehouse_'.$time.'_'.$k;
            $redis->hmset($prefix.$key,$data);
            $redis->rpush($prefix.'crontab_dynamic_warehouse',$key);*/

            adlog("是不是",$img_url);
            
        }

        $this->success('导入成功');
    }
    
    
    
    
    public function dynamic_greating(){
        $dynamic_id = $this->request->param('dynamic_id');
        if(!$dynamic_id){$this->error('参数错误');}
        $prefix = Env::get('redis.redis_prefix');
        $redis = (new Redis())->handler;
        $redis->rpush($prefix.'crontab_dynamic_great',strval($dynamic_id));
        $redis->setex($prefix.'dynamic_greating_'.$dynamic_id,86400,'1');
        $this->success('点赞任务添加成功');
    }
    
    public function dynamic_cmting(){
        $dynamic_id = $this->request->param('dynamic_id');
        if(!$dynamic_id){$this->error('参数错误');}
        $prefix = Env::get('redis.redis_prefix');
        $redis = (new Redis())->handler;
        $redis->rpush($prefix.'crontab_dynamic_cmt',strval($dynamic_id));
        $redis->setex($prefix.'dynamic_cmting_'.$dynamic_id,86400,'1');
        $this->success('评论任务添加成功');
    }
    
    
}
