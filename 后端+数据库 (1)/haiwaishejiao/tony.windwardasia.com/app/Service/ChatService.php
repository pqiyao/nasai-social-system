<?php

declare(strict_types=1);

namespace App\Service;

use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Redis\Redis;

class ChatService
{
    private const MESSAGE_TYPES = ['text', 'image', 'video', 'tips', 'liwu', 'gift', 'custom'];
    private const FORBIDDEN_DIRECT_TYPES = ['liwu', 'gift'];

    #[Inject]
    private Redis $redis;

    #[Inject]
    private GlobalConfigService $globalConfig;

    public function send(int $fromId, array $params): array
    {
        $toId = (int)($params['to_user_id'] ?? $params['user_id'] ?? $params['to_id'] ?? 0);
        $messageType = trim((string)($params['message_type'] ?? 'text'));
        $clientMsgId = trim((string)($params['client_msg_id'] ?? ''));
        $payload = $this->normalizePayload($params['payload'] ?? []);
        $attachmentClaimRequired = (int)($params['attachment_claim_required'] ?? 0) === 1;
        $content = $this->previewText((string)($params['content'] ?? ''), $messageType, $payload);

        if ($fromId <= 0) {
            throw new \RuntimeException('login error', 10001);
        }
        if ($toId <= 0 || $fromId === $toId) {
            throw new \InvalidArgumentException('invalid receiver');
        }
        if (!in_array($messageType, self::MESSAGE_TYPES, true)) {
            throw new \InvalidArgumentException('invalid message type');
        }
        if (in_array($messageType, self::FORBIDDEN_DIRECT_TYPES, true)) {
            throw new \RuntimeException('gift message must use gift api', 10006);
        }
        if (mb_strlen((string)($payload['text'] ?? $content), 'UTF-8') > 3000) {
            throw new \InvalidArgumentException('message content too long');
        }
        $this->validatePayload($messageType, $payload);
        $this->assertContentAllowed($messageType, $content, $payload);
        if ($clientMsgId === '') {
            $clientMsgId = 'srv_' . $fromId . '_' . bin2hex(random_bytes(12));
        }
        if (strlen($clientMsgId) > 80 || !preg_match('/^[a-zA-Z0-9_.:-]+$/', $clientMsgId)) {
            throw new \InvalidArgumentException('invalid client message id');
        }

        $exists = Db::table('chat_message')
            ->where('from_id', $fromId)
            ->where('client_msg_id', $clientMsgId)
            ->first();
        if ($exists) {
            $message = $this->formatMessageForUser($exists, $fromId);
            $message['_deduplicated'] = true;
            return $message;
        }

        $conversationKey = $this->conversationKey($fromId, $toId);
        $now = time();
        $provider = $this->realtimeProvider();
        $quotaReserved = false;

        try {
            $quotaReserved = $this->reserveSendQuota($fromId, $toId, $messageType);

            return Db::transaction(function () use (
                $fromId,
                $toId,
                $messageType,
                $clientMsgId,
                $payload,
                $attachmentClaimRequired,
                $content,
                $conversationKey,
                $now,
                $provider
            ) {
                $messageId = (int)Db::table('chat_message')->insertGetId([
                    'conversation_key' => $conversationKey,
                    'client_msg_id' => $clientMsgId,
                    'from_id' => $fromId,
                    'to_id' => $toId,
                    'message_type' => $messageType,
                    'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'content' => $content,
                    'status' => 'normal',
                    'is_read' => 0,
                    'readtime' => 0,
                    'provider' => $provider,
                    'provider_message_id' => '',
                    'extra' => json_encode([], JSON_UNESCAPED_UNICODE),
                    'createtime' => $now,
                    'updatetime' => $now,
                ]);

                $message = Db::table('chat_message')->where('id', $messageId)->first();
                $this->claimChatAttachments($fromId, $messageId, $messageType, $payload, $now, $attachmentClaimRequired);
                $this->upsertConversationPair($fromId, $toId, $message);

                $outboxId = $this->createChatOutbox($message, 'message');

                $result = $this->formatMessage($message);
                $result['_deduplicated'] = false;
                $result['outbox_id'] = $outboxId;
                return $result;
            });
        } catch (\Throwable $e) {
            $exists = Db::table('chat_message')
                ->where('from_id', $fromId)
                ->where('client_msg_id', $clientMsgId)
                ->first();
            if ($exists) {
                if ($quotaReserved) {
                    $this->releaseSendQuota($fromId);
                }
                $message = $this->formatMessageForUser($exists, $fromId);
                $message['_deduplicated'] = true;
                return $message;
            }
            if ($quotaReserved) {
                $this->releaseSendQuota($fromId);
            }
            throw $e;
        }
    }

