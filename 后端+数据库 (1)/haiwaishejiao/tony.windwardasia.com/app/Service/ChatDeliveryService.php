<?php

declare(strict_types=1);

namespace App\Service;

use App\Job\ChatGoEasyDeliveryJob;
use App\Job\ChatUniPushDeliveryJob;
use Hyperf\Context\ApplicationContext;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\AsyncQueue\Driver\DriverFactory;
use Hyperf\Redis\Redis;
use Hyperf\Server\ServerFactory;
use Hyperf\Server\ServerManager;
use Psr\Log\LoggerInterface;
use Swoole\WebSocket\Server as SwooleWebSocketServer;

class ChatDeliveryService
{
    #[Inject]
    private Redis $redis;

    #[Inject]
    private UniPushService $uniPushService;

    #[Inject]
    private DriverFactory $queueDriverFactory;

    #[Inject]
    private GoEasyImService $goEasyImService;

    #[Inject]
    private ChatOutboxService $chatOutboxService;

    #[Inject]
    private ChatDeliveryLogService $deliveryLogService;

    #[Inject]
    private RealtimeNodeService $realtimeNodes;

    #[Inject]
    private LoggerInterface $logger;

    private int $lastRelayErrorLogAt = 0;

    public function bindConnection(int $userId, int $fd): void
    {
        if ($userId <= 0 || $fd <= 0) {
            return;
        }

        $nodeId = $this->realtimeNodes->nodeId();
        $connection = $this->realtimeNodes->connectionRef($fd);
        $fdKey = $this->realtimeNodes->fdKey($nodeId, $fd);
        $oldUserId = (int)$this->redis->get($fdKey);
        if ($oldUserId > 0 && $oldUserId !== $userId) {
            $this->redis->sRem($this->realtimeNodes->userConnectionsKey($oldUserId), $connection);
        }

        $this->redis->set($fdKey, (string)$userId, 120);
        $connectionsKey = $this->realtimeNodes->userConnectionsKey($userId);
        $this->redis->sAdd($connectionsKey, $connection);
        $this->redis->expire($connectionsKey, 180);
    }

    public function unbindConnection(int $fd): void
    {
        if ($fd <= 0) {
            return;
        }

        $nodeId = $this->realtimeNodes->nodeId();
        $fdKey = $this->realtimeNodes->fdKey($nodeId, $fd);
        $connection = $this->realtimeNodes->connectionRef($fd);
        $userId = (int)$this->redis->get($fdKey);
        if ($userId > 0) {
            $this->redis->sRem($this->realtimeNodes->userConnectionsKey($userId), $connection);
        }
        $this->redis->del($fdKey);
    }

    public function userIdByFd(int $fd): int
    {
        if ($fd <= 0) {
            return 0;
        }

        return (int)$this->redis->get(
            $this->realtimeNodes->fdKey($this->realtimeNodes->nodeId(), $fd)
        );
    }

    public function isUserOnline(int $userId, ?SwooleWebSocketServer $server = null): bool
    {
        $server = $server ?? $this->server();
        return count($this->activeConnections($userId, $server)) > 0;
    }

    public function deliverMessage(array $message): array
    {
        $outboxId = (int)($message['outbox_id'] ?? 0);
        if ($outboxId > 0) {
            $queued = $this->chatOutboxService->queueById($outboxId);
            return [
                'channel' => $queued ? 'outbox' : 'none',
                'provider' => $this->realtimeProvider(),
                'queued' => $queued,
                'sent' => false,
            ];
        }

        // Messages created before the outbox migration still use the legacy
        // direct path. New messages always carry outbox_id.
        return $this->deliverOutboxMessage($message);
    }

    public function queueOutbox(int $outboxId): bool
    {
        return $this->chatOutboxService->queueById($outboxId);
    }

    public function deliverOutboxEvent(string $eventType, array $payload, int $outboxAttempt = 1): array
    {
        $outboxAttempt = max(1, $outboxAttempt);
        if ($eventType === 'recall') {
            return $this->deliverOutboxRecall($payload, $outboxAttempt);
        }
        if ($eventType === 'read') {
            return $this->deliverOutboxRead($payload, $outboxAttempt);
        }
        if ($eventType !== 'message') {
            throw new \RuntimeException('unsupported chat outbox event: ' . $eventType);
        }
        return $this->deliverOutboxMessage($payload, $outboxAttempt);
    }

