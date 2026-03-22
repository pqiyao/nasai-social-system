<?php

declare(strict_types=1);

namespace App\Middleware\Auth;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
// use Hyperf\Utils\Context;
use Hyperf\Context\Context;
use Hyperf\HttpServer\Contract\ResponseInterface as HttpResponse;

use App\Controller\TokenController as Token;

class TokenMiddleware implements MiddlewareInterface
{
    private const PUBLIC_CALLBACK_PATHS = [
        '/money/notify_paypal',
        '/money/webhook_paypal',
        '/money/notify_cropay',
    ];

    protected ContainerInterface $container;

    public function __construct(ContainerInterface $container){
        $this->container = $container;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface{
        $path = '/' . trim(strtolower($request->getUri()->getPath()), '/');
        if (str_starts_with($path, '/api/')) {
            $path = substr($path, 4);
        }
        if (in_array($path, self::PUBLIC_CALLBACK_PATHS, true)) {
            Context::set('user_id', 0);
            return $handler->handle($request);
        }

        $arr = $request->getParsedBody();
        $token = is_array($arr) ? trim((string)($arr['token'] ?? '')) : '';
        if ($token === '') {
            $token = trim($request->getHeaderLine('token'));
        }
        if ($token === '') {
            $authorization = trim($request->getHeaderLine('authorization'));
            if (stripos($authorization, 'Bearer ') === 0) {
                $token = trim(substr($authorization, 7));
            }
        }

        if ($token === '') {
            return $this->unauthorizedResponse();
        }

        $token_user = Token::get($token);
        if (!is_array($token_user) || empty($token_user['user_id'])) {
            return $this->unauthorizedResponse();
        }

        Context::set('user_id', (int) $token_user['user_id']);
        return $handler->handle($request);
    }

    private function unauthorizedResponse(): ResponseInterface
    {
        Context::set('user_id', 0);
        return $this->container
            ->get(HttpResponse::class)
            ->json(error(\Hyperf\Translation\trans('params.loginError'), (object) [], '10001'))
            ->withStatus(401);
    }
}
