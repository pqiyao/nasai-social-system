<?php

namespace app\admin\controller;

use app\common\controller\Backend;
use app\common\library\Redis;
use app\common\library\ThirdpartyConfig;
use think\Db;
use think\Env;
use Exception;
use think\exception\DbException;
use think\exception\PDOException;
use think\exception\ValidateException;
use think\Request;

/**
 * 拉黑管理
 *
 * @icon fa fa-circle-o
 */
class Chat extends Backend
{
    private const REALTIME_PROVIDERS = ['self', 'hybrid', 'goeasy'];
    private const PROVIDER_SWITCH_LOCK = 'im_realtime_provider_switch';
    private const HYBRID_OBSERVATION_SECONDS = 600;
    private const GOEASY_PROMOTION_MIN_RATIO = 99.0;
    private const GOEASY_SECURE_APP_MIN_RATIO = 100.0;
    private const GOEASY_SECURE_APP_MIN_VERSION_CODE = 106;
    private const GOEASY_SECURE_APP_ID = '__UNI__200F612';
    private const GOEASY_SECURE_PACKAGE_NAME = 'uni.app.UNI200F612';
    private const GOEASY_SECURE_CHANNEL = 'official';
    private const OUTBOX_MAX_UNFINISHED_AGE_SECONDS = 300;

    /**
     * ForbidUser模型对象
     * @var \app\admin\model\Chat
     */
    protected $model = null;
    protected $noNeedRight = [];

    public function _initialize()
    {
        parent::_initialize();
        $this->model = new \app\admin\model\Chat();
        $this->view->assign("statusList", $this->model->getStatusList());
        ThirdpartyConfig::ensure();
        $this->ensureProviderStateRows();
        $this->view->assign('imProvider', $this->currentRealtimeProvider());
        $this->model = new \app\admin\model\Chat();

    }


