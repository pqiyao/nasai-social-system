<?php

declare(strict_types=1);

namespace App\Service;

use Hyperf\DbConnection\Db;
use Hyperf\Redis\Redis;

class ChatDeliveryLogService
{
    private const REQUEST_KEYS = [
        'type',
        'message_id',
        'client_msg_id',
        'message_type',
        'event_type',
        'provider',
        'recipient_online',
        'force_notification',
        'read_up_to_id',
        'read_count',
        'reader_id',
        'peer_id',
    ];

    private Redis $redis;

    public function __construct(Redis $redis)
    {
        $this->redis = $redis;
    }

    public function write(
        int $messageId,
        int $fromId,
        int $toId,
        string $channel,
        string $eventType,
        string $status,
        array $requestPayload,
        $responsePayload,
        string $provider = '',
        int $providerEpoch = 0
    ): void {
        try {
            $now = time();
            if ($provider === '' || $providerEpoch <= 0) {
                [$provider, $providerEpoch] = $this->providerSnapshot();
            }
            $response = is_array($responsePayload) ? $responsePayload : [];
            $failed = in_array(strtolower($status), ['failed', 'dead', 'error'], true)
                || $this->findFirst($response, ['sent']) === false;
            $reason = $failed
                ? $this->safeIdentifier((string)$this->findFirst($response, ['reason', 'error_code', 'code']), 80)
                : '';
            Db::table('chat_delivery_log')->insert([
                'message_id' => $messageId,
                'from_id' => $fromId,
                'to_id' => $toId,
                'provider' => $provider,
                'provider_epoch' => $providerEpoch,
                'channel' => $this->safeIdentifier($channel, 30),
                'event_type' => $this->safeIdentifier($eventType, 30),
                'status' => $this->safeIdentifier($status, 20),
                'error_code' => $reason,
                'error_message' => $reason === '' ? '' : 'delivery failed: ' . $reason,
                'request_payload' => $this->encode($this->requestSummary($requestPayload)),
                'response_payload' => $this->encode($this->responseSummary($response)),
                'createtime' => $now,
                'updatetime' => $now,
            ]);
        } catch (\Throwable $e) {
        }
    }

    private function providerSnapshot(): array
    {
        $key = (string)env('redis_prefix', '') . 'global_config';
        $provider = '';
        $epoch = 0;
        try {
            $values = $this->redis->hMGet($key, ['im_realtime_provider', 'im_realtime_provider_epoch']);
            $configuredProvider = strtolower(trim((string)($values['im_realtime_provider'] ?? '')));
            if (in_array($configuredProvider, ['self', 'hybrid', 'goeasy'], true)) {
                $provider = $configuredProvider;
            }
            $epoch = max(0, (int)($values['im_realtime_provider_epoch'] ?? 0));
        } catch (\Throwable $e) {
        }
        if ($provider === '' || $epoch <= 0) {
            try {
                $rows = Db::table('config')
                    ->whereIn('name', ['im_realtime_provider', 'im_realtime_provider_epoch'])
                    ->pluck('value', 'name')
                    ->toArray();
                $dbProvider = strtolower(trim((string)($rows['im_realtime_provider'] ?? '')));
                if ($provider === '' && in_array($dbProvider, ['self', 'hybrid', 'goeasy'], true)) {
                    $provider = $dbProvider;
                }
                if ($epoch <= 0) {
                    $epoch = max(0, (int)($rows['im_realtime_provider_epoch'] ?? 0));
                }
            } catch (\Throwable $e) {
            }
        }
        if ($provider === '') {
            $provider = strtolower(trim((string)env('IM_REALTIME_PROVIDER', env('IM_PROVIDER', 'goeasy'))));
            $provider = in_array($provider, ['self', 'hybrid', 'goeasy'], true) ? $provider : 'goeasy';
        }
        return [$provider, max(1, $epoch ?: (int)env('IM_REALTIME_PROVIDER_EPOCH', 1))];
    }

