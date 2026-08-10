<?php

namespace app\common\library;

use think\Db;

/**
 * 第三方服务（OSS / IM / 支付）系统配置项维护与同步。
 */
class ThirdpartyConfig
{
    public const GROUP = 'thirdparty';

    private const PASSWORD_FIELDS = [
        'oss_access_key_secret',
        'paypal_secret',
        'goeasy_rest_appkey',
        'goeasy_user_secret',
        'goeasy_otp_secret',
    ];

    public const OSS_FIELD_MAP = [
        'oss_access_key_id' => 'accessKeyId',
        'oss_access_key_secret' => 'accessKeySecret',
        'oss_bucket' => 'bucket',
        'oss_endpoint' => 'endpoint',
        'oss_cdnurl' => 'cdnurl',
    ];

    public static function ensure(): void
    {
        $alioss = [];
        if (function_exists('get_addon_config')) {
            try {
                $alioss = get_addon_config('alioss') ?: [];
            } catch (\Throwable $e) {
                $alioss = [];
            }
        }

        $configs = [
            [
                'name' => 'upload_storage_provider',
                'title' => '默认上传存储',
                'tip' => '新上传文件走 OSS 或本地；历史附件不迁移。附件管理页可一键切换。',
                'type' => 'radio',
                'value' => 'oss',
                'content' => '{"oss":"阿里云OSS","local":"本地存储"}',
            ],
            [
                'name' => 'oss_access_key_id',
                'title' => 'OSS AccessKey ID',
                'tip' => 'API上传运行时直接读取此配置，不依赖插件配置文件。',
                'type' => 'string',
                'value' => (string)($alioss['accessKeyId'] ?? ''),
            ],
            [
                'name' => 'oss_access_key_secret',
                'title' => 'OSS AccessKey Secret',
                'tip' => '留空表示不修改原密钥。',
                'type' => 'password',
                'value' => (string)($alioss['accessKeySecret'] ?? ''),
            ],
            [
                'name' => 'oss_bucket',
                'title' => 'OSS Bucket',
                'tip' => '存储空间名称',
                'type' => 'string',
                'value' => (string)($alioss['bucket'] ?? ''),
            ],
            [
                'name' => 'oss_endpoint',
                'title' => 'OSS Endpoint',
                'tip' => '不含 http(s)://，如 oss-ap-southeast-5.aliyuncs.com',
                'type' => 'string',
                'value' => (string)($alioss['endpoint'] ?? ''),
            ],
            [
                'name' => 'oss_cdnurl',
                'title' => 'OSS CDN 地址',
                'tip' => '必须以 http(s):// 开头',
                'type' => 'string',
                'value' => (string)($alioss['cdnurl'] ?? ''),
            ],
            [
                'name' => 'paypal_mode',
                'title' => 'PayPal 环境',
                'tip' => 'live 须使用 PayPal 正式应用的 Client ID / Secret，不能与沙箱混用。',
                'type' => 'radio',
                'value' => 'sandbox',
                'content' => '{"sandbox":"沙箱(sandbox)","live":"正式(live)"}',
            ],
            [
                'name' => 'paypal_client_id',
                'title' => 'PayPal Client ID',
                'tip' => 'PayPal 应用 Client ID',
                'type' => 'string',
                'value' => '',
            ],
            [
                'name' => 'paypal_secret',
                'title' => 'PayPal Secret',
                'tip' => '留空表示不修改原密钥。',
                'type' => 'password',
                'value' => '',
            ],
            [
                'name' => 'paypal_callback_url',
                'title' => 'PayPal 回调根地址',
                'tip' => '须公网可访问，以 / 结尾，如 https://ucooo.tech/api/',
                'type' => 'string',
                'value' => '',
            ],
            [
                'name' => 'paypal_webhook_id',
                'title' => 'PayPal Webhook ID',
                'tip' => 'Create a PayPal webhook, then paste its Webhook ID here for signature verification.',
                'type' => 'string',
                'value' => '',
            ],
            [
                'name' => 'frontend_url',
                'title' => '支付完成页根地址',
                'tip' => '用户支付后跳转的前端根地址，以 / 结尾，如 https://ucooo.tech/',
                'type' => 'string',
                'value' => '',
            ],
            [
                'name' => 'paypal_brand_name',
                'title' => 'PayPal 品牌名',
                'tip' => '可选，结账页展示名称',
                'type' => 'string',
                'value' => '',
            ],
            [
                'name' => 'im_realtime_provider',
                'title' => 'IM 实时通道',
                'tip' => '只影响实时推送通道；消息仍入自建库。self=WebSocket，hybrid=双通道，goeasy=GoEasy。',
                'type' => 'radio',
                'value' => 'goeasy',
                'content' => '{"self":"自建WebSocket","hybrid":"双通道灰度","goeasy":"GoEasy"}',
            ],
            [
                'name' => 'goeasy_rest_host',
                'title' => 'GoEasy REST Host',
                'tip' => '服务端投递地址，默认 rest-singapore.goeasy.io',
                'type' => 'string',
                'value' => 'rest-singapore.goeasy.io',
            ],
            [
                'name' => 'goeasy_rest_appkey',
                'title' => 'GoEasy REST AppKey',
                'tip' => '服务端 REST 投递密钥；留空表示不修改原值。',
                'type' => 'password',
                'value' => '',
            ],
            [
                'name' => 'goeasy_user_secret',
                'title' => 'GoEasy 服务端身份密钥',
                'tip' => '仅服务端使用，至少32位随机密钥；不会下发到客户端。留空表示不修改原值。',
                'type' => 'password',
                'value' => '',
            ],
            [
                'name' => 'goeasy_otp_secret',
                'title' => 'GoEasy Professional Secret Key',
                'tip' => '控制台 Professional keys 中的16字符 Secret key，仅服务端生成一次性OTP；留空表示不修改原值。',
                'type' => 'password',
                'value' => '',
            ],
			[
				'name' => 'goeasy_identity_mode',
				'title' => 'GoEasy 接收身份模式',
				'tip' => '正式主通道必须使用设备级身份。切换前先发布并覆盖Android 106，再重新走hybrid灰度。',
				'type' => 'radio',
				'value' => 'account',
				'content' => '{"account":"旧版账号身份(仅迁移)","device":"设备级身份(正式推荐)"}',
			],
            [
                'name' => 'goeasy_client_appkey',
                'title' => 'GoEasy 客户端 AppKey',
                'tip' => '填写控制台 Professional Client Key，与OTP Secret和REST AppKey属于同一应用。',
                'type' => 'string',
                'value' => '',
            ],
            [
                'name' => 'goeasy_client_host',
                'title' => 'GoEasy 客户端 Host',
                'tip' => '默认 singapore.goeasy.io',
                'type' => 'string',
                'value' => 'singapore.goeasy.io',
            ],
        ];

        foreach ($configs as $config) {
            self::upsertConfig($config);
        }

        self::migrateGroupToThirdparty();
        self::ensureConfigGroupLabel();
    }

