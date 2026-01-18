<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\GlobalConfigService;
use App\Service\RealtimeNodeService;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;
use Hyperf\HttpServer\Annotation\AutoController;
use Hyperf\Redis\Redis;
use Psr\Http\Message\ResponseInterface;

#[AutoController]
class HealthController extends AbstractController
{
    #[Inject]
    private Redis $redis;

    #[Inject]
    private GlobalConfigService $globalConfig;

    #[Inject]
    private RealtimeNodeService $nodes;

    public function ready(): ResponseInterface
    {
        $checks = [
            'mysql' => false,
            'redis' => false,
            'self_relay' => true,
        ];
        $provider = 'unknown';

        try {
            Db::select('SELECT 1 AS healthy');
            $checks['mysql'] = true;
        } catch (\Throwable $e) {
        }

        try {
            $checks['redis'] = (bool)$this->redis->ping();
            $provider = strtolower(trim($this->globalConfig->get('im_realtime_provider', 'goeasy')));
            if (in_array($provider, ['self', 'hybrid'], true)) {
                $checks['self_relay'] = $this->nodes->isLocalHeartbeatAlive();
            }
        } catch (\Throwable $e) {
        }

        $ok = !in_array(false, $checks, true);
        return $this->response->json([
            'ok' => $ok,
            'checks' => $checks,
            'provider' => $provider,
        ])->withStatus($ok ? 200 : 503);
    }
}
