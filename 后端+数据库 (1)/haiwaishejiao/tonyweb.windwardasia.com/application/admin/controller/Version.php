<?php

namespace app\admin\controller;

use app\common\controller\Backend;
use Exception;
use think\Db;

/**
 * APP版本发布
 *
 * @icon fa fa-cloud-upload
 */
class Version extends Backend
{
    private const LOCALES = [
        'zh_hk' => ['code' => 'zh-hk', 'name' => '繁體中文'],
        'zh_cn' => ['code' => 'zh-cn', 'name' => '简体中文'],
        'en' => ['code' => 'en', 'name' => 'English'],
        'ko' => ['code' => 'ko', 'name' => '한국어'],
        'ja' => ['code' => 'ja', 'name' => '日本語'],
        'de' => ['code' => 'de', 'name' => 'Deutsch'],
        'fr' => ['code' => 'fr', 'name' => 'Français'],
    ];

    /** @var \app\admin\model\Version */
    protected $model = null;

    protected $modelValidate = true;

    protected $modelSceneValidate = true;

    public function _initialize()
    {
        parent::_initialize();
        $this->model = new \app\admin\model\Version();
        $this->view->assign('platformList', $this->model->getPlatformList());
        $this->view->assign('channelList', $this->model->getChannelList());
        $this->view->assign('updateModeList', $this->model->getUpdateModeList());
        $this->view->assign('downloadStrategyList', $this->model->getDownloadStrategyList());
        $this->view->assign('statusList', $this->model->getStatusList());
        $this->view->assign('allowIgnoreList', $this->model->getAllowIgnoreList());
        $localeList = [];
        foreach (self::LOCALES as $key => $locale) {
            $localeList[$key] = $locale['name'];
        }
        $this->view->assign('localeList', $localeList);
    }

    public function index()
    {
        $this->relationSearch = false;
        $this->request->filter(['strip_tags', 'trim']);
        if (!$this->request->isAjax()) {
            return $this->view->fetch();
        }
        if ($this->request->request('keyField')) {
            return $this->selectpage();
        }

        list($where, $sort, $order, $offset, $limit) = $this->buildparams();
        $list = $this->model->where($where)->order($sort, $order)->paginate($limit);
        foreach ($list as $row) {
            $row->visible([
                'id', 'app_id', 'package_name', 'platform', 'platform_text', 'channel', 'channel_text',
                'version_name', 'version_code', 'min_supported_version_code', 'update_mode',
                'update_mode_text', 'download_strategy', 'download_strategy_text', 'download_url',
                'package_size', 'package_size_text', 'allow_ignore', 'remind_after_hours',
                'policy_revision', 'status', 'status_text', 'publish_at', 'createtime', 'updatetime', 'weigh',
            ]);
        }

        return json(['total' => $list->total(), 'rows' => $list->items()]);
    }

    public function add()
    {
        if (!$this->request->isPost()) {
            $this->view->assign('row', $this->defaultRow());
            $this->view->assign('locales', $this->defaultLocales());
            return $this->view->fetch();
        }

        $params = $this->request->post('row/a');
        $locales = $this->request->post('locale/a', []);
        if (empty($params)) {
            $this->error(__('Parameter %s can not be empty', ''));
        }

        Db::startTrans();
        try {
            $params = $this->normalizeReleaseParams($params);
            $this->assertReleaseIsValid($params, $locales);
            $validate = str_replace('\\model\\', '\\validate\\', get_class($this->model)) . '.add';
            $this->model->validateFailException()->validate($validate);
            $result = $this->model->allowField(true)->save($params);
            if ($result === false) {
                throw new Exception(__('No rows were inserted'));
            }
            $this->saveLocales((int) $this->model->id, $locales);
            Db::commit();
        } catch (\Throwable $exception) {
            Db::rollback();
            $this->error($exception->getMessage());
        }

        $this->success();
    }

