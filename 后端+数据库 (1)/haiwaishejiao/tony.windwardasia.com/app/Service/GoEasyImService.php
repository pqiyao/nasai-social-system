<?php

declare(strict_types=1);

namespace App\Service;

use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\Redis\Redis;

class GoEasyImService
{
    #[Inject]
    private Redis $redis;

    public function sendPrivateMessage(array $message): array
    {
        return $this->sendPrivateEvent(
            (int)($message['from_id'] ?? $message['senderId'] ?? 0),
            (int)($message['to_id'] ?? $message['receiverId'] ?? 0),
            $this->messagePayload($message)
        );
    }

    public function realtimeUserId(int $userId, string $installationId = ''): string
    {
        if ($userId <= 0) {
            throw new \InvalidArgumentException('invalid GoEasy user');
        }

        $secret = $this->identitySecret();
        if ($secret === '') {
            throw new \RuntimeException('GoEasy user identity secret not configured');
        }

		if ($installationId !== '') {
			if (!preg_match('/^[A-Za-z0-9_-]{16,80}$/', $installationId)) {
				throw new \InvalidArgumentException('invalid GoEasy installation identity');
			}
			return 'd_' . substr(hash_hmac('sha256', "device\n{$userId}\n{$installationId}", $secret), 0, 40);
		}

        return 'u_' . substr(hash_hmac('sha256', "account\n{$userId}", $secret), 0, 40);
    }

    public function isConfigured(): bool
    {
        return trim($this->configValue('goeasy_rest_appkey', (string)env('GOEASY_REST_APPKEY', env('GOEASY_APPKEY', '')))) !== ''
            && $this->identitySecret() !== '';
    }