    /**
     * 查看
     */
    public function index()
    {
        $req     = Request::instance();
        $from_id = $req->param('from_id', '');
        $read    = $req->param('read', 'all');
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
            $list   = $this->model
                ->where(function ($sql) use ($from_id, $read) {
                    if ($from_id) {
                        $sql->where('from_id', $from_id);
                        /*$sql->whereor('to_id',$from_id);*/
                    }
                    if ($read != 'all') {
                        $sql->where('read', $read);
                    }
                    return $sql;
                })
                ->where($where)
                ->order($sort, $order)
                ->paginate($limit)->each(function ($item) {
                    $item['nickname'] = \app\admin\model\User::where('id', $item->to_id)->value('nickname');
                    return $item;
                });
            $result = array("total" => $list->total(), "rows" => $list->items());
            return json($result);
        }
        return $this->view->fetch();
    }

    public function provider()
    {
        $this->success('ok', null, $this->providerSnapshot());
    }

    public function switch_provider()
    {
        if (!$this->request->isPost()) {
            $this->error('Invalid request');
        }

        if ($this->request->post('action', '') === 'verify_goeasy_identity') {
            $this->recordGoEasyIdentityVerification();
            return;
        }

        $provider = strtolower(trim((string)$this->request->post('provider', '')));
        if (!in_array($provider, self::REALTIME_PROVIDERS, true)) {
            $this->error('IM通道参数错误');
        }

        ThirdpartyConfig::ensure();
        $this->ensureProviderStateRows();
        $failure = null;
        $unchanged = false;
        $switchClaimed = false;
        $probe = ['ready' => true, 'latency_ms' => 0];
        $lockAcquired = $this->acquireProviderSwitchLock();
        if (!$lockAcquired) {
            $this->error('已有IM通道切换正在执行，请稍后重试');
        }

        try {
            $current = $this->currentRealtimeProvider();
            if ($provider === $current && $this->configValue('im_realtime_provider_state', 'active') === 'active') {
                $unchanged = true;
            } else {
                $this->assertProviderTransitionReady($current, $provider);
                $preflight = $this->providerPreflight($provider);
                if (!$preflight['ready']) {
                    throw new \RuntimeException('切换前检查未通过：' . implode('；', $preflight['errors']));
                }

                $oldValues = $this->providerConfigValues();
                $epoch = max(1, (int)($oldValues['im_realtime_provider_epoch'] ?? 0) + 1);
                $now = time();
                $this->claimProviderSwitch();
                $switchClaimed = true;
                $preparingValues = [
                    'im_realtime_provider_previous' => $current,
                    'im_realtime_provider_pending' => $provider,
                    'im_realtime_provider_state' => 'preparing',
                    'im_realtime_provider_switch_started_at' => (string)$now,
                    'im_realtime_provider_last_error' => '',
                    'im_realtime_provider_probe_status' => 'checking',
                    'im_realtime_provider_probe_error' => '',
                ];
                Db::transaction(function () use ($preparingValues) {
                    foreach ($preparingValues as $name => $value) {
                        $this->setConfigValue($name, $value);
                    }
                });
                $this->syncGlobalConfigValues($preparingValues);

                $probe = $this->providerStabilityProbe($provider);
                $committedAt = time();
                $committed = [
                    'im_realtime_provider' => $provider,
                    'im_realtime_provider_previous' => $current,
                    'im_realtime_provider_pending' => '',
                    'im_realtime_provider_state' => 'active',
                    'im_realtime_provider_epoch' => (string)$epoch,
                    'im_realtime_provider_changed_at' => (string)$committedAt,
                    'im_realtime_provider_switch_started_at' => '0',
                    'im_realtime_provider_last_error' => '',
                    'im_realtime_provider_probe_status' => $probe['ready'] ? 'healthy' : 'failed',
                    'im_realtime_provider_probe_at' => (string)time(),
                    'im_realtime_provider_probe_latency_ms' => (string)($probe['latency_ms'] ?? 0),
                    'im_realtime_provider_probe_error' => (string)($probe['error'] ?? ''),
                ];
                if ($current === 'hybrid' && $provider === 'goeasy') {
                    $committed += [
                        'goeasy_promotion_completed_at' => (string)$committedAt,
                        'goeasy_promotion_source_epoch' => (string)max(1, $epoch - 1),
                        'goeasy_promotion_target_epoch' => (string)$epoch,
                        'goeasy_promotion_fingerprint' => $this->goEasyIdentityFingerprint(),
                    ];
                }
                Db::transaction(function () use ($committed) {
                    foreach ($committed as $name => $value) {
                        $this->setConfigValue($name, $value);
                    }
                });
                $this->syncGlobalConfigValues($committed);
            }
        } catch (\Throwable $e) {
            if ($switchClaimed) {
                $this->rollbackProviderSwitch($oldValues, $e->getMessage());
            }
            $failure = $e->getMessage();
        } finally {
            if ($lockAcquired) {
                $this->releaseProviderSwitchLock();
            }
        }

        if ($failure !== null) {
            $prefix = $switchClaimed ? 'IM通道切换失败，已恢复原通道：' : '';
            $this->error($prefix . $failure);
        }
        if ($unchanged) {
            $this->success('当前已是所选通道', null, $this->providerSnapshot());
        }

        try {
            \app\common\model\Config::refreshFile();
        } catch (\Throwable $e) {
        }

        $tips = [
            'self' => '已切换为自建WebSocket通道',
            'hybrid' => '已切换为双通道灰度',
            'goeasy' => '已切换为GoEasy通道',
        ];
        $this->success($tips[$provider], null, $this->providerSnapshot());
    }

    private function recordGoEasyIdentityVerification()
    {
        if ($this->currentRealtimeProvider() !== 'hybrid') {
            $this->error('只能在双通道灰度期间登记 GoEasy 身份冒充验收');
        }
        $evidence = trim((string)$this->request->post('evidence', ''));
        if (mb_strlen($evidence, 'UTF-8') < 20 || mb_strlen($evidence, 'UTF-8') > 500) {
            $this->error('请填写20到500字的验收证据，包含账号A/B、测试时间和GoEasy拒绝结果');
        }
        $epoch = max(1, (int)$this->configValue('im_realtime_provider_epoch', '1'));
        $values = [
            'goeasy_identity_verified_at' => (string)time(),
            'goeasy_identity_verified_epoch' => (string)$epoch,
            'goeasy_identity_verified_fingerprint' => $this->goEasyIdentityFingerprint(),
            'goeasy_identity_verification_evidence' => $evidence,
        ];
        Db::transaction(function () use ($values) {
            foreach ($values as $name => $value) {
                $this->setConfigValue($name, $value);
            }
        });
        $this->syncGlobalConfigValues($values);
        $this->success('GoEasy 跨账号身份冒充验收已登记', null, $this->providerSnapshot());
    }

    /**
     * 编辑
     *
     * @param $ids
     * @return string
     * @throws DbException
     * @throws \think\Exception
     */
    public function edit($ids = null)
    {
        $row = $this->model->get($ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        $adminIds = $this->getDataLimitAdminIds();
        if (is_array($adminIds) && !in_array($row[$this->dataLimitField], $adminIds)) {
            $this->error(__('You have no permission'));
        }
        if (false === $this->request->isPost()) {
            $row->nickname = \app\admin\model\User::where('id', $row->to_id)->value('nickname');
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
        }
        $this->success();
    }

    private function currentRealtimeProvider()
    {
        $value = (string)Db::name('config')->where('name', 'im_realtime_provider')->value('value');
        $value = strtolower(trim($value));
        return in_array($value, self::REALTIME_PROVIDERS, true) ? $value : 'goeasy';
    }

    private function providerSnapshot()
    {
        $provider = $this->currentRealtimeProvider();
        $epoch = max(1, (int)$this->configValue('im_realtime_provider_epoch', '1'));
        $changedAt = max(0, (int)$this->configValue('im_realtime_provider_changed_at', '0'));
        $ack = $this->providerAckSnapshot($provider, $epoch, $changedAt);
        $messageAck = $this->messageAckSnapshot($provider, $epoch, $changedAt);
        $runtimeHealth = $this->runtimeHealthSnapshot($provider);
        $outbox = $this->chatOutboxSnapshot();
        return [
            'provider' => $provider,
            'providers' => self::REALTIME_PROVIDERS,
            'state' => $this->configValue('im_realtime_provider_state', 'active'),
            'pending_provider' => $this->configValue('im_realtime_provider_pending', ''),
            'previous_provider' => $this->configValue('im_realtime_provider_previous', $provider),
            'epoch' => $epoch,
            'changed_at' => $changedAt,
            'last_error' => $this->configValue('im_realtime_provider_last_error', ''),
            'probe_status' => $this->configValue('im_realtime_provider_probe_status', 'unknown'),
            'probe_at' => (int)$this->configValue('im_realtime_provider_probe_at', '0'),
            'probe_latency_ms' => (int)$this->configValue('im_realtime_provider_probe_latency_ms', '0'),
            'probe_error' => $this->configValue('im_realtime_provider_probe_error', ''),
            'ack' => $ack,
            'message_ack' => $messageAck,
            'preflight' => $this->providerPreflight($provider),
            'runtime_health' => $runtimeHealth,
            'outbox' => $outbox,
            'identity_verification' => $this->goEasyIdentityVerificationSnapshot($epoch, $changedAt),
            'promotion_gate' => $this->goEasyPromotionGate($provider, $epoch, $changedAt, $ack, $runtimeHealth, $outbox, $messageAck),
        ];
    }

    private function runtimeHealthSnapshot($provider)
    {
        $defaults = [
            'status' => 'unknown',
            'checked_at' => 0,
            'last_success_at' => 0,
            'last_failure_at' => 0,
            'consecutive_failures' => 0,
            'latency_ms' => 0,
            'http_code' => 0,
            'gateway_code' => '',
            'error' => '',
            'auto_failover' => false,
        ];
        try {
            $decoded = json_decode($this->configValue('im_goeasy_runtime_health', '{}'), true);
            if (is_array($decoded)) {
                $defaults = array_merge($defaults, array_intersect_key($decoded, $defaults));
            }
        } catch (\Throwable $e) {
        }

        $defaults['checked_at'] = max(0, (int)$defaults['checked_at']);
        $defaults['last_success_at'] = max(0, (int)$defaults['last_success_at']);
        $defaults['last_failure_at'] = max(0, (int)$defaults['last_failure_at']);
        $defaults['consecutive_failures'] = max(0, (int)$defaults['consecutive_failures']);
        $defaults['latency_ms'] = max(0, (int)$defaults['latency_ms']);
        $defaults['http_code'] = max(0, (int)$defaults['http_code']);
        $defaults['age_seconds'] = $defaults['checked_at'] > 0 ? max(0, time() - $defaults['checked_at']) : 0;
        $defaults['stale'] = in_array($provider, ['goeasy', 'hybrid'], true)
            && ($defaults['checked_at'] === 0 || $defaults['age_seconds'] > 180);
        $defaults['alert'] = in_array($provider, ['goeasy', 'hybrid'], true)
            && ($defaults['stale'] || ($defaults['status'] === 'unhealthy' && $defaults['consecutive_failures'] >= 3));
        $defaults['auto_failover'] = false;
        return $defaults;
    }

    private function chatOutboxSnapshot()
    {
        $result = [
            'available' => true,
            'statuses' => [],
            'ready_now' => 0,
            'dead' => 0,
            'unfinished' => 0,
            'oldest_unfinished_at' => 0,
            'oldest_unfinished_age_seconds' => 0,
        ];
        try {
            $rows = Db::name('chat_outbox')
                ->field('status, COUNT(*) AS total')
                ->group('status')
                ->select();
            foreach ($rows as $row) {
                $result['statuses'][(string)$row['status']] = (int)$row['total'];
            }
            $result['ready_now'] = (int)Db::name('chat_outbox')
                ->where('status', 'in', ['pending', 'failed'])
                ->where('available_at', '<=', time())
                ->count();
            $result['dead'] = (int)($result['statuses']['dead'] ?? 0);
            $result['unfinished'] = (int)Db::name('chat_outbox')
                ->where('status', 'not in', ['accepted', 'dead'])
                ->count();
            $oldest = (int)Db::name('chat_outbox')
                ->where('status', 'not in', ['accepted', 'dead'])
                ->min('createtime');
            $result['oldest_unfinished_at'] = max(0, $oldest);
            $result['oldest_unfinished_age_seconds'] = $oldest > 0 ? max(0, time() - $oldest) : 0;
        } catch (\Throwable $e) {
            $result['available'] = false;
            $result['error'] = 'Outbox统计暂不可用';
        }
        return $result;
    }

    private function providerAckSnapshot($provider, $epoch, $changedAt)
    {
        $result = [
            'eligible_users' => 0,
            'channels' => [],
            'hybrid_complete_installations' => 0,
            'latest_app' => [
                'available' => false,
                'version_name' => '',
                'version_code' => 0,
                'eligible_users' => 0,
                'users' => 0,
                'user_ratio' => 0,
            ],
        ];
        try {
            $recentLoginUsers = Db::name('user')
                ->where('status', 'normal')
                ->where('logintime', '>=', $changedAt)
                ->column('id');
            $ackUsers = Db::name('im_provider_ack')
                ->where('provider', $provider)
                ->where('provider_epoch', $epoch)
                ->where('last_seen_at', '>=', $changedAt)
				->where(function ($query) {
					$query->where('channel', '<>', 'goeasy')->whereOr('identity_mode', 'device');
				})
                ->distinct(true)
                ->column('user_id');
            $eligibleUsers = array_unique(array_map('intval', array_merge($recentLoginUsers, $ackUsers)));
            $result['eligible_users'] = count(array_filter($eligibleUsers));
            $rows = Db::name('im_provider_ack')
                ->where('provider', $provider)
                ->where('provider_epoch', $epoch)
                ->where('last_seen_at', '>=', $changedAt)
				->where(function ($query) {
					$query->where('channel', '<>', 'goeasy')->whereOr('identity_mode', 'device');
				})
                ->field('channel, COUNT(DISTINCT user_id) AS users, COUNT(DISTINCT installation_id) AS installations, MAX(last_seen_at) AS last_seen_at')
                ->group('channel')
                ->select();
            foreach ($rows as $row) {
                $channel = (string)$row['channel'];
                $users = (int)$row['users'];
                $result['channels'][$channel] = [
                    'users' => $users,
                    'installations' => (int)$row['installations'],
                    'last_seen_at' => (int)$row['last_seen_at'],
                    'user_ratio' => $result['eligible_users'] > 0
                        ? round($users * 100 / $result['eligible_users'], 2)
                        : 0,
                ];
            }
            $release = Db::name('app_release')
                ->where('app_id', self::GOEASY_SECURE_APP_ID)
                ->where('package_name', self::GOEASY_SECURE_PACKAGE_NAME)
                ->where('platform', 'android')
                ->where('channel', self::GOEASY_SECURE_CHANNEL)
                ->where('status', 'published')
                ->where(function ($query) {
                    $query->whereNull('publish_at')->whereOr('publish_at', '<=', time());
                })
                ->order('version_code', 'desc')
                ->order('id', 'desc')
                ->field('version_name,version_code')
                ->find();
            if ($release) {
                $acceptedVersions = array_values(array_unique(array_filter([
                    trim((string)$release['version_name']),
                    (string)(int)$release['version_code'],
                ])));
                $androidEligibleUsers = (int)Db::name('im_provider_ack')
                    ->where('provider', $provider)
                    ->where('provider_epoch', $epoch)
                    ->where('channel', 'goeasy')
                    ->where('platform', 'android')
					->where('identity_mode', 'device')
                    ->where('last_seen_at', '>=', $changedAt)
                    ->distinct(true)
                    ->count('user_id');
                $latestUsers = (int)Db::name('im_provider_ack')
                    ->where('provider', $provider)
                    ->where('provider_epoch', $epoch)
                    ->where('channel', 'goeasy')
                    ->where('platform', 'android')
					->where('identity_mode', 'device')
                    ->where('last_seen_at', '>=', $changedAt)
					->where(function ($query) {
						$query->where('channel', '<>', 'goeasy')->whereOr('identity_mode', 'device');
					})
                    ->where('app_version', 'in', $acceptedVersions)
                    ->distinct(true)
                    ->count('user_id');
                $result['latest_app'] = [
                    'available' => true,
                    'version_name' => (string)$release['version_name'],
                    'version_code' => (int)$release['version_code'],
                    'eligible_users' => $androidEligibleUsers,
                    'users' => $latestUsers,
                    'user_ratio' => $androidEligibleUsers > 0
                        ? round($latestUsers * 100 / $androidEligibleUsers, 2)
                        : 0,
                ];
            }
            if ($provider === 'hybrid') {
                $complete = Db::name('im_provider_ack')
                    ->where('provider', $provider)
                    ->where('provider_epoch', $epoch)
                    ->where('last_seen_at', '>=', $changedAt)
                    ->field('user_id, installation_id')
                    ->group('user_id, installation_id')
                    ->having('COUNT(DISTINCT channel) >= 2')
                    ->select();
                $result['hybrid_complete_installations'] = count($complete);
            }
        } catch (\Throwable $e) {
            $result['error'] = 'ACK统计暂不可用';
        }
        return $result;
    }

    private function messageAckSnapshot($provider, $epoch, $changedAt)
    {
        $result = [
            'available' => true,
            'delivered_messages' => 0,
            'acked_messages' => 0,
            'message_ratio' => 0,
            'acked_installations' => 0,
            'last_received_at' => 0,
        ];
        if (!in_array($provider, ['hybrid', 'goeasy'], true)) {
            return $result;
        }
        try {
            $delivered = Db::name('chat_delivery_log')
                ->where('provider', $provider)
                ->where('provider_epoch', $epoch)
                ->where('channel', 'goeasy')
                ->where('event_type', 'message')
                ->where('status', 'in', ['accepted', 'success'])
                ->where('createtime', '>=', $changedAt)
                ->field('COUNT(DISTINCT message_id) AS total')
                ->find();
            $acked = Db::name('chat_message_ack')->alias('a')
                ->join('chat_delivery_log d', 'd.message_id=a.message_id', 'inner')
                ->where('a.provider', $provider)
                ->where('a.provider_epoch', $epoch)
                ->where('a.channel', 'goeasy')
                ->where('a.received_at', '>=', $changedAt)
                ->where('d.provider', $provider)
                ->where('d.provider_epoch', $epoch)
                ->where('d.channel', 'goeasy')
                ->where('d.event_type', 'message')
                ->where('d.status', 'in', ['accepted', 'success'])
                ->where('d.createtime', '>=', $changedAt)
                ->field('COUNT(DISTINCT a.message_id) AS messages, COUNT(DISTINCT a.installation_id) AS installations, MAX(a.received_at) AS last_received_at')
                ->find();
            $result['delivered_messages'] = (int)($delivered['total'] ?? 0);
            $result['acked_messages'] = (int)($acked['messages'] ?? 0);
            $result['acked_installations'] = (int)($acked['installations'] ?? 0);
            $result['last_received_at'] = (int)($acked['last_received_at'] ?? 0);
            $result['message_ratio'] = $result['delivered_messages'] > 0
                ? round(min($result['acked_messages'], $result['delivered_messages']) * 100 / $result['delivered_messages'], 2)
                : 0;
        } catch (\Throwable $e) {
            $result['available'] = false;
            $result['error'] = '消息ACK统计暂不可用';
        }
        return $result;
    }

    private function assertProviderTransitionReady($current, $target)
    {
        if ($current === 'self' && $target === 'goeasy') {
            throw new \RuntimeException('禁止从自建通道直接切到 GoEasy，请先切换到双通道灰度并完成观察');
        }
        if ($current !== 'hybrid' || $target !== 'goeasy') {
            return;
        }

        $epoch = max(1, (int)$this->configValue('im_realtime_provider_epoch', '1'));
        $changedAt = max(0, (int)$this->configValue('im_realtime_provider_changed_at', '0'));
        $gate = $this->goEasyPromotionGate($current, $epoch, $changedAt);
        if (!$gate['ready']) {
            throw new \RuntimeException('GoEasy 灰度晋级条件未通过：' . implode('；', $gate['errors']));
        }
    }

    private function goEasyPromotionGate($provider, $epoch, $changedAt, $ack = null, $health = null, $outbox = null, $messageAck = null)
    {
        $observedSeconds = $changedAt > 0 ? max(0, time() - $changedAt) : 0;
        $result = [
            'required' => $provider === 'hybrid',
            'ready' => false,
            'observation_required_seconds' => self::HYBRID_OBSERVATION_SECONDS,
            'observation_elapsed_seconds' => $observedSeconds,
            'minimum_ratio' => self::GOEASY_PROMOTION_MIN_RATIO,
            'errors' => [],
        ];
        if ($provider !== 'hybrid') {
            return $result;
        }
        if ($changedAt <= 0 || $observedSeconds < self::HYBRID_OBSERVATION_SECONDS) {
            $remaining = max(0, self::HYBRID_OBSERVATION_SECONDS - $observedSeconds);
            $result['errors'][] = '双通道灰度观察尚需 ' . $remaining . ' 秒';
        }

        $identityVerification = $this->goEasyIdentityVerificationSnapshot($epoch, $changedAt);
        $result['identity_verification'] = $identityVerification;
        if (!$identityVerification['valid']) {
            $result['errors'][] = $identityVerification['error'];
        }

        $ack = is_array($ack) ? $ack : $this->providerAckSnapshot($provider, $epoch, $changedAt);
        if (isset($ack['error'])) {
            $result['errors'][] = 'ACK统计不可用';
        } else {
            $eligibleUsers = (int)($ack['eligible_users'] ?? 0);
            $goEasyAck = $ack['channels']['goeasy'] ?? [];
            $goEasyUsers = (int)($goEasyAck['users'] ?? 0);
            $goEasyRatio = (float)($goEasyAck['user_ratio'] ?? 0);
            if ($eligibleUsers <= 0 || $goEasyUsers <= 0) {
                $result['errors'][] = '没有可用于验收的 GoEasy 用户 ACK';
            } elseif ($goEasyRatio < self::GOEASY_PROMOTION_MIN_RATIO) {
                $result['errors'][] = 'GoEasy 用户 ACK 覆盖率 ' . $goEasyRatio . '%，要求至少 ' . self::GOEASY_PROMOTION_MIN_RATIO . '%';
            }

            $latestApp = $ack['latest_app'] ?? [];
            if (empty($latestApp['available'])) {
                $result['errors'][] = '没有可用于验收的已发布 Android 版本';
            } elseif ((int)($latestApp['version_code'] ?? 0) < self::GOEASY_SECURE_APP_MIN_VERSION_CODE) {
                $result['errors'][] = '已发布 Android 版本低于 GoEasy 安全协议最低构建号 ' . self::GOEASY_SECURE_APP_MIN_VERSION_CODE;
            } elseif ((int)($latestApp['users'] ?? 0) <= 0) {
                $result['errors'][] = '没有最新版 APP 的 GoEasy ACK';
            } elseif ((float)($latestApp['user_ratio'] ?? 0) < self::GOEASY_SECURE_APP_MIN_RATIO) {
                $result['errors'][] = '最新版安全协议 APP 覆盖率 ' . (float)$latestApp['user_ratio'] . '%，要求达到 ' . self::GOEASY_SECURE_APP_MIN_RATIO . '%';
            }
        }

        $messageAck = is_array($messageAck) ? $messageAck : $this->messageAckSnapshot($provider, $epoch, $changedAt);
        $result['message_ack'] = $messageAck;
        if (empty($messageAck['available'])) {
            $result['errors'][] = '终端消息 ACK 统计不可用';
        } elseif ((int)$messageAck['delivered_messages'] <= 0) {
            $result['errors'][] = '灰度期尚无 GoEasy 已接受的业务消息可供终端 ACK 验收';
        } elseif ((float)$messageAck['message_ratio'] < self::GOEASY_PROMOTION_MIN_RATIO) {
            $result['errors'][] = 'GoEasy 终端消息 ACK 覆盖率 ' . (float)$messageAck['message_ratio'] . '%，要求至少 ' . self::GOEASY_PROMOTION_MIN_RATIO . '%';
        }

        $health = is_array($health) ? $health : $this->runtimeHealthSnapshot($provider);
        if ($health['status'] !== 'healthy') {
            $result['errors'][] = 'GoEasy 运行健康状态不是 healthy';
        }
        if (!empty($health['stale'])) {
            $result['errors'][] = 'GoEasy 运行健康快照已过期';
        }
        if ((int)$health['consecutive_failures'] !== 0) {
            $result['errors'][] = 'GoEasy 运行健康仍有连续失败记录';
        }

        $outbox = is_array($outbox) ? $outbox : $this->chatOutboxSnapshot();
        if (empty($outbox['available'])) {
            $result['errors'][] = 'Outbox 统计不可用';
        } else {
            if ((int)$outbox['dead'] > 0) {
                $result['errors'][] = 'Outbox 存在 ' . (int)$outbox['dead'] . ' 条死信';
            }
            if ((int)$outbox['oldest_unfinished_age_seconds'] > self::OUTBOX_MAX_UNFINISHED_AGE_SECONDS) {
                $result['errors'][] = 'Outbox 最老未完成事件已超过 5 分钟';
            }
        }

        $result['ready'] = empty($result['errors']);
        return $result;
    }

    private function providerPreflight($provider)
    {
        $errors = [];
        if (in_array($provider, ['goeasy', 'hybrid'], true)) {
            if ($this->configValue('goeasy_rest_host', '') === '') {
                $errors[] = '未配置 GoEasy REST Host';
            }
            if ($this->configValue('goeasy_rest_appkey', '') === '') {
                $errors[] = '未配置 GoEasy REST AppKey';
            }
            if ($this->configValue('goeasy_client_appkey', '') === '') {
                $errors[] = '未配置 GoEasy 客户端 AppKey';
            }
            if (strlen($this->configValue('goeasy_user_secret', '')) < 32) {
                $errors[] = 'GoEasy 服务端身份密钥必须至少32位';
            }
            if (strlen($this->configValue('goeasy_otp_secret', '')) !== 16) {
                $errors[] = 'GoEasy Professional Secret Key 必须为16字符';
            }
			if ($this->configValue('goeasy_identity_mode', 'account') !== 'device') {
				$errors[] = 'GoEasy 正式主通道必须启用设备级接收身份';
			}
        }
        return ['ready' => empty($errors), 'errors' => $errors];
    }

    private function goEasyIdentityVerificationSnapshot($epoch, $changedAt)
    {
        $verifiedAt = max(0, (int)$this->configValue('goeasy_identity_verified_at', '0'));
        $verifiedEpoch = max(0, (int)$this->configValue('goeasy_identity_verified_epoch', '0'));
        $fingerprint = $this->configValue('goeasy_identity_verified_fingerprint', '');
        $evidence = $this->configValue('goeasy_identity_verification_evidence', '');
        $error = '';
        if ($verifiedAt <= 0 || $evidence === '') {
            $error = '尚未登记 GoEasy 跨账号连接ID冒充验收';
        } elseif ($verifiedEpoch !== (int)$epoch || $verifiedAt < (int)$changedAt) {
            $error = 'GoEasy 身份验收不属于本次双通道灰度';
        } elseif (!hash_equals($this->goEasyIdentityFingerprint(), $fingerprint)) {
            $error = 'GoEasy 配置已变化，必须重新执行跨账号身份冒充验收';
        }
        return [
            'valid' => $error === '',
            'verified_at' => $verifiedAt,
            'verified_epoch' => $verifiedEpoch,
            'evidence' => $evidence,
            'error' => $error,
        ];
    }

    private function goEasyIdentityFingerprint()
    {
        return hash('sha256', implode("\n", [
            $this->configValue('goeasy_rest_host', ''),
            $this->configValue('goeasy_rest_appkey', ''),
            $this->configValue('goeasy_client_host', ''),
            $this->configValue('goeasy_client_appkey', ''),
            $this->configValue('goeasy_user_secret', ''),
            $this->configValue('goeasy_otp_secret', ''),
			$this->configValue('goeasy_identity_mode', 'account'),
        ]));
    }

    private function ensureProviderStateRows()
    {
        $provider = $this->currentRealtimeProvider();
        $defaults = [
            'im_realtime_provider_state' => 'active',
            'im_realtime_provider_pending' => '',
            'im_realtime_provider_previous' => $provider,
            'im_realtime_provider_epoch' => '1',
            'im_realtime_provider_changed_at' => '0',
            'im_realtime_provider_last_error' => '',
            'im_realtime_provider_switch_started_at' => '0',
            'im_realtime_provider_probe_status' => 'unknown',
            'im_realtime_provider_probe_at' => '0',
            'im_realtime_provider_probe_latency_ms' => '0',
            'im_realtime_provider_probe_error' => '',
            'goeasy_identity_verified_at' => '0',
            'goeasy_identity_verified_epoch' => '0',
            'goeasy_identity_verified_fingerprint' => '',
            'goeasy_identity_verification_evidence' => '',
            'goeasy_promotion_completed_at' => '0',
            'goeasy_promotion_source_epoch' => '0',
            'goeasy_promotion_target_epoch' => '0',
            'goeasy_promotion_fingerprint' => '',
			'goeasy_identity_mode' => 'account',
        ];
        foreach ($defaults as $name => $value) {
            if (!Db::name('config')->where('name', $name)->find()) {
                Db::name('config')->insert([
                    'name' => $name,
                    'group' => ThirdpartyConfig::GROUP,
                    'title' => $name,
                    'tip' => 'IM通道安全切换状态，请勿手工修改。',
                    'type' => 'string',
                    'visible' => '',
                    'value' => $value,
                    'content' => '',
                    'rule' => '',
                    'extend' => '',
                    'setting' => '',
                ]);
            }
        }
    }

    private function providerConfigValues()
    {
        $names = [
            'im_realtime_provider',
            'im_realtime_provider_state',
            'im_realtime_provider_pending',
            'im_realtime_provider_previous',
            'im_realtime_provider_epoch',
            'im_realtime_provider_changed_at',
            'im_realtime_provider_last_error',
            'im_realtime_provider_switch_started_at',
            'im_realtime_provider_probe_status',
            'im_realtime_provider_probe_at',
            'im_realtime_provider_probe_latency_ms',
            'im_realtime_provider_probe_error',
            'goeasy_promotion_completed_at',
            'goeasy_promotion_source_epoch',
            'goeasy_promotion_target_epoch',
            'goeasy_promotion_fingerprint',
        ];
        $values = [];
        foreach ($names as $name) {
            $values[$name] = $this->configValue($name, '');
        }
        return $values;
    }

    private function configValue($name, $default = '')
    {
        $value = Db::name('config')->where('name', $name)->value('value');
        return $value === null ? $default : trim((string)$value);
    }

    private function setConfigValue($name, $value)
    {
        $affected = Db::name('config')->where('name', $name)->update(['value' => (string)$value]);
        if ($affected === false) {
            throw new \RuntimeException('保存配置失败：' . $name);
        }
    }

    private function rollbackProviderSwitch(array $oldValues, $error)
    {
        try {
            Db::transaction(function () use ($oldValues, $error) {
                foreach ($oldValues as $name => $value) {
                    $this->setConfigValue($name, $value);
                }
                $this->setConfigValue('im_realtime_provider_state', 'rollback');
                $this->setConfigValue('im_realtime_provider_pending', '');
                $this->setConfigValue('im_realtime_provider_switch_started_at', '0');
                $this->setConfigValue('im_realtime_provider_last_error', mb_substr((string)$error, 0, 500, 'UTF-8'));
                $this->setConfigValue('im_realtime_provider_probe_status', 'failed');
                $this->setConfigValue('im_realtime_provider_probe_at', (string)time());
                $this->setConfigValue('im_realtime_provider_probe_latency_ms', '0');
                $this->setConfigValue('im_realtime_provider_probe_error', mb_substr((string)$error, 0, 500, 'UTF-8'));
            });
            $this->syncGlobalConfigValues($this->providerConfigValues());
        } catch (\Throwable $rollbackError) {
            error_log('IM provider rollback failed: ' . $rollbackError->getMessage());
        }
    }

    private function claimProviderSwitch()
    {
        $state = $this->configValue('im_realtime_provider_state', 'active');
        $startedAt = (int)$this->configValue('im_realtime_provider_switch_started_at', '0');
        if ($state === 'preparing' && $startedAt > 0 && $startedAt < time() - 30) {
            $this->setConfigValue('im_realtime_provider_state', 'rollback');
            $this->setConfigValue('im_realtime_provider_pending', '');
            $this->setConfigValue('im_realtime_provider_switch_started_at', '0');
            $this->setConfigValue('im_realtime_provider_last_error', '已恢复超过30秒未完成的IM通道切换');
        }

        $claimed = Db::name('config')
            ->where('name', 'im_realtime_provider_state')
            ->where('value', 'in', ['active', 'rollback'])
            ->update(['value' => 'preparing']);
        if ($claimed !== 1) {
            throw new \RuntimeException('已有IM通道切换正在执行，请稍后重试');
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
            error_log('IM provider switch lock release failed: ' . $e->getMessage());
        }
    }

    private function providerStabilityProbe($provider)
    {
        if ($provider === 'self') {
            return ['ready' => true, 'latency_ms' => 0, 'error' => ''];
        }

        $first = ThirdpartyConfig::probeGoEasy();
        if (!$first['ready']) {
            throw new \RuntimeException('GoEasy首次健康探测失败：' . $first['error']);
        }
        usleep(750000);
        $second = ThirdpartyConfig::probeGoEasy();
        if (!$second['ready']) {
            throw new \RuntimeException('GoEasy稳定窗口复检失败：' . $second['error']);
        }
        return [
            'ready' => true,
            'latency_ms' => max((int)$first['latency_ms'], (int)$second['latency_ms']),
            'error' => '',
        ];
    }

    private function syncGlobalConfigValue($name, $value)
    {
        $this->syncGlobalConfigValues([$name => $value]);
    }

    private function syncGlobalConfigValues(array $values)
    {
        $redis = (new Redis())->handler;
        foreach ([2, 0] as $db) {
            $redis->select($db);
            $redis->hmset('global_config', $values);
            $this->assertRedisConfigValues($redis, 'global_config', $values, 'db' . $db);
        }

        $prefix = Env::get('redis.redis_prefix');
        if ($prefix) {
            $redis->select(0);
            $key = $prefix . 'global_config';
            $redis->hmset($key, $values);
            $this->assertRedisConfigValues($redis, $key, $values, 'prefixed');
        }
    }

    private function assertRedisConfigValues($redis, $key, array $values, $target)
    {
        foreach ($values as $name => $expected) {
            $actual = $redis->hget($key, $name);
            if ($actual === false || (string)$actual !== (string)$expected) {
                throw new \RuntimeException('Redis配置同步校验失败：' . $target . '/' . $name);
            }
        }
    }

}
