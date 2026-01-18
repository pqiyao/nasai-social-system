<?php

declare(strict_types=1);

namespace App\Service;

use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Redis\Redis;

class GlobalConfigService
{
    #[Inject]
    private Redis $redis;

    public function get(string $name, string $default = ''): string
    {
		if ($name === 'goeasy_identity_mode') {
			try {
				$value = Db::table('config')->where('name', $name)->value('value');
				return $value === null || (string)$value === '' ? $default : trim((string)$value);
			} catch (\Throwable $e) {
				return $default;
			}
		}
        $prefix = (string) env('redis_prefix', '');
        $redisKey = $prefix . 'global_config';

        try {
            $value = $this->redis->hGet($redisKey, $name);
            if ($value !== false && $value !== null && (string) $value !== '') {
                return (string) $value;
            }
        } catch (\Throwable $e) {
        }

        try {
            $dbValue = Db::table('config')->where('name', $name)->value('value');
            if ($dbValue !== null && (string) $dbValue !== '') {
                $value = (string) $dbValue;
                try {
                    $this->redis->hSet($redisKey, $name, $value);
                } catch (\Throwable $e) {
                }
                return $value;
            }
        } catch (\Throwable $e) {
        }

        return $this->envFallback($name, $default);
    }

    public function resolvePaypalMode(): string
    {
        $mode = strtolower(trim($this->get('paypal_mode', '')));
        if (in_array($mode, ['live', 'sandbox'], true)) {
            return $mode;
        }

        $appEnv = strtolower(trim((string) env('APP_ENV', 'dev')));
        return in_array($appEnv, ['prod', 'production'], true) ? 'live' : 'sandbox';
    }

    private function envFallback(string $name, string $default): string
    {
        $aliases = [
            'paypal_client_id' => ['paypal_client_id', 'paypal_clientId'],
            'paypal_secret' => ['paypal_secret'],
            'paypal_webhook_id' => ['paypal_webhook_id', 'PAYPAL_WEBHOOK_ID'],
            'paypal_callback_url' => ['paypal_callback_url', 'paypal_return_url'],
            'frontend_url' => ['frontend_url', 'paypal_frontend_url', 'url'],
            'paypal_mode' => ['paypal_mode'],
            'paypal_brand_name' => ['paypal_brand_name'],
            'goeasy_rest_appkey' => ['goeasy_rest_appkey', 'GOEASY_REST_APPKEY', 'GOEASY_APPKEY'],
            'goeasy_rest_host' => ['goeasy_rest_host', 'GOEASY_REST_HOST'],
            'goeasy_client_appkey' => ['goeasy_client_appkey', 'GOEASY_APPKEY'],
            'goeasy_client_host' => ['goeasy_client_host', 'GOEASY_HOST'],
            'goeasy_user_secret' => ['goeasy_user_secret', 'GOEASY_USER_SECRET'],
            'goeasy_otp_secret' => ['goeasy_otp_secret', 'GOEASY_OTP_SECRET'],
            'goeasy_identity_mode' => ['goeasy_identity_mode', 'GOEASY_IDENTITY_MODE'],
            'im_realtime_provider' => ['im_realtime_provider', 'IM_REALTIME_PROVIDER', 'IM_PROVIDER'],
            'im_realtime_provider_state' => ['im_realtime_provider_state'],
            'im_realtime_provider_pending' => ['im_realtime_provider_pending'],
            'im_realtime_provider_epoch' => ['im_realtime_provider_epoch'],
            'im_realtime_provider_changed_at' => ['im_realtime_provider_changed_at'],
            'goeasy_identity_verified_at' => ['goeasy_identity_verified_at'],
            'goeasy_identity_verified_epoch' => ['goeasy_identity_verified_epoch'],
            'goeasy_identity_verified_fingerprint' => ['goeasy_identity_verified_fingerprint'],
            'goeasy_identity_verification_evidence' => ['goeasy_identity_verification_evidence'],
            'goeasy_promotion_completed_at' => ['goeasy_promotion_completed_at'],
            'goeasy_promotion_source_epoch' => ['goeasy_promotion_source_epoch'],
            'goeasy_promotion_target_epoch' => ['goeasy_promotion_target_epoch'],
            'goeasy_promotion_fingerprint' => ['goeasy_promotion_fingerprint'],
        ];

        $keys = $aliases[$name] ?? [$name];
        foreach ($keys as $envKey) {
            $value = env($envKey);
            if ($value !== null && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return $default;
    }
}
