<?php

declare(strict_types=1);

namespace App\Service;

use App\Job\ChatOutboxDeliveryJob;
use Hyperf\AsyncQueue\Driver\DriverFactory;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;

class ChatOutboxService
{
    private const MAX_ATTEMPTS = 8;

    #[Inject]
    private DriverFactory $queueDriverFactory;

    #[Inject]
    private ChatDeliveryLogService $deliveryLogService;

    #[Inject]
    private GoEasyHealthMonitorService $goEasyHealthMonitorService;

    public function queueById(int $outboxId): bool
    {
        if ($outboxId <= 0) {
            return false;
        }

        $now = time();
        $claim = Db::transaction(function () use ($outboxId, $now) {
            $snapshot = Db::table('chat_outbox')->where('id', $outboxId)->first();
            if (!$snapshot) {
                return 'missing';
            }
            if ($this->lockUnfinishedPredecessor($snapshot)) {
                Db::table('chat_outbox')
                    ->where('id', $outboxId)
                    ->whereIn('status', ['pending', 'failed'])
                    ->update(['status' => 'waiting', 'updatetime' => $now]);
                return 'waiting';
            }

            $row = Db::table('chat_outbox')->where('id', $outboxId)->lockForUpdate()->first();
            if (!$row) {
                return 'missing';
            }
            $status = (string)$this->rowValue($row, 'status', '');
            if (in_array($status, ['queued', 'processing', 'accepted'], true)) {
                return 'already';
            }
            if (!in_array($status, ['pending', 'failed', 'waiting'], true)
                || (int)$this->rowValue($row, 'available_at', 0) > $now) {
                return $status === 'waiting' ? 'waiting' : 'unavailable';
            }

            Db::table('chat_outbox')->where('id', $outboxId)->update([
                'status' => 'queued',
                'updatetime' => $now,
            ]);
            return 'claimed';
        });
        if ($claim !== 'claimed') {
            return in_array($claim, ['waiting', 'already'], true);
        }

        try {
            $this->queueDriverFactory->get('default')->push(new ChatOutboxDeliveryJob($outboxId));
            return true;
        } catch (\Throwable $e) {
            Db::table('chat_outbox')
                ->where('id', $outboxId)
                ->where('status', 'queued')
                ->update([
                    'status' => 'failed',
                    'last_error' => $this->truncate($e->getMessage()),
                    'available_at' => $now + 5,
                    'updatetime' => $now,
                ]);
            return false;
        }
    }

    public function dispatchPending(int $limit = 100): array
    {
        $now = time();
        $logMaintenance = $this->deliveryLogService->maintain();
        $goEasyHealth = $this->goEasyHealthMonitorService->monitor();
        $staleBefore = $now - 90;
        $staleIds = Db::table('chat_outbox')
            ->whereIn('status', ['queued', 'processing'])
            ->where('updatetime', '<', $staleBefore)
            ->orderBy('status')
            ->orderBy('updatetime')
            ->orderBy('id')
            ->limit(500)
            ->pluck('id')
            ->map(static fn($id) => (int)$id)
            ->all();
        $staleRecovered = $staleIds
            ? (int)Db::table('chat_outbox')
                ->whereIn('id', $staleIds)
                ->whereIn('status', ['queued', 'processing'])
                ->where('updatetime', '<', $staleBefore)
                ->update([
                'status' => 'failed',
                'last_error' => 'stale chat outbox task recovered',
                'available_at' => $now,
                'updatetime' => $now,
                ])
            : 0;

        $ids = Db::table('chat_outbox')
            ->whereIn('status', ['pending', 'failed'])
            ->where('available_at', '<=', $now)
            ->orderBy('id')
            ->limit(max(1, min($limit, 500)))
            ->pluck('id')
            ->toArray();

        $result = [
            'selected' => count($ids),
            'queued' => 0,
            'failed' => 0,
            'stale_recovered' => $staleRecovered,
            'logs_pruned' => (int)($logMaintenance['pruned'] ?? 0),
            'logs_redacted' => (int)($logMaintenance['redacted'] ?? 0),
            'goeasy_health_checked' => !empty($goEasyHealth['checked']),
            'goeasy_health_status' => (string)($goEasyHealth['status'] ?? ''),
        ];
        foreach ($ids as $id) {
            if ($this->queueById((int)$id)) {
                $result['queued']++;
            } else {
                $result['failed']++;
            }
        }
        return $result;
    }