    public function deliverOutboxMessage(array $message, int $outboxAttempt = 1): array
    {
        $toId = (int)($message['to_id'] ?? $message['receiverId'] ?? 0);
        $fromId = (int)($message['from_id'] ?? $message['senderId'] ?? 0);
        $messageId = (int)($message['message_id'] ?? $message['id'] ?? 0);
        $payload = [
            'type' => 'private_message_received',
            'data' => $message,
        ];

        [$provider, $providerEpoch] = $this->realtimeProviderSnapshot();
        $outboxAttempt = max(1, $outboxAttempt);
        $websocketSent = false;
        $selfRecipientOnline = false;
        $goEasySent = false;
        $goEasyResult = ['sent' => false, 'reason' => 'not_selected'];

        if ($this->shouldDeliverSelf($provider, $outboxAttempt)) {
            $selfRecipientOnline = $this->isUserOnline($toId);
            if ($selfRecipientOnline) {
                $websocketSent = $this->pushToUser($toId, $payload);
            }
            $this->writeDeliveryLog(
                $messageId,
                $fromId,
                $toId,
                'websocket',
                'message',
                $websocketSent ? 'success' : ($selfRecipientOnline ? 'failed' : 'deferred'),
                $payload,
                [
                    'sent' => $websocketSent,
                    'provider' => $provider,
                    'recipient_online' => $selfRecipientOnline,
                    'reason' => $selfRecipientOnline ? '' : 'offline_history_sync',
                ],
                $provider,
                $providerEpoch
            );
        }

        if (in_array($provider, ['goeasy', 'hybrid'], true)) {
            try {
                $goEasyResult = $this->goEasyImService->sendPrivateMessage($message);
                $goEasySent = !empty($goEasyResult['sent']);
            } catch (\Throwable $e) {
                $goEasyResult = ['sent' => false, 'reason' => 'goeasy_exception', 'error' => $e->getMessage()];
            }
            $this->writeDeliveryLog(
                $messageId,
                $fromId,
                $toId,
                'goeasy',
                'message',
                $goEasySent ? 'accepted' : 'failed',
                $payload,
                $goEasyResult,
                $provider,
                $providerEpoch
            );
        }

        // uniPush is an auxiliary notification channel. It must never make a
        // message outbox look delivered when the configured realtime channel
        // has not accepted it.
        $realtimeAccepted = $this->realtimeAccepted($provider, $websocketSent, $goEasySent, $selfRecipientOnline);
        $forceNotification = $this->shouldForceNotification($toId, $message);

        $pushResult = [
            'sent' => false,
            'reason' => $realtimeAccepted ? 'not_configured_or_no_device' : 'realtime_not_accepted',
        ];
        if ($realtimeAccepted && empty($message['suppress_unipush'])) {
            try {
                $pushResult = $this->uniPushService->sendChatNotification(
                    $fromId,
                    $toId,
                    (string)($message['content'] ?? ''),
                    (string)($message['message_type'] ?? $message['type'] ?? 'text'),
                    [
                        'message_id' => $messageId,
                        'client_msg_id' => (string)($message['client_msg_id'] ?? $message['clientMsgId'] ?? ''),
                        'force_notification' => $forceNotification,
                    ]
                );
            } catch (\Throwable $e) {
                $pushResult = [
                    'sent' => false,
                    'reason' => 'push_exception',
                    'error' => $e->getMessage(),
                ];
            }
        } elseif (!empty($message['suppress_unipush'])) {
            $pushResult['reason'] = 'suppressed_outbox_replay';
        }
        $this->writeDeliveryLog(
            $messageId,
            $fromId,
            $toId,
            'unipush',
            'message',
            !empty($message['suppress_unipush']) ? 'skipped' : (!empty($pushResult['sent']) ? 'accepted' : 'failed'),
            $payload,
            $pushResult,
            $provider,
            $providerEpoch
        );

        return [
            'channel' => $this->channelName($websocketSent, $goEasySent, !empty($pushResult['sent'])),
            'accepted' => $realtimeAccepted,
            'sent' => $websocketSent || $goEasySent,
            'provider' => $provider,
            'websocket_sent' => $websocketSent,
            'self_recipient_online' => $selfRecipientOnline,
            'offline_sync' => $provider === 'self' && !$selfRecipientOnline,
            'goeasy_sent' => $goEasySent,
            'unipush_sent' => !empty($pushResult['sent']),
            'goeasy_result' => $goEasyResult,
            'unipush_result' => $pushResult,
            'reason' => $realtimeAccepted ? '' : $this->realtimeFailureReason($provider, $goEasyResult),
        ];
    }

