<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\GlobalConfigService;
use App\Service\GoEasyHealthMonitorService;
use Hyperf\Command\Command as HyperfCommand;
use Hyperf\DbConnection\Db;
use Hyperf\Redis\Redis;
use Psr\Container\ContainerInterface;

class CommercialReadinessCommand extends HyperfCommand
{
    private const GOEASY_SECURE_APP_MIN_VERSION_CODE = 106;
    private const GOEASY_SECURE_APP_ID = '__UNI__200F612';
    private const GOEASY_SECURE_PACKAGE_NAME = 'uni.app.UNI200F612';
    private const GOEASY_SECURE_CHANNEL = 'official';
    private const GOEASY_HEALTH_MAX_AGE_SECONDS = 180;
    private const OUTBOX_MAX_UNFINISHED_AGE_SECONDS = 300;

    protected ?string $name = 'commercial:check';

    private array $checks = [];

    public function __construct(
        protected ContainerInterface $container,
        private GlobalConfigService $globalConfig,
        private Redis $redis
    ) {
        parent::__construct($this->name);
    }

    public function configure()
    {
        parent::configure();
        $this->setDescription('Check production configuration without printing secrets');
    }

    public function handle()
    {
        $appEnv = strtolower(trim((string)env('APP_ENV', 'dev')));
        $this->check('APP_ENV is production', in_array($appEnv, ['prod', 'production'], true));
        $this->check('API URL uses HTTPS', $this->isHttps((string)env('url', '')));

        try {
            Db::select('SELECT 1 AS healthy');
            $this->check('MySQL connection', true);
        } catch (\Throwable $e) {
            $this->check('MySQL connection', false);
        }
        try {
            $this->redis->ping();
            $this->check('Redis connection', true);
        } catch (\Throwable $e) {
            $this->check('Redis connection', false);
        }

        foreach (['vip_order', 'recharge_order', 'payment_event_log', 'payment_outbox', 'chat_message', 'chat_conversation', 'chat_delivery_log', 'chat_outbox', 'user_push_device', 'im_provider_ack', 'chat_message_ack'] as $table) {
            try {
                Db::table($table)->limit(1)->exists();
                $this->check('Table ' . $table, true);
            } catch (\Throwable $e) {
                $this->check('Table ' . $table, false);
            }
        }
        $this->check('Chat reliability columns', $this->chatReliabilityColumnsValid());
        $this->check('Chat reliability indexes', $this->chatReliabilityIndexesValid());

        $this->check('PayPal live mode', $this->globalConfig->resolvePaypalMode() === 'live');
        $this->check('PayPal Client ID', $this->configured('paypal_client_id'));
        $this->check('PayPal Secret', $this->configured('paypal_secret'));
        $this->check('PayPal Webhook ID', $this->configured('paypal_webhook_id'));
        $this->check('PayPal callback HTTPS', $this->isHttps($this->globalConfig->get('paypal_callback_url', '')));
        $this->check('Frontend URL HTTPS', $this->isHttps($this->globalConfig->get('frontend_url', '')));

        $provider = strtolower($this->globalConfig->get('im_realtime_provider', ''));
        $this->check('GoEasy is primary provider', $provider === 'goeasy');
        $this->check('IM provider state is active', strtolower($this->globalConfig->get('im_realtime_provider_state', '')) === 'active');
        $this->check('IM provider has no pending switch', trim($this->globalConfig->get('im_realtime_provider_pending', '')) === '');
        $this->check('GoEasy client AppKey', $this->configured('goeasy_client_appkey'));
        $this->check('GoEasy REST AppKey', $this->configured('goeasy_rest_appkey'));
        $this->check('GoEasy user secret length', strlen($this->globalConfig->get('goeasy_user_secret', '')) >= 32);
        $this->check('GoEasy OTP secret length', strlen($this->globalConfig->get('goeasy_otp_secret', '')) === 16);
		$this->check('GoEasy device identity mode', $this->globalConfig->get('goeasy_identity_mode', 'account') === 'device');
        $this->check('GoEasy cross-account identity verification', $this->goEasyIdentityVerificationValid($provider));
        $this->check('GoEasy controlled promotion evidence', $this->goEasyPromotionEvidenceValid($provider));
        $this->check('GoEasy secure Android release', $this->goEasySecureAndroidReleasePublished());
        $this->check('GoEasy runtime health is current', $this->goEasyRuntimeHealthValid());
        $this->check('Chat Outbox is release ready', $this->chatOutboxReleaseReady());
        $this->check('Media allowed hosts', $this->globalConfig->get('media_allowed_hosts', (string)env('MEDIA_ALLOWED_HOSTS', '')) !== '');

        $pushUrl = trim((string)env('UNIPUSH_WEBHOOK_URL', ''));
        $this->check('UniPush gateway HTTPS', $this->isHttps($pushUrl));
        $this->check('UniPush webhook secret', trim((string)env('UNIPUSH_WEBHOOK_SECRET', '')) !== '');

        $failed = count(array_filter($this->checks, static fn(bool $passed): bool => !$passed));
        $this->line(sprintf('Summary: %d passed, %d failed', count($this->checks) - $failed, $failed), $failed === 0 ? 'info' : 'error');
        $this->exitCode = $failed === 0 ? 0 : 1;
        return $this->exitCode;
    }

