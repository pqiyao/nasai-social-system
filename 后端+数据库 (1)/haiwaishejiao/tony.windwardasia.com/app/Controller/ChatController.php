<?php

declare(strict_types=1);

namespace App\Controller;

use App\Controller\TokenController as Token;
use App\Service\ChatDeliveryService;
use App\Service\ChatMessageAckService;
use App\Service\ChatService;
use App\Service\RealtimeProviderAckService;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\AutoController;
use Hyperf\HttpServer\Contract\RequestInterface;

#[AutoController]
class ChatController extends AbstractController
{
    #[Inject]
    private ChatService $chatService;

    #[Inject]
    private ChatDeliveryService $deliveryService;

    #[Inject]
    private RealtimeProviderAckService $providerAckService;

    #[Inject]
    private ChatMessageAckService $messageAckService;

    public function send(RequestInterface $request)
    {
        try {
            $userId = $this->currentUserId($request);
            $data = $this->chatService->send($userId, $request->all());
            if (empty($data['_deduplicated'])) {
                $this->deliveryService->deliverMessage($data);
            }
            return success('ok', $data, 1);
        } catch (\Throwable $e) {
            return $this->failed($e);
        }
    }

    public function history(RequestInterface $request)
    {
        try {
            $userId = $this->currentUserId($request);
            $peerId = (int)$request->input('user_id', $request->input('peer_id', 0));
            $lastTimestamp = (int)$request->input('last_timestamp', 0);
            $beforeId = (int)$request->input('before_id', 0);
            $limit = (int)$request->input('limit', 30);

            $data = $this->chatService->history($userId, $peerId, $lastTimestamp, $limit, $beforeId);
            return success('ok', $data, 1);
        } catch (\Throwable $e) {
            return $this->failed($e);
        }
    }

    public function sync(RequestInterface $request)
    {
        try {
            $userId = $this->currentUserId($request);
            $peerId = (int)$request->input('user_id', $request->input('peer_id', 0));
            $afterId = (int)$request->input('after_id', 0);
            $updatedAfter = (int)$request->input('updated_after', 0);
            $changedAfterTime = (int)$request->input('changed_after_time', 0);
            $changedAfterId = (int)$request->input('changed_after_id', 0);
            $changedBeforeId = (int)$request->input('changed_before_id', 0);
            $syncBefore = (int)$request->input('sync_before', 0);
            $limit = (int)$request->input('limit', 100);
            return success('ok', $this->chatService->sync(
                $userId,
                $peerId,
                $afterId,
                $updatedAfter,
                $limit,
                $changedAfterTime,
                $changedAfterId,
                $changedBeforeId,
                $syncBefore
            ), 1);
        } catch (\Throwable $e) {
            return $this->failed($e);
        }
    }

    public function realtime_event(RequestInterface $request)
    {
        try {
            $userId = $this->currentUserId($request);
            return success('ok', $this->chatService->authoritativeRealtimeEvent($userId, $request->all()), 1);
        } catch (\Throwable $e) {
            return $this->failed($e);
        }
    }

    public function conversations(RequestInterface $request)
    {
        try {
            $userId = $this->currentUserId($request);
            $limit = (int)$request->input('limit', 200);

            $data = $this->chatService->conversations($userId, $limit);
            return success('ok', $data, 1);
        } catch (\Throwable $e) {
            return $this->failed($e);
        }
    }

    public function mark_read(RequestInterface $request)
    {
        try {
            $userId = $this->currentUserId($request);
            $peerId = (int)$request->input('user_id', $request->input('peer_id', 0));

            $data = $this->chatService->markRead($userId, $peerId);
            if (!empty($data['outbox_id'])) {
                $this->deliveryService->queueOutbox((int)$data['outbox_id']);
            }
            return success('ok', $data, 1);
        } catch (\Throwable $e) {
            return $this->failed($e);
        }
    }

    public function recall(RequestInterface $request)
    {
        try {
            $userId = $this->currentUserId($request);
            $messageId = (int)$request->input('message_id', 0);

            $data = $this->chatService->recall($userId, $messageId);
            if (!empty($data['outbox_id'])) {
                $this->deliveryService->queueOutbox((int)$data['outbox_id']);
            }
            return success('ok', $data, 1);
        } catch (\Throwable $e) {
            return $this->failed($e);
        }
    }

    public function provider_ack(RequestInterface $request)
    {
        try {
            $userId = $this->currentUserId($request);
            return success('ok', $this->providerAckService->acknowledge($userId, $request->all()), 1);
        } catch (\Throwable $e) {
            return $this->failed($e);
        }
    }

    public function message_ack(RequestInterface $request)
    {
        try {
            $userId = $this->currentUserId($request);
            return success('ok', $this->messageAckService->acknowledge($userId, $request->all()), 1);
        } catch (\Throwable $e) {
            return $this->failed($e);
        }
    }

    private function currentUserId(RequestInterface $request): int
    {
        $token = trim((string)$request->input('token', ''));
        if ($token === '') {
            $token = trim((string)$request->header('token', ''));
        }
        if ($token === '') {
            $authorization = trim((string)$request->header('authorization', ''));
            if (stripos($authorization, 'Bearer ') === 0) {
                $token = trim(substr($authorization, 7));
            }
        }

        $tokenUser = $token === '' ? false : Token::get($token);
        if ($tokenUser === false) {
            throw new \RuntimeException(\Hyperf\Translation\trans('params.loginError'), 10001);
        }

        return (int)$tokenUser['user_id'];
    }

    private function failed(\Throwable $e): array
    {
        $code = (int)$e->getCode();
        if ($code <= 0) {
            $code = 0;
        }
        return error($e->getMessage(), null, $code);
    }
}