    public function maintain(): array
    {
        $retentionDays = max(1, min((int)env('CHAT_DELIVERY_LOG_RETENTION_DAYS', 30), 365));
        $key = (string)env('redis_prefix', '') . 'chat:delivery_log_maintenance_lock';
        $redactionCursorKey = (string)env('redis_prefix', '') . 'chat:delivery_log_redaction_cursor';
        try {
            if (!$this->redis->set($key, '1', ['NX', 'EX' => 3600])) {
                return ['pruned' => 0, 'redacted' => 0];
            }
        } catch (\Throwable $e) {
            return ['pruned' => 0, 'redacted' => 0];
        }

        try {
            $expiredIds = Db::table('chat_delivery_log')
                ->where('createtime', '<', time() - ($retentionDays * 86400))
                ->orderBy('createtime')
                ->orderBy('id')
                ->limit(5000)
                ->pluck('id')
                ->toArray();
            $pruned = $expiredIds
                ? (int)Db::table('chat_delivery_log')->whereIn('id', array_map('intval', $expiredIds))->delete()
                : 0;

            $redactionCursor = max(0, (int)$this->redis->get($redactionCursorKey));
            $legacyScanRows = Db::table('chat_delivery_log')
                ->where('id', '>', $redactionCursor)
                ->orderBy('id')
                ->limit(5000)
                ->get(['id', 'request_payload', 'response_payload'])
                ->toArray();
            $legacyIds = [];
            foreach ($legacyScanRows as $row) {
                $requestPayload = (string)($row->request_payload ?? '');
                $responsePayload = (string)($row->response_payload ?? '');
                if (strpos($requestPayload, '"log_schema":"v2"') === false
                    || strpos($responsePayload, '"log_schema":"v2"') === false) {
                    $legacyIds[] = (int)($row->id ?? 0);
                }
            }
            $redacted = $legacyIds
                ? (int)Db::table('chat_delivery_log')->whereIn('id', array_map('intval', $legacyIds))->update([
                    'error_message' => '',
                    'request_payload' => '{"log_schema":"v2","legacy_redacted":true}',
                    'response_payload' => '{"log_schema":"v2","legacy_redacted":true}',
                    'updatetime' => time(),
                ])
                : 0;
            $nextCursor = count($legacyScanRows) < 5000
                ? 0
                : (int)($legacyScanRows[count($legacyScanRows) - 1]->id ?? 0);
            $this->redis->set($redactionCursorKey, (string)$nextCursor);
            return ['pruned' => $pruned, 'redacted' => $redacted];
        } catch (\Throwable $e) {
            return ['pruned' => 0, 'redacted' => 0];
        }
    }

    private function requestSummary(array $payload): array
    {
        $summary = ['log_schema' => 'v2'];
        foreach (self::REQUEST_KEYS as $key) {
            $value = $this->findFirst($payload, [$key]);
            if (is_bool($value) || is_int($value)) {
                $summary[$key] = $value;
            } elseif (is_string($value) && $value !== '') {
                $summary[$key] = $this->safeIdentifier($value, 120);
            }
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $summary['original_bytes'] = is_string($encoded) ? strlen($encoded) : 0;
        return $summary;
    }

    private function responseSummary(array $payload): array
    {
        $summary = ['log_schema' => 'v2'];
        $sent = $this->findFirst($payload, ['sent']);
        if ($sent !== null) {
            $summary['sent'] = (bool)$sent;
        }
        foreach (['reason', 'request_id', 'status', 'code'] as $key) {
            $value = $this->findFirst($payload, [$key]);
            if (is_int($value)) {
                $summary[$key] = $value;
            } elseif (is_string($value) && $value !== '') {
                $summary[$key] = $this->safeIdentifier($value, 120);
            }
        }
        foreach (['retryable', 'deduplicated'] as $key) {
            $value = $this->findFirst($payload, [$key]);
            if ($value !== null) {
                $summary[$key] = (bool)$value;
            }
        }
        foreach (['success_count', 'failure_count', 'device_count', 'http_status'] as $key) {
            $value = $this->findFirst($payload, [$key]);
            if (is_numeric($value)) {
                $summary[$key] = (int)$value;
            }
        }
        $providerMessageId = $this->findFirst($payload, ['messageId', 'message_id']);
        if (is_string($providerMessageId) && $providerMessageId !== '') {
            $summary['provider_message_id'] = $this->safeIdentifier($providerMessageId, 120);
        }
        return $summary;
    }

    private function findFirst(array $payload, array $keys)
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload) && !is_array($payload[$key]) && !is_object($payload[$key])) {
                return $payload[$key];
            }
        }
        foreach ($payload as $value) {
            if (is_array($value)) {
                $found = $this->findFirst($value, $keys);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    private function safeIdentifier(string $value, int $maxLength): string
    {
        $value = preg_replace('/[^A-Za-z0-9_.:-]/', '_', trim($value));
        return mb_substr((string)$value, 0, $maxLength, 'UTF-8');
    }

    private function encode(array $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($encoded) ? $encoded : '{}';
    }
}