    public function createTrustedMessage(
        int $fromId,
        int $toId,
        string $messageType,
        string $clientMsgId,
        array $payload,
        string $content = '',
        array $extra = []
    ): array {
        if ($fromId <= 0 || $toId <= 0 || $fromId === $toId) {
            throw new \InvalidArgumentException('invalid chat user');
        }
        if (!in_array($messageType, self::MESSAGE_TYPES, true)) {
            throw new \InvalidArgumentException('invalid message type');
        }
        if ($clientMsgId === '') {
            $clientMsgId = 'srv_' . $fromId . '_' . bin2hex(random_bytes(12));
        }
        if (strlen($clientMsgId) > 80 || !preg_match('/^[a-zA-Z0-9_.:-]+$/', $clientMsgId)) {
            throw new \InvalidArgumentException('invalid client message id');
        }
        $this->validatePayload($messageType, $payload);

        $exists = Db::table('chat_message')
            ->where('from_id', $fromId)
            ->where('client_msg_id', $clientMsgId)
            ->first();
        if ($exists) {
            $message = $this->formatMessageForUser($exists, $fromId);
            $message['_deduplicated'] = true;
            return $message;
        }

        $now = time();
        $conversationKey = $this->conversationKey($fromId, $toId);
        $content = $this->previewText($content, $messageType, $payload);
        $provider = $this->realtimeProvider();
        try {
            return Db::transaction(function () use ($conversationKey, $clientMsgId, $fromId, $toId, $messageType, $payload, $content, $extra, $now, $provider) {
                $messageId = (int)Db::table('chat_message')->insertGetId([
                    'conversation_key' => $conversationKey,
                    'client_msg_id' => $clientMsgId,
                    'from_id' => $fromId,
                    'to_id' => $toId,
                    'message_type' => $messageType,
                    'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'content' => $content,
                    'status' => 'normal',
                    'is_read' => 0,
                    'readtime' => 0,
                    'provider' => $provider,
                    'provider_message_id' => '',
                    'extra' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'createtime' => $now,
                    'updatetime' => $now,
                ]);

                $message = Db::table('chat_message')->where('id', $messageId)->first();
                $this->upsertConversationPair($fromId, $toId, $message);

                $outboxId = $this->createChatOutbox($message, 'message');

                $result = $this->formatMessage($message);
                $result['_deduplicated'] = false;
                $result['outbox_id'] = $outboxId;
                return $result;
            });
        } catch (\Throwable $e) {
            $existing = Db::table('chat_message')
                ->where('from_id', $fromId)
                ->where('client_msg_id', $clientMsgId)
                ->first();
            if ($existing) {
                $result = $this->formatMessageForUser($existing, $fromId);
                $result['_deduplicated'] = true;
                return $result;
            }
            throw $e;
        }
    }

    public function history(int $userId, int $peerId, int $lastTimestamp = 0, int $limit = 30, int $beforeId = 0): array
    {
        if ($userId <= 0 || $peerId <= 0) {
            throw new \InvalidArgumentException('invalid user');
        }

        $limit = max(1, min($limit, 100));
        $beforeTime = $lastTimestamp > 9999999999 ? (int)floor($lastTimestamp / 1000) : $lastTimestamp;
        $conversationKey = $this->conversationKey($userId, $peerId);
        $snapshotTime = time();

        $query = Db::table('chat_message')
            ->where('conversation_key', $conversationKey)
            ->where('status', '<>', 'deleted');

        if ($beforeId > 0) {
            $query->where('id', '<', $beforeId);
        } elseif ($beforeTime > 0) {
            $query->where('createtime', '<', $beforeTime);
        }

        $rows = $query->orderBy('id', 'desc')
            ->limit($limit)
            ->get()
            ->toArray();

        $messages = $this->formatMessages(array_reverse($rows), $userId);

        return [
            'content' => $messages,
            'next_cursor' => $messages ? (int)($messages[0]['message_id'] ?? 0) : 0,
            'server_time' => $snapshotTime,
        ];
    }

    public function authoritativeRealtimeEvent(int $userId, array $input): array
    {
        if ($userId <= 0) {
            throw new \RuntimeException('login error', 10001);
        }
        $event = strtolower(trim((string)($input['event'] ?? 'message')));
        $messageId = (int)($input['message_id'] ?? 0);
        if (!in_array($event, ['message', 'recall', 'read'], true) || $messageId <= 0) {
            throw new \InvalidArgumentException('invalid realtime event');
        }
        $proof = strtolower(trim((string)($input['event_proof'] ?? '')));
        $proofVersion = (int)($input['event_proof_v'] ?? 0);
        $proofSecret = $this->globalConfig->get('goeasy_user_secret', '');
        if (strlen($proofSecret) < 32) {
            throw new \RuntimeException('realtime event verification unavailable', 503);
        }
        $expectedProof = hash_hmac(
            'sha256',
            "goeasy-event-v1\n" . $event . "\n" . $messageId,
            $proofSecret
        );
        if ($proofVersion !== 1 || !preg_match('/^[a-f0-9]{64}$/', $proof) || !hash_equals($expectedProof, $proof)) {
            throw new \RuntimeException('realtime event not found', 404);
        }
        $this->assertRealtimeEventVerificationRate($userId, $messageId);

        $message = Db::table('chat_message')->where('id', $messageId)->first();
        if (!$message) {
            throw new \RuntimeException('realtime event not found', 404);
        }
        $fromId = (int)$this->rowValue($message, 'from_id', 0);
        $toId = (int)$this->rowValue($message, 'to_id', 0);
        if ($userId !== $fromId && $userId !== $toId) {
            throw new \RuntimeException('realtime event not found', 404);
        }

        if ($event === 'message') {
            if ($userId !== $toId || (string)$this->rowValue($message, 'status', '') === 'deleted') {
                throw new \RuntimeException('realtime event not found', 404);
            }
            return ['event' => 'message', 'message' => $this->formatMessageForUser($message, $userId)];
        }
        if ($event === 'recall') {
            if ($userId !== $toId || (string)$this->rowValue($message, 'status', '') !== 'recalled') {
                throw new \RuntimeException('realtime event not found', 404);
            }
            return ['event' => 'recall', 'message' => $this->formatMessageForUser($message, $userId)];
        }

        $readerId = $toId;
        $peerId = $fromId;
        if ($userId !== $peerId || (int)$this->rowValue($message, 'is_read', 0) !== 1) {
            throw new \RuntimeException('realtime event not found', 404);
        }
        return [
            'event' => 'read',
            'reader_id' => $readerId,
            'peer_id' => $peerId,
            'conversation' => [
                'reader_id' => $readerId,
                'peer_id' => $peerId,
                'read_up_to_id' => $messageId,
                'read_count' => 1,
            ],
        ];
    }

