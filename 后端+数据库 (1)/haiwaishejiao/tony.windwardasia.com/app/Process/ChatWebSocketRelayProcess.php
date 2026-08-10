<?php

declare(strict_types=1);

namespace App\Process;

use App\Service\ChatDeliveryService;
use App\Service\RealtimeNodeService;
use Hyperf\Process\AbstractProcess;
use Hyperf\Process\ProcessManager;
use Hyperf\Redis\Redis;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Swoole\WebSocket\Server as SwooleWebSocketServer;

class ChatWebSocketRelayProcess extends AbstractProcess
{
    public string $name = 'chat-websocket-relay';

    private ?SwooleWebSocketServer $server = null;

    private int $lastErrorLogAt = 0;

    public function __construct(
        ContainerInterface $container,
        private Redis $redis,
        private RealtimeNodeService $nodes,
        private ChatDeliveryService $deliveryService,
        private LoggerInterface $logger
    ) {
        parent::__construct($container);
    }

    public function bind($server): void
    {
        if ($server instanceof SwooleWebSocketServer) {
            $this->server = $server;
        }
        parent::bind($server);
    }

    public function handle(): void
    {
        $stream = $this->nodes->streamKey();
        $cursor = null;
        while (ProcessManager::isRunning()) {
            try {
                if ($cursor === null) {
                    $cursor = $this->startingCursor($stream);
                }
                // Publish node health only after the consumer has a cursor.
                // Otherwise another node can enqueue into the initialization gap.
                $this->nodes->heartbeat();
                $rows = $this->redis->xRead([$stream => $cursor], 100, 1000);
                if (!is_array($rows) || empty($rows[$stream])) {
                    continue;
                }
                foreach ($rows[$stream] as $id => $fields) {
                    $cursor = (string)$id;
                    $this->deliver($fields);
                }
            } catch (\Throwable $e) {
                $this->logRelayError($e);
                usleep(500000);
            }
        }
    }

    private function startingCursor(string $stream): string
    {
        $latest = $this->redis->xRevRange($stream, '+', '-', 1);
        if (!is_array($latest) || $latest === []) {
            return '0-0';
        }

        return (string)array_key_first($latest);
    }

    private function deliver(array $fields): void
    {
        $expiresAt = (int)($fields['expires_at'] ?? 0);
        if ($expiresAt > 0 && $expiresAt < time()) {
            return;
        }
        $userId = (int)($fields['user_id'] ?? 0);
        $payload = json_decode((string)($fields['payload'] ?? ''), true);
        if ($userId <= 0 || !is_array($payload) || !$this->server) {
            return;
        }
        $this->deliveryService->pushToLocalUser($userId, $payload, $this->server);
    }

    private function logRelayError(\Throwable $e): void
    {
        $now = time();
        if ($now - $this->lastErrorLogAt < 10) {
            return;
        }
        $this->lastErrorLogAt = $now;
        $this->logger->error('Chat WebSocket relay failed', [
            'node_id' => $this->nodes->nodeId(),
            'error' => $e->getMessage(),
        ]);
    }
}