    public function beginAttempt(int $outboxId): ?array
    {
        return Db::transaction(function () use ($outboxId) {
            $snapshot = Db::table('chat_outbox')->where('id', $outboxId)->first();
            if (!$snapshot) {
                return null;
            }
            if ($this->lockUnfinishedPredecessor($snapshot)) {
                Db::table('chat_outbox')->where('id', $outboxId)->update([
                    'status' => 'waiting',
                    'updatetime' => time(),
                ]);
                return null;
            }

            $row = Db::table('chat_outbox')->where('id', $outboxId)->lockForUpdate()->first();
            if (!$row) {
                return null;
            }

            $status = (string)$this->rowValue($row, 'status', '');
            if (in_array($status, ['accepted', 'dead'], true)) {
                return null;
            }
            if (!in_array($status, ['queued', 'failed'], true)) {
                return null;
            }

			if ($status === 'failed' && (int)$this->rowValue($row, 'available_at', 0) > time()) {
				return null;
			}

            $attempts = (int)$this->rowValue($row, 'attempts', 0) + 1;
            Db::table('chat_outbox')->where('id', $outboxId)->update([
                'status' => 'processing',
                'attempts' => $attempts,
                'updatetime' => time(),
            ]);

            return [
                'id' => $outboxId,
                'attempts' => $attempts,
                'event_type' => (string)$this->rowValue($row, 'event_type', 'message'),
                'message_id' => (int)$this->rowValue($row, 'message_id', 0),
                'payload' => (string)$this->rowValue($row, 'payload', ''),
            ];
        });
    }

    public function markAccepted(int $outboxId, int $attempts, array $result): bool
    {
        $outcome = Db::transaction(function () use ($outboxId, $attempts, $result) {
            $now = time();
            $row = Db::table('chat_outbox')->where('id', $outboxId)->lockForUpdate()->first();
            if (!$row
                || (string)$this->rowValue($row, 'status', '') !== 'processing'
                || (int)$this->rowValue($row, 'attempts', 0) !== $attempts) {
                return ['accepted' => false, 'next_id' => 0];
            }
            Db::table('chat_outbox')->where('id', $outboxId)->update([
                'status' => 'accepted',
                'last_error' => '',
                'result_payload' => $this->encode($result),
                'processed_at' => $now,
                'updatetime' => $now,
            ]);
            return ['accepted' => true, 'next_id' => $this->releaseNext($row, $now)];
        });
        $nextId = (int)($outcome['next_id'] ?? 0);
        if ($nextId > 0) {
            $this->queueById($nextId);
        }
        return !empty($outcome['accepted']);
    }

    public function renewAttempt(int $outboxId, int $attempts): bool
    {
        if ($outboxId <= 0 || $attempts <= 0) {
            return false;
        }
        return Db::transaction(function () use ($outboxId, $attempts) {
            $row = Db::table('chat_outbox')->where('id', $outboxId)->lockForUpdate()->first();
            if (!$row
                || (string)$this->rowValue($row, 'status', '') !== 'processing'
                || (int)$this->rowValue($row, 'attempts', 0) !== $attempts) {
                return false;
            }
            Db::table('chat_outbox')->where('id', $outboxId)->update(['updatetime' => time()]);
            return true;
        });
    }

    public function markFailed(int $outboxId, int $attempts, \Throwable $error): ?bool
    {
        $dead = $attempts >= self::MAX_ATTEMPTS;
        $delay = min(600, 5 * (2 ** min(max($attempts - 1, 0), 7)));
        $nextId = Db::transaction(function () use ($outboxId, $attempts, $dead, $delay, $error) {
            $now = time();
            $row = Db::table('chat_outbox')->where('id', $outboxId)->lockForUpdate()->first();
            if (!$row
                || (string)$this->rowValue($row, 'status', '') !== 'processing'
                || (int)$this->rowValue($row, 'attempts', 0) !== $attempts) {
                return null;
            }
            Db::table('chat_outbox')->where('id', $outboxId)->update([
                'status' => $dead ? 'dead' : 'failed',
                'last_error' => $this->truncate($error->getMessage()),
                'available_at' => $now + $delay,
                'updatetime' => $now,
            ]);
            return $dead ? $this->releaseNext($row, $now) : 0;
        });
        if ($nextId === null) {
            return null;
        }
        if ($nextId > 0) {
            $this->queueById($nextId);
        }
        return $dead;
    }

    public function stats(): array
    {
        $rows = Db::table('chat_outbox')
            ->select('status', Db::raw('COUNT(*) AS total'), Db::raw('MIN(createtime) AS oldest_created_at'))
            ->groupBy('status')
            ->get()
            ->toArray();
        $statuses = [];
        foreach ($rows as $row) {
            $status = (string)$this->rowValue($row, 'status', 'unknown');
            $statuses[$status] = [
                'total' => (int)$this->rowValue($row, 'total', 0),
                'oldest_created_at' => (int)$this->rowValue($row, 'oldest_created_at', 0),
            ];
        }
        return [
            'statuses' => $statuses,
            'ready_now' => (int)Db::table('chat_outbox')
                ->whereIn('status', ['pending', 'failed'])
                ->where('available_at', '<=', time())
                ->count(),
        ];
    }

