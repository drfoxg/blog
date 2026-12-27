<?php

use App\Http\Middleware\AntiSpam;
use App\Http\Middleware\ApiDeprecated;
use App\Http\Middleware\MeasureRequestTime;
use App\Http\Middleware\NoStoreFiontechResponses;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: [__DIR__.'/../routes/web.php', __DIR__.'/../routes/debug.php'],
        api: [__DIR__.'/../routes/api.php'],
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(NoStoreFiontechResponses::class);

        $proxies = array_filter(array_map(
            'trim',
            explode(',', env('TRUSTED_PROXIES', ''))
        ));

        $middleware->trustProxies(
            empty($proxies) ? null : $proxies,
            Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
        );

        $middleware->alias([
            'deprecated' => ApiDeprecated::class,
            'antispam' => AntiSpam::class,
        ]);

        $middleware->api(prepend: [
            HandleCors::class,
            MeasureRequestTime::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {})->create()
;