    private function realtimeAccepted(string $provider, bool $websocketSent, bool $goEasySent, bool $selfRecipientOnline): bool
    {
        if ($provider === 'goeasy') {
            return $goEasySent;
        }
        if ($provider === 'self') {
            // Offline self-IM users recover from MySQL history on reconnect;
            // there is no live socket to retry indefinitely in that case.
            return !$selfRecipientOnline || $websocketSent;
        }
        // Hybrid is the GoEasy promotion observation stage. Self delivery is
        // only a parallel mirror and must not hide a failed GoEasy attempt.
        return $goEasySent;
    }

    private function shouldDeliverSelf(string $provider, int $outboxAttempt): bool
    {
        return $provider === 'self' || ($provider === 'hybrid' && $outboxAttempt <= 1);
    }

    private function realtimeFailureReason(string $provider, array $goEasyResult): string
    {
        if ($provider === 'goeasy') {
            return (string)($goEasyResult['reason'] ?? 'goeasy_delivery_not_accepted');
        }
        if ($provider === 'self') {
            return 'websocket_delivery_not_accepted';
        }
        return (string)($goEasyResult['reason'] ?? 'goeasy_delivery_not_accepted');
    }

    private function shouldForceNotification(int $toId, array $message): bool
    {
        if (array_key_exists('force_notification', $message)) {
            return (bool)$message['force_notification'];
        }

        // UniPushService filters foreground devices by CID. Remaining devices
        // are background or unknown and must receive a system notification.
        return true;
    }

    public function deliverRecall(array $message): bool
    {
        $toId = (int)($message['to_id'] ?? $message['receiverId'] ?? 0);
        $fromId = (int)($message['from_id'] ?? $message['senderId'] ?? 0);
        $messageId = (int)($message['message_id'] ?? $message['id'] ?? 0);
        $payload = [
            'type' => 'message_recalled',
            'data' => [$message],
        ];
        [$provider, $providerEpoch] = $this->realtimeProviderSnapshot();
        $websocketSent = false;
        $goEasySent = false;
        if (in_array($provider, ['self', 'hybrid'], true)) {
            $websocketSent = $this->pushToUser($toId, $payload);
            $this->writeDeliveryLog($messageId, $fromId, $toId, 'websocket', 'recall', $websocketSent ? 'success' : 'failed', $payload, ['sent' => $websocketSent, 'provider' => $provider], $provider, $providerEpoch);
        }
        if (in_array($provider, ['goeasy', 'hybrid'], true)) {
            $goEasySent = $this->queueGoEasyDelivery($message, 'recall', $payload, $provider, $providerEpoch);
        }
        return $websocketSent || $goEasySent;
    }

    private function deliverOutboxRecall(array $message, int $outboxAttempt): array
    {
        $toId = (int)($message['to_id'] ?? $message['receiverId'] ?? 0);
        $fromId = (int)($message['from_id'] ?? $message['senderId'] ?? 0);
        $messageId = (int)($message['message_id'] ?? $message['id'] ?? 0);
        $payload = ['type' => 'message_recalled', 'data' => [$message]];
        return $this->deliverStateEvent(
            'recall',
            $messageId,
            $fromId,
            $toId,
            $payload,
            fn() => $this->goEasyImService->sendRecall($message),
            $outboxAttempt
        );
    }

    public function deliverRead(int $readerId, int $peerId, array $data): bool
    {
        $payload = [
            'type' => 'messages_read',
            'data' => [
                'reader_id' => $readerId,
                'peer_id' => $peerId,
                'conversation' => $data,
            ],
        ];
        [$provider, $providerEpoch] = $this->realtimeProviderSnapshot();
        $websocketSent = false;
        $goEasySent = false;
        if (in_array($provider, ['self', 'hybrid'], true)) {
            $websocketSent = $this->pushToUser($peerId, $payload);
        }
        if (in_array($provider, ['goeasy', 'hybrid'], true)) {
            $goEasySent = $this->queueGoEasyRead($readerId, $peerId, $payload['data'], $provider, $providerEpoch);
        }
        return $websocketSent || $goEasySent;
    }