    public function edit($ids = null)
    {
        $row = $this->model->get($ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }

        if (!$this->request->isPost()) {
            $row['publish_at_text'] = $row['publish_at'] ? date('Y-m-d H:i:s', (int) $row['publish_at']) : '';
            $this->view->assign('row', $row);
            $this->view->assign('locales', $this->loadLocales((int) $row['id']));
            return $this->view->fetch();
        }

        $params = $this->request->post('row/a');
        $locales = $this->request->post('locale/a', []);
        if (empty($params)) {
            $this->error(__('Parameter %s can not be empty', ''));
        }

        Db::startTrans();
        try {
            $before = $row->toArray();
            $params = $this->normalizeReleaseParams($params, $before);
            $params['policy_revision'] = $this->nextPolicyRevision($before, $params);
            $this->assertReleaseIsValid($params, $locales);
            $validate = str_replace('\\model\\', '\\validate\\', get_class($this->model)) . '.edit';
            $row->validateFailException()->validate($validate);
            $result = $row->allowField(true)->save($params);
            if ($result === false) {
                throw new Exception(__('No rows were updated'));
            }
            $this->saveLocales((int) $row['id'], $locales);
            Db::commit();
        } catch (\Throwable $exception) {
            Db::rollback();
            $this->error($exception->getMessage());
        }

        $this->success();
    }

    private function defaultRow()
    {
        return [
            'app_id' => '__UNI__200F612',
            'package_name' => 'uni.app.UNI200F612',
            'platform' => 'android',
            'channel' => 'official',
            'version_name' => '',
            'version_code' => 101,
            'min_supported_version_code' => 0,
            'update_mode' => 'optional',
            'allow_ignore' => 1,
            'remind_after_hours' => 24,
            'download_strategy' => 'browser',
            'download_url' => '',
            'package_size' => 0,
            'file_sha256' => '',
            'status' => 'draft',
            'publish_at_text' => '',
            'weigh' => 0,
        ];
    }

    private function defaultLocales()
    {
        $result = [];
        foreach (self::LOCALES as $key => $locale) {
            $result[$key] = ['title' => '', 'release_notes' => ''];
        }
        return $result;
    }

    private function loadLocales($releaseId)
    {
        $result = $this->defaultLocales();
        $rows = Db::name('app_release_locale')->where('release_id', $releaseId)->select();
        foreach ($rows as $row) {
            foreach (self::LOCALES as $key => $locale) {
                if ($row['locale'] === $locale['code']) {
                    $result[$key] = [
                        'title' => (string) $row['title'],
                        'release_notes' => (string) $row['release_notes'],
                    ];
                    break;
                }
            }
        }
        return $result;
    }

    private function normalizeReleaseParams(array $params, array $existing = [])
    {
        $allowed = [
            'app_id', 'package_name', 'platform', 'channel', 'version_name', 'version_code',
            'min_supported_version_code', 'update_mode', 'allow_ignore', 'remind_after_hours',
            'download_strategy', 'download_url', 'package_size', 'file_sha256', 'status',
            'publish_at', 'publish_at_text', 'weigh',
        ];
        $params = array_intersect_key($params, array_flip($allowed));
        $params['app_id'] = trim((string) ($params['app_id'] ?? ''));
        $params['package_name'] = trim((string) ($params['package_name'] ?? ''));
        $params['platform'] = strtolower(trim((string) ($params['platform'] ?? 'android')));
        $params['channel'] = strtolower(trim((string) ($params['channel'] ?? 'official')));
        $params['version_name'] = trim((string) ($params['version_name'] ?? ''));
        $params['version_code'] = max(0, (int) ($params['version_code'] ?? 0));
        $params['min_supported_version_code'] = max(0, (int) ($params['min_supported_version_code'] ?? 0));
        $params['update_mode'] = strtolower(trim((string) ($params['update_mode'] ?? 'optional')));
        $params['allow_ignore'] = $params['update_mode'] === 'force' ? 0 : (int) ($params['allow_ignore'] ?? 0);
        $params['remind_after_hours'] = max(1, min(720, (int) ($params['remind_after_hours'] ?? 24)));
        $params['download_strategy'] = strtolower(trim((string) ($params['download_strategy'] ?? 'store')));
        $params['download_url'] = trim((string) ($params['download_url'] ?? ''));
        $params['package_size'] = max(0, (int) ($params['package_size'] ?? 0));
        $params['file_sha256'] = strtolower(trim((string) ($params['file_sha256'] ?? '')));
        $params['status'] = strtolower(trim((string) ($params['status'] ?? 'draft')));
        $params['weigh'] = (int) ($params['weigh'] ?? 0);

        $publishAt = $params['publish_at_text'] ?? ($params['publish_at'] ?? null);
        unset($params['publish_at_text']);
        if (is_numeric($publishAt)) {
            $publishAt = (int) $publishAt;
        } else {
            $publishAt = $publishAt ? strtotime((string) $publishAt) : null;
        }
        if ($params['status'] === 'published' && !$publishAt) {
            $publishAt = time();
        }
        $params['publish_at'] = $publishAt ?: null;

        if (!$existing) {
            $params['policy_revision'] = 1;
        }

        return $params;
    }

