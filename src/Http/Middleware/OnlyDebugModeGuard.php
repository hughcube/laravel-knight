<?php

/**
 * Created by PhpStorm.
 * User: hugh.li
 * Date: 2022/8/31
 * Time: 18:21.
 */

namespace HughCube\Laravel\Knight\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class OnlyDebugModeGuard
{
    public function handle(Request $request, Closure $next)
    {
        $app = app();
        $debug = method_exists($app, 'hasDebugModeEnabled')
            ? $app->hasDebugModeEnabled()
            : (bool) $app['config']->get('app.debug');

        if (! $debug) {
            throw new AccessDeniedHttpException('Only accessible in debug mode!');
        }

        return $next($request);
    }
}
