<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\AppUpdateService;
use Hyperf\HttpServer\Contract\RequestInterface;
use Hyperf\Logger\LoggerFactory;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Throwable;

final class AppUpdateController extends AbstractController
{
    private const PLATFORMS = ['android', 'ios'];

    private const LOCALES = ['zh-hk', 'zh-cn', 'en', 'ko', 'ja', 'de', 'fr'];

    private AppUpdateService $appUpdateService;

    private LoggerInterface $logger;

    public function __construct(AppUpdateService $appUpdateService, LoggerFactory $loggerFactory)
    {
        $this->appUpdateService = $appUpdateService;
        $this->logger = $loggerFactory->get('app-update');
    }

    public function check(RequestInterface $request): ResponseInterface
    {
        try {
            $client = $this->normalizeClient($request);
            return $this->response->json(success('', $this->appUpdateService->check($client)));
        } catch (InvalidArgumentException $exception) {
            return $this->response
                ->json(error($exception->getMessage(), '', '422'))
                ->withStatus(422);
        } catch (Throwable $exception) {
            $this->logger->error('APP update check failed', [
                'exception' => get_class($exception),
                'message' => $exception->getMessage(),
            ]);
            return $this->response
                ->json(error('APP update service unavailable', '', '503'))
                ->withStatus(503);
        }
    }

    private function normalizeClient(RequestInterface $request): array
    {
        $platform = strtolower(trim((string) $request->input('platform', '')));
        $appId = trim((string) $request->input('app_id', ''));
        $packageName = trim((string) $request->input('package_name', ''));
        $channel = strtolower(trim((string) $request->input('channel', 'official')));
        $versionName = trim((string) $request->input('version_name', ''));
        $versionCode = $request->input('version_code', null);
        $locale = strtolower(trim((string) $request->input('locale', 'en')));

        if (!in_array($platform, self::PLATFORMS, true)) {
            throw new InvalidArgumentException('Invalid APP platform');
        }
        if (!preg_match('/^[A-Za-z0-9_]{3,64}$/', $appId)) {
            throw new InvalidArgumentException('Invalid APP id');
        }
        if (!preg_match('/^[A-Za-z0-9._-]{3,128}$/', $packageName)) {
            throw new InvalidArgumentException('Invalid package name');
        }
        if (!preg_match('/^[a-z0-9_-]{2,32}$/', $channel)) {
            throw new InvalidArgumentException('Invalid APP channel');
        }
        if ($versionCode === null || filter_var($versionCode, FILTER_VALIDATE_INT) === false || (int) $versionCode < 0) {
            throw new InvalidArgumentException('Invalid APP version code');
        }
        if (!in_array($locale, self::LOCALES, true)) {
            $locale = 'en';
        }

        return [
            'platform' => $platform,
            'app_id' => $appId,
            'package_name' => $packageName,
            'channel' => $channel,
            'version_name' => mb_substr($versionName, 0, 32),
            'version_code' => (int) $versionCode,
            'locale' => $locale,
        ];
    }
}
