<?php

declare(strict_types=1);

namespace App\Middleware;

use Hyperf\Contract\TranslatorInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Hyperf\Context\Context;


class GlobalMiddleware implements MiddlewareInterface
{
    protected TranslatorInterface $translator;
    public function __construct(protected ContainerInterface $container,TranslatorInterface  $translator)
    {
        $this->translator = $translator;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($lang = $request->getHeaderLine('Accept-Language')) {
            Context::set('lang', $lang);
            $this->translator->setLocale($lang);
        }
        return $handler->handle($request);
    }
}
