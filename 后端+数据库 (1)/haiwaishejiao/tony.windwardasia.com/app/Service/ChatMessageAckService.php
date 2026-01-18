<?php

declare(strict_types=1);

namespace App\Service;

use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Redis\Redis;

class ChatMessageAckService
{
    private const MAX_BATCH_SIZE = 100;

    #[Inject]
    private Redis $redis;

    public function acknowledge(int $userId, array $input): array
    {
        $provider = strtolower(trim((string)($input['provider'] ?? '')));
        $channel = strtolower(trim((string)($input['channel'] ?? '')));
        $epoch = (int)($input['epoch'] ?? 0);
        $installationId = trim((string)($input['installation_id'] ?? ''));
        $messageIds = $this->messageIds($input['message_ids'] ?? []);
        if ($userId <= 0
            || !in_array($provider, ['hybrid', 'goeasy'], true)
            || $channel !== 'goeasy'
            || $epoch <= 0
            || !preg_match('/^[A-Za-z0-9_-]{16,80}$/', $installationId)
            || !$messageIds) {
            throw new \InvalidArgumentException('invalid chat message acknowledgement');
        }

        $currentProvider = strtolower($this->configValue('im_realtime_provider', 'goeasy'));
        $currentState = strtolower($this->configValue('im_realtime_provider_state', 'active'));
        $currentEpoch = max(1, (int)$this->configValue('im_realtime_provider_epoch', '1'));
        $currentChangedAt = max(0, (int)$this->configValue('im_realtime_provider_changed_at', '0'));
		$identityMode = strtolower(trim($this->configValue('goeasy_identity_mode', 'account')));
        if ($currentState !== 'active' || $provider !== $currentProvider || $epoch !== $currentEpoch) {
            throw new \RuntimeException('stale chat message acknowledgement', 409);
        }

        $this->assertRateLimit($userId);
        $providerInstallationExists = Db::table('im_provider_ack')
            ->where('user_id', $userId)
            ->where('installation_id', $installationId)
            ->where('provider', $provider)
            ->where('provider_epoch', $epoch)
            ->where('channel', 'goeasy')
			->where('identity_mode', $identityMode)
            ->exists();
        if (!$providerInstallationExists) {
            throw new \RuntimeException('GoEasy installation acknowledgement missing', 409);
        }
        $validIds = Db::table('chat_message')
            ->where('to_id', $userId)
            ->whereIn('id', $messageIds)
            ->pluck('id')
            ->map(static fn($id) => (int)$id)
            ->all();
        if (count($validIds) !== count($messageIds)) {
            throw new \RuntimeException('chat messages not found', 404);
        }
        $deliveredIds = Db::table('chat_delivery_log')
            ->where('provider', $provider)
            ->where('provider_epoch', $epoch)
            ->where('channel', 'goeasy')
            ->where('event_type', 'message')
            ->whereIn('status', ['accepted', 'success'])
            ->where('createtime', '>=', $currentChangedAt)
            ->whereIn('message_id', $validIds)
            ->distinct()
            ->pluck('message_id')
            ->map(static fn($id) => (int)$id)
            ->all();
        if (count(array_unique($deliveredIds)) !== count($messageIds)) {
            throw new \RuntimeException('GoEasy delivery evidence missing', 409);
        }

        sort($validIds, SORT_NUMERIC);
        $now = time();
        $newlyDeliveredIds = Db::transaction(function () use (
            $validIds,
            $userId,
            $installationId,
            $provider,
            $epoch,
            $channel,
            $now
        ) {
            // Serialize first-delivery decisions across devices. Ordering the
            // message locks keeps overlapping acknowledgement batches consistent.
            $lockedIds = Db::table('chat_message')
                ->where('to_id', $userId)
                ->whereIn('id', $validIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->map(static fn($id) => (int)$id)
                ->all();
            if ($lockedIds !== $validIds) {
                throw new \RuntimeException('chat messages changed during acknowledgement', 409);
            }

            $alreadyAcknowledgedIds = Db::table('chat_message_ack')
                ->where('user_id', $userId)
                ->whereIn('message_id', $validIds)
                ->distinct()
                ->pluck('message_id')
                ->map(static fn($id) => (int)$id)
                ->all();
            $newlyDeliveredIds = array_values(array_diff($validIds, $alreadyAcknowledgedIds));

            $rows = [];
            foreach ($validIds as $messageId) {
                $rows[] = [
                    'message_id' => $messageId,
                    'user_id' => $userId,
                    'installation_id' => $installationId,
                    'provider' => $provider,
                    'provider_epoch' => $epoch,
                    'channel' => $channel,
                    'received_at' => $now,
                    'createtime' => $now,
                    'updatetime' => $now,
                ];
            }
            Db::table('chat_message_ack')->insertOrIgnore($rows);
            Db::table('chat_message_ack')
                ->where('user_id', $userId)
                ->where('installation_id', $installationId)
                ->where('provider', $provider)
                ->where('provider_epoch', $epoch)
                ->where('channel', $channel)
                ->whereIn('message_id', $validIds)
                ->update(['received_at' => $now, 'updatetime' => $now]);
            if ($newlyDeliveredIds) {
                Db::table('chat_message')
                    ->where('to_id', $userId)
                    ->whereIn('id', $newlyDeliveredIds)
                    ->update(['updatetime' => $now]);
            }

            return $newlyDeliveredIds;
        });
        $this->cleanupExpiredAcks($now);

        return [
            'accepted' => count($validIds),
            'newly_delivered' => count($newlyDeliveredIds),
            'requested' => count($messageIds),
            'provider' => $provider,
            'epoch' => $epoch,
            'channel' => $channel,
            'server_time' => $now,
        ];
    }

    private function cleanupExpiredAcks(int $now): void
    {
        $lockKey = (string)env('redis_prefix', '') . 'chat:message_ack_cleanup_lock';
        try {
            if (!$this->redis->set($lockKey, (string)$now, ['NX', 'EX' => 3600])) {
                return;
            }
            $ids = Db::table('chat_message_ack')
                ->where('received_at', '<', $now - 30 * 86400)
                ->orderBy('received_at')
                ->orderBy('id')
                ->limit(200)
                ->pluck('id')
                ->map(static fn($id) => (int)$id)
                ->all();
            if ($ids) {
                Db::table('chat_message_ack')->whereIn('id', $ids)->delete();
            }
        } catch (\Throwable $e) {
            // Retention is auxiliary and must not turn a valid delivery ACK into a failure.
        }
    }

    private function messageIds($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : explode(',', $value);
        }
        if (!is_array($value) || count($value) > self::MAX_BATCH_SIZE) {
            return [];
        }
        $ids = [];
        foreach ($value as $item) {
            $id = filter_var($item, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false) {
                $ids[(int)$id] = (int)$id;
            }
        }
        return array_values($ids);
    }

    private function configValue(string $name, string $default): string
    {
		if ($name === 'goeasy_identity_mode') {
			$value = Db::table('config')->where('name', $name)->value('value');
			return $value === null || (string)$value === '' ? $default : trim((string)$value);
		}
        $key = (string)env('redis_prefix', '') . 'global_config';
        try {
            $value = $this->redis->hGet($key, $name);
            if ($value !== false && $value !== null && (string)$value !== '') {
                return trim((string)$value);
            }
        } catch (\Throwable $e) {
        }
        $value = Db::table('config')->where('name', $name)->value('value');
        return $value === null || (string)$value === '' ? $default : trim((string)$value);
    }

    private function assertRateLimit(int $userId): void
    {
        $key = (string)env('redis_prefix', '') . 'chat:message_ack_rate:' . $userId . ':' . intdiv(time(), 60);
        try {
            $count = (int)$this->redis->incr($key);
            if ($count === 1) {
                $this->redis->expire($key, 120);
            }
            if ($count > 120) {
                throw new \RuntimeException('chat message acknowledgement rate limited', 429);
            }
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \RuntimeException('chat message acknowledgement unavailable', 503);
        }
    }
}
