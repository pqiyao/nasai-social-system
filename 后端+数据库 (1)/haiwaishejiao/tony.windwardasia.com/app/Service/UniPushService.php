<?php

declare(strict_types=1);

namespace App\Service;

use App\Model\User;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Redis\Redis;

class UniPushService
{
    private const TITLE_MAX_LENGTH = 20;
    private const CONTENT_MAX_LENGTH = 50;
    private const PAYLOAD_MAX_BYTES = 800;

    #[Inject]
    private Redis $redis;

    private function getRedisPrefix(): string
    {
        return env('redis_prefix', '');
    }

    private function limitText(string $text, int $maxLength): string
    {
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text, 'UTF-8') <= $maxLength) {
            return $text;
        }
        return mb_substr($text, 0, max($maxLength - 3, 0), 'UTF-8') . '...';
    }

    public function bindDevice(int $userId, string $clientId, array $meta = []): array
    {
        $clientId = trim($clientId);
        if ($clientId === '' || in_array(strtolower($clientId), ['null', 'undefined'], true)) {
            throw new \InvalidArgumentException('invalid push client id');
        }

        $now = time();
        $platform = strtolower(trim((string)($meta['platform'] ?? 'unknown')));
        $platform = in_array($platform, ['ios', 'android'], true) ? $platform : 'unknown';
        $data = [
            'user_id' => $userId,
            'client_id' => $clientId,
            'platform' => $platform,
            'device_model' => $meta['device_model'] ?? '',
            'os_name' => $meta['os_name'] ?? '',
            'os_version' => $meta['os_version'] ?? '',
            'app_version' => $meta['app_version'] ?? '',
            'status' => 'normal',
            'updatetime' => $now,
        ];

        $exists = Db::table('user_push_device')->where('client_id', $clientId)->first();
        if ($exists) {
            Db::table('user_push_device')->where('client_id', $clientId)->update($data);
        } else {
            $data['createtime'] = $now;
            Db::table('user_push_device')->insert($data);
        }

        $redisSaved = true;
        try {
            $prefix = $this->getRedisPrefix();
            $oldOwner = (int)$this->redis->hGet($prefix . 'push_client_owner', $clientId);
            if ($oldOwner > 0 && $oldOwner !== $userId) {
                $this->redis->hDel($prefix . 'user_push_clients:' . $oldOwner, $clientId);
            }

            $this->redis->hSet($prefix . 'user_push_clients:' . $userId, $clientId, json_encode($data, JSON_UNESCAPED_UNICODE));
            $this->redis->hSet($prefix . 'push_client_owner', $clientId, (string)$userId);
        } catch (\Throwable $e) {
            $redisSaved = false;
        }

        return [
            'client_id' => $clientId,
            'db_saved' => true,
            'redis_saved' => $redisSaved,
        ];
    }

    public function updateDeviceAppState(int $userId, string $clientId, string $state): bool
    {
        $clientId = $this->normalizeClientId($clientId);
        if ($userId <= 0 || $clientId === '' || !in_array($state, ['foreground', 'background'], true)) {
            return false;
        }

        $owned = Db::table('user_push_device')
            ->where('user_id', $userId)
            ->where('client_id', $clientId)
            ->where('status', 'normal')
            ->exists();
        if (!$owned) {
            return false;
        }

        $ttl = $state === 'foreground' ? 180 : 86400;
        $this->redis->setex($this->deviceStateKey($userId, $clientId), $ttl, $state);
        return true;
    }

    public function unbindDevice(int $userId, string $clientId): array
    {
        $clientId = $this->normalizeClientId($clientId);
        if ($userId <= 0 || $clientId === '') {
            throw new \InvalidArgumentException('invalid push client id');
        }

        Db::table('user_push_device')
            ->where('user_id', $userId)
            ->where('client_id', $clientId)
            ->update(['status' => 'disabled', 'updatetime' => time()]);

        $redisSaved = true;
        try {
            $prefix = $this->getRedisPrefix();
            $this->redis->hDel($prefix . 'user_push_clients:' . $userId, $clientId);
            if ((int)$this->redis->hGet($prefix . 'push_client_owner', $clientId) === $userId) {
                $this->redis->hDel($prefix . 'push_client_owner', $clientId);
            }
            $this->redis->del($this->deviceStateKey($userId, $clientId));
        } catch (\Throwable $e) {
            $redisSaved = false;
        }

        return [
            'client_id' => $clientId,
            'db_saved' => true,
            'redis_saved' => $redisSaved,
        ];
    }

    public function disableUserDevices(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        $clientIds = Db::table('user_push_device')
            ->where('user_id', $userId)
            ->where('status', 'normal')
            ->pluck('client_id')
            ->toArray();
        $normalized = array_values(array_filter(array_map(
            [$this, 'normalizeClientId'],
            array_map('strval', $clientIds)
        )));

        $updated = Db::table('user_push_device')
            ->where('user_id', $userId)
            ->where('status', 'normal')
            ->update(['status' => 'disabled', 'updatetime' => time()]);

        $this->removeRedisClients($userId, $normalized);
        return (int)$updated;
    }

    public function sendChatNotification(
        int $fromUserId,
        int $toUserId,
        string $content,
        string $messageType = 'text',
        array $meta = []
    ): array
    {
        if ($fromUserId === $toUserId) {
            return ['sent' => false, 'reason' => 'self'];
        }

        $clientIds = $this->getClientIds($toUserId);
        if (!$clientIds) {
            return ['sent' => false, 'reason' => 'no_client'];
        }

        $forceNotification = !empty($meta['force_notification']);
        if ($forceNotification) {
            $clientIds = $this->notificationClientIds($toUserId, $clientIds);
            if (!$clientIds) {
                return ['sent' => false, 'reason' => 'recipient_foreground'];
            }
        }

        $sender = User::query()
            ->where('id', $fromUserId)
            ->select('id', 'nickname', 'avatar')
            ->first();
        if (!$sender) {
            return ['sent' => false, 'reason' => 'sender_empty'];
        }

        $title = $this->limitText((string)($sender->nickname ?: 'New message'), self::TITLE_MAX_LENGTH);
        $body = $this->formatMessageContent($content, $messageType);
        $messageId = (int)($meta['message_id'] ?? 0);
        $clientMessageId = trim((string)($meta['client_msg_id'] ?? ''));
        $payload = [
            'scene' => 'chat',
            'from_id' => $fromUserId,
            'sender_id' => $fromUserId,
            'to_id' => $toUserId,
            'chat_user_id' => $fromUserId,
            'message_type' => $messageType,
            'message_id' => $messageId,
            'client_msg_id' => $clientMessageId,
            'title' => $title,
            'content' => $body,
            'url' => '/pages/chatNew/chatpage?id=' . $fromUserId,
        ];
        $payload = $this->fitPayload($payload);

        return $this->callGateway([
            'push_clientid' => array_values($clientIds),
            'title' => $title,
            'content' => $body,
            'payload' => $payload,
            'force_notification' => $forceNotification,
            'badge' => '+1',
            'request_id' => $this->requestId($fromUserId, $toUserId, $messageId, $clientMessageId),
            'group_name' => 'chat_message',
        ]);
    }

    private function getClientIds(int $userId): array
    {
        $rows = Db::table('user_push_device')
            ->where('user_id', $userId)
            ->where('status', 'normal')
            ->pluck('client_id')
            ->toArray();
        $clientIds = array_filter(array_map(
            [$this, 'normalizeClientId'],
            array_map('strval', $rows)
        ));

        return array_values(array_unique(array_filter($clientIds)));
    }

    private function notificationClientIds(int $userId, array $clientIds): array
    {
        try {
            $deviceStates = [];
            $hasDeviceState = false;
            foreach ($clientIds as $clientId) {
                $deviceState = (string)$this->redis->get($this->deviceStateKey($userId, $clientId));
                $deviceStates[$clientId] = $deviceState;
                $hasDeviceState = $hasDeviceState || $deviceState !== '';
            }
            $legacyState = (string)$this->redis->get($this->getRedisPrefix() . 'push_app_state:' . $userId);
        } catch (\Throwable $e) {
            return array_values($clientIds);
        }

        return array_values(array_filter($clientIds, function (string $clientId) use ($deviceStates, $hasDeviceState, $legacyState): bool {
            $state = $hasDeviceState ? ($deviceStates[$clientId] ?? '') : $legacyState;
            return $state !== 'foreground';
        }));
    }

    private function deviceStateKey(int $userId, string $clientId): string
    {
        return $this->getRedisPrefix() . 'push_device_state:' . $userId . ':' . hash('sha256', $clientId);
    }

    public function gatewayStatus(): array
    {
        return $this->callGateway([
            'action' => 'health',
            'request_id' => 'health_' . substr(hash('sha256', (string)time()), 0, 24),
        ]);
    }

    public function isRetryableFailure(array $result): bool
    {
        return in_array((string)($result['reason'] ?? ''), [
            'gateway_exception',
            'gateway_network_error',
            'gateway_http_error',
            'gateway_failed',
            'invalid_gateway_response',
        ], true);
    }

    private function normalizeClientId(string $clientId): string
    {
        $clientId = trim($clientId);
        if ($clientId === '' || in_array(strtolower($clientId), ['null', 'undefined'], true)) {
            return '';
        }
        return $clientId;
    }

    private function formatMessageContent(string $content, string $messageType): string
    {
        $map = [
            'image' => '[Image]',
            'video' => '[Video]',
            'gift' => '[Gift]',
            'liwu' => '[Gift]',
            'tips' => '[Notice]',
        ];
        $text = $map[$messageType] ?? $content;
        return $this->limitText($text ?: 'New message', self::CONTENT_MAX_LENGTH);
    }

    private function fitPayload(array $payload): array
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($encoded) && strlen($encoded) < self::PAYLOAD_MAX_BYTES) {
            return $payload;
        }

        unset($payload['content'], $payload['title'], $payload['url']);
        return $payload;
    }

    private function requestId(
        int $fromUserId,
        int $toUserId,
        int $messageId,
        string $clientMessageId
    ): string {
        return substr(hash('sha256', implode(':', [
            'chat',
            $fromUserId,
            $toUserId,
            $messageId,
            $clientMessageId,
        ])), 0, 32);
    }

    private function callGateway(array $payload): array
    {
        $url = trim((string)env('UNIPUSH_WEBHOOK_URL', ''));
        $secret = trim((string)env('UNIPUSH_WEBHOOK_SECRET', ''));
        if ($url === '' || $secret === '') {
            return [
                'sent' => false,
                'reason' => 'unipush_not_configured',
            ];
        }
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return ['sent' => false, 'reason' => 'unipush_url_invalid'];
        }
        if (strtolower((string)env('APP_ENV', 'dev')) === 'prod' && stripos($url, 'https://') !== 0) {
            return ['sent' => false, 'reason' => 'unipush_https_required'];
        }
        if (strlen($secret) < 16) {
            return ['sent' => false, 'reason' => 'unipush_secret_too_short'];
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) {
            return ['sent' => false, 'reason' => 'payload_encode_failed'];
        }
        $timestamp = (string)time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

        $connectTimeoutMs = max(300, (int)env('UNIPUSH_CONNECT_TIMEOUT_MS', 1200));
        $timeoutMs = max($connectTimeoutMs, (int)env('UNIPUSH_TIMEOUT_MS', 3000));
        $verifySsl = strtolower((string)env('HTTP_VERIFY_SSL', 'true')) !== 'false';
        if (!function_exists('curl_init')) {
            return ['sent' => false, 'reason' => 'curl_extension_missing'];
        }
        $curl = curl_init();
        if ($curl === false) {
            return ['sent' => false, 'reason' => 'curl_init_failed'];
        }

        try {
            curl_setopt_array($curl, [
                CURLOPT_URL => $url,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER => false,
                CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
                CURLOPT_TIMEOUT_MS => $timeoutMs,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_SSL_VERIFYPEER => $verifySsl,
                CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'X-Push-Timestamp: ' . $timestamp,
                    'X-Push-Signature: ' . $signature,
                ],
            ]);
            $response = curl_exec($curl);
            $curlError = curl_error($curl);
            $curlCode = curl_errno($curl);
            $httpStatus = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        } catch (\Throwable $e) {
            curl_close($curl);
            return [
                'sent' => false,
                'reason' => 'gateway_exception',
                'error' => $e->getMessage(),
            ];
        }
        curl_close($curl);

        if ($response === false || $curlCode !== 0) {
            return [
                'sent' => false,
                'reason' => 'gateway_network_error',
                'error' => $curlError,
                'curl_code' => $curlCode,
            ];
        }
        if ($httpStatus < 200 || $httpStatus >= 300) {
            $permanent = $httpStatus >= 400
                && $httpStatus < 500
                && !in_array($httpStatus, [408, 429], true);
            return [
                'sent' => false,
                'reason' => $permanent ? 'gateway_permanent_error' : 'gateway_http_error',
                'http_status' => $httpStatus,
                'gateway' => (string)$response,
            ];
        }

        $decoded = json_decode((string)$response, true);
        if (is_array($decoded) && is_string($decoded['body'] ?? null)) {
            $wrappedBody = json_decode($decoded['body'], true);
            if (is_array($wrappedBody)) {
                $decoded = $wrappedBody;
            }
        }
        $gateway = is_array($decoded) && is_array($decoded['result'] ?? null)
            ? $decoded['result']
            : $decoded;
        $sent = is_array($gateway)
            && (($gateway['success'] ?? null) === true
                || (array_key_exists('code', $gateway) && (int)$gateway['code'] === 0)
                || (array_key_exists('errCode', $gateway) && (int)$gateway['errCode'] === 0));
        $gatewayCode = is_array($gateway)
            ? (int)($gateway['code'] ?? $gateway['errCode'] ?? 0)
            : 0;
        $permanent = !$sent && $gatewayCode >= 400 && $gatewayCode < 500;
        $removedInvalidClients = $this->disableInvalidClientIds(
            is_array($gateway) ? $gateway : [],
            array_map('strval', (array)($payload['push_clientid'] ?? []))
        );

        return [
            'sent' => $sent,
            'reason' => $sent
                ? ''
                : (is_array($gateway)
                    ? ($permanent ? 'gateway_permanent_error' : 'gateway_failed')
                    : 'invalid_gateway_response'),
            'http_status' => $httpStatus,
            'gateway' => $gateway ?: $response,
            'invalid_client_count' => $removedInvalidClients,
        ];
    }

    private function disableInvalidClientIds(array $gateway, array $requestedClientIds): int
    {
        $values = $gateway['invalid_clientids']
            ?? $gateway['invalid_client_ids']
            ?? ($gateway['data']['invalid_clientids'] ?? null)
            ?? ($gateway['data']['invalid_client_ids'] ?? null)
            ?? [];
        if (is_string($values)) {
            $values = preg_split('/[\s,]+/', $values) ?: [];
        }
        if (!is_array($values)) {
            return 0;
        }

        $requested = array_values(array_filter(array_map([$this, 'normalizeClientId'], $requestedClientIds)));
        $invalid = array_values(array_intersect(
            array_values(array_filter(array_map([$this, 'normalizeClientId'], array_map('strval', $values)))),
            $requested
        ));
        if (!$invalid) {
            return 0;
        }

        $updated = Db::table('user_push_device')
            ->whereIn('client_id', $invalid)
            ->update(['status' => 'invalid', 'updatetime' => time()]);
        foreach ($invalid as $clientId) {
            try {
                $prefix = $this->getRedisPrefix();
                $owner = (int)$this->redis->hGet($prefix . 'push_client_owner', $clientId);
                if ($owner > 0) {
                    $this->redis->hDel($prefix . 'user_push_clients:' . $owner, $clientId);
                    $this->redis->del($this->deviceStateKey($owner, $clientId));
                }
                $this->redis->hDel($prefix . 'push_client_owner', $clientId);
            } catch (\Throwable $e) {
            }
        }
        return (int)$updated;
    }

    private function removeRedisClients(int $userId, array $clientIds): void
    {
        try {
            $prefix = $this->getRedisPrefix();
            foreach ($clientIds as $clientId) {
                $this->redis->hDel($prefix . 'user_push_clients:' . $userId, $clientId);
                if ((int)$this->redis->hGet($prefix . 'push_client_owner', $clientId) === $userId) {
                    $this->redis->hDel($prefix . 'push_client_owner', $clientId);
                }
                $this->redis->del($this->deviceStateKey($userId, $clientId));
            }
        } catch (\Throwable $e) {
        }
    }
}
