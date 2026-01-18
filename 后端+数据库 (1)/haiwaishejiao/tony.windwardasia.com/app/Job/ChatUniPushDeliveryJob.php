<?php

declare(strict_types=1);

namespace App\Job;

use App\Service\ChatDeliveryLogService;
use App\Service\UniPushService;
use Hyperf\AsyncQueue\Job;
use Hyperf\Context\ApplicationContext;

class ChatUniPushDeliveryJob extends Job
{
    protected int $maxAttempts = 3;

    private array $params;

    public function __construct(array $params)
    {
        $this->params = $params;
    }

    public function handle()
    {
        $container = ApplicationContext::getContainer();
        $service = $container->get(UniPushService::class);
        $message = is_array($this->params['message'] ?? null) ? $this->params['message'] : [];
        $messageId = (int)($message['message_id'] ?? $message['id'] ?? 0);
        $fromId = (int)($message['from_id'] ?? $message['senderId'] ?? 0);
        $toId = (int)($message['to_id'] ?? $message['receiverId'] ?? 0);

        $result = $service->sendChatNotification(
            $fromId,
            $toId,
            (string)($message['content'] ?? ''),
            (string)($message['message_type'] ?? $message['type'] ?? 'text'),
            [
                'message_id' => $messageId,
                'client_msg_id' => (string)($message['client_msg_id'] ?? $message['clientMsgId'] ?? ''),
                'force_notification' => !empty($this->params['force_notification']),
            ]
        );

        $container->get(ChatDeliveryLogService::class)->write(
            $messageId,
            $fromId,
            $toId,
            'unipush',
            'message_retry',
            !empty($result['sent']) ? 'success' : 'failed',
            $this->params,
            $result
        );
        if (empty($result['sent']) && $service->isRetryableFailure($result)) {
            throw new \RuntimeException('uniPush delivery failed: ' . (string)($result['reason'] ?? 'unknown'));
        }
    }

}