    private function deliverOutboxRead(array $data, int $outboxAttempt): array
    {
        $readerId = (int)($data['reader_id'] ?? 0);
        $peerId = (int)($data['peer_id'] ?? 0);
        $messageId = (int)($data['read_up_to_id'] ?? 0);
        $payload = [
            'type' => 'messages_read',
            'data' => [
                'reader_id' => $readerId,
                'peer_id' => $peerId,
                'conversation' => $data,
            ],
        ];
        return $this->deliverStateEvent(
            'read',
            $messageId,
            $readerId,
            $peerId,
            $payload,
            fn() => $this->goEasyImService->sendRead($readerId, $peerId, $data),
            $outboxAttempt
        );
    }

    private function deliverStateEvent(
        string $eventType,
        int $messageId,
        int $fromId,
        int $toId,
        array $payload,
        callable $goEasyDelivery,
        int $outboxAttempt = 1
    ): array {
        if ($fromId <= 0 || $toId <= 0) {
            throw new \RuntimeException('chat state event users invalid');
        }

        [$provider, $providerEpoch] = $this->realtimeProviderSnapshot();
        $websocketSent = false;
        $selfRecipientOnline = false;
        $goEasySent = false;
        $goEasyResult = ['sent' => false, 'reason' => 'not_selected'];

        if ($this->shouldDeliverSelf($provider, $outboxAttempt)) {
            $selfRecipientOnline = $this->isUserOnline($toId);
            if ($selfRecipientOnline) {
                $websocketSent = $this->pushToUser($toId, $payload);
            }
            $this->writeDeliveryLog(
                $messageId,
                $fromId,
                $toId,
                'websocket',
                $eventType,
                $websocketSent ? 'success' : ($selfRecipientOnline ? 'failed' : 'deferred'),
                $payload,
                [
                    'sent' => $websocketSent,
                    'provider' => $provider,
                    'recipient_online' => $selfRecipientOnline,
                    'reason' => $selfRecipientOnline ? '' : 'offline_mysql_sync',
                ],
                $provider,
                $providerEpoch
            );
        }

        if (in_array($provider, ['goeasy', 'hybrid'], true)) {
            try {
                $goEasyResult = $goEasyDelivery();
                $goEasySent = !empty($goEasyResult['sent']);
            } catch (\Throwable $e) {
                $goEasyResult = ['sent' => false, 'reason' => 'goeasy_exception', 'error' => $e->getMessage()];
            }
            $this->writeDeliveryLog(
                $messageId,
                $fromId,
                $toId,
                'goeasy',
                $eventType,
                $goEasySent ? 'accepted' : 'failed',
                $payload,
                $goEasyResult,
                $provider,
                $providerEpoch
            );
        }

        $accepted = $this->realtimeAccepted($provider, $websocketSent, $goEasySent, $selfRecipientOnline);
        return [
            'accepted' => $accepted,
            'sent' => $websocketSent || $goEasySent,
            'provider' => $provider,
            'event_type' => $eventType,
            'websocket_sent' => $websocketSent,
            'self_recipient_online' => $selfRecipientOnline,
            'offline_sync' => $provider === 'self' && !$selfRecipientOnline,
            'goeasy_sent' => $goEasySent,
            'goeasy_result' => $goEasyResult,
            'reason' => $accepted ? '' : $this->realtimeFailureReason($provider, $goEasyResult),
        ];
    }

    private function realtimeProvider(): string
    {
        return $this->realtimeProviderSnapshot()[0];
    }

    private function realtimeProviderSnapshot(): array
    {
        $provider = '';
        $epoch = 0;
        try {
            $values = $this->redis->hMGet($this->redisPrefix() . 'global_config', ['im_realtime_provider', 'im_realtime_provider_epoch']);
            $provider = strtolower(trim((string)($values['im_realtime_provider'] ?? '')));
            $epoch = max(0, (int)($values['im_realtime_provider_epoch'] ?? 0));
        } catch (\Throwable $e) {
        }
        if (!in_array($provider, ['self', 'goeasy', 'hybrid'], true) || $epoch <= 0) {
            $provider = strtolower(trim($this->configValue('im_realtime_provider', (string)env('IM_REALTIME_PROVIDER', env('IM_PROVIDER', 'goeasy')))));
            $epoch = max(1, (int)$this->configValue('im_realtime_provider_epoch', (string)env('IM_REALTIME_PROVIDER_EPOCH', 1)));
        }
        return [in_array($provider, ['self', 'goeasy', 'hybrid'], true) ? $provider : 'goeasy', $epoch];
    }

