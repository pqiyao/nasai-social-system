<?php

declare(strict_types=1);

namespace App\Job;

use App\Service\ChatDeliveryLogService;
use App\Service\GoEasyImService;
use Hyperf\AsyncQueue\Job;
use Hyperf\DbConnection\Db;
use Hyperf\Context\ApplicationContext;

class ChatGoEasyDeliveryJob extends Job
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
        $goEasy = $container->get(GoEasyImService::class);
        $eventType = (string)($this->params['event_type'] ?? 'message');

        if ($eventType === 'read') {
            $readerId = (int)($this->params['reader_id'] ?? 0);
            $peerId = (int)($this->params['peer_id'] ?? 0);
            $data = is_array($this->params['data'] ?? null) ? $this->params['data'] : [];
            $result = $goEasy->sendRead($readerId, $peerId, $data);
            $container->get(ChatDeliveryLogService::class)->write(
                0,
                $readerId,
                $peerId,
                'goeasy',
                'read',
                !empty($result['sent']) ? 'success' : 'failed',
                [
                    'type' => 'messages_read',
                    'data' => $data,
                ],
                $result,
                (string)($this->params['provider'] ?? ''),
                (int)($this->params['provider_epoch'] ?? 0)
            );
            if (empty($result['sent'])) {
                throw new \RuntimeException('GoEasy read delivery failed: ' . (string)($result['reason'] ?? 'unknown'));
            }
            return;
        }

        $message = $this->params['message'] ?? [];
        if (!is_array($message)) {
            return;
        }

        $result = $eventType === 'recall'
            ? $goEasy->sendRecall($message)
            : $goEasy->sendPrivateMessage($message);

        $requestPayload = $this->params['request_payload'] ?? [];
        $container->get(ChatDeliveryLogService::class)->write(
            (int)($this->params['message_id'] ?? $message['message_id'] ?? $message['id'] ?? 0),
            (int)($this->params['from_id'] ?? $message['from_id'] ?? $message['senderId'] ?? 0),
            (int)($this->params['to_id'] ?? $message['to_id'] ?? $message['receiverId'] ?? 0),
            'goeasy',
            $eventType,
            !empty($result['sent']) ? 'success' : 'failed',
            is_array($requestPayload) ? $requestPayload : [],
            $result,
            (string)($this->params['provider'] ?? ''),
            (int)($this->params['provider_epoch'] ?? 0)
        );
        if (empty($result['sent'])) {
            throw new \RuntimeException('GoEasy delivery failed: ' . (string)($result['reason'] ?? 'unknown'));
        }

        if ($eventType === 'message') {
            $providerMessageId = $this->providerMessageId($result);
            if ($providerMessageId !== '') {
                Db::table('chat_message')
                    ->where('id', (int)($this->params['message_id'] ?? $message['message_id'] ?? $message['id'] ?? 0))
                    ->update(['provider' => 'goeasy', 'provider_message_id' => $providerMessageId]);
            }
        }
    }

    private function providerMessageId(array $result): string
    {
        $gateway = $result['gateway'] ?? [];
        if (!is_array($gateway)) {
            return '';
        }

        return (string)($gateway['content']['messageId'] ?? $gateway['content']['message_id'] ?? $gateway['messageId'] ?? '');
    }

}
