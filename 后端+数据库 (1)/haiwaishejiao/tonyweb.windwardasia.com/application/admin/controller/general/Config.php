<?php

namespace app\admin\controller\general;

use app\common\controller\Backend;
use app\common\library\Email;
use app\common\library\Redis;
use app\common\library\CryptoPaymentConfig;
use app\common\library\ThirdpartyConfig;
use app\common\model\Config as ConfigModel;
use think\Cache;
use think\Db;
use think\Exception;
use think\Validate;

/**
 * 系统配置
 *
 * @icon   fa fa-cogs
 * @remark 可以在此增改系统的变量和分组,也可以自定义分组和变量,如果需要删除请从数据库中删除
 */
class Config extends Backend
{
	private const PROVIDER_SWITCH_LOCK = 'im_realtime_provider_switch';

    /**
     * @var \app\common\model\Config
     */
    protected $model = null;
    protected $noNeedRight = ['check', 'rulelist', 'selectpage', 'get_fields_list'];

    public function _initialize()
    {
        parent::_initialize();
        // $this->model = model('Config');
        $this->model = new ConfigModel;
        $this->ensureFemaleFaceAuthConfig();
        ThirdpartyConfig::ensure();
        CryptoPaymentConfig::ensure();
        ConfigModel::event('before_write', function ($row) {
            if (isset($row['name']) && $row['name'] == 'name' && preg_match("/fast" . "admin/i", $row['value'])) {
                throw new Exception(__("Site name incorrect"));
            }
        });
    }

    private function ensureFemaleFaceAuthConfig()
    {
        $this->ensureSingleFaceAuthConfig(
            'female_face_auth_enabled',
            '女性真人视频认证',
            '开启后女性完善资料时必须录制3-5秒正脸视频并等待后台审核；关闭后女用户跳过视频认证并直接放行。',
            '1'
        );
        $this->ensureSingleFaceAuthConfig(
            'male_face_auth_enabled',
            '男性真人视频认证',
            '开启后男性完善资料时必须录制3-5秒正脸视频并等待后台审核；关闭后男用户跳过视频认证并直接放行。',
            '0'
        );
        return;

        $name = 'female_face_auth_enabled';
        if ($this->model->where('name', $name)->find()) {
            return;
        }

        ConfigModel::create([
            'name' => $name,
            'group' => 'user',
            'title' => '女性真人视频认证',
            'tip' => '开启后女性完善资料必须录制3-5秒正脸视频并等待后台审核；关闭后跳过视频认证并直接放行。',
            'type' => 'switch',
            'visible' => '',
            'value' => '1',
            'content' => '',
            'rule' => '',
            'extend' => '',
            'setting' => '',
        ]);

        $this->syncGlobalConfigValue($name, '1');
    }

    private function ensureSingleFaceAuthConfig($name, $title, $tip, $default)
    {
        $config = $this->model->where('name', $name)->find();
        if ($config) {
            $config->save([
                'group' => 'user',
                'title' => $title,
                'tip' => $tip,
                'type' => 'switch',
            ]);
            return;
        }

        ConfigModel::create([
            'name' => $name,
            'group' => 'user',
            'title' => $title,
            'tip' => $tip,
            'type' => 'switch',
            'visible' => '',
            'value' => $default,
            'content' => '',
            'rule' => '',
            'extend' => '',
            'setting' => '',
        ]);

        $this->syncGlobalConfigValue($name, $default);
    }

    private function syncGlobalConfigValue($name, $value)
    {
        try {
            $redis = (new Redis())->handler;
            foreach ([2, 0] as $db) {
                $redis->select($db);
                $redis->hdel('global_config', $name);
                $redis->hsetnx('global_config', $name, $value);
            }

            $prefix = \think\Env::get('redis.redis_prefix');
            if ($prefix) {
                $redis->select(0);
                $redis->hdel($prefix . 'global_config', $name);
                $redis->hsetnx($prefix . 'global_config', $name, $value);
            }
        } catch (\Exception $e) {
            // Redis is a cache for this config; the database value remains the source of truth.
        }
    }