    private function assertRealtimeEventVerificationRate(int $userId, int $messageId): void
    {
        $key = $this->redisPrefix() . 'chat:realtime_event_verify:' . $userId . ':' . intdiv(time(), 60);
        try {
            $count = (int)$this->redis->incr($key);
            if ($count === 1) {
                $this->redis->expire($key, 120);
            }
            if ($count > 600) {
                throw new \RuntimeException('realtime event verification rate limited', 429);
            }
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \RuntimeException('realtime event verification unavailable', 503);
        }
    }

    public function sync(
        int $userId,
        int $peerId,
        int $afterId = 0,
        int $updatedAfter = 0,
        int $limit = 100,
        int $changedAfterTime = 0,
        int $changedAfterId = 0,
        int $changedBeforeId = 0,
        int $syncBefore = 0
    ): array
    {
        if ($userId <= 0 || $peerId <= 0) {
            throw new \InvalidArgumentException('invalid user');
        }

        $limit = max(1, min($limit, 200));
        $conversationKey = $this->conversationKey($userId, $peerId);
        $syncBefore = $syncBefore > 0 ? min($syncBefore, time()) : time();
        $changedBeforeId = $changedBeforeId > 0 ? min($changedBeforeId, max(0, $afterId)) : max(0, $afterId);
        $rowsById = [];

        $newRows = Db::table('chat_message')
            ->where('conversation_key', $conversationKey)
            ->where('status', '<>', 'deleted')
            ->where('id', '>', max(0, $afterId))
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->toArray();
        foreach ($newRows as $row) {
            $rowsById[(int)$this->rowValue($row, 'id', 0)] = $row;
        }

        // Existing messages can change because of read or recall events. The
        // overlap on the timestamp boundary is intentional; clients merge by id.
        $changedHasMore = false;
        $nextChangedTime = max(0, $changedAfterTime ?: $updatedAfter);
        $nextChangedId = max(0, $changedAfterId);
        if ($updatedAfter > 0 && $afterId > 0) {
            $changedQuery = Db::table('chat_message')
                ->where('conversation_key', $conversationKey)
                ->where('status', '<>', 'deleted')
                ->where('id', '<=', $changedBeforeId)
                ->where('updatetime', '<=', $syncBefore);
            $cursorTime = max($updatedAfter, $changedAfterTime);
            $cursorId = $changedAfterTime > 0 ? max(0, $changedAfterId) : 0;
            $changedQuery->where(function ($query) use ($cursorTime, $cursorId) {
                $query->where('updatetime', '>', $cursorTime)
                    ->orWhere(function ($sameSecond) use ($cursorTime, $cursorId) {
                        $sameSecond->where('updatetime', $cursorTime)->where('id', '>', $cursorId);
                    });
            });
            $changedRows = $changedQuery
                ->orderBy('updatetime')
                ->orderBy('id')
                ->limit($limit + 1)
                ->get()
                ->toArray();
            $changedHasMore = count($changedRows) > $limit;
            if ($changedHasMore) {
                $changedRows = array_slice($changedRows, 0, $limit);
            }
            foreach ($changedRows as $row) {
                $rowsById[(int)$this->rowValue($row, 'id', 0)] = $row;
            }
            if ($changedRows) {
                $lastChanged = end($changedRows);
                $nextChangedTime = (int)$this->rowValue($lastChanged, 'updatetime', $nextChangedTime);
                $nextChangedId = (int)$this->rowValue($lastChanged, 'id', $nextChangedId);
            }
        }

        ksort($rowsById, SORT_NUMERIC);
        $messages = $this->formatMessages(array_values($rowsById), $userId);
        $latestId = (int)Db::table('chat_message')
            ->where('conversation_key', $conversationKey)
            ->where('status', '<>', 'deleted')
            ->max('id');
        $newCursorId = $newRows ? (int)$this->rowValue(end($newRows), 'id', $afterId) : $afterId;
        $newHasMore = $latestId > $newCursorId;

        return [
            'content' => $messages,
            'latest_message_id' => $latestId,
            'has_more' => $newHasMore || $changedHasMore,
            'new_has_more' => $newHasMore,
            'changed_has_more' => $changedHasMore,
            'next_after_id' => $newCursorId,
            'next_changed_time' => $nextChangedTime,
            'next_changed_id' => $nextChangedId,
            'changed_before_id' => $changedBeforeId,
            'sync_before' => $syncBefore,
            'server_time' => time(),
        ];
    }

