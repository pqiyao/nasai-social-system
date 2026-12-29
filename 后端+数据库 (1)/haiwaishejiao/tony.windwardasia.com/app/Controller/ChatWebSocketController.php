<?php

declare(strict_types=1);

namespace App\Controller;

use App\Controller\TokenController as Token;
use App\Service\ChatDeliveryService;
use Hyperf\Contract\OnCloseInterface;
use Hyperf\Contract\OnMessageInterface;
use Hyperf\Contract\OnOpenInterface;
use Hyperf\Di\Annotation\Inject;
use Hyperf\DbConnection\Db;
use Hyperf\Redis\Redis;
use Swoole\Http\Request;
use Swoole\Timer;
use Swoole\WebSocket\Server;

class ChatWebSocketController implements OnOpenInterface, OnMessageInterface, OnCloseInterface
{
    private const AUTH_TIMEOUT_MS = 10000;

    #[Inject]
    private ChatDeliveryService $deliveryService;

    #[Inject]
    private Redis $redis;

    /** @var array<int, string> */
    private array $pendingAuth = [];

    public function onOpen($server, $request): void
    {
        $fd = (int)$request->fd;
        $authToken = bin2hex(random_bytes(16));
        $this->pendingAuth[$fd] = $authToken;
        Timer::after(self::AUTH_TIMEOUT_MS, function () use ($server, $fd, $authToken): void {
            if (($this->pendingAuth[$fd] ?? '') !== $authToken) {
                return;
            }
            unset($this->pendingAuth[$fd]);
            if (!method_exists($server, 'isEstablished') || $server->isEstablished($fd)) {
                $server->close($fd);
            }
        });

        $this->push($server, $fd, [
            'type' => 'connected',
            'data' => ['fd' => $fd],
        ]);
    }

    public function onMessage($server, $frame): void
    {
        $fd = (int)$frame->fd;
        $raw = (string)$frame->data;
        if (strlen($raw) > 16384) {
            $this->push($server, $fd, ['type' => 'error', 'msg' => 'message too large']);
            $server->close($fd);
            return;
        }
        $message = json_decode($raw, true);
        if (!is_array($message)) {
            $this->push($server, $fd, ['type' => 'error', 'msg' => 'invalid message']);
            return;
        }

        $type = (string)($message['type'] ?? '');
        if ($type === 'auth') {
            $userId = $this->authenticate($message);
            if ($userId <= 0) {
                $this->push($server, $fd, ['type' => 'auth_failed', 'msg' => 'login error']);
                $server->close($fd);
                return;
            }

            unset($this->pendingAuth[$fd]);
            $this->deliveryService->bindConnection($userId, $fd);
            $this->push($server, $fd, [
                'type' => 'auth_ok',
                'data' => ['user_id' => $userId, 'server_time' => time()],
            ]);
            $this->pushOnlineStatus($server, $fd, $userId, (string)($message['user_ids'] ?? ''));
            return;
        }

        $userId = $this->deliveryService->userIdByFd($fd);
        if ($userId <= 0) {
            $this->push($server, $fd, ['type' => 'auth_required']);
            return;
        }

        if ($type === 'getOnline' || isset($message['user_ids'])) {
            $this->pushOnlineStatus($server, $fd, $userId, (string)($message['user_ids'] ?? ''));
            return;
        }

        if ($type === 'ping') {
            $this->deliveryService->bindConnection($userId, $fd);
            $this->push($server, $fd, ['type' => 'pong', 'data' => ['server_time' => time()]]);
        }
    }

    public function onClose($server, int $fd, int $reactorId): void
    {
        unset($this->pendingAuth[$fd]);
        $this->deliveryService->unbindConnection($fd);
    }

    private function authenticate(array $message): int
    {
        $token = trim((string)($message['token'] ?? ''));
        $tokenUser = $token === '' ? false : Token::get($token);
        if ($tokenUser === false) {
            return 0;
        }

        $tokenUserId = (int)($tokenUser['user_id'] ?? 0);
        $messageUserId = (int)($message['uid'] ?? $message['user_id'] ?? 0);
        if ($messageUserId > 0 && $messageUserId !== $tokenUserId) {
            return 0;
        }

        return $tokenUserId;
    }

    private function pushOnlineStatus(Server $server, int $fd, int $requesterId, string $userIds): void
    {
        if ($requesterId <= 0 || !$this->allowOnlineQuery($requesterId)) {
            $this->push($server, $fd, ['type' => 'error', 'msg' => 'online query rate limited']);
            return;
        }
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', $userIds))))), 0, 100);
        if (!$ids) {
            return;
        }

        $allowed = [$requesterId => true];
        $conversationPeers = Db::table('chat_conversation')
            ->where('user_id', $requesterId)
            ->whereIn('peer_id', $ids)
            ->pluck('peer_id')
            ->toArray();
        foreach ($conversationPeers as $peerId) {
            $allowed[(int)$peerId] = true;
        }
        $followRows = Db::table('follow')
            ->where(function ($query) use ($requesterId, $ids) {
                $query->where('from_id', $requesterId)->whereIn('to_id', $ids);
            })
            ->orWhere(function ($query) use ($requesterId, $ids) {
                $query->where('to_id', $requesterId)->whereIn('from_id', $ids);
            })
            ->select('from_id', 'to_id')
            ->get()
            ->toArray();
        foreach ($followRows as $row) {
            $fromId = (int)$this->rowValue($row, 'from_id', 0);
            $toId = (int)$this->rowValue($row, 'to_id', 0);
            $allowed[$fromId === $requesterId ? $toId : $fromId] = true;
        }

        $visibleUserIds = Db::table('user')
            ->whereIn('id', array_keys($allowed))
            ->where('on_line', 1)
            ->pluck('id')
            ->map(static function ($id) {
                return (int)$id;
            })
            ->all();
        $visible = array_fill_keys($visibleUserIds, true);

        $data = [];
        foreach ($ids as $userId) {
            if (empty($allowed[$userId])) {
                continue;
            }
            $data[] = [
                'uid' => (string)$userId,
                'status' => !empty($visible[$userId]) && $this->deliveryService->isUserOnline($userId, $server) ? 'normal' : 'offline',
            ];
        }

        $this->push($server, $fd, ['type' => 'getOnline', 'data' => $data]);
    }

    private function allowOnlineQuery(int $userId): bool
    {
        $key = (string)env('redis_prefix', '') . 'im:online_query:' . $userId . ':' . time();
        try {
            $count = (int)$this->redis->incr($key);
            if ($count === 1) {
                $this->redis->expire($key, 3);
            }
            return $count <= 5;
        } catch (\Throwable $e) {
            return false;
        }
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

    private function push(Server $server, int $fd, array $payload): void
    {
        if (method_exists($server, 'isEstablished') && ! $server->isEstablished($fd)) {
            return;
        }
        $server->push($fd, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
