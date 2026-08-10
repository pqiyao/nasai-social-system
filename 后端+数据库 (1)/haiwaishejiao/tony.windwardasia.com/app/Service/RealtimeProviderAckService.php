<?php

declare(strict_types=1);

namespace App\Service;

use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Redis\Redis;

class RealtimeProviderAckService
{
    private const MAX_INSTALLATIONS_PER_EPOCH = 20;

    #[Inject]
    private Redis $redis;

	#[Inject]
	private GoEasyImService $goEasyImService;

    public function acknowledge(int $userId, array $input): array
    {
        $provider = strtolower(trim((string)($input['provider'] ?? '')));
        $channel = strtolower(trim((string)($input['channel'] ?? '')));
        $epoch = (int)($input['epoch'] ?? 0);
        $installationId = trim((string)($input['installation_id'] ?? ''));
        if ($userId <= 0
            || !in_array($provider, ['self', 'hybrid', 'goeasy'], true)
            || !in_array($channel, ['self', 'goeasy'], true)
            || ($provider === 'self' && $channel !== 'self')
            || ($provider === 'goeasy' && $channel !== 'goeasy')
            || $epoch <= 0
            || !preg_match('/^[A-Za-z0-9_-]{16,80}$/', $installationId)) {
            throw new \InvalidArgumentException('invalid IM provider acknowledgement');
        }

        $currentProvider = strtolower($this->configValue('im_realtime_provider', 'goeasy'));
        $currentState = strtolower($this->configValue('im_realtime_provider_state', 'active'));
        $currentEpoch = max(1, (int)$this->configValue('im_realtime_provider_epoch', '1'));
		$identityMode = $channel === 'goeasy'
			? strtolower(trim($this->configValue('goeasy_identity_mode', 'account')))
			: 'self';
		if (!in_array($identityMode, ['self', 'account', 'device'], true)) {
			throw new \RuntimeException('invalid IM identity mode', 409);
		}
		if ($channel === 'goeasy') {
			$reportedRealtimeId = trim((string)($input['realtime_id'] ?? ''));
			$expectedRealtimeId = $this->goEasyImService->realtimeUserId(
				$userId,
				$identityMode === 'device' ? $installationId : ''
			);
			if ($reportedRealtimeId === '' || !hash_equals($expectedRealtimeId, $reportedRealtimeId)) {
				throw new \RuntimeException('GoEasy realtime identity mismatch', 409);
			}
		}
        if ($currentState !== 'active' || $provider !== $currentProvider || $epoch !== $currentEpoch) {
            throw new \RuntimeException('stale IM provider acknowledgement', 409);
        }

        $this->assertRateLimit($userId);
        $knownInstallation = Db::table('im_provider_ack')
            ->where('user_id', $userId)
            ->where('provider', $provider)
            ->where('provider_epoch', $epoch)
            ->where('installation_id', $installationId)
            ->where('channel', $channel)
            ->exists();
        $now = time();
        $identity = [
            'user_id' => $userId,
            'installation_id' => $installationId,
            'provider' => $provider,
            'provider_epoch' => $epoch,
            'channel' => $channel,
			'identity_mode' => $identityMode,
        ];
        $values = [
            'platform' => $this->limit((string)($input['platform'] ?? ''), 20),
            'app_version' => $this->limit((string)($input['app_version'] ?? ''), 50),
            'last_seen_at' => $now,
            'updatetime' => $now,
        ];

        if (!$knownInstallation) {
            $this->insertNewInstallation($identity, $values, $now);
        }
        Db::table('im_provider_ack')->where($identity)->update($values);
        $this->cleanupExpiredAcks($epoch, $now);

        return [
            'accepted' => true,
            'provider' => $provider,
            'epoch' => $epoch,
            'channel' => $channel,
            'server_time' => $now,
        ];
    }

    private function cleanupExpiredAcks(int $epoch, int $now): void
    {
        $lockKey = (string)env('redis_prefix', '') . 'im:provider_ack_cleanup_lock';
        try {
            if (!$this->redis->set($lockKey, (string)$now, ['NX', 'EX' => 3600])) {
                return;
            }
            $ids = Db::table('im_provider_ack')
                ->where('provider_epoch', '<', max(1, $epoch - 5))
                ->where('last_seen_at', '<', $now - 30 * 86400)
                ->orderBy('last_seen_at')
                ->orderBy('id')
                ->limit(200)
                ->pluck('id')
                ->map(static fn($id) => (int)$id)
                ->all();
            if ($ids) {
                Db::table('im_provider_ack')->whereIn('id', $ids)->delete();
            }
        } catch (\Throwable $e) {
            // Retention is auxiliary and must not turn a valid provider ACK into a failure.
        }
    }

    private function insertNewInstallation(array $identity, array $values, int $now): void
    {
        $lockKey = (string)env('redis_prefix', '')
            . 'im:provider_ack_install_lock:'
            . $identity['user_id'] . ':' . $identity['provider'] . ':' . $identity['provider_epoch'];
        $lockToken = bin2hex(random_bytes(16));
        try {
            $acquired = $this->redis->set($lockKey, $lockToken, ['NX', 'EX' => 5]);
        } catch (\Throwable $e) {
            throw new \RuntimeException('IM installation acknowledgement unavailable', 503);
        }
        if (!$acquired) {
            throw new \RuntimeException('IM installation acknowledgement busy', 409);
        }

        try {
            // Recheck after acquiring the per-user/epoch lock: another request may
            // have inserted this installation while this request was waiting.
            $knownInstallation = Db::table('im_provider_ack')
                ->where($identity)
                ->exists();
            if ($knownInstallation) {
                return;
            }

            $installationCount = Db::table('im_provider_ack')
                ->where('user_id', $identity['user_id'])
                ->where('provider', $identity['provider'])
                ->where('provider_epoch', $identity['provider_epoch'])
                ->distinct()
                ->count('installation_id');
            if ($installationCount >= self::MAX_INSTALLATIONS_PER_EPOCH) {
                throw new \RuntimeException('too many IM installations', 42901);
            }

            $inserted = Db::table('im_provider_ack')->insertOrIgnore(array_merge($identity, $values, [
                'createtime' => $now,
            ]));
            if (!$inserted && !Db::table('im_provider_ack')->where($identity)->exists()) {
                throw new \RuntimeException('IM installation acknowledgement failed', 503);
            }
        } finally {
            try {
                $this->redis->eval(
                    "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end",
                    [$lockKey, $lockToken],
                    1
                );
            } catch (\Throwable $e) {
            }
        }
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
        $key = (string)env('redis_prefix', '') . 'im:provider_ack_rate:' . $userId . ':' . intdiv(time(), 60);
        try {
            $count = (int)$this->redis->incr($key);
            if ($count === 1) {
                $this->redis->expire($key, 120);
            }
            if ($count > 30) {
                throw new \RuntimeException('IM provider acknowledgement rate limited', 429);
            }
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \RuntimeException('IM provider acknowledgement unavailable', 503);
        }
    }

    private function limit(string $value, int $length): string
    {
        return mb_substr(trim($value), 0, $length, 'UTF-8');
    }
}