    public function conversations(int $userId, int $limit = 200): array
    {
        if ($userId <= 0) {
            throw new \RuntimeException('login error', 10001);
        }

        $limit = max(1, min($limit, 500));
        $rows = Db::table('chat_conversation')
            ->where('user_id', $userId)
            ->where('status', 'normal')
            ->orderBy('last_message_time', 'desc')
            ->limit($limit)
            ->get()
            ->toArray();

        $peerIds = array_values(array_unique(array_map(fn($row) => (int)$this->rowValue($row, 'peer_id', 0), $rows)));
        $users = $this->usersByIds($peerIds);
        $messageStatusMap = $this->messageStatusMap(array_values(array_unique(array_map(
            fn($row) => (int)$this->rowValue($row, 'last_message_id', 0),
            $rows
        ))));
        $conversations = [];

        foreach ($rows as $row) {
            $peerId = (int)$this->rowValue($row, 'peer_id', 0);
            $peer = $users[$peerId] ?? [];
            $lastMessageId = (int)$this->rowValue($row, 'last_message_id', 0);
            $lastMessageStatus = (string)($messageStatusMap[$lastMessageId]['status'] ?? 'normal');
            $lastMessageSender = (string)($messageStatusMap[$lastMessageId]['from_id'] ?? '');
            $lastPayload = $this->decodeJson((string)$this->rowValue($row, 'last_message_payload', '[]'));
            $lastMessage = [
                'id' => (string)$lastMessageId,
                'messageId' => (string)$lastMessageId,
                'message_id' => $lastMessageId,
                'type' => (string)$this->rowValue($row, 'last_message_type', ''),
                'payload' => $lastPayload,
                'timestamp' => ((int)$this->rowValue($row, 'last_message_time', 0)) * 1000,
                'recaller' => $lastMessageStatus === 'recalled' ? $lastMessageSender : '',
            ];

            $conversations[] = [
                'id' => (string)$this->rowValue($row, 'id', ''),
                'userId' => (string)$peerId,
                'userName' => (string)($peer['nickname'] ?? ''),
                'unread' => (int)$this->rowValue($row, 'unread_count', 0),
                'lastMessage' => $lastMessage,
                'data' => [
                    'avatar' => (string)($peer['avatar'] ?? ''),
                    'nickname' => (string)($peer['nickname'] ?? ''),
                    'gender' => (string)($peer['gender'] ?? ''),
                    'is_vip' => (string)($peer['is_vip'] ?? ''),
                    'is_auth' => (string)($peer['is_auth'] ?? ''),
                ],
                'hereNow' => 'offline',
            ];
        }

        $unreadTotal = (int)Db::table('chat_conversation')
            ->where('user_id', $userId)
            ->where('status', 'normal')
            ->sum('unread_count');

        return [
            'conversations' => $conversations,
            'unreadTotal' => $unreadTotal,
        ];
    }

    public function markRead(int $userId, int $peerId): array
    {
        if ($userId <= 0 || $peerId <= 0) {
            throw new \InvalidArgumentException('invalid user');
        }

        $now = time();
        $conversationKey = $this->conversationKey($userId, $peerId);

        $result = Db::transaction(function () use ($userId, $peerId, $conversationKey, $now) {
            $readUpToId = (int)Db::table('chat_message')
                ->where('conversation_key', $conversationKey)
                ->where('to_id', $userId)
                ->where('from_id', $peerId)
                ->where('is_read', 0)
                ->max('id');
            $readCount = Db::table('chat_message')
                ->where('conversation_key', $conversationKey)
                ->where('to_id', $userId)
                ->where('from_id', $peerId)
                ->where('is_read', 0)
                ->update([
                    'is_read' => 1,
                    'readtime' => $now,
                    'updatetime' => $now,
                ]);

            if ($readCount > 0) {
                Db::table('chat_conversation')
                    ->where('user_id', $userId)
                    ->where('peer_id', $peerId)
                    ->update([
                        'unread_count' => Db::raw('GREATEST(unread_count - ' . (int)$readCount . ', 0)'),
                        'updatetime' => $now,
                    ]);
            }

            $currentUnread = (int)Db::table('chat_conversation')
                ->where('user_id', $userId)
                ->where('peer_id', $peerId)
                ->value('unread_count');
            $data = [
                'userId' => (string)$peerId,
                'peer_id' => $peerId,
                'reader_id' => $userId,
                'read_count' => (int)$readCount,
                'read_up_to_id' => $readUpToId,
                'unread' => $currentUnread,
                'unreadTotal' => (int)Db::table('chat_conversation')
                    ->where('user_id', $userId)
                    ->where('status', 'normal')
                    ->sum('unread_count'),
            ];
            $data['outbox_id'] = $readCount > 0 && $readUpToId > 0
                ? $this->createEventOutbox(
                    'chat:read:' . $userId . ':' . $peerId . ':' . $readUpToId,
                    $readUpToId,
                    'read',
                    $data,
                    $conversationKey
                )
                : 0;
            return $data;
        });
        return $result;
    }