    private function configValue(string $name, string $default = ''): string
    {
        try {
            $value = $this->redis->hGet($this->redisPrefix() . 'global_config', $name);
            if ($value !== false && $value !== null && $value !== '') {
                return (string)$value;
            }
        } catch (\Throwable $e) {
        }

        try {
            $dbValue = Db::table('config')->where('name', $name)->value('value');
            if ($dbValue !== null && $dbValue !== '') {
                return (string)$dbValue;
            }
        } catch (\Throwable $e) {
        }

        return $default;
    }

    private function channelName(bool $websocketSent, bool $goEasySent, bool $uniPushSent = false): string
    {
        $channels = [];
        if ($websocketSent) {
            $channels[] = 'websocket';
        }
        if ($goEasySent) {
            $channels[] = 'goeasy';
        }
        if ($uniPushSent) {
            $channels[] = 'unipush';
        }
        return $channels ? implode('+', $channels) : 'none';
    }

    private function queueGoEasyDelivery(array $message, string $eventType, array $payload, string $provider, int $providerEpoch): bool
    {
        if (!$this->goEasyConfigured()) {
            $this->writeDeliveryLog(
                (int)($message['message_id'] ?? $message['id'] ?? 0),
                (int)($message['from_id'] ?? $message['senderId'] ?? 0),
                (int)($message['to_id'] ?? $message['receiverId'] ?? 0),
                'goeasy',
                $eventType,
                'failed',
                $payload,
                [
                    'sent' => false,
                    'reason' => 'goeasy_not_configured',
                ],
                $provider,
                $providerEpoch
            );
            return false;
        }

        try {
            $this->queueDriverFactory->get('default')->push(new ChatGoEasyDeliveryJob([
                'message' => $message,
                'message_id' => (int)($message['message_id'] ?? $message['id'] ?? 0),
                'from_id' => (int)($message['from_id'] ?? $message['senderId'] ?? 0),
                'to_id' => (int)($message['to_id'] ?? $message['receiverId'] ?? 0),
                'event_type' => $eventType,
                'request_payload' => $payload,
                'provider' => $provider,
                'provider_epoch' => $providerEpoch,
            ]));
            return true;
        } catch (\Throwable $e) {
            $this->writeDeliveryLog(
                (int)($message['message_id'] ?? $message['id'] ?? 0),
                (int)($message['from_id'] ?? $message['senderId'] ?? 0),
                (int)($message['to_id'] ?? $message['receiverId'] ?? 0),
                'goeasy',
                $eventType,
                'failed',
                $payload,
                [
                    'sent' => false,
                    'reason' => 'queue_failed',
                    'error' => $e->getMessage(),
                ],
                $provider,
                $providerEpoch
            );
            return false;
        }
    }

