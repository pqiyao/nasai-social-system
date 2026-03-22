<?php
declare(strict_types=1);

namespace App\Middleware;

use Hyperf\Context\Context;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class CorsMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // 1. 获取响应对象
        $response = Context::get(ResponseInterface::class);

        // 2. 配置跨域参数（根据你的实际需求调整）
        $configuredOrigins = array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGIN', '')))));
        $requestOrigin = $request->getHeaderLine('Origin');
        $allowedOrigin = '*';
        if (in_array('*', $configuredOrigins, true)) {
            $allowedOrigin = '*';
        } elseif ($requestOrigin !== '' && in_array($requestOrigin, $configuredOrigins, true)) {
            $allowedOrigin = $requestOrigin;
        } elseif (!empty($configuredOrigins)) {
            $allowedOrigin = $configuredOrigins[0];
        }
        $allowCredentials = $allowedOrigin === '*' ? 'false' : 'true';
        $allowedMethods = "GET, POST, PUT, DELETE, OPTIONS";
        $allowedHeaders = "DNT,Keep-Alive,User-Agent,Cache-Control,Content-Type,Authorization,token"; // 包含token头
        $maxAge = 86400; // 预检请求缓存1天

        // 3. 为所有请求添加基础跨域头
        $response = $response
            ->withHeader('Access-Control-Allow-Origin', $allowedOrigin)
            ->withHeader('Access-Control-Allow-Credentials', $allowCredentials) // 若前端需要传Cookie则设为true，否则false
            ->withHeader('Access-Control-Allow-Methods', $allowedMethods)
            ->withHeader('Access-Control-Allow-Headers', $allowedHeaders)
            ->withHeader('Access-Control-Max-Age', (string)$maxAge);

        // 4. 存储修改后的响应对象到上下文
        Context::set(ResponseInterface::class, $response);

        // 5. 处理 OPTIONS 预检请求（直接返回响应，无需继续向下传递）
        if ($request->getMethod() === 'OPTIONS') {
            return $response;
        }

        // 6. 处理常规请求（继续执行后续中间件和业务逻辑）
        return $handler->handle($request);
    }
}