	private function guardRealtimeIdentityConfig(array &$row)
	{
		$currentProvider = strtolower(trim((string)Db::name('config')->where('name', 'im_realtime_provider')->value('value')));
		if (isset($row['im_realtime_provider']) && strtolower(trim((string)$row['im_realtime_provider'])) !== $currentProvider) {
			$this->error('IM实时通道只能通过聊天管理页的受控切换按钮修改');
		}
		if (!isset($row['goeasy_identity_mode'])) {
			return;
		}
		$newMode = strtolower(trim((string)$row['goeasy_identity_mode']));
		if (!in_array($newMode, ['account', 'device'], true)) {
			$this->error('GoEasy接收身份模式无效');
		}
		$oldMode = strtolower(trim((string)Db::name('config')->where('name', 'goeasy_identity_mode')->value('value')));
		$oldMode = in_array($oldMode, ['account', 'device'], true) ? $oldMode : 'account';
		$row['goeasy_identity_mode'] = $newMode;
		if ($newMode === $oldMode) {
			return;
		}
		$state = strtolower(trim((string)Db::name('config')->where('name', 'im_realtime_provider_state')->value('value')));
		$pending = trim((string)Db::name('config')->where('name', 'im_realtime_provider_pending')->value('value'));
		if ($currentProvider !== 'self' || $state !== 'active' || $pending !== '') {
			$this->error('GoEasy身份模式只能在self通道、active状态且无待切换任务时修改');
		}
		$currentEpoch = max(1, (int)Db::name('config')->where('name', 'im_realtime_provider_epoch')->value('value'));
		$row['im_realtime_provider_epoch'] = (string)($currentEpoch + 1);
		$row['im_realtime_provider_changed_at'] = (string)time();
		foreach ([
			'goeasy_identity_verified_at' => '0',
			'goeasy_identity_verified_epoch' => '0',
			'goeasy_identity_verified_fingerprint' => '',
			'goeasy_identity_verification_evidence' => '',
			'goeasy_promotion_completed_at' => '0',
			'goeasy_promotion_source_epoch' => '0',
			'goeasy_promotion_target_epoch' => '0',
			'goeasy_promotion_fingerprint' => '',
		] as $name => $value) {
			$row[$name] = $value;
		}
	}

	private function acquireProviderSwitchLock()
	{
		$row = Db::query('SELECT GET_LOCK(?, 0) AS acquired', [self::PROVIDER_SWITCH_LOCK]);
		return isset($row[0]['acquired']) && (int)$row[0]['acquired'] === 1;
	}

	private function releaseProviderSwitchLock()
	{
		try {
			Db::query('SELECT RELEASE_LOCK(?) AS released', [self::PROVIDER_SWITCH_LOCK]);
		} catch (\Throwable $e) {
			error_log('IM identity config lock release failed: ' . $e->getMessage());
		}
	}

    /**
     * 查看
     */
    public function index()
    {
        $siteList = [];
        $groupList = ConfigModel::getGroupList();
        foreach ($groupList as $k => $v) {
            $siteList[$k]['name'] = $k;
            $siteList[$k]['title'] = $v;
            $siteList[$k]['list'] = [];
        }

        foreach ($this->model->all() as $k => $v) {
            if (!isset($siteList[$v['group']])) {
                continue;
            }
            $value = $v->toArray();
            $value['title'] = __($value['title']);
            if (in_array($value['type'], ['select', 'selects', 'checkbox', 'radio'])) {
                $value['value'] = explode(',', $value['value']);
            }
            $value['content'] = json_decode($value['content'], true);
            if (in_array($value['name'], ['categorytype', 'configgroup', 'attachmentcategory'])) {
                $dictValue = (array)json_decode($value['value'], true);
                foreach ($dictValue as $index => &$item) {
                    $item = __($item);
                }
                unset($item);
                $value['value'] = json_encode($dictValue, JSON_UNESCAPED_UNICODE);
            }
            $value['tip'] = htmlspecialchars($value['tip']);
            if ($value['name'] == 'cdnurl') {
                //cdnurl不支持在线修改
                continue;
            }
            $siteList[$v['group']]['list'][] = $value;
        }
        $index = 0;
        foreach ($siteList as $k => &$v) {
            $v['active'] = !$index ? true : false;
            $index++;
        }
        $this->view->assign('siteList', $siteList);
        $this->view->assign('typeList', ConfigModel::getTypeList());
        $this->view->assign('ruleList', ConfigModel::getRegexList());
        $this->view->assign('groupList', ConfigModel::getGroupList());
        return $this->view->fetch();
    }