    private function queueGoEasyRead(int $readerId, int $peerId, array $data, string $provider, int $providerEpoch): bool
    {
        if (!$this->goEasyConfigured()) {
            return false;
        }

        try {
            $this->queueDriverFactory->get('default')->push(new ChatGoEasyDeliveryJob([
                'event_type' => 'read',
                'reader_id' => $readerId,
                'peer_id' => $peerId,
                'data' => $data,
                'provider' => $provider,
                'provider_epoch' => $providerEpoch,
            ]));
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function queueUniPushRetry(array $message, bool $forceNotification): bool
    {
        try {
            $this->queueDriverFactory->get('default')->push(new ChatUniPushDeliveryJob([
                'message' => $message,
                'force_notification' => $forceNotification,
            ]));
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function shouldRetryUniPush(array $result): bool
    {
        return $this->uniPushService->isRetryableFailure($result);
    }

    private function goEasyConfigured(): bool
    {
        return trim($this->configValue('goeasy_rest_appkey', (string)env('GOEASY_REST_APPKEY', env('GOEASY_APPKEY', '')))) !== ''
            && trim($this->configValue('goeasy_user_secret', (string)env('GOEASY_USER_SECRET', ''))) !== '';
    }

    private function pushToUser(int $userId, array $payload): bool
    {
        $server = $this->server();
        if ($userId <= 0) {
            return false;
        }

        $sent = false;
        $remoteNodes = [];
        foreach ($this->activeConnections($userId, $server) as $connection) {
            [$nodeId, $fd] = $this->realtimeNodes->parseConnectionRef($connection);
            if ($nodeId !== $this->realtimeNodes->nodeId()) {
                $remoteNodes[$nodeId] = true;
                continue;
            }
            if ($server) {
                $sent = $this->pushToLocalFd($fd, $payload, $server) || $sent;
            }
        }

        foreach (array_keys($remoteNodes) as $nodeId) {
            $sent = $this->queueRemotePush($nodeId, $userId, $payload) || $sent;
        }

        return $sent;
    }

    public function pushToLocalUser(int $userId, array $payload, SwooleWebSocketServer $server): bool
    {
        $sent = false;
        foreach ($this->activeConnections($userId, $server) as $connection) {
            [$nodeId, $fd] = $this->realtimeNodes->parseConnectionRef($connection);
            if ($nodeId === $this->realtimeNodes->nodeId()) {
                $sent = $this->pushToLocalFd($fd, $payload, $server) || $sent;
            }
        }
        return $sent;
    }

    private function activeConnections(int $userId, ?SwooleWebSocketServer $server = null): array
    {
        if ($userId <= 0) {
            return [];
        }
        $localNode = $this->realtimeNodes->nodeId();
        $active = [];
        $key = $this->realtimeNodes->userConnectionsKey($userId);
        $rows = $this->redis->sMembers($key) ?: [];
        foreach (array_map('strval', $rows) as $connection) {
            [$nodeId, $fd] = $this->realtimeNodes->parseConnectionRef($connection);
            if ($nodeId === '' || $fd <= 0 || !$this->realtimeNodes->isAlive($nodeId)) {
                $this->redis->sRem($key, $connection);
                continue;
            }
            $fdKey = $this->realtimeNodes->fdKey($nodeId, $fd);
            if (!$this->redis->exists($fdKey)) {
                $this->redis->sRem($key, $connection);
                continue;
            }
            if ($nodeId === $localNode) {
                if (!$server) {
                    continue;
                }
                if (!$server->isEstablished($fd)) {
                    $this->unbindConnection($fd);
                    continue;
                }
            }
            $active[] = $connection;
        }
        return $active;
    }

    private function pushToLocalFd(int $fd, array $payload, SwooleWebSocketServer $server): bool
    {
        if (!$server->isEstablished($fd)) {
            $this->unbindConnection($fd);
            return false;
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return false;
        }
        $sent = (bool)$server->push($fd, $encoded);
        if (!$sent) {
            $this->unbindConnection($fd);
        }
        return $sent;
    }

    private function queueRemotePush(string $nodeId, int $userId, array $payload): bool
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || !$this->realtimeNodes->isAlive($nodeId)) {
            return false;
        }
        try {
            $id = $this->redis->xAdd($this->realtimeNodes->streamKey($nodeId), '*', [
                'user_id' => (string)$userId,
                'payload' => $encoded,
                'expires_at' => (string)(time() + 30),
            ]);
            if ($id !== false) {
                $this->redis->xTrim($this->realtimeNodes->streamKey($nodeId), 10000, true);
                return true;
            }
        } catch (\Throwable $e) {
            $this->logRelayError($nodeId, $userId, $e);
        }
        return false;
    }

    private function logRelayError(string $nodeId, int $userId, \Throwable $e): void
    {
        $now = time();
        if ($now - $this->lastRelayErrorLogAt < 10) {
            return;
        }
        $this->lastRelayErrorLogAt = $now;
        $this->logger->error('Chat WebSocket remote relay enqueue failed', [
            'node_id' => $nodeId,
            'user_id' => $userId,
            'error' => $e->getMessage(),
        ]);
    }

    private function server(): ?SwooleWebSocketServer
    {
        try {
            $container = ApplicationContext::getContainer();
            if ($container->has(ServerFactory::class)) {
                $server = $container->get(ServerFactory::class)->getServer()->getServer();
                if ($server instanceof SwooleWebSocketServer) {
                    return $server;
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            $managed = ServerManager::get('http');
            $server = is_array($managed) ? ($managed[1] ?? null) : null;
            if ($server instanceof SwooleWebSocketServer) {
                return $server;
            }
        } catch (\Throwable $e) {
        }

        return null;
    }

    private function writeDeliveryLog(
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
        $this->deliveryLogService->write(
            $messageId,
            $fromId,
            $toId,
            $channel,
            $eventType,
            $status,
            $requestPayload,
            $responsePayload,
            $provider,
            $providerEpoch
        );
    }

    private function redisPrefix(): string
    {
        return (string)env('redis_prefix', '');
    }
}
