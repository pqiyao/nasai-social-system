<?php

declare(strict_types=1);

namespace App\Job;

use App\Service\ChatDeliveryService;
use App\Service\ChatOutboxService;
use Hyperf\AsyncQueue\Job;
use Hyperf\Context\ApplicationContext;

class ChatOutboxDeliveryJob extends Job
{
    protected int $maxAttempts = 3;
    private int $outboxId;

    public function __construct(int $outboxId)
    {
        $this->outboxId = $outboxId;
    }

    public function handle(): void
    {
        $container = ApplicationContext::getContainer();
        $outbox = $container->get(ChatOutboxService::class);
        $row = $outbox->beginAttempt($this->outboxId);
        if ($row === null) {
            return;
        }

        $attempts = (int)$row['attempts'];
        try {
            $message = json_decode((string)$row['payload'], true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($message)) {
                throw new \RuntimeException('chat outbox payload invalid');
            }
            if (!$outbox->renewAttempt($this->outboxId, $attempts)) {
                return;
            }
            $delivery = $container->get(ChatDeliveryService::class);
            $result = $delivery->deliverOutboxEvent((string)$row['event_type'], $message, $attempts);
            if (empty($result['accepted'])) {
                throw new \RuntimeException((string)($result['reason'] ?? 'chat delivery not accepted'));
            }
            if (!$outbox->markAccepted($this->outboxId, $attempts, $result)) {
                return;
            }
        } catch (\Throwable $e) {
            $dead = $outbox->markFailed($this->outboxId, $attempts, $e);
            if ($dead === null) {
                return;
            }
            if (!$dead) {
                throw $e;
            }
        }
    }
}
