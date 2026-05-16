<?php

namespace app\common\library;

use think\Config;
use think\Db;

/**
 * Resolves AliOSS runtime configuration with the database as source of truth.
 */
class OssConfig
{
    protected static $config = null;
    protected static $loadError = '';

    protected const OPERATIONAL_DEFAULTS = [
        'uploadmode' => 'server',
        'serverbackup' => '0',
        'savekey' => '/uploads/{year}{mon}{day}/{filemd5}{.suffix}',
        'expire' => '600',
        'maxsize' => '10M',
        'multiple' => '0',
        'chunking' => '0',
        'chunksize' => '4194304',
        'syncdelete' => '1',
    ];

    public static function get(): array
    {
        if (self::$config !== null) {
            return self::$config;
        }

        $config = self::pluginDefaults();
        foreach (self::OPERATIONAL_DEFAULTS as $name => $value) {
            if (!array_key_exists($name, $config) || $config[$name] === '') {
                $config[$name] = $value;
            }
        }

        try {
            $rows = Db::name('config')
                ->where('name', 'in', array_keys(ThirdpartyConfig::OSS_FIELD_MAP))
                ->column('value', 'name');
            $rows = is_array($rows) ? $rows : [];
        } catch (\Throwable $e) {
            $rows = [];
            self::$loadError = 'OSS配置数据库读取失败';
        }

        foreach (ThirdpartyConfig::OSS_FIELD_MAP as $dbField => $addonField) {
            $config[$addonField] = trim((string)($rows[$dbField] ?? ''));
        }

        $config['endpoint'] = preg_replace('#^https?://#i', '', $config['endpoint']);
        $config['endpoint'] = rtrim($config['endpoint'], '/');
        $config['cdnurl'] = rtrim($config['cdnurl'], '/');
        $config['apiupload'] = '1';

        $modules = array_values(array_filter(array_map('trim', explode(',', (string)($config['uploadmodule'] ?? '')))));
        if (!in_array('api', $modules, true)) {
            $modules[] = 'api';
        }
        $config['uploadmodule'] = implode(',', array_unique($modules));

        self::$config = $config;
        return self::$config;
    }

    public static function errors(?array $config = null): array
    {
        $config = $config ?? self::get();
        $errors = [];
        if (self::$loadError !== '') {
            $errors[] = self::$loadError;
        }

        foreach (['accessKeyId', 'accessKeySecret', 'bucket', 'endpoint', 'cdnurl'] as $field) {
            if (trim((string)($config[$field] ?? '')) === '') {
                $errors[] = 'OSS配置缺少 ' . $field;
            }
        }
        if (!empty($config['bucket']) && !preg_match('/^[0-9a-z][0-9a-z-]{1,61}[0-9a-z]$/', $config['bucket'])) {
            $errors[] = 'OSS Bucket格式错误';
        }
        if (!empty($config['endpoint']) && !preg_match('/^[A-Za-z0-9.-]+(?::\d+)?$/', $config['endpoint'])) {
            $errors[] = 'OSS Endpoint格式错误';
        }
        if (!empty($config['cdnurl']) && !preg_match('#^https?://[^\s/]+(?:/.*)?$#i', $config['cdnurl'])) {
            $errors[] = 'OSS CDN地址格式错误';
        }

        return array_values(array_unique($errors));
    }

    public static function applyRuntime(): array
    {
        $config = self::get();
        try {
            if (function_exists('set_addon_config')) {
                set_addon_config('alioss', $config, false);
            } else {
                Config::set('alioss', $config, 'addonconfig');
            }
        } catch (\Throwable $e) {
            Config::set('alioss', $config, 'addonconfig');
        }
        return $config;
    }

    public static function reset(): void
    {
        self::$config = null;
        self::$loadError = '';
    }

    protected static function pluginDefaults(): array
    {
        if (!function_exists('get_addon_config')) {
            return [];
        }
        try {
            $config = get_addon_config('alioss');
            return is_array($config) ? $config : [];
        } catch (\Throwable $e) {
            return [];
        }
    }
}