    private function assertReleaseIsValid(array $params, array $locales)
    {
        if (!preg_match('/^[A-Za-z0-9_]{3,64}$/', $params['app_id'])) {
            throw new Exception('AppID格式不正确');
        }
        if (!preg_match('/^[A-Za-z0-9._-]{3,128}$/', $params['package_name'])) {
            throw new Exception('包名或Bundle ID格式不正确');
        }
        if (!in_array($params['platform'], ['android', 'ios'], true)) {
            throw new Exception('系统平台不正确');
        }
        if (!preg_match('/^[a-z0-9_-]{2,32}$/', $params['channel'])) {
            throw new Exception('分发渠道格式不正确');
        }
        if ($params['version_code'] < 1 || $params['version_name'] === '') {
            throw new Exception('版本名称和版本代码不能为空');
        }
        if ($params['min_supported_version_code'] > $params['version_code']) {
            throw new Exception('最低允许版本不能高于目标版本');
        }
        if (!in_array($params['update_mode'], ['optional', 'force'], true)) {
            throw new Exception('更新策略不正确');
        }
        if (!in_array($params['download_strategy'], ['store', 'browser'], true)) {
            throw new Exception('更新跳转方式不正确');
        }
        if (!in_array($params['status'], ['draft', 'published', 'disabled'], true)) {
            throw new Exception('发布状态不正确');
        }

        if ($params['status'] !== 'published') {
            return;
        }

        if (!filter_var($params['download_url'], FILTER_VALIDATE_URL)
            || strtolower((string) parse_url($params['download_url'], PHP_URL_SCHEME)) !== 'https') {
            throw new Exception('发布版本必须填写有效的HTTPS更新地址');
        }
        if ($params['download_strategy'] === 'browser' && !preg_match('/^[a-f0-9]{64}$/', $params['file_sha256'])) {
            throw new Exception('官网APK发布必须填写64位SHA-256');
        }

        $hasNotice = false;
        foreach (self::LOCALES as $key => $locale) {
            $item = isset($locales[$key]) && is_array($locales[$key]) ? $locales[$key] : [];
            if (trim((string) ($item['title'] ?? '')) !== '' && trim((string) ($item['release_notes'] ?? '')) !== '') {
                $hasNotice = true;
                break;
            }
        }
        if (!$hasNotice) {
            throw new Exception('发布版本至少需要填写一种语言的标题和更新内容');
        }
    }

    private function saveLocales($releaseId, array $locales)
    {
        Db::name('app_release_locale')->where('release_id', $releaseId)->delete();
        $now = time();
        $rows = [];
        foreach (self::LOCALES as $key => $locale) {
            $item = isset($locales[$key]) && is_array($locales[$key]) ? $locales[$key] : [];
            $title = trim(strip_tags((string) ($item['title'] ?? '')));
            $notes = trim(strip_tags((string) ($item['release_notes'] ?? '')));
            $notes = preg_replace('/\r\n|\r/', "\n", $notes);
            if ($title === '' && $notes === '') {
                continue;
            }
            $rows[] = [
                'release_id' => $releaseId,
                'locale' => $locale['code'],
                'title' => mb_substr($title, 0, 80),
                'release_notes' => mb_substr($notes, 0, 4000),
                'createtime' => $now,
                'updatetime' => $now,
            ];
        }
        if ($rows) {
            Db::name('app_release_locale')->insertAll($rows);
        }
    }

    private function nextPolicyRevision(array $before, array $after)
    {
        $policyFields = [
            'min_supported_version_code', 'update_mode', 'allow_ignore', 'remind_after_hours',
            'download_strategy', 'download_url', 'status', 'publish_at',
        ];
        foreach ($policyFields as $field) {
            if ((string) ($before[$field] ?? '') !== (string) ($after[$field] ?? '')) {
                return max(1, (int) ($before['policy_revision'] ?? 1) + 1);
            }
        }
        return max(1, (int) ($before['policy_revision'] ?? 1));
    }
}
