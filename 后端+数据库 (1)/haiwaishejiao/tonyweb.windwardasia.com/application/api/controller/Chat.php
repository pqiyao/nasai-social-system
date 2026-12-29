<?php

namespace app\api\controller;

use app\common\controller\Api;
use think\Db;

class Chat extends Api
{
    protected $noNeedLogin = [];
    protected $noNeedRight = '*';

    protected function _initialize()
    {
        $this->error('Not Found', null, 404);
    }

    protected function nowMs()
    {
        return (int) round(microtime(true) * 1000);
    }

    protected function userId()
    {
        return (int) $this->auth->id;
    }

    protected function conversationKey($a, $b)
    {
        $a = (int) $a;
        $b = (int) $b;
        return $a < $b ? $a . ':' . $b : $b . ':' . $a;
    }

    protected function decodePayload($payload)
    {
        if (is_array($payload)) {
            return $payload;
        }
        $payload = htmlspecialchars_decode((string) $payload, ENT_QUOTES);
        $data = json_decode($payload, true);
        return is_array($data) ? $data : [];
    }

    protected function previewContent($type, array $payload, $content = '')
    {
        $content = htmlspecialchars_decode((string) $content, ENT_QUOTES);
        if ($content !== '') {
            return mb_substr($content, 0, 500, 'UTF-8');
        }
        if ($type === 'text') {
            return mb_substr((string) ($payload['text'] ?? ''), 0, 500, 'UTF-8');
        }
        if ($type === 'image') {
            return '图片';
        }
        if ($type === 'video') {
            return '视频';
        }
        if ($type === 'liwu') {
            return '礼物';
        }
        if ($type === 'tips') {
            return (string) ($payload['tipsText'] ?? '违规提示');
        }
        return $type;
    }

    protected function formatMessage(array $row)
    {
        $payload = $this->decodePayload($row['payload'] ?? '');
        $status = $row['status'] ?? 'normal';
        $message = [
            'id' => (string) $row['id'],
            'messageId' => (string) $row['id'],
            'message_id' => (int) $row['id'],
            'clientMsgId' => (string) ($row['client_msg_id'] ?? ''),
            'client_msg_id' => (string) ($row['client_msg_id'] ?? ''),
            'type' => (string) ($row['message_type'] ?? 'text'),
            'payload' => $payload,
            'senderId' => (string) ($row['from_id'] ?? 0),
            'receiverId' => (string) ($row['to_id'] ?? 0),
            'timestamp' => (int) ($row['createtime'] ?? 0),
            'read' => (int) ($row['is_read'] ?? 0) === 1,
            'status' => $status,
        ];
        if ($status === 'recalled') {
            $message['recaller'] = true;
        }
        return $message;
    }

    protected function formatConversation(array $row, array $peer = [])
    {
        $lastPayload = $this->decodePayload($row['last_message_payload'] ?? '');
        $lastMessage = [
            'id' => (string) ($row['last_message_id'] ?? 0),
            'messageId' => (string) ($row['last_message_id'] ?? 0),
            'type' => (string) ($row['last_message_type'] ?? ''),
            'payload' => $lastPayload,
            'timestamp' => (int) ($row['last_message_time'] ?? 0),
        ];
        if (($row['last_message_type'] ?? '') === 'recall') {
            $lastMessage['recaller'] = true;
        }
        return [
            'id' => (string) $row['peer_id'],
            'userId' => (string) $row['peer_id'],
            'userName' => (string) ($peer['nickname'] ?? ''),
            'data' => [
                'avatar' => (string) ($peer['avatar'] ?? ''),
                'nickname' => (string) ($peer['nickname'] ?? ''),
            ],
            'lastMessage' => $lastMessage,
            'unread' => (int) ($row['unread_count'] ?? 0),
            'unreadCount' => (int) ($row['unread_count'] ?? 0),
        ];
    }