    /**
     * 添加
     */
    public function add()
    {
        if (!config('app_debug')) {
            $this->error(__('Only work at development environment'));
        }
        if ($this->request->isPost()) {
            $this->token();
            $params = $this->request->post("row/a", [], 'trim');
            if ($params) {
                foreach ($params as $k => &$v) {
                    $v = is_array($v) && $k !== 'setting' ? implode(',', $v) : $v;
                }
                if (in_array($params['type'], ['select', 'selects', 'checkbox', 'radio', 'array'])) {
                    $params['content'] = json_encode(ConfigModel::decode($params['content']), JSON_UNESCAPED_UNICODE);
                } else {
                    $params['content'] = '';
                }
                try {
                    Db::transaction(function () use ($params) {
                        $result = $this->model->create($params);
                        if ($result === false) {
                            throw new Exception($this->model->getError());
                        }
                        if (!ConfigModel::refreshFile(false)) {
                            throw new Exception('配置文件刷新失败');
                        }
                    });
                    ConfigModel::refreshRedis();
                } catch (\Throwable $e) {
                    $this->restoreConfigFileAfterRollback();
                    $this->error($e->getMessage());
                }
                $this->success();
            }
            $this->error(__('Parameter %s can not be empty', ''));
        }
        return $this->view->fetch();
    }

