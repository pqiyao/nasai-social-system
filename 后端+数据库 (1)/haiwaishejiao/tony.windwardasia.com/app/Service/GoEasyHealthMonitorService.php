<?php

declare(strict_types=1);

namespace App\Service;

use Hyperf\DbConnection\Db;
use Hyperf\Redis\Redis;

class GoEasyHealthMonitorService
{
    private const SNAPSHOT_TTL = 86400;
    private const PROBE_INTERVAL = 60;

    private Redis $redis;

    public function __construct(Redis $redis)
    {
        $this->redis = $redis;
    }

    public function monitor(): array
    {
        $provider = strtolower($this->configValue('im_realtime_provider', 'goeasy'));
        if (!in_array($provider, ['goeasy', 'hybrid'], true)) {
            return ['checked' => false, 'reason' => 'goeasy_not_active'];
        }

        $lockKey = $this->redisPrefix() . 'im:goeasy_health:lock';
        try {
            if (!$this->redis->set($lockKey, (string)time(), ['nx', 'ex' => self::PROBE_INTERVAL])) {
                return ['checked' => false, 'reason' => 'probe_throttled'];
            }
        } catch (\Throwable $e) {
            return ['checked' => false, 'reason' => 'health_lock_unavailable'];
        }

        $now = time();
        $result = $this->probe();
        $previous = $this->snapshot();
        $healthy = !empty($result['healthy']);
        $snapshot = [
            'status' => $healthy ? 'healthy' : 'unhealthy',
            'checked_at' => $now,
            'last_success_at' => $healthy ? $now : (int)($previous['last_success_at'] ?? 0),
            'last_failure_at' => $healthy ? (int)($previous['last_failure_at'] ?? 0) : $now,
            'consecutive_failures' => $healthy ? 0 : ((int)($previous['consecutive_failures'] ?? 0) + 1),
            'latency_ms' => (int)($result['latency_ms'] ?? 0),
            'http_code' => (int)($result['http_code'] ?? 0),
            'gateway_code' => $this->safeIdentifier((string)($result['gateway_code'] ?? ''), 30),
            'error' => $healthy ? '' : $this->safeError((string)($result['error'] ?? 'goeasy_health_failed')),
            'auto_failover' => false,
        ];
        try {
            $this->redis->setex(
                $this->snapshotKey(),
                self::SNAPSHOT_TTL,
                (string)json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
        } catch (\Throwable $e) {
        }
        $stored = $this->persistSnapshot($snapshot);
        return array_merge(['checked' => true, 'stored' => $stored], $snapshot);
    }

    public function snapshot(): array
    {
        try {
            $raw = $this->redis->get($this->snapshotKey());
            $decoded = $raw ? json_decode((string)$raw, true) : null;
            if (is_array($decoded)) {
                return $decoded;
            }
        } catch (\Throwable $e) {
        }
        try {
            $raw = Db::table('config')->where('name', 'im_goeasy_runtime_health')->value('value');
            $decoded = $raw ? json_decode((string)$raw, true) : null;
            return is_array($decoded) ? $decoded : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function probe(): array
    {
        $host = $this->normalizeRestHost($this->configValue(
            'goeasy_rest_host',
            (string)env('GOEASY_REST_HOST', 'rest-singapore.goeasy.io')
        ));
        $appKey = trim($this->configValue(
            'goeasy_rest_appkey',
            (string)env('GOEASY_REST_APPKEY', env('GOEASY_APPKEY', ''))
        ));
        if ($host === '' || $appKey === '') {
            return ['healthy' => false, 'error' => 'goeasy_not_configured', 'latency_ms' => 0];
        }
        if (!preg_match('/^(?:rest-)?[a-z0-9-]+\.goeasy\.io$/i', $host)) {
            return ['healthy' => false, 'error' => 'goeasy_host_not_allowed', 'latency_ms' => 0];
        }
        if (!function_exists('curl_init')) {
            return ['healthy' => false, 'error' => 'curl_unavailable', 'latency_ms' => 0];
        }

        $probeId = 'runtime_' . substr(hash('sha256', uniqid('', true)), 0, 24);
        $body = json_encode([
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
            'payload' => ['event' => 'runtime_health', 'request_id' => $probeId],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) {
            return ['healthy' => false, 'error' => 'goeasy_probe_encode_failed', 'latency_ms' => 0];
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
            $error = curl_error($curl) ?: 'goeasy_request_failed';
            curl_close($curl);
            return ['healthy' => false, 'error' => $error, 'latency_ms' => $latencyMs];
        }
        $httpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        $decoded = json_decode((string)$response, true);
        $gatewayCode = is_array($decoded) ? (string)($decoded['code'] ?? '') : '';
        $healthy = $httpCode >= 200 && $httpCode < 300 && in_array($gatewayCode, ['0', '200'], true);
        return [
            'healthy' => $healthy,
            'error' => $healthy ? '' : 'goeasy_probe_rejected',
            'latency_ms' => $latencyMs,
            'http_code' => $httpCode,
            'gateway_code' => $gatewayCode,
        ];
    }

    private function configValue(string $name, string $default = ''): string
    {
        try {
            $value = $this->redis->hGet($this->redisPrefix() . 'global_config', $name);
            if ($value !== false && $value !== null && (string)$value !== '') {
                return trim((string)$value);
            }
        } catch (\Throwable $e) {
        }
        try {
            $value = Db::table('config')->where('name', $name)->value('value');
            if ($value !== null && (string)$value !== '') {
                return trim((string)$value);
            }
        } catch (\Throwable $e) {
        }
        return $default;
    }

    private function persistSnapshot(array $snapshot): bool
    {
        $encoded = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return false;
        }
        try {
            Db::table('config')->insertOrIgnore([
                'name' => 'im_goeasy_runtime_health',
                'group' => 'thirdparty',
                'title' => 'GoEasy运行期健康',
                'tip' => '只记录健康状态，不会自动切换到自建通道。',
                'type' => 'string',
                'visible' => '',
                'value' => '{}',
                'content' => '',
                'rule' => '',
                'extend' => '',
                'setting' => '',
            ]);
            return Db::table('config')
                ->where('name', 'im_goeasy_runtime_health')
                ->update(['value' => $encoded]) !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function snapshotKey(): string
    {
        return $this->redisPrefix() . 'im:goeasy_health:snapshot';
    }

    private function redisPrefix(): string
    {
        return (string)env('redis_prefix', '');
    }

    private function normalizeRestHost(string $host): string
    {
        $host = preg_replace('#^https?://#i', '', trim($host));
        return rtrim((string)$host, '/');
    }

    private function safeIdentifier(string $value, int $length): string
    {
        $value = preg_replace('/[^A-Za-z0-9_.:-]/', '_', trim($value));
        return mb_substr((string)$value, 0, $length, 'UTF-8');
    }

    private function safeError(string $value): string
    {
        $value = preg_replace('/[^A-Za-z0-9_.: -]/', '_', trim($value));
        return mb_substr((string)$value, 0, 160, 'UTF-8');
    }
}
