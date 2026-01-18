<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\AppUpdateService;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Contract\RequestInterface;
use Hyperf\Logger\LoggerFactory;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Hyperf\Redis\Redis;
use Throwable;

final class PromotionController extends AbstractController
{
    private const TRACKABLE_EVENT_TYPES = [
        'page_view',
        'android_download_click',
        'h5_open_click',
    ];

    #[Inject]
    private Redis $redis;

    private AppUpdateService $appUpdateService;

    private LoggerInterface $logger;

    public function __construct(AppUpdateService $appUpdateService, LoggerFactory $loggerFactory)
    {
        $this->appUpdateService = $appUpdateService;
        $this->logger = $loggerFactory->get('website-promotion');
    }

    public function release(RequestInterface $request): ResponseInterface
    {
        try {
            $client = $this->normalizeWebsiteClient($request);
            $release = $this->appUpdateService->websiteRelease(
                $client,
                $this->positiveInteger($request, 'release_id')
            );

            return $this->jsonResponse(success('', $release ?? [
                'has_release' => false,
                'server_time' => time(),
            ]));
        } catch (InvalidArgumentException $exception) {
            return $this->jsonResponse(error('Invalid website release request', '', '422'), 422);
        } catch (Throwable $exception) {
            $this->logFailure('Website release lookup failed', $exception);
            return $this->jsonResponse(error('Website release service unavailable', '', '503'), 503);
        }
    }

    public function contact(): ResponseInterface
    {
        try {
            $value = Db::table('config')
                ->where('name', 'website_customer_qrcode')
                ->value('value');
            $url = $this->publicAssetUrl((string) $value);

            return $this->jsonResponse(success('', [
                'has_qrcode' => $url !== '',
                'qrcode_url' => $url,
                'server_time' => time(),
            ]));
        } catch (Throwable $exception) {
            $this->logFailure('Website contact lookup failed', $exception);
            return $this->jsonResponse(error('Website contact service unavailable', [
                'has_qrcode' => false,
                'qrcode_url' => '',
                'server_time' => time(),
            ], '503'), 503);
        }
    }

