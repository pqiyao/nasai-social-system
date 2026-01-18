<?php

declare(strict_types=1);

namespace App\Service;

use Hyperf\Redis\Redis;

class RealtimeNodeService
{
    private const NODE_TTL = 30;

    public function __construct(private Redis $redis)
    {
    }

    public function nodeId(): string
    {
        $configured = trim((string)env('IM_NODE_ID', env('HOSTNAME', '')));
        if ($configured === '') {
            $configured = gethostname() ?: 'local';
        }
        $normalized = preg_replace('/[^A-Za-z0-9_-]/', '_', $configured);
        return substr((string)$normalized, 0, 64) ?: 'local';
    }

    public function heartbeat(): void
    {
        $this->redis->set($this->nodeKey($this->nodeId()), (string)time(), self::NODE_TTL);
    }

    public function isAlive(string $nodeId): bool
    {
        return $nodeId === $this->nodeId() || (bool)$this->redis->exists($this->nodeKey($nodeId));
    }

    public function isLocalHeartbeatAlive(): bool
    {
        return (bool)$this->redis->exists($this->nodeKey($this->nodeId()));
    }

    public function streamKey(?string $nodeId = null): string
    {
        return $this->prefix() . 'im:relay:' . ($nodeId ?: $this->nodeId());
    }

    public function connectionRef(int $fd): string
    {
        return $this->nodeId() . ':' . $fd;
    }

    public function parseConnectionRef(string $reference): array
    {
        $position = strrpos($reference, ':');
        if ($position === false) {
            return ['', 0];
        }
        $nodeId = substr($reference, 0, $position);
        $fd = (int)substr($reference, $position + 1);
        return [$nodeId, $fd];
    }

    public function fdKey(string $nodeId, int $fd): string
    {
        return $this->prefix() . 'im:node:' . $nodeId . ':fd:' . $fd;
    }

    public function userConnectionsKey(int $userId): string
    {
        return $this->prefix() . 'im:user:' . $userId . ':connections';
    }

    private function nodeKey(string $nodeId): string
    {
        return $this->prefix() . 'im:node:' . $nodeId;
    }

    private function prefix(): string
    {
        return (string)env('redis_prefix', '');
    }
}