    public function recall(int $userId, int $messageId): array
    {
        if ($userId <= 0 || $messageId <= 0) {
            throw new \InvalidArgumentException('invalid message');
        }

        $now = time();
        return Db::transaction(function () use ($userId, $messageId, $now) {
            $message = Db::table('chat_message')->where('id', $messageId)->lockForUpdate()->first();
            if (!$message || (int)$this->rowValue($message, 'from_id', 0) !== $userId) {
                throw new \RuntimeException('message not found');
            }
            if ((string)$this->rowValue($message, 'status', '') !== 'recalled') {
                if (in_array((string)$this->rowValue($message, 'message_type', ''), self::FORBIDDEN_DIRECT_TYPES, true)) {
                    throw new \RuntimeException('gift messages cannot be recalled');
                }
                $recallSeconds = (int)$this->configValue('chat_recall_seconds');
                $recallSeconds = $recallSeconds > 0 ? $recallSeconds : (int)env('CHAT_RECALL_SECONDS', 120);
                if ($recallSeconds > 0 && $now - (int)$this->rowValue($message, 'createtime', 0) > $recallSeconds) {
                    throw new \RuntimeException('message recall window expired');
                }
                Db::table('chat_message')->where('id', $messageId)->update([
                    'status' => 'recalled',
                    'content' => '',
                    'payload' => '[]',
                    'extra' => '[]',
                    'updatetime' => $now,
                ]);
                Db::table('chat_conversation')->where('last_message_id', $messageId)->update([
                    'last_message_payload' => '[]',
                    'last_message_content' => '',
                    'updatetime' => $now,
                ]);
                Db::table('attachment')
                    ->where('user_id', $userId)
                    ->where('extparam', 'chat_claimed:' . $messageId)
                    ->update([
                        'extparam' => 'chat_recalled',
                        'updatetime' => $now,
                    ]);
            }

            $updated = Db::table('chat_message')->where('id', $messageId)->first();
            $result = $this->formatMessageForUser($updated, $userId);
            $result['outbox_id'] = $this->createEventOutbox(
                'chat:recall:' . $messageId,
                $messageId,
                'recall',
                $result,
                (string)$this->rowValue($updated, 'conversation_key', '')
            );
            return $result;
        });
    }

    public function conversationKey(int $userA, int $userB): string
    {
        $min = min($userA, $userB);
        $max = max($userA, $userB);
        return $min . ':' . $max;
    }

    public function reserveSendQuota(int $fromId, int $toId, string $messageType): bool
    {
        $this->assertSendRate($fromId);
        $sender = Db::table('user')
            ->where('id', $fromId)
            ->select('id', 'status', 'have_exit', 'nomessage', 'is_vip', 'forever_on')
            ->first();
        if (!$sender) {
            throw new \RuntimeException('sender not found', 10001);
        }

        $receiver = Db::table('user')
            ->where('id', $toId)
            ->select('id', 'status', 'have_exit', 'forever_on')
            ->first();
        if (!$receiver) {
            throw new \InvalidArgumentException('receiver not found');
        }

        $this->assertUserCanChat($sender, true);
        $this->assertUserCanChat($receiver, false);

        $serviceInvolved = $this->isCustomerServiceChat($fromId, $toId, $sender, $receiver);
        if ((int)$this->rowValue($sender, 'nomessage', 0) === 1 && !$serviceInvolved) {
            throw new \RuntimeException('user muted', 10003);
        }

        if ($this->isBlocked($toId, $fromId)) {
            throw new \RuntimeException('blocked by receiver', 10004);
        }
        if ($this->isBlocked($fromId, $toId)) {
            throw new \RuntimeException('receiver is blocked', 10004);
        }

        if ($messageType === 'tips' && !$serviceInvolved) {
            throw new \RuntimeException('tips message forbidden', 10007);
        }

        if ($serviceInvolved || (string)$this->rowValue($sender, 'is_vip', 'three') === 'one') {
            return false;
        }

        $limit = $this->dailyFreeLimit();
        if ($limit <= 0) {
            throw new \RuntimeException('free chat quota not configured', 10005);
        }

        $todayKey = $this->redisPrefix() . 'daily_messages_' . $fromId;
        $today = date('Ymd');
        $newCount = (int)$this->redis->hIncrBy($todayKey, $today, 1);
        $this->redis->expire($todayKey, $this->dailyQuotaTtl());

        if ($newCount > $limit) {
            $this->redis->hIncrBy($todayKey, $today, -1);
            throw new \RuntimeException('free chat quota exhausted', 10005);
        }

        return true;
    }

    public function releaseSendQuota(int $fromId): void
    {
        try {
            $todayKey = $this->redisPrefix() . 'daily_messages_' . $fromId;
            $today = date('Ymd');
            $current = (int)$this->redis->hGet($todayKey, $today);
            if ($current > 0) {
                $this->redis->hIncrBy($todayKey, $today, -1);
            }
        } catch (\Throwable $e) {
        }
    }

    private function assertUserCanChat($user, bool $isSender): void
    {
        $status = (string)$this->rowValue($user, 'status', '');
        $haveExit = (int)$this->rowValue($user, 'have_exit', 0);
        if ($status !== 'normal' || $haveExit !== 0) {
            throw new \RuntimeException($isSender ? 'sender unavailable' : 'receiver unavailable', 10002);
        }
    }

    private function isCustomerServiceChat(int $fromId, int $toId, $sender, $receiver): bool
    {
        $serviceId = $this->customerServiceId();
        if ($serviceId > 0 && ($fromId === $serviceId || $toId === $serviceId)) {
            return true;
        }

        return (string)$this->rowValue($sender, 'forever_on', '0') === '2'
            || (string)$this->rowValue($receiver, 'forever_on', '0') === '2';
    }

    private function customerServiceId(): int
    {
        $value = $this->configValue('set_customer_service');
        return (int)$value;
    }

    private function dailyFreeLimit(): int
    {
        return (int)$this->configValue('times_debutante');
    }

    private function configValue(string $name): string
    {
        $value = false;
        try {
            $value = $this->redis->hGet($this->redisPrefix() . 'global_config', $name);
        } catch (\Throwable $e) {
        }

        if ($value !== false && $value !== null && $value !== '') {
            return (string)$value;
        }

        $dbValue = Db::table('config')->where('name', $name)->value('value');
        return $dbValue === null ? '' : (string)$dbValue;
    }