    private function configured(string $name): bool
    {
        return trim($this->globalConfig->get($name, '')) !== '';
    }

    private function isHttps(string $url): bool
    {
        return str_starts_with(strtolower(trim($url)), 'https://');
    }

    private function goEasyIdentityVerificationValid(string $provider): bool
    {
        if ($provider !== 'goeasy') {
            return false;
        }
        $epoch = max(1, (int)$this->globalConfig->get('im_realtime_provider_epoch', '1'));
        $changedAt = max(0, (int)$this->globalConfig->get('im_realtime_provider_changed_at', '0'));
        $verifiedAt = max(0, (int)$this->globalConfig->get('goeasy_identity_verified_at', '0'));
        $verifiedEpoch = max(0, (int)$this->globalConfig->get('goeasy_identity_verified_epoch', '0'));
        $evidence = trim($this->globalConfig->get('goeasy_identity_verification_evidence', ''));
        $fingerprint = trim($this->globalConfig->get('goeasy_identity_verified_fingerprint', ''));
        if ($changedAt <= 0
            || $verifiedAt <= 0
            || $verifiedAt > $changedAt
            || $verifiedEpoch !== max(1, $epoch - 1)
            || mb_strlen($evidence, 'UTF-8') < 20
            || !preg_match('/^[a-f0-9]{64}$/', $fingerprint)) {
            return false;
        }

        return hash_equals($this->goEasyIdentityFingerprint(), $fingerprint);
    }

    private function goEasyIdentityFingerprint(): string
    {
        return hash('sha256', implode("\n", [
            $this->globalConfig->get('goeasy_rest_host', ''),
            $this->globalConfig->get('goeasy_rest_appkey', ''),
            $this->globalConfig->get('goeasy_client_host', ''),
            $this->globalConfig->get('goeasy_client_appkey', ''),
            $this->globalConfig->get('goeasy_user_secret', ''),
            $this->globalConfig->get('goeasy_otp_secret', ''),
			$this->globalConfig->get('goeasy_identity_mode', 'account'),
        ]));
    }