    public function track(RequestInterface $request): ResponseInterface
    {
        $eventType = strtolower(trim((string) $request->input('event', '')));
        if (!in_array($eventType, self::TRACKABLE_EVENT_TYPES, true)) {
            return $this->jsonResponse(error('Invalid promotion event', '', '422'), 422);
        }

        $visitorId = $this->cleanIdentifier((string) $request->input('visitor_id', ''), 64);
        if ($visitorId === '') {
            return $this->jsonResponse(error('Invalid visitor id', '', '422'), 422);
        }

        $ip = $this->clientIp($request);
        $ipHash = $this->hashIp($ip);
        if (!$this->allowRequest($ipHash, $visitorId)) {
            return $this->jsonResponse(error('Too many promotion events', '', '429'), 429);
        }

        try {
            Db::table('promo_event')->insert([
                'event_type' => $eventType,
                'position' => $this->cleanIdentifier((string) $request->input('position', 'unknown'), 64, 'unknown'),
                'visitor_id' => $visitorId,
                'channel' => $this->cleanIdentifier((string) $request->input('channel', 'official'), 64, 'official'),
                'campaign' => $this->cleanIdentifier((string) $request->input('campaign', 'homepage'), 64, 'homepage'),
                'medium' => $this->cleanIdentifier((string) $request->input('medium', 'direct'), 32, 'direct'),
                'page_url' => $this->cleanText((string) $request->input('page_url', ''), 500),
                'referrer' => $this->cleanText((string) $request->input('referrer', ''), 500),
                'user_agent' => $this->cleanText((string) $request->header('user-agent', ''), 255),
                'ip_hash' => $ipHash,
                'language' => $this->cleanIdentifier((string) $request->input('language', ''), 32),
                'screen' => $this->cleanIdentifier((string) $request->input('screen', ''), 32),
                'app_version' => $this->cleanIdentifier((string) $request->input('app_version', ''), 32),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $exception) {
            $this->logFailure('Promotion event storage failed', $exception);
            return $this->jsonResponse(error('Promotion tracking is unavailable', '', '503'), 503);
        }

        return $this->jsonResponse(success('', ['accepted' => true]));
    }

    public function download(RequestInterface $request): ResponseInterface
    {
        $release = null;
        try {
            $client = $this->normalizeWebsiteClient($request);
            $releaseId = $this->positiveInteger($request, 'release_id');
            $release = $this->appUpdateService->websiteRelease($client, $releaseId);
            if (!$release && $releaseId !== null) {
                $release = $this->appUpdateService->websiteRelease($client);
            }
        } catch (Throwable $exception) {
            $this->logFailure('Promotion download release lookup failed', $exception);
            // A temporary release-table or parameter failure must not break the APK fallback.
        }

        $visitorId = $this->cleanIdentifier((string) $request->input('visitor_id', ''), 64, 'anonymous');
        $ipHash = $this->hashIp($this->clientIp($request));

        if ($this->allowRequest($ipHash, $visitorId)) {
            try {
                Db::table('promo_event')->insert([
                    'event_type' => 'android_download_request',
                    'position' => $this->cleanIdentifier((string) $request->input('position', 'unknown'), 64, 'unknown'),
                    'visitor_id' => $visitorId,
                    'channel' => $this->cleanIdentifier((string) $request->input('channel', 'official'), 64, 'official'),
                    'campaign' => $this->cleanIdentifier((string) $request->input('campaign', 'homepage'), 64, 'homepage'),
                    'medium' => $this->cleanIdentifier((string) $request->input('medium', 'direct'), 32, 'direct'),
                    'page_url' => '',
                    'referrer' => $this->cleanText((string) $request->header('referer', ''), 500),
                    'user_agent' => $this->cleanText((string) $request->header('user-agent', ''), 255),
                    'ip_hash' => $ipHash,
                    'language' => $this->cleanIdentifier((string) $request->header('accept-language', ''), 32),
                    'screen' => '',
                    'app_version' => $this->cleanIdentifier(
                        (string) ($release['version_name'] ?? $request->input('app_version', '')),
                        32
                    ),
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
            } catch (Throwable $exception) {
                $this->logFailure('Promotion download tracking failed', $exception);
                // Download availability does not depend on analytics storage.
            }
        }

        $target = trim((string) ($release['download_url'] ?? env('PROMO_ANDROID_DOWNLOAD_URL', '/downloads/ucooo-android.apk')));
        $target = preg_replace('/[\x00-\x1F\x7F]+/', '', $target) ?? '';
        if ($target === '' || !preg_match('#^(?:https://|/)#i', $target)) {
            $target = '/downloads/ucooo-android.apk';
        }

        return $this->response
            ->withStatus(302)
            ->withHeader('Location', $target)
            ->withHeader('Cache-Control', 'no-store');
    }

    private function normalizeWebsiteClient(RequestInterface $request): array
    {
        $platform = strtolower(trim((string) $request->input('platform', 'android')));
        $appId = trim((string) $request->input('app_id', env('PROMO_APP_ID', '__UNI__200F612')));
        $packageName = trim((string) $request->input('package_name', env('PROMO_PACKAGE_NAME', 'uni.app.UNI200F612')));
        $channel = strtolower(trim((string) $request->input('release_channel', $request->input('channel', 'official'))));
        $locale = strtolower(trim((string) $request->input('locale', 'zh-cn')));

        if ($platform !== 'android'
            || !preg_match('/^[A-Za-z0-9_]{3,64}$/', $appId)
            || !preg_match('/^[A-Za-z0-9._-]{3,128}$/', $packageName)
            || !preg_match('/^[a-z0-9_-]{2,32}$/', $channel)
            || !in_array($locale, ['zh-hk', 'zh-cn', 'en', 'ko', 'ja', 'de', 'fr'], true)) {
            throw new InvalidArgumentException('Invalid website APP identity');
        }

        return [
            'platform' => $platform,
            'app_id' => $appId,
            'package_name' => $packageName,
            'channel' => $channel,
            'locale' => $locale,
        ];
    }

    private function positiveInteger(RequestInterface $request, string $key): ?int
    {
        $value = $request->input($key, null);
        if ($value === null || $value === '') {
            return null;
        }
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 1) {
            throw new InvalidArgumentException('Invalid release identifier');
        }
        return (int) $value;
    }

    private function allowRequest(string $ipHash, string $visitorId): bool
    {
        $identity = $ipHash !== '' ? $ipHash : hash('sha256', $visitorId);
        $key = 'promo:track:rate:' . date('YmdHi') . ':' . substr($identity, 0, 24);
        try {
            $count = (int) $this->redis->incr($key);
            if ($count === 1) {
                $this->redis->expire($key, 120);
            }
            return $count <= 90;
        } catch (Throwable $exception) {
            // Tracking must remain non-blocking when Redis is temporarily unavailable.
            return true;
        }
    }

    private function clientIp(RequestInterface $request): string
    {
        foreach (['cf-connecting-ip', 'x-forwarded-for', 'x-real-ip'] as $header) {
            $value = trim((string) $request->header($header, ''));
            if ($value === '') {
                continue;
            }
            foreach (explode(',', $value) as $candidate) {
                $candidate = trim($candidate);
                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    return $candidate;
                }
            }
        }

        $server = $request->getServerParams();
        $candidate = (string) ($server['remote_addr'] ?? $server['REMOTE_ADDR'] ?? '');
        return filter_var($candidate, FILTER_VALIDATE_IP) ? $candidate : '';
    }

    private function hashIp(string $ip): string
    {
        if ($ip === '') {
            return '';
        }
        $secret = trim((string) env('PROMO_TRACKING_SECRET', ''));
        return $secret === ''
            ? hash('sha256', $ip)
            : hash_hmac('sha256', $ip, $secret);
    }

    private function cleanIdentifier(string $value, int $limit, string $fallback = ''): string
    {
        $value = preg_replace('/[^A-Za-z0-9_.:-]+/', '_', trim($value)) ?? '';
        $value = trim($value, '_.:-');
        if ($value === '') {
            return $fallback;
        }
        return mb_substr($value, 0, $limit);
    }

    private function cleanText(string $value, int $limit): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', '', trim($value)) ?? '';
        return mb_substr($value, 0, $limit);
    }

    private function publicAssetUrl(string $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/', '', trim($value)) ?? '';
        if ($value === '') {
            return '';
        }
        if (preg_match('#^https://#i', $value)) {
            return mb_substr($value, 0, 500);
        }
        if ($value[0] === '/' && substr($value, 0, 2) !== '//') {
            return mb_substr($value, 0, 500);
        }
        return '';
    }

    private function jsonResponse(array $payload, int $status = 200): ResponseInterface
    {
        return $this->response->json($payload)->withStatus($status);
    }

    private function logFailure(string $message, Throwable $exception): void
    {
        $this->logger->error($message, [
            'exception' => get_class($exception),
            'message' => $exception->getMessage(),
        ]);
    }
}