    public function createOtp(): string
    {
        $secret = trim($this->configValue('goeasy_otp_secret', (string)env('GOEASY_OTP_SECRET', '')));
        if (strlen($secret) !== 16) {
            return '';
        }
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $milliseconds = (int)floor(microtime(true) * 1000);
            $uniqueKey = $this->redisPrefix() . 'goeasy:otp_millisecond:' . $milliseconds;
            try {
                if (!$this->redis->set($uniqueKey, '1', ['NX', 'EX' => 10])) {
                    usleep(1000);
                    continue;
                }
            } catch (\Throwable $e) {
                return '';
            }
            $otp = openssl_encrypt('000' . $milliseconds, 'AES-128-ECB', $secret, OPENSSL_ZERO_PADDING, '');
            return is_string($otp) ? $otp : '';
        }
        return '';
    }

    public function sendRecall(array $message): array
    {
        return $this->sendPrivateEvent(
            (int)($message['from_id'] ?? $message['senderId'] ?? 0),
            (int)($message['to_id'] ?? $message['receiverId'] ?? 0),
            [
                'event' => 'message_recalled',
                'message_id' => (int)($message['message_id'] ?? $message['id'] ?? 0),
            ]
        );
    }

    public function sendRead(int $readerId, int $peerId, array $data): array
    {
        return $this->sendPrivateEvent(
            $readerId,
            $peerId,
            [
                'event' => 'messages_read',
                'message_id' => (int)($data['read_up_to_id'] ?? 0),
            ]
        );
    }

    private function sendPrivateEvent(int $fromId, int $toId, $eventPayload): array
    {
        $appKey = $this->configValue('goeasy_rest_appkey', (string)env('GOEASY_REST_APPKEY', env('GOEASY_APPKEY', '')));
        $host = $this->normalizeRestHost($this->configValue('goeasy_rest_host', (string)env('GOEASY_REST_HOST', 'rest-singapore.goeasy.io')));
        if ($appKey === '' || $this->identitySecret() === '') {
            return [
                'sent' => false,
                'reason' => 'goeasy_not_configured',
            ];
        }

        if ($fromId <= 0 || $toId <= 0) {
            return [
                'sent' => false,
                'reason' => 'invalid_user',
            ];
        }

		$epoch = max(1, (int)$this->configValue('im_realtime_provider_epoch', '1'));
		$identityMode = strtolower(trim($this->configValue('goeasy_identity_mode', 'account')));
		$identityMode = in_array($identityMode, ['account', 'device'], true) ? $identityMode : 'account';
		$senderRealtimeId = 'sender_' . substr(hash_hmac('sha256', "sender\n{$fromId}\n{$epoch}", $this->identitySecret()), 0, 40);
		$receiverRealtimeIds = $this->receiverRealtimeIds($toId, $identityMode, $epoch);
		if (!$receiverRealtimeIds) {
			return ['sent' => false, 'reason' => 'goeasy_no_active_receiver'];
		}
        $eventPayload = is_array($eventPayload) ? $eventPayload : ['data' => $eventPayload];
        $eventClass = (string)($eventPayload['event'] ?? 'message');
        $eventClass = $eventClass === 'message_recalled' ? 'recall' : ($eventClass === 'messages_read' ? 'read' : 'message');
        $goEasyType = $this->goEasyType($eventClass);
        $eventMessageId = (int)($eventPayload['message_id'] ?? 0);
        if ($eventMessageId <= 0) {
            return ['sent' => false, 'reason' => 'invalid_event_message'];
        }
        $eventPayload['event_proof_v'] = 1;
        $eventPayload['event_proof'] = $this->eventProof($eventClass, $eventMessageId);
        $eventPayload = [
            'event' => $eventClass,
            'message_id' => $eventMessageId,
            'event_proof_v' => 1,
            'event_proof' => $eventPayload['event_proof'],
        ];
        $payload = [
            'appkey' => $appKey,
            'senderId' => $senderRealtimeId,
            'senderData' => [],
            'to' => [
                'type' => 'private',
				'receivers' => array_map(static fn(string $id): array => [
					'id' => $id,
					'data' => [],
				], $receiverRealtimeIds),
            ],
            'type' => $goEasyType,
            'payload' => $eventPayload,
        ];
        $url = 'https://' . $host . '/v2/im/message';
        try {
            $response = $this->postJson($url, $payload);
        } catch (\Throwable $e) {
            return [
                'sent' => false,
                'reason' => 'goeasy_exception',
                'error' => $e->getMessage(),
                'request' => $this->maskRequest($payload),
            ];
        }

        $decoded = json_decode((string)$response, true);
        $code = is_array($decoded) ? (string)($decoded['code'] ?? '') : '';
        $sent = $code === '200' || $code === '0';

        return [
            'sent' => $sent,
            'reason' => $sent ? '' : 'goeasy_failed',
            'request' => $this->maskRequest($payload),
            'gateway' => $decoded ?: $response,
        ];
    }

    private function eventProof(string $event, int $messageId): string
    {
        return hash_hmac('sha256', "goeasy-event-v1\n" . $event . "\n" . $messageId, $this->identitySecret());
    }

	private function receiverRealtimeIds(int $userId, string $identityMode, int $epoch): array
	{
		if ($identityMode !== 'device') {
			return [$this->realtimeUserId($userId)];
		}
		$installations = Db::table('im_provider_ack')
			->selectRaw('installation_id, MAX(last_seen_at) AS latest_seen_at')
			->where('user_id', $userId)
			->whereIn('provider', ['hybrid', 'goeasy'])
			->where('channel', 'goeasy')
			->where('identity_mode', 'device')
			->where('last_seen_at', '>=', time() - 30 * 86400)
			->groupBy('installation_id')
			->orderBy('latest_seen_at', 'desc')
			->limit(20)
			->get()
			->pluck('installation_id')
			->map(static fn($id): string => trim((string)$id))
			->filter(static fn(string $id): bool => preg_match('/^[A-Za-z0-9_-]{16,80}$/', $id) === 1)
			->values()
			->all();
		return array_map(fn(string $id): string => $this->realtimeUserId($userId, $id), $installations);
	}

    private function messagePayload(array $message)
    {
        return [
            'event' => 'message',
            'message_id' => (int)($message['message_id'] ?? $message['id'] ?? 0),
        ];
    }

    private function goEasyType(string $type): string
    {
        return 'server_' . preg_replace('/[^a-zA-Z0-9_:-]/', '_', $type);
    }

    private function postJson(string $url, array $payload): string
    {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => 800,
            CURLOPT_TIMEOUT_MS => 1800,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);

        $response = curl_exec($curl);
        if ($response === false) {
            $error = curl_error($curl);
            curl_close($curl);
            throw new \RuntimeException($error ?: 'goeasy request failed');
        }
        curl_close($curl);

        return (string)$response;
    }

    private function normalizeRestHost(string $host): string
    {
        $host = trim($host);
        $host = preg_replace('#^https?://#i', '', $host);
        return rtrim((string)$host, '/');
    }

    private function configValue(string $name, string $default = ''): string
    {
		if ($name === 'goeasy_identity_mode') {
			try {
				$dbValue = Db::table('config')->where('name', $name)->value('value');
				if ($dbValue !== null && $dbValue !== '') {
					return (string)$dbValue;
				}
			} catch (\Throwable $e) {
				return $default;
			}
		}
        try {
            $value = $this->redis->hGet($this->redisPrefix() . 'global_config', $name);
            if ($value !== false && $value !== null && $value !== '') {
                return (string)$value;
            }
        } catch (\Throwable $e) {
        }

        try {
            $dbValue = Db::table('config')->where('name', $name)->value('value');
            if ($dbValue !== null && $dbValue !== '') {
                return (string)$dbValue;
            }
        } catch (\Throwable $e) {
        }

        return $default;
    }

    private function identitySecret(): string
    {
        return trim($this->configValue('goeasy_user_secret', (string)env('GOEASY_USER_SECRET', '')));
    }

    private function redisPrefix(): string
    {
        return (string)env('redis_prefix', '');
    }

    private function maskRequest(array $payload): array
    {
        if (isset($payload['appkey'])) {
            $payload['appkey'] = '***';
        }
        if (isset($payload['payload']['event_proof'])) {
            $payload['payload']['event_proof'] = '***';
        }
		if (isset($payload['senderId'])) {
			$payload['senderId'] = '***';
		}
		if (isset($payload['to']['receivers']) && is_array($payload['to']['receivers'])) {
			$payload['receiver_count'] = count($payload['to']['receivers']);
			foreach ($payload['to']['receivers'] as &$receiver) {
				if (is_array($receiver) && isset($receiver['id'])) {
					$receiver['id'] = '***';
				}
			}
			unset($receiver);
		}
        return $payload;
    }
}
