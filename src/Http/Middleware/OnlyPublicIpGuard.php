<?php

/**
 * Created by PhpStorm.
 * User: hugh.li
 * Date: 2022/8/31
 * Time: 18:21.
 */

namespace HughCube\Laravel\Knight\Http\Middleware;

use Closure;
use HughCube\Laravel\Knight\Support\Str;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class OnlyPublicIpGuard
{
    public function handle(Request $request, Closure $next)
    {
        $ip = $request->getClientIp();

        if (! is_string($ip)
            || '' === $ip
            || ! Str::isPublicIp($ip)
            || IpUtils::checkIp($ip, ['100.64.0.0/10'])
        ) {
            throw new AccessDeniedHttpException('Only allow public ip access!');
        }

        return $next($request);
    }
}
