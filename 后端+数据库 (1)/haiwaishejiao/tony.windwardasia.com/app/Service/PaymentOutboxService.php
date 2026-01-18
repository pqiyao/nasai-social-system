<?php

declare(strict_types=1);

namespace App\Service;

use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Nsq\Nsq;

class PaymentOutboxService
{
    #[Inject]
    private Nsq $nsq;

    public function enqueue(
        string $dedupeKey,
        string $orderSn,
        string $eventType,
        string $topic,
        array $payload
    ): void {
        if ($dedupeKey === '' || $orderSn === '' || $eventType === '' || $topic === '') {
            throw new \InvalidArgumentException('invalid payment outbox event');
        }
        if (Db::table('payment_outbox')->where('dedupe_key', $dedupeKey)->exists()) {
            return;
        }

        $now = time();
        try {
            Db::table('payment_outbox')->insert([
                'dedupe_key' => $dedupeKey,
                'order_sn' => $orderSn,
                'event_type' => $eventType,
                'topic' => $topic,
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status' => 'pending',
                'attempts' => 0,
                'last_error' => '',
                'available_at' => $now,
                'processed_at' => 0,
                'createtime' => $now,
                'updatetime' => $now,
            ]);
        } catch (\Throwable $e) {
            if (!Db::table('payment_outbox')->where('dedupe_key', $dedupeKey)->exists()) {
                throw $e;
            }
        }
    }

    public function dispatch(?string $orderSn = null, int $limit = 100): array
    {
        $now = time();
        Db::table('payment_outbox')
            ->where('status', 'processing')
            ->where('updatetime', '<', $now - 300)
            ->update([
                'status' => 'failed',
                'last_error' => 'stale processing task recovered',
                'available_at' => $now,
                'updatetime' => $now,
            ]);

        $query = Db::table('payment_outbox')
            ->whereIn('status', ['pending', 'failed'])
            ->where('available_at', '<=', $now);
        if ($orderSn !== null && $orderSn !== '') {
            $query->where('order_sn', $orderSn);
        }

        $rows = $query->orderBy('id')->limit(max(1, min($limit, 500)))->get()->toArray();
        $result = ['selected' => count($rows), 'sent' => 0, 'failed' => 0];

        foreach ($rows as $row) {
            $id = (int)$this->rowValue($row, 'id', 0);
            $attempts = (int)$this->rowValue($row, 'attempts', 0) + 1;
            $claimed = Db::table('payment_outbox')
                ->where('id', $id)
                ->whereIn('status', ['pending', 'failed'])
                ->update([
                    'status' => 'processing',
                    'attempts' => $attempts,
                    'updatetime' => time(),
                ]);
            if ($claimed !== 1) {
                continue;
            }

            try {
                $topic = trim((string)$this->rowValue($row, 'topic', ''));
                $payload = (string)$this->rowValue($row, 'payload', '');
                if ($topic === '' || $payload === '') {
                    throw new \RuntimeException('outbox topic or payload missing');
                }
                $this->nsq->publish($topic, $payload);
                Db::table('payment_outbox')->where('id', $id)->update([
                    'status' => 'sent',
                    'last_error' => '',
                    'processed_at' => time(),
                    'updatetime' => time(),
                ]);
                $result['sent']++;
            } catch (\Throwable $e) {
                $retryDelay = min(3600, 30 * (2 ** min($attempts, 7)));
                Db::table('payment_outbox')->where('id', $id)->update([
                    'status' => 'failed',
                    'last_error' => mb_substr($e->getMessage(), 0, 1000, 'UTF-8'),
                    'available_at' => time() + $retryDelay,
                    'updatetime' => time(),
                ]);
                $result['failed']++;
            }
        }

        return $result;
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