    private function goEasySecureAndroidReleasePublished(): bool
    {
        try {
            return Db::table('app_release')
                ->where('app_id', self::GOEASY_SECURE_APP_ID)
                ->where('package_name', self::GOEASY_SECURE_PACKAGE_NAME)
                ->where('platform', 'android')
                ->where('channel', self::GOEASY_SECURE_CHANNEL)
                ->where('status', 'published')
                ->where('version_code', '>=', self::GOEASY_SECURE_APP_MIN_VERSION_CODE)
                ->where(static function ($query): void {
                    $query->whereNull('publish_at')->orWhere('publish_at', '<=', time());
                })
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function goEasyPromotionEvidenceValid(string $provider): bool
    {
        if ($provider !== 'goeasy') {
            return false;
        }
        $epoch = max(1, (int)$this->globalConfig->get('im_realtime_provider_epoch', '1'));
        $changedAt = max(0, (int)$this->globalConfig->get('im_realtime_provider_changed_at', '0'));
        $completedAt = max(0, (int)$this->globalConfig->get('goeasy_promotion_completed_at', '0'));
        $sourceEpoch = max(0, (int)$this->globalConfig->get('goeasy_promotion_source_epoch', '0'));
        $targetEpoch = max(0, (int)$this->globalConfig->get('goeasy_promotion_target_epoch', '0'));
        $fingerprint = trim($this->globalConfig->get('goeasy_promotion_fingerprint', ''));

        return $changedAt > 0
            && $completedAt === $changedAt
            && $sourceEpoch === max(1, $epoch - 1)
            && $targetEpoch === $epoch
            && preg_match('/^[a-f0-9]{64}$/', $fingerprint) === 1
            && hash_equals($this->goEasyIdentityFingerprint(), $fingerprint);
    }

    private function goEasyRuntimeHealthValid(): bool
    {
        try {
            $snapshot = $this->container->get(GoEasyHealthMonitorService::class)->snapshot();
        } catch (\Throwable $e) {
            return false;
        }
        if (!is_array($snapshot)) {
            return false;
        }
        $checkedAt = max(0, (int)($snapshot['checked_at'] ?? 0));
        return ($snapshot['status'] ?? '') === 'healthy'
            && $checkedAt > 0
            && $checkedAt >= time() - self::GOEASY_HEALTH_MAX_AGE_SECONDS
            && (int)($snapshot['consecutive_failures'] ?? -1) === 0;
    }

    private function chatOutboxReleaseReady(): bool
    {
        try {
            if (Db::table('chat_outbox')->where('status', 'dead')->exists()) {
                return false;
            }
            $oldest = (int)Db::table('chat_outbox')
                ->whereNotIn('status', ['accepted', 'dead'])
                ->min('createtime');
            return $oldest <= 0 || $oldest >= time() - self::OUTBOX_MAX_UNFINISHED_AGE_SECONDS;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function chatReliabilityColumnsValid(): bool
    {
        $required = [
            'chat_message' => ['client_msg_id', 'conversation_key'],
            'chat_delivery_log' => ['provider', 'provider_epoch', 'channel', 'event_type', 'status', 'createtime'],
            'chat_outbox' => ['event_id', 'message_id', 'event_type', 'conversation_key', 'conversation_sequence', 'payload', 'status', 'attempts', 'available_at', 'last_error', 'result_payload', 'processed_at', 'createtime', 'updatetime'],
            'im_provider_ack' => ['user_id', 'installation_id', 'provider', 'provider_epoch', 'channel', 'identity_mode', 'platform', 'app_version', 'last_seen_at'],
            'chat_message_ack' => ['message_id', 'user_id', 'installation_id', 'provider', 'provider_epoch', 'channel', 'received_at'],
        ];
        try {
            foreach ($required as $table => $columns) {
                $rows = Db::select(
                    'SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?',
                    [$this->physicalTable($table)]
                );
                $found = [];
                foreach ($rows as $row) {
                    $found[(string)$this->rowValue($row, 'column_name', '')] = true;
                }
                if (array_diff($columns, array_keys($found))) {
                    return false;
                }
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function chatReliabilityIndexesValid(): bool
    {
        $required = [
            'chat_message' => [
                'uniq_sender_client' => [true, ['from_id', 'client_msg_id']],
                'idx_chat_message_sync' => [false, ['conversation_key', 'updatetime', 'id']],
            ],
            'chat_delivery_log' => [
                'idx_delivery_provider_epoch' => [false, ['provider', 'provider_epoch', 'channel', 'event_type', 'status', 'createtime']],
            ],
            'chat_outbox' => [
                'uniq_chat_outbox_event' => [true, ['event_id']],
                'uniq_chat_outbox_conversation_sequence' => [true, ['conversation_key', 'conversation_sequence']],
                'idx_chat_outbox_pending' => [false, ['status', 'available_at', 'id']],
            ],
            'im_provider_ack' => [
                'uniq_provider_ack' => [true, ['user_id', 'installation_id', 'provider', 'provider_epoch', 'channel']],
                'idx_provider_epoch_channel' => [false, ['provider', 'provider_epoch', 'channel', 'last_seen_at']],
            ],
            'chat_message_ack' => [
                'uniq_chat_message_ack' => [true, ['message_id', 'user_id', 'installation_id', 'provider', 'provider_epoch', 'channel']],
                'idx_chat_message_ack_epoch' => [false, ['provider', 'provider_epoch', 'channel', 'received_at']],
            ],
        ];
        try {
            foreach ($required as $table => $indexes) {
                $rows = Db::select(
                    'SELECT index_name, non_unique, seq_in_index, column_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? ORDER BY index_name, seq_in_index',
                    [$this->physicalTable($table)]
                );
                $found = [];
                foreach ($rows as $row) {
                    $name = (string)$this->rowValue($row, 'index_name', '');
                    $found[$name]['unique'] = (int)$this->rowValue($row, 'non_unique', 1) === 0;
                    $found[$name]['columns'][] = (string)$this->rowValue($row, 'column_name', '');
                }
                foreach ($indexes as $name => [$unique, $columns]) {
                    if (!isset($found[$name])
                        || $found[$name]['unique'] !== $unique
                        || $found[$name]['columns'] !== $columns) {
                        return false;
                    }
                }
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function physicalTable(string $table): string
    {
        $prefix = (string)env('DB_PREFIX', '');
        if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
            throw new \RuntimeException('invalid DB_PREFIX');
        }
        return $prefix . $table;
    }

    private function rowValue($row, string $key, $default = null)
    {
        if (is_array($row)) {
            if (array_key_exists($key, $row)) {
                return $row[$key];
            }
            foreach ($row as $rowKey => $value) {
                if (strcasecmp((string)$rowKey, $key) === 0) {
                    return $value;
                }
            }
            return $default;
        }
        if (is_object($row)) {
            return $this->rowValue(get_object_vars($row), $key, $default);
        }
        return $default;
    }

    private function check(string $name, bool $passed): void
    {
        $this->checks[] = $passed;
        $this->line(($passed ? '[PASS] ' : '[FAIL] ') . $name, $passed ? 'info' : 'error');
    }
}
