<?php

namespace app\admin\model;

use think\Model;

class Version extends Model
{
    protected $name = 'app_release';

    protected $autoWriteTimestamp = 'integer';

    protected $createTime = 'createtime';

    protected $updateTime = 'updatetime';

    protected $deleteTime = false;

    protected $append = [
        'platform_text', 'channel_text', 'update_mode_text', 'download_strategy_text',
        'status_text', 'allow_ignore_text', 'package_size_text',
    ];

    protected static function init()
    {
        self::afterInsert(function ($row) {
            $pk = $row->getPk();
            $row->getQuery()->where($pk, $row[$pk])->update(['weigh' => $row[$pk]]);
        });
    }

    public function getPlatformList()
    {
        return ['android' => 'Android', 'ios' => 'iOS'];
    }

    public function getChannelList()
    {
        return [
            'official' => '官网APK',
            'google_play' => 'Google Play',
            'app_store' => 'App Store',
            'huawei' => '华为应用市场',
            'honor' => '荣耀应用市场',
            'xiaomi' => '小米应用商店',
            'oppo' => 'OPPO软件商店',
            'vivo' => 'vivo应用商店',
            'tencent' => '应用宝',
            'qihoo_360' => '360手机助手',
        ];
    }

    public function getUpdateModeList()
    {
        return ['optional' => '普通更新', 'force' => '强制更新'];
    }

    public function getDownloadStrategyList()
    {
        return ['store' => '打开应用商店', 'browser' => '浏览器下载APK'];
    }

    public function getStatusList()
    {
        return ['draft' => '草稿', 'published' => '已发布', 'disabled' => '已下线'];
    }

    public function getAllowIgnoreList()
    {
        return [1 => '允许', 0 => '不允许'];
    }

    public function getPlatformTextAttr($value, $data)
    {
        return $this->mapText($value, $data, 'platform', $this->getPlatformList());
    }

    public function getChannelTextAttr($value, $data)
    {
        return $this->mapText($value, $data, 'channel', $this->getChannelList());
    }

    public function getUpdateModeTextAttr($value, $data)
    {
        return $this->mapText($value, $data, 'update_mode', $this->getUpdateModeList());
    }

    public function getDownloadStrategyTextAttr($value, $data)
    {
        return $this->mapText($value, $data, 'download_strategy', $this->getDownloadStrategyList());
    }

    public function getStatusTextAttr($value, $data)
    {
        return $this->mapText($value, $data, 'status', $this->getStatusList());
    }

    public function getAllowIgnoreTextAttr($value, $data)
    {
        return $this->mapText($value, $data, 'allow_ignore', $this->getAllowIgnoreList());
    }

    public function getPackageSizeTextAttr($value, $data)
    {
        $bytes = (int) ($data['package_size'] ?? 0);
        if ($bytes <= 0) {
            return '-';
        }
        return number_format($bytes / 1048576, 1) . ' MB';
    }

    private function mapText($value, $data, $field, array $list)
    {
        $key = $value !== '' && $value !== null ? $value : ($data[$field] ?? '');
        return isset($list[$key]) ? $list[$key] : (string) $key;
    }
}