    /**
     * 编辑
     * @param null $ids
     */
    public function edit($ids = null)
    {
        if ($this->request->isPost()) {
            $this->token();
            $row = $this->request->post("row/a", [], 'trim');
            if ($row) {
				$this->guardRealtimeIdentityConfig($row);
                if (isset($row['dynamic_great_start_num']) && isset($row['dynamic_great_end_num'])){
                    if ($row['dynamic_great_end_num'] < $row['dynamic_great_start_num']){
                        $this->error(__('动态点赞数量区间上限不能低于动态点赞数量区间下限'));
                    }
                }
                if (isset($row['dynamic_great_start_time']) && isset($row['dynamic_great_end_time'])){
                    if (strtotime($row['dynamic_great_end_time']) < strtotime($row['dynamic_great_start_time'])){
                        $this->error(__('动态点赞时间区间结束时间不能小于动态点赞时间区间开始时间'));
                    }
                }
                if (isset($row['dynamic_cmt_start_num']) && isset($row['dynamic_cmt_end_num'])){
                    if ($row['dynamic_cmt_end_num'] < $row['dynamic_cmt_start_num']){
                        $this->error(__('动态评论数量区间上限不能低于动态点赞数量区间下限'));
                    }
                }
                if (isset($row['dynamic_cmt_start_time']) && isset($row['dynamic_cmt_end_time'])){
                    if (strtotime($row['dynamic_cmt_end_time']) < strtotime($row['dynamic_cmt_start_time'])){
                        $this->error(__('动态评论时间区间结束时间不能小于动态点赞时间区间开始时间'));
                    }
                }
                try {
                    CryptoPaymentConfig::validateBeforeSave($row);
                } catch (Exception $e) {
                    $this->error($e->getMessage());
                }
                if (isset($row['paypal_mode']) && (string)$row['paypal_mode'] === 'live') {
                    $clientId = trim((string)($row['paypal_client_id'] ?? ''));
                    $secret = trim((string)($row['paypal_secret'] ?? ''));
                    if ($clientId === '') {
                        $clientId = (string)Db::name('config')->where('name', 'paypal_client_id')->value('value');
                    }
                    if ($secret === '') {
                        $secret = (string)Db::name('config')->where('name', 'paypal_secret')->value('value');
                    }
                    if ($clientId === '' || $secret === '') {
                        $this->error('PayPal 正式环境须填写 Client ID 与 Secret');
                    }
                }
                $configList = [];
				$redisValues = [];
				$identityLockAcquired = false;
                $redisPrefix = \think\Env::get('redis.redis_prefix');
                try {
					if (isset($row['goeasy_identity_mode'])) {
						$identityLockAcquired = $this->acquireProviderSwitchLock();
						if (!$identityLockAcquired) {
							throw new Exception('IM通道切换或身份配置正在执行，请稍后重试');
						}
						// Re-read the provider state while holding the same lock used by the switch console.
						$this->guardRealtimeIdentityConfig($row);
					}
					foreach ($this->model->all() as $v) {
						if (!isset($row[$v['name']])) {
							continue;
						}
						if ($v['type'] === 'password' && trim((string)$row[$v['name']]) === '') {
							continue;
						}
						$value = $row[$v['name']];
						if (is_array($value) && isset($value['field'])) {
							$value = json_encode(ConfigModel::getArrayData($value), JSON_UNESCAPED_UNICODE);
						} else {
							$value = is_array($value) ? implode(',', $value) : $value;
						}
						$v['value'] = $value;
						$redisValues[$v['name']] = (string)$value;
						$configList[] = $v->toArray();
					}
					Db::transaction(function () use ($configList) {
						$this->model->allowField(true)->saveAll($configList);
						if (!ConfigModel::refreshFile(false)) {
							throw new Exception('配置文件刷新失败');
						}
					});
					foreach ($redisValues as $name => $value) {
						$this->syncGlobalConfigValue($name, $value);
					}
                } catch (\Throwable $e) {
                    $this->restoreConfigFileAfterRollback();
                    $this->error($e->getMessage());
				} finally {
					if ($identityLockAcquired) {
						$this->releaseProviderSwitchLock();
					}
                }
                if (isset($row['female_face_auth_enabled'])) {
                    $this->syncGlobalConfigValue('female_face_auth_enabled', (string)$row['female_face_auth_enabled']);
                }
                if (isset($row['male_face_auth_enabled'])) {
                    $this->syncGlobalConfigValue('male_face_auth_enabled', (string)$row['male_face_auth_enabled']);
                }
                ThirdpartyConfig::afterSave($row);
                if (isset($row['female_face_auth_enabled']) && (string)$row['female_face_auth_enabled'] === '0') {
                    Db::name('user')
                        ->where('gender', 2)
                        ->where('status', 'hidden')
                        ->where('video_auth', 'in', ['2', '3'])
                        ->update([
                            'status' => 'normal',
                            'is_auth' => 1,
                            'img_auth' => 1,
                            'video_auth' => 1,
                            'video_failure' => ''
                        ]);
                }
                if (isset($row['male_face_auth_enabled']) && (string)$row['male_face_auth_enabled'] === '0') {
                    Db::name('user')
                        ->where('gender', 1)
                        ->where('status', 'hidden')
                        ->where('video_auth', 'in', ['2', '3'])
                        ->update([
                            'status' => 'normal',
                            'is_auth' => 1,
                            'img_auth' => 0,
                            'video_auth' => 1,
                            'video_failure' => ''
                        ]);
                }
                $this->success();
            }
            $this->error(__('Parameter %s can not be empty', ''));
        }
    }

    /**
     * 删除
     * @param string $ids
     */
    public function del($ids = "")
    {
        if (!config('app_debug')) {
            $this->error(__('Only work at development environment'));
        }
        $name = $this->request->post('name');
        $config = ConfigModel::getByName($name);
        if ($name && $config) {
            try {
                Db::transaction(function () use ($config) {
                    if ($config->delete() === false) {
                        throw new Exception($config->getError());
                    }
                    if (!ConfigModel::refreshFile(false)) {
                        throw new Exception('配置文件刷新失败');
                    }
                });
                ConfigModel::refreshRedis();
            } catch (\Throwable $e) {
                $this->restoreConfigFileAfterRollback();
                $this->error($e->getMessage());
            }
            $this->success();
        } else {
            $this->error(__('Invalid parameters'));
        }
    }