    private function isBlocked(int $fromId, int $toId): bool
    {
        try {
            $redisValue = $this->redis->sIsMember($this->redisPrefix() . 'forbid_user_' . $fromId, (string)$toId);
            if ($redisValue) {
                return true;
            }
        } catch (\Throwable $e) {
        }

        return Db::table('forbid_user')
            ->where('from_id', $fromId)
            ->where('to_id', $toId)
            ->exists();
    }

    private function redisPrefix(): string
    {
        return (string)env('redis_prefix', '');
    }

    private function dailyQuotaTtl(): int
    {
        return max((strtotime('tomorrow') - time()) + 86400, 86400);
    }

    private function upsertConversationPair(int $fromId, int $toId, $message): void
    {
        $rows = [
            ['user_id' => $fromId, 'peer_id' => $toId, 'increase_unread' => false],
            ['user_id' => $toId, 'peer_id' => $fromId, 'increase_unread' => true],
        ];
        usort($rows, fn(array $left, array $right) => $left['user_id'] <=> $right['user_id']);
        foreach ($rows as $row) {
            $this->upsertConversation(
                (int)$row['user_id'],
                (int)$row['peer_id'],
                $message,
                (bool)$row['increase_unread']
            );
        }
    }

    private function upsertConversation(int $userId, int $peerId, $message, bool $increaseUnread): void
    {
        $now = time();
        $data = [
            'last_message_id' => (int)$this->rowValue($message, 'id', 0),
            'last_message_type' => (string)$this->rowValue($message, 'message_type', ''),
            'last_message_payload' => (string)$this->rowValue($message, 'payload', ''),
            'last_message_content' => (string)$this->rowValue($message, 'content', ''),
            'last_message_time' => (int)$this->rowValue($message, 'createtime', $now),
            'status' => 'normal',
            'updatetime' => $now,
        ];

        $data['user_id'] = $userId;
        $data['peer_id'] = $peerId;
        $data['unread_count'] = $increaseUnread ? 1 : 0;
        $data['createtime'] = $now;

        // insertOrIgnore makes the first conversation creation atomic. The
        // duplicate path only updates message metadata and increments unread,
        // so concurrent first messages cannot overwrite unread_count with 1.
        $inserted = Db::table('chat_conversation')->insertOrIgnore($data);
        if ($inserted === 1) {
            return;
        }

        Db::table('chat_conversation')
            ->where('user_id', $userId)
            ->where('peer_id', $peerId)
            ->where('last_message_id', '<=', $data['last_message_id'])
            ->update([
                'last_message_id' => $data['last_message_id'],
                'last_message_type' => $data['last_message_type'],
                'last_message_payload' => $data['last_message_payload'],
                'last_message_content' => $data['last_message_content'],
                'last_message_time' => $data['last_message_time'],
                'status' => $data['status'],
                'updatetime' => $data['updatetime'],
            ]);
        if ($increaseUnread) {
            Db::table('chat_conversation')
                ->where('user_id', $userId)
                ->where('peer_id', $peerId)
                ->increment('unread_count', 1, ['updatetime' => $now]);
        }
    }

    private function createChatOutbox($message, string $eventType): int
    {
        $messageId = (int)$this->rowValue($message, 'id', 0);
        if ($messageId <= 0) {
            throw new \RuntimeException('chat message id missing');
        }

        return $this->createEventOutbox(
            'chat:' . $eventType . ':' . $messageId,
            $messageId,
            $eventType,
            $this->formatMessage($message),
            (string)$this->rowValue($message, 'conversation_key', '')
        );
    }

    private function createEventOutbox(
        string $eventId,
        int $messageId,
        string $eventType,
        array $eventPayload,
        string $conversationKey
    ): int
    {
        if ($conversationKey === '') {
            throw new \RuntimeException('chat outbox conversation key missing');
        }
        $payload = json_encode($eventPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) {
            throw new \RuntimeException('chat outbox payload encode failed');
        }

        $now = time();
        Db::table('chat_outbox_sequence')->insertOrIgnore([
            'conversation_key' => $conversationKey,
            'last_sequence' => 0,
            'createtime' => $now,
            'updatetime' => $now,
        ]);
        $sequenceRow = Db::table('chat_outbox_sequence')
            ->where('conversation_key', $conversationKey)
            ->lockForUpdate()
            ->first();
        if (!$sequenceRow) {
            throw new \RuntimeException('chat outbox sequence row missing');
        }
        $conversationSequence = (int)$this->rowValue($sequenceRow, 'last_sequence', 0) + 1;
        $sequenceUpdated = Db::table('chat_outbox_sequence')
            ->where('conversation_key', $conversationKey)
            ->update([
                'last_sequence' => $conversationSequence,
                'updatetime' => $now,
            ]);
        if ($conversationSequence <= 0 || $sequenceUpdated !== 1) {
            throw new \RuntimeException('chat outbox sequence allocation failed');
        }

        $outboxInserted = Db::table('chat_outbox')->insertOrIgnore([
            'event_id' => $eventId,
            'message_id' => $messageId,
            'event_type' => $eventType,
            'conversation_key' => $conversationKey,
            'conversation_sequence' => $conversationSequence,
            'payload' => $payload,
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $now,
            'last_error' => '',
            'createtime' => $now,
            'updatetime' => $now,
        ]);

        if ($outboxInserted !== 1) {
            $existingId = (int)Db::table('chat_outbox')->where('event_id', $eventId)->value('id');
            if ($existingId <= 0) {
                throw new \RuntimeException('chat outbox event insert failed');
            }
            return $existingId;
        }

        return (int)Db::table('chat_outbox')->where('event_id', $eventId)->value('id');
    }

