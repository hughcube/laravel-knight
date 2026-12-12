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
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class OnlyIpGuard
{
    public function handle(Request $request, Closure $next, ...$ips)
    {
        $clientIp = $request->getClientIp();
        $allowedIps = [];

        foreach ($ips as $item) {
            if (! is_string($item)) {
                continue;
            }
            foreach (explode(',', $item) as $part) {
                $part = trim($part);
                if ('' !== $part) {
                    $allowedIps[] = $part;
                }
            }
        }

        if (! is_string($clientIp)
            || '' === $clientIp
            || empty($allowedIps)
            || ! IpUtils::checkIp($clientIp, $allowedIps)
        ) {
            throw new AccessDeniedHttpException('Only allow specified ip access!');
        }

        return $next($request);
    }
}