    private function restoreConfigFileAfterRollback()
    {
        try {
            ConfigModel::refreshFile(false);
        } catch (\Throwable $ignored) {
            // Atomic replacement leaves the previous file intact when writing fails.
        }
    }

    /**
     * 检测配置项是否存在
     * @internal
     */
    public function check()
    {
        $params = $this->request->post("row/a");
        if ($params) {
            $config = $this->model->get($params);
            if (!$config) {
                $this->success();
            } else {
                $this->error(__('Name already exist'));
            }
        } else {
            $this->error(__('Invalid parameters'));
        }
    }

    /**
     * 规则列表
     * @internal
     */
    public function rulelist()
    {
        //主键
        $primarykey = $this->request->request("keyField");
        //主键值
        $keyValue = $this->request->request("keyValue", "");

        $keyValueArr = array_filter(explode(',', $keyValue));
        $regexList = \app\common\model\Config::getRegexList();
        $list = [];
        foreach ($regexList as $k => $v) {
            if ($keyValueArr) {
                if (in_array($k, $keyValueArr)) {
                    $list[] = ['id' => $k, 'name' => $v];
                }
            } else {
                $list[] = ['id' => $k, 'name' => $v];
            }
        }
        return json(['list' => $list]);
    }

    /**
     * 发送测试邮件
     * @internal
     */
    public function emailtest()
    {
        $row = $this->request->post('row/a');
        $receiver = $this->request->post("receiver");
        if ($receiver) {
            if (!Validate::is($receiver, "email")) {
                $this->error(__('Please input correct email'));
            }
            \think\Config::set('site', array_merge(\think\Config::get('site'), $row));
            $email = new Email;
            $result = $email
                ->to($receiver)
                ->subject(__("This is a test mail", config('site.name')))
                ->message('<div style="min-height:550px; padding: 100px 55px 200px;">' . __('This is a test mail content', config('site.name')) . '</div>')
                ->send();
            if ($result) {
                $this->success();
            } else {
                $this->error($email->getError());
            }
        } else {
            $this->error(__('Invalid parameters'));
        }
    }

    public function selectpage()
    {
        $id = $this->request->get("id/d");
        $config = \app\common\model\Config::get($id);
        if (!$config) {
            $this->error(__('Invalid parameters'));
        }
        $setting = $config['setting'];
        //自定义条件
        $custom = isset($setting['conditions']) ? (array)json_decode($setting['conditions'], true) : [];
        $custom = array_filter($custom);
        $arr = ['showField' => $setting['field'], 'keyField' => $setting['primarykey'], 'custom' => $custom, 'searchField' => [$setting['field'], $setting['primarykey']]];
        $this->request->request($arr);
        $this->model = \think\Db::connect()->setTable($setting['table']);
        return parent::selectpage();
    }

    /**
     * 获取表列表
     * @internal
     */
    public function get_table_list()
    {
        $tableList = [];
        $dbname = \think\Config::get('database.database');
        $tableList = \think\Db::query("SELECT `TABLE_NAME` AS `name`,`TABLE_COMMENT` AS `title` FROM `information_schema`.`TABLES` where `TABLE_SCHEMA` = '{$dbname}';");
        $this->success('', null, ['tableList' => $tableList]);
    }

    /**
     * 获取表字段列表
     * @internal
     */
    public function get_fields_list()
    {
        $table = $this->request->request('table');
        $dbname = \think\Config::get('database.database');
        //从数据库中获取表字段信息
        $sql = "SELECT `COLUMN_NAME` AS `name`,`COLUMN_COMMENT` AS `title`,`DATA_TYPE` AS `type` FROM `information_schema`.`columns` WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION";
        //加载主表的列
        $fieldList = Db::query($sql, [$dbname, $table]);
        $this->success("", null, ['fieldList' => $fieldList]);
    }
}