    private function formatMessage($row): array
    {
        $id = (int)$this->rowValue($row, 'id', 0);
        $type = (string)$this->rowValue($row, 'message_type', 'text');
        $payload = $this->decodeJson((string)$this->rowValue($row, 'payload', '[]'));
        $status = (string)$this->rowValue($row, 'status', 'normal');

        return [
            'id' => (string)$id,
            'messageId' => (string)$id,
            'message_id' => $id,
            // The single MySQL primary key is globally monotonic and therefore
            // also monotonic for each conversation. It is exposed as the client
            // ordering cursor; Outbox delivery has its own per-conversation sequence.
            'conversation_seq' => $id,
            'clientMsgId' => (string)$this->rowValue($row, 'client_msg_id', ''),
            'client_msg_id' => (string)$this->rowValue($row, 'client_msg_id', ''),
            'type' => $type,
            'message_type' => $type,
            'payload' => $payload,
            'content' => (string)$this->rowValue($row, 'content', ''),
            'senderId' => (string)$this->rowValue($row, 'from_id', ''),
            'receiverId' => (string)$this->rowValue($row, 'to_id', ''),
            'from_id' => (int)$this->rowValue($row, 'from_id', 0),
            'to_id' => (int)$this->rowValue($row, 'to_id', 0),
            'timestamp' => ((int)$this->rowValue($row, 'createtime', 0)) * 1000,
            'createtime' => (int)$this->rowValue($row, 'createtime', 0),
            'is_read' => (int)$this->rowValue($row, 'is_read', 0),
            'read' => (int)$this->rowValue($row, 'is_read', 0) === 1,
            'delivered' => false,
            'status' => $status,
            'recaller' => $status === 'recalled' ? (string)$this->rowValue($row, 'from_id', '') : '',
            'provider' => (string)$this->rowValue($row, 'provider', 'goeasy'),
        ];
    }

    private function formatMessages(array $rows, int $userId): array
    {
        $sentIds = [];
        $recipientByMessageId = [];
        foreach ($rows as $row) {
            $id = (int)$this->rowValue($row, 'id', 0);
            if ($id > 0 && (int)$this->rowValue($row, 'from_id', 0) === $userId) {
                $sentIds[] = $id;
                $recipientByMessageId[$id] = (int)$this->rowValue($row, 'to_id', 0);
            }
        }

        $delivered = [];
        if ($sentIds) {
            $recipientIds = array_values(array_unique(array_filter($recipientByMessageId)));
            $acknowledgedIds = Db::table('chat_message_ack')
                ->whereIn('message_id', array_values(array_unique($sentIds)))
                ->whereIn('user_id', $recipientIds)
                ->distinct()
                ->select('message_id', 'user_id')
                ->get()
                ->toArray();
            foreach ($acknowledgedIds as $ack) {
                $messageId = (int)$this->rowValue($ack, 'message_id', 0);
                if ($messageId > 0 && (int)$this->rowValue($ack, 'user_id', 0) === ($recipientByMessageId[$messageId] ?? 0)) {
                    $delivered[$messageId] = true;
                }
            }
        }

        return array_map(function ($row) use ($delivered): array {
            $message = $this->formatMessage($row);
            $message['delivered'] = !empty($message['read']) || !empty($delivered[(int)$message['message_id']]);
            return $message;
        }, $rows);
    }

    private function formatMessageForUser($row, int $userId): array
    {
        $message = $this->formatMessage($row);
        if (!empty($message['read'])) {
            $message['delivered'] = true;
            return $message;
        }
        if ((int)$message['from_id'] !== $userId || (int)$message['message_id'] <= 0) {
            return $message;
        }
        $message['delivered'] = Db::table('chat_message_ack')
            ->where('message_id', (int)$message['message_id'])
            ->where('user_id', (int)$message['to_id'])
            ->exists();
        return $message;
    }

    private function realtimeProvider(): string
    {
        $provider = strtolower(trim($this->globalConfig->get('im_realtime_provider', 'goeasy')));
        return in_array($provider, ['self', 'hybrid', 'goeasy'], true) ? $provider : 'goeasy';
    }