    private static function ensureConfigGroupLabel(): void
    {
        $row = Db::name('config')->where('name', 'configgroup')->find();
        if (!$row) {
            return;
        }

        $value = $row['value'] ?? '';
        $groups = [];
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $groups = $decoded;
            }
        }
        if (!is_array($groups)) {
            $groups = [];
        }
        if (!isset($groups['thirdparty'])) {
            $groups['thirdparty'] = '第三方服务';
            Db::name('config')->where('name', 'configgroup')->update([
                'value' => json_encode($groups, JSON_UNESCAPED_UNICODE),
            ]);
        }
    }

    public static function isPasswordField(string $name): bool
    {
        return in_array($name, self::PASSWORD_FIELDS, true);
    }

    /**
     * 保存系统配置后刷新当前请求的 OSS 运行配置。
     *
     * @param array $row POST row 数据
     */
    public static function afterSave(array $row): void
    {
        $touchOss = false;
        foreach (array_keys(self::OSS_FIELD_MAP) as $field) {
            if (array_key_exists($field, $row)) {
                $touchOss = true;
                break;
            }
        }
        if ($touchOss) {
            self::syncOssToAliossAddon();
        }
    }

    public static function syncOssToAliossAddon(): void
    {
        OssConfig::reset();
        OssConfig::applyRuntime();
    }

    /**
     * Send an authenticated message to an isolated synthetic GoEasy user.
     * This verifies DNS/TLS, the REST endpoint and the configured REST AppKey.
     */
    public static function probeGoEasy(): array
    {
        $host = self::normalizeGoEasyRestHost(self::configValue('goeasy_rest_host'));
        $appKey = self::configValue('goeasy_rest_appkey');
        if ($host === '' || $appKey === '') {
            return ['ready' => false, 'error' => 'GoEasy REST 配置不完整', 'latency_ms' => 0];
        }
        if (!preg_match('/^(?:rest-)?[a-z0-9-]+\.goeasy\.io$/i', $host)) {
            return ['ready' => false, 'error' => 'GoEasy REST Host 不在允许域名内', 'latency_ms' => 0];
        }
        if (!function_exists('curl_init')) {
            return ['ready' => false, 'error' => '服务器未安装 cURL 扩展', 'latency_ms' => 0];
        }

        $probeId = 'health_' . substr(hash('sha256', uniqid('', true)), 0, 24);
        $payload = [
            'appkey' => $appKey,
            'senderId' => $probeId,
            'senderData' => ['health' => true],
            'to' => [
                'type' => 'private',
                'receivers' => [[
                    'id' => $probeId,
                    'data' => ['health' => true],
                ]],
            ],
            'type' => 'server_health',
            'payload' => [
                'event' => 'provider_preflight',
                'request_id' => $probeId,
            ],
        ];
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) {
            return ['ready' => false, 'error' => 'GoEasy 探测请求编码失败', 'latency_ms' => 0];
        }

        $startedAt = microtime(true);
        $curl = curl_init('https://' . $host . '/v2/im/message');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => 1200,
            CURLOPT_TIMEOUT_MS => 3000,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
        $response = curl_exec($curl);
        $latencyMs = (int)round((microtime(true) - $startedAt) * 1000);
        if ($response === false) {
            $message = curl_error($curl) ?: 'GoEasy REST 请求失败';
            curl_close($curl);
            return ['ready' => false, 'error' => $message, 'latency_ms' => $latencyMs];
        }
        $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        $decoded = json_decode((string)$response, true);
        $gatewayCode = is_array($decoded) ? (string)($decoded['code'] ?? '') : '';
        $ready = $httpCode >= 200 && $httpCode < 300 && in_array($gatewayCode, ['0', '200'], true);
        return [
            'ready' => $ready,
            'error' => $ready ? '' : 'GoEasy REST 拒绝探测请求（HTTP ' . $httpCode . '，code ' . ($gatewayCode ?: 'unknown') . '）',
            'latency_ms' => $latencyMs,
            'http_code' => $httpCode,
            'gateway_code' => $gatewayCode,
        ];
    }

    private static function upsertConfig(array $config): void
    {
        $name = $config['name'];
        $exists = Db::name('config')->where('name', $name)->find();
        $payload = [
            'group' => self::GROUP,
            'title' => $config['title'],
            'tip' => $config['tip'],
            'type' => $config['type'],
            'content' => $config['content'] ?? '',
        ];

        if ($exists) {
            Db::name('config')->where('name', $name)->update($payload);
            if (($exists['value'] === '' || $exists['value'] === null) && ($config['value'] ?? '') !== '') {
                Db::name('config')->where('name', $name)->update(['value' => $config['value']]);
                self::syncRedis($name, (string)$config['value']);
            }
            return;
        }

        Db::name('config')->insert([
            'name' => $name,
            'group' => self::GROUP,
            'title' => $config['title'],
            'tip' => $config['tip'],
            'type' => $config['type'],
            'visible' => '',
            'value' => $config['value'] ?? '',
            'content' => $config['content'] ?? '',
            'rule' => '',
            'extend' => '',
            'setting' => '',
        ]);
        self::syncRedis($name, (string)($config['value'] ?? ''));
    }

    private static function configValue(string $name): string
    {
        $value = Db::name('config')->where('name', $name)->value('value');
        return $value === null ? '' : trim((string)$value);
    }

    private static function normalizeGoEasyRestHost(string $host): string
    {
        $host = preg_replace('#^https?://#i', '', trim($host));
        return strtolower(rtrim((string)$host, '/'));
    }

    private static function migrateGroupToThirdparty(): void
    {
        $names = [
            'upload_storage_provider',
            'oss_access_key_id',
            'oss_access_key_secret',
            'oss_bucket',
            'oss_endpoint',
            'oss_cdnurl',
            'paypal_mode',
            'paypal_client_id',
            'paypal_secret',
            'paypal_callback_url',
            'paypal_webhook_id',
            'frontend_url',
            'paypal_brand_name',
            'im_realtime_provider',
            'goeasy_rest_host',
            'goeasy_rest_appkey',
            'goeasy_user_secret',
            'goeasy_otp_secret',
			'goeasy_identity_mode',
            'goeasy_client_appkey',
            'goeasy_client_host',
        ];
        Db::name('config')->where('name', 'in', $names)->update(['group' => self::GROUP]);
    }

    private static function syncRedis(string $name, string $value): void
    {
        try {
            $redis = (new Redis())->handler;
            foreach ([2, 0] as $db) {
                $redis->select($db);
                $redis->hdel('global_config', $name);
                $redis->hset('global_config', $name, $value);
            }
            $prefix = \think\Env::get('redis.redis_prefix');
            if ($prefix) {
                $redis->select(0);
                $redis->hdel($prefix . 'global_config', $name);
                $redis->hset($prefix . 'global_config', $name, $value);
            }
        } catch (\Throwable $e) {
        }
    }
}