    protected function upsertConversation($userId, $peerId, array $message, $unreadIncrement)
    {
        $now = $this->nowMs();
        $where = ['user_id' => (int) $userId, 'peer_id' => (int) $peerId];
        $row = Db::name('chat_conversation')->where($where)->find();
        $data = [
            'last_message_id' => (int) $message['id'],
            'last_message_type' => (string) $message['message_type'],
            'last_message_payload' => (string) $message['payload'],
            'last_message_content' => (string) $message['content'],
            'last_message_time' => (int) $message['createtime'],
            'status' => 'normal',
            'updatetime' => $now,
        ];
        if ($row) {
            Db::name('chat_conversation')->where($where)->update($data);
            if ($unreadIncrement) {
                Db::name('chat_conversation')->where($where)->setInc('unread_count');
            }
            return;
        }
        $data = array_merge($where, $data, [
            'unread_count' => $unreadIncrement ? 1 : 0,
            'createtime' => $now,
        ]);
        Db::name('chat_conversation')->insert($data);
    }

    protected function pushToUid($uid, array $payload)
    {
        try {
            $autoload = ROOT_PATH . 'extend/GatewayWorker/vendor/autoload.php';
            if (!is_file($autoload)) {
                return false;
            }
            require_once $autoload;
            \GatewayWorker\Lib\Gateway::$registerAddress = '127.0.0.1:1338';
            \GatewayWorker\Lib\Gateway::sendToUid((string) $uid, json_encode($payload, JSON_UNESCAPED_UNICODE));
            return true;
        } catch (\Exception $e) {
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function send()
    {
        $fromId = $this->userId();
        $toId = (int) $this->request->post('to_user_id/d', 0);
        $type = (string) $this->request->post('message_type/s', 'text');
        $clientMsgId = (string) $this->request->post('client_msg_id/s', '');
        $payload = $this->decodePayload($this->request->post('payload', ''));
        $content = $this->previewContent($type, $payload, $this->request->post('content', ''));

        if (!$toId || $toId === $fromId) {
            $this->error('聊天对象异常');
        }
        if ($clientMsgId === '') {
            $clientMsgId = $fromId . '_' . $this->nowMs() . '_' . mt_rand(1000, 9999);
        }

        $sender = Db::name('user')->where('id', $fromId)->field('id,nickname,avatar,nomessage,status')->find();
        $receiver = Db::name('user')->where('id', $toId)->field('id,nickname,avatar,status')->find();
        if (!$receiver || $receiver['status'] !== 'normal') {
            $this->error('聊天对象不存在或状态异常');
        }
        if ($sender && (int) ($sender['nomessage'] ?? 0) === 1) {
            $this->error('你已被禁言');
        }
        $blocked = Db::name('forbid_user')->where(['from_id' => $toId, 'to_id' => $fromId])->count();
        if ($blocked) {
            $this->error('您已被对方拉黑');
        }

        $exists = Db::name('chat_message')->where(['from_id' => $fromId, 'client_msg_id' => $clientMsgId])->find();
        if ($exists) {
            $this->success('ok', $this->formatMessage($exists));
        }

        $now = $this->nowMs();
        $message = [
            'conversation_key' => $this->conversationKey($fromId, $toId),
            'client_msg_id' => $clientMsgId,
            'from_id' => $fromId,
            'to_id' => $toId,
            'message_type' => $type,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'content' => $content,
            'status' => 'normal',
            'is_read' => 0,
            'readtime' => 0,
            'createtime' => $now,
            'updatetime' => $now,
        ];

        Db::startTrans();
        try {
            $message['id'] = Db::name('chat_message')->insertGetId($message);
            $this->upsertConversation($fromId, $toId, $message, false);
            $this->upsertConversation($toId, $fromId, $message, true);
            Db::name('chat_log')->insert([
                'from_id' => $fromId,
                'to_id' => $toId,
                'nickname' => $receiver['nickname'] ?? '',
                'text' => $content,
                'createtime' => (int) floor($now / 1000),
                'read' => 0,
            ]);
            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }

        $formatted = $this->formatMessage($message);
        $this->pushToUid($toId, [
            'type' => 'private_message_received',
            'data' => $formatted,
        ]);
        $this->success('ok', $formatted);
    }

    public function history()
    {
        $userId = $this->userId();
        $peerId = (int) $this->request->post('user_id/d', 0);
        $lastTimestamp = (int) $this->request->post('last_timestamp/d', 0);
        $limit = (int) $this->request->post('limit/d', 30);
        $limit = max(1, min($limit, 100));
        if (!$peerId) {
            $this->error('聊天对象异常');
        }

        $query = Db::name('chat_message')
            ->where('conversation_key', $this->conversationKey($userId, $peerId));
        if ($lastTimestamp > 0) {
            $query->where('createtime', '<', $lastTimestamp);
        }
        $rows = $query->order('createtime desc,id desc')->limit($limit)->select();
        $rows = array_reverse($rows);
        $messages = array_map(function ($row) {
            return $this->formatMessage($row);
        }, $rows);

        $this->success('ok', [
            'content' => $messages,
            'hasMore' => count($rows) === $limit,
        ]);
    }

    public function conversations()
    {
        $userId = $this->userId();
        $limit = (int) $this->request->post('limit/d', 100);
        $limit = max(1, min($limit, 500));
        $rows = Db::name('chat_conversation')
            ->where(['user_id' => $userId, 'status' => 'normal'])
            ->order('last_message_time desc,id desc')
            ->limit($limit)
            ->select();

        $peerIds = array_values(array_unique(array_map(function ($row) {
            return (int) $row['peer_id'];
        }, $rows)));
        $users = [];
        if ($peerIds) {
            $userRows = Db::name('user')->where('id', 'in', $peerIds)->field('id,nickname,avatar')->select();
            foreach ($userRows as $user) {
                $users[(int) $user['id']] = $user;
            }
        }

        $conversations = [];
        $unreadTotal = 0;
        foreach ($rows as $row) {
            $unreadTotal += (int) ($row['unread_count'] ?? 0);
            $conversations[] = $this->formatConversation($row, $users[(int) $row['peer_id']] ?? []);
        }

        $this->success('ok', [
            'conversations' => $conversations,
            'unreadTotal' => $unreadTotal,
        ]);
    }

    public function mark_read()
    {
        $userId = $this->userId();
        $peerId = (int) $this->request->post('user_id/d', 0);
        if (!$peerId) {
            $this->error('聊天对象异常');
        }
        $now = $this->nowMs();
        Db::name('chat_message')
            ->where([
                'from_id' => $peerId,
                'to_id' => $userId,
                'status' => 'normal',
                'is_read' => 0,
            ])
            ->update(['is_read' => 1, 'readtime' => $now, 'updatetime' => $now]);
        Db::name('chat_conversation')
            ->where(['user_id' => $userId, 'peer_id' => $peerId])
            ->update(['unread_count' => 0, 'updatetime' => $now]);
        $this->pushToUid($peerId, [
            'type' => 'messages_read',
            'data' => [
                'readerId' => (string) $userId,
                'peerId' => (string) $peerId,
                'timestamp' => $now,
            ],
        ]);
        $this->success('ok', ['readtime' => $now]);
    }

    public function recall()
    {
        $userId = $this->userId();
        $messageId = (int) $this->request->post('message_id/d', 0);
        if (!$messageId) {
            $this->error('消息异常');
        }
        $message = Db::name('chat_message')->where('id', $messageId)->find();
        if (!$message || (int) $message['from_id'] !== $userId) {
            $this->error('消息不存在或无权撤回');
        }
        if (($message['status'] ?? '') === 'recalled') {
            $this->success('ok', $this->formatMessage($message));
        }
        $now = $this->nowMs();
        Db::name('chat_message')->where('id', $messageId)->update([
            'status' => 'recalled',
            'updatetime' => $now,
        ]);
        $message['status'] = 'recalled';
        $message['updatetime'] = $now;

        Db::name('chat_conversation')
            ->where('last_message_id', $messageId)
            ->update([
                'last_message_type' => 'recall',
                'last_message_content' => '撤回了一条消息',
                'updatetime' => $now,
            ]);

        $formatted = $this->formatMessage($message);
        $event = ['type' => 'message_recalled', 'data' => [$formatted]];
        $this->pushToUid((int) $message['from_id'], $event);
        $this->pushToUid((int) $message['to_id'], $event);
        $this->success('ok', $formatted);
    }
}