    public function deadLetters(int $limit = 50): array
    {
        $rows = Db::table('chat_outbox')
            ->where('status', 'dead')
            ->orderBy('id', 'desc')
            ->limit(max(1, min($limit, 200)))
            ->get()
            ->toArray();
        return array_map(function ($row) {
            return [
                'id' => (int)$this->rowValue($row, 'id', 0),
                'event_id' => (string)$this->rowValue($row, 'event_id', ''),
                'message_id' => (int)$this->rowValue($row, 'message_id', 0),
                'event_type' => (string)$this->rowValue($row, 'event_type', ''),
                'conversation_key' => (string)$this->rowValue($row, 'conversation_key', ''),
                'conversation_sequence' => (int)$this->rowValue($row, 'conversation_sequence', 0),
                'attempts' => (int)$this->rowValue($row, 'attempts', 0),
                'last_error' => (string)$this->rowValue($row, 'last_error', ''),
                'updatetime' => (int)$this->rowValue($row, 'updatetime', 0),
            ];
        }, $rows);
    }

    public function replay(int $outboxId): bool
    {
        if ($outboxId <= 0) {
            return false;
        }
        $updated = Db::transaction(function () use ($outboxId) {
            $row = Db::table('chat_outbox')->where('id', $outboxId)->lockForUpdate()->first();
            if (!$row || !in_array((string)$this->rowValue($row, 'status', ''), ['dead', 'failed'], true)) {
                return 0;
            }
            $conversationKey = (string)$this->rowValue($row, 'conversation_key', '');
            $sequence = (int)$this->rowValue($row, 'conversation_sequence', 0);
            if ($conversationKey === '' || $sequence <= 0) {
                return 0;
            }

            $chain = Db::table('chat_outbox')
                ->where('conversation_key', $conversationKey)
                ->where('conversation_sequence', '>=', $sequence)
                ->orderBy('conversation_sequence')
                ->lockForUpdate()
                ->get()
                ->toArray();
            if (!$chain) {
                return 0;
            }
            foreach ($chain as $event) {
                if (in_array((string)$this->rowValue($event, 'status', ''), ['queued', 'processing'], true)) {
                    return 0;
                }
            }

            $now = time();
            foreach ($chain as $index => $event) {
                $changes = [
                    'status' => $index === 0 ? 'pending' : 'waiting',
                    'attempts' => 0,
                    'available_at' => $now,
                    'last_error' => '',
                    'result_payload' => null,
                    'processed_at' => 0,
                    'updatetime' => $now,
                ];
                if ((string)$this->rowValue($event, 'status', '') === 'accepted'
                    && (string)$this->rowValue($event, 'event_type', '') === 'message') {
                    $payload = json_decode((string)$this->rowValue($event, 'payload', ''), true);
                    if (is_array($payload)) {
                        $payload['suppress_unipush'] = true;
                        $changes['payload'] = $this->encode($payload);
                    }
                }
                Db::table('chat_outbox')->where('id', (int)$this->rowValue($event, 'id', 0))->update($changes);
            }
            return count($chain);
        });
        return $updated > 0 && $this->queueById($outboxId);
    }

    private function lockUnfinishedPredecessor($row): bool
    {
        $conversationKey = (string)$this->rowValue($row, 'conversation_key', '');
        $sequence = (int)$this->rowValue($row, 'conversation_sequence', 0);
        if ($conversationKey === '' || $sequence <= 0) {
            return false;
        }

        return (bool)Db::table('chat_outbox')
            ->where('conversation_key', $conversationKey)
            ->where('conversation_sequence', '<', $sequence)
            ->whereNotIn('status', ['accepted', 'dead'])
            ->orderBy('conversation_sequence')
            ->lockForUpdate()
            ->first();
    }

    private function releaseNext($row, int $now): int
    {
        $conversationKey = (string)$this->rowValue($row, 'conversation_key', '');
        $sequence = (int)$this->rowValue($row, 'conversation_sequence', 0);
        if ($conversationKey === '' || $sequence <= 0) {
            return 0;
        }

        $next = Db::table('chat_outbox')
            ->where('conversation_key', $conversationKey)
            ->where('conversation_sequence', '>', $sequence)
            ->whereNotIn('status', ['accepted', 'dead'])
            ->orderBy('conversation_sequence')
            ->lockForUpdate()
            ->first();
        if (!$next) {
            return 0;
        }

        $nextId = (int)$this->rowValue($next, 'id', 0);
        if ((string)$this->rowValue($next, 'status', '') === 'waiting') {
            Db::table('chat_outbox')->where('id', $nextId)->update([
                'status' => 'pending',
                'updatetime' => $now,
            ]);
        }
        return $nextId;
    }

    private function encode(array $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($encoded) ? $encoded : '{}';
    }

    private function truncate(string $value): string
    {
        return mb_substr($value, 0, 1000, 'UTF-8');
    }

    private function rowValue($row, string $key, $default = null)
    {
        if (is_array($row)) {
            return $row[$key] ?? $default;
        }
        if (is_object($row)) {
            return $row->{$key} ?? $default;
        }
        return $default;
    }
}