    private function normalizePayload($payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }
        if (is_object($payload)) {
            return (array)$payload;
        }
        $payload = trim((string)$payload);
        if ($payload === '') {
            return [];
        }
        $decoded = json_decode($payload, true);
        return is_array($decoded) ? $decoded : ['text' => $payload];
    }

    private function validatePayload(string $messageType, array $payload): void
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || strlen($encoded) > (int)env('CHAT_MAX_PAYLOAD_BYTES', 65536)) {
            throw new \InvalidArgumentException('message payload too large');
        }

        if (!in_array($messageType, ['image', 'video'], true)) {
            return;
        }

        $urls = [];
        $this->collectPayloadUrls($payload, $urls);
        if (!$urls) {
            throw new \InvalidArgumentException('media url missing');
        }

        $allowedHosts = array_values(array_filter(array_map('trim', explode(',', $this->configValue('media_allowed_hosts') ?: (string)env('MEDIA_ALLOWED_HOSTS', '')))));
        $appEnv = strtolower((string)env('APP_ENV', 'dev'));
        $production = in_array($appEnv, ['prod', 'production'], true);
        if ($production && !$allowedHosts) {
            throw new \RuntimeException('media allowed hosts not configured');
        }

        foreach ($urls as $url) {
            if (str_starts_with($url, '/')) {
                continue;
            }
            $parts = parse_url($url);
            $scheme = strtolower((string)($parts['scheme'] ?? ''));
            $host = strtolower((string)($parts['host'] ?? ''));
            if (!in_array($scheme, $production ? ['https'] : ['http', 'https'], true) || $host === '') {
                throw new \InvalidArgumentException('invalid media url');
            }
            if ($allowedHosts && !in_array($host, array_map('strtolower', $allowedHosts), true)) {
                throw new \InvalidArgumentException('media host not allowed');
            }
        }
    }

    private function collectPayloadUrls(array $payload, array &$urls): void
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $this->collectPayloadUrls($value, $urls);
                continue;
            }
            if (is_string($value) && stripos((string)$key, 'url') !== false && trim($value) !== '') {
                $urls[] = trim($value);
            }
        }
    }

    private function claimChatAttachments(int $userId, int $messageId, string $messageType, array $payload, int $now, bool $required): void
    {
        if (!in_array($messageType, ['image', 'video'], true)) {
            return;
        }
        $urls = [];
        $this->collectPayloadUrls($payload, $urls);
        $paths = [];
        foreach ($urls as $url) {
            $path = parse_url($url, PHP_URL_PATH);
            if (!is_string($path) || !str_starts_with($path, '/uploads/')) {
                continue;
            }
            $paths[] = $path;
        }
        $paths = array_values(array_unique($paths));
        if (!$paths && $required) {
            throw new \RuntimeException('chat attachment path missing');
        }
        if (!$paths) {
            return;
        }

        $claimed = Db::table('attachment')
            ->where('user_id', $userId)
            ->where('extparam', 'chat_pending')
            ->whereIn('url', $paths)
            ->update([
                'extparam' => 'chat_claimed:' . $messageId,
                'updatetime' => $now,
            ]);
        if ($claimed < 1 && $required) {
            throw new \RuntimeException('chat attachment not owned by sender');
        }
    }

    private function assertContentAllowed(string $messageType, string $content, array $payload): void
    {
        if ($messageType !== 'text') {
            return;
        }

        $text = (string)($payload['text'] ?? $content);
        $words = array_values(array_filter(array_map('trim', explode(',', $this->configValue('chat_forbidden_words')))));
        foreach ($words as $word) {
            if ($word !== '' && mb_stripos($text, $word, 0, 'UTF-8') !== false) {
                throw new \RuntimeException('message contains forbidden content', 10008);
            }
        }
    }

    private function assertSendRate(int $fromId): void
    {
        $limit = (int)$this->configValue('chat_send_rate_limit');
        $limit = $limit > 0 ? $limit : (int)env('CHAT_SEND_RATE_LIMIT', 10);
        if ($limit <= 0) {
            return;
        }

        $key = $this->redisPrefix() . 'chat_rate:' . $fromId . ':' . time();
        $count = (int)$this->redis->incr($key);
        if ($count === 1) {
            $this->redis->expire($key, 2);
        }
        if ($count > $limit) {
            throw new \RuntimeException('message rate limit exceeded', 10009);
        }
    }

    private function previewText(string $content, string $messageType, array $payload): string
    {
        if ($content === '' && $messageType === 'text') {
            $content = (string)($payload['text'] ?? '');
        }
        if ($content === '') {
            $map = [
                'image' => '[image]',
                'video' => '[video]',
                'gift' => '[gift]',
                'liwu' => '[gift]',
                'tips' => (string)($payload['tipsText'] ?? '[tips]'),
            ];
            $content = $map[$messageType] ?? '[' . $messageType . ']';
        }
        return mb_substr($content, 0, 1000, 'UTF-8');
    }

    private function usersByIds(array $ids): array
    {
        if (!$ids) {
            return [];
        }

        $rows = Db::table('user')
            ->whereIn('id', $ids)
            ->select('id', 'nickname', 'avatar', 'gender', 'is_vip', 'is_auth')
            ->get()
            ->toArray();
        $users = [];
        foreach ($rows as $row) {
            $id = (int)$this->rowValue($row, 'id', 0);
            $avatar = (string)$this->rowValue($row, 'avatar', '');
            $users[$id] = [
                'nickname' => (string)$this->rowValue($row, 'nickname', ''),
                'avatar' => function_exists('get_avatar') ? get_avatar($avatar) : $avatar,
                'gender' => (string)$this->rowValue($row, 'gender', ''),
                'is_vip' => (string)$this->rowValue($row, 'is_vip', ''),
                'is_auth' => (string)$this->rowValue($row, 'is_auth', ''),
            ];
        }
        return $users;
    }

    private function messageStatusMap(array $ids): array
    {
        $ids = array_values(array_filter(array_unique($ids)));
        if (!$ids) {
            return [];
        }

        $rows = Db::table('chat_message')
            ->whereIn('id', $ids)
            ->select('id', 'status', 'from_id')
            ->get()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$this->rowValue($row, 'id', 0)] = [
                'status' => (string)$this->rowValue($row, 'status', 'normal'),
                'from_id' => (int)$this->rowValue($row, 'from_id', 0),
            ];
        }
        return $map;
    }

    private function decodeJson(string $json): array
    {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function rowValue($row, string $key, $default = null)
    {
        if (is_array($row)) {
            return $row[$key] ?? $default;
        }
        if (is_object($row) && isset($row->{$key})) {
            return $row->{$key};
        }
        return $default;
    }
}
