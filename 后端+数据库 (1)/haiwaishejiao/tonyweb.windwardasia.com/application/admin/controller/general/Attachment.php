<?php

namespace app\admin\controller\general;

use app\common\controller\Backend;
use app\common\library\Redis;
use think\Db;
use think\Env;

/**
 * 附件管理
 *
 * @icon   fa fa-circle-o
 * @remark 主要用于管理上传到服务器或第三方存储的数据
 */
class Attachment extends Backend
{
    private const STORAGE_PROVIDERS = ['oss', 'local'];

    /**
     * @var \app\common\model\Attachment
     */
    protected $model = null;

    protected $searchFields = 'id,filename,url';
    protected $noNeedRight = ['classify'];

    public function _initialize()
    {
        parent::_initialize();
        $this->model = model('Attachment');
        $this->view->assign("mimetypeList", \app\common\model\Attachment::getMimetypeList());
        $this->view->assign("categoryList", \app\common\model\Attachment::getCategoryList());
        $this->ensureUploadStorageConfig();
        $this->view->assign('uploadStorageProvider', $this->currentUploadStorageProvider());
        $this->assignconfig("categoryList", \app\common\model\Attachment::getCategoryList());
    }

    /**
     * 查看
     */
    public function index()
    {
        //设置过滤方法
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            $mimetypeQuery = [];
            $filter = $this->request->request('filter');
            $filterArr = (array)json_decode($filter, true);
            if (isset($filterArr['category']) && $filterArr['category'] == 'unclassed') {
                $filterArr['category'] = ',unclassed';
                $this->request->get(['filter' => json_encode(array_diff_key($filterArr, ['category' => '']))]);
            }
            if (isset($filterArr['mimetype']) && preg_match("/(\/|\,|\*)/", $filterArr['mimetype'])) {
                $mimetype = $filterArr['mimetype'];
                $filterArr = array_diff_key($filterArr, ['mimetype' => '']);
                $mimetypeQuery = function ($query) use ($mimetype) {
                    $mimetypeArr = array_filter(explode(',', $mimetype));
                    foreach ($mimetypeArr as $index => $item) {
                        $query->whereOr('mimetype', 'like', '%' . str_replace("/*", "/", $item) . '%');
                    }
                };
            }
            $this->request->get(['filter' => json_encode($filterArr)]);

            list($where, $sort, $order, $offset, $limit) = $this->buildparams();

            $list = $this->model
                ->where($mimetypeQuery)
                ->where($where)
                ->order($sort, $order)
                ->paginate($limit);

            $cdnurl = preg_replace("/\/(\w+)\.php$/i", '', $this->request->root());
            foreach ($list as $k => &$v) {
                $v['fullurl'] = ($v['storage'] == 'local' ? $cdnurl : $this->view->config['upload']['cdnurl']) . $v['url'];
            }
            unset($v);
            $result = array("total" => $list->total(), "rows" => $list->items());

            return json($result);
        }
        return $this->view->fetch();
    }

    public function storage_provider()
    {
        $this->success('ok', null, [
            'provider' => $this->currentUploadStorageProvider(),
            'providers' => self::STORAGE_PROVIDERS,
        ]);
    }

    public function switch_storage_provider()
    {
        if (!$this->request->isPost()) {
            $this->error('Invalid request');
        }

        $provider = strtolower(trim((string)$this->request->post('provider', '')));
        if (!in_array($provider, self::STORAGE_PROVIDERS, true)) {
            $this->error('上传存储参数错误');
        }

        $this->ensureUploadStorageConfig();
        Db::name('config')->where('name', 'upload_storage_provider')->update(['value' => $provider]);
        $this->syncGlobalConfigValue('upload_storage_provider', $provider);
        try {
            \app\common\model\Config::refreshFile();
        } catch (\Throwable $e) {
        }

        $tips = [
            'oss' => '已切换为阿里云OSS存储',
            'local' => '已切换为本地存储',
        ];
        $this->success($tips[$provider], null, ['provider' => $provider]);
    }

    /**
     * 选择附件
     */
    public function select()
    {
        if ($this->request->isAjax()) {
            return $this->index();
        }
        $mimetype = $this->request->get('mimetype', '');
        $mimetype = substr($mimetype, -1) === '/' ? $mimetype . '*' : $mimetype;
        $this->view->assign('mimetype', $mimetype);
        return $this->view->fetch();
    }

    /**
     * 添加
     */
    public function add()
    {
        if ($this->request->isAjax()) {
            $this->error();
        }
        return $this->view->fetch();
    }

    /**
     * 删除附件
     * @param array $ids
     */
    public function del($ids = "")
    {
        if (!$this->request->isPost()) {
            $this->error(__("Invalid parameters"));
        }
        $ids = $ids ? $ids : $this->request->post("ids");
        if ($ids) {
            \think\Hook::add('upload_delete', function ($params) {
                if ($params['storage'] == 'local') {
                    $attachmentFile = ROOT_PATH . '/public' . $params['url'];
                    if (is_file($attachmentFile)) {
                        @unlink($attachmentFile);
                    }
                }
            });
            $attachmentlist = $this->model->where('id', 'in', $ids)->select();
            foreach ($attachmentlist as $attachment) {
                \think\Hook::listen("upload_delete", $attachment);
                $attachment->delete();
            }
            $this->success();
        }
        $this->error(__('Parameter %s can not be empty', 'ids'));
    }

    /**
     * 归类
     */
    public function classify()
    {
        if (!$this->auth->check('general/attachment/edit')) {
            \think\Hook::listen('admin_nopermission', $this);
            $this->error(__('You have no permission'), '');
        }
        if (!$this->request->isPost()) {
            $this->error(__("Invalid parameters"));
        }
        $category = $this->request->post('category', '');
        $ids = $this->request->post('ids');
        if (!$ids) {
            $this->error(__('Parameter %s can not be empty', 'ids'));
        }
        $categoryList = \app\common\model\Attachment::getCategoryList();
        if ($category && !isset($categoryList[$category])) {
            $this->error(__('Category not found'));
        }
        $category = $category == 'unclassed' ? '' : $category;
        \app\common\model\Attachment::where('id', 'in', $ids)->update(['category' => $category]);
        $this->success();
    }

    private function ensureUploadStorageConfig()
    {
        $config = [
            'name' => 'upload_storage_provider',
            'group' => 'user',
            'title' => '上传存储通道',
            'tip' => '控制 common/upload 新上传文件的存储位置。oss=阿里云OSS，local=服务器本地/uploads；只影响新上传，不迁移历史附件。',
            'type' => 'radio',
            'value' => 'oss',
            'content' => '{"oss":"阿里云OSS","local":"本地存储"}',
        ];

        $exists = Db::name('config')->where('name', $config['name'])->find();
        if ($exists) {
            Db::name('config')->where('name', $config['name'])->update([
                'group' => $config['group'],
                'title' => $config['title'],
                'tip' => $config['tip'],
                'type' => $config['type'],
                'content' => $config['content'],
            ]);
            return;
        }

        Db::name('config')->insert([
            'name' => $config['name'],
            'group' => $config['group'],
            'title' => $config['title'],
            'tip' => $config['tip'],
            'type' => $config['type'],
            'visible' => '',
            'value' => $config['value'],
            'content' => $config['content'],
            'rule' => '',
            'extend' => '',
            'setting' => '',
        ]);
        $this->syncGlobalConfigValue($config['name'], $config['value']);
    }

    private function currentUploadStorageProvider()
    {
        $value = (string)Db::name('config')->where('name', 'upload_storage_provider')->value('value');
        $value = strtolower(trim($value));
        return in_array($value, self::STORAGE_PROVIDERS, true) ? $value : 'oss';
    }

    private function syncGlobalConfigValue($name, $value)
    {
        try {
            $redis = (new Redis())->handler;
            foreach ([2, 0] as $db) {
                $redis->select($db);
                $redis->hdel('global_config', $name);
                $redis->hset('global_config', $name, $value);
            }

            $prefix = Env::get('redis.redis_prefix');
            if ($prefix) {
                $redis->select(0);
                $redis->hdel($prefix . 'global_config', $name);
                $redis->hset($prefix . 'global_config', $name, $value);
            }
        } catch (\Throwable $e) {
        }
    }

}
