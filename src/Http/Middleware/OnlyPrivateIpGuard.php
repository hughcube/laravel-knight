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

class OnlyPrivateIpGuard
{
    /**
     * Extra internal/loopback/link-local/CGNAT CIDR ranges treated as intranet IPs.
     *
     * @return array<int, string>
     */
    protected function extraIntranetRanges(): array
    {
        return [
            '127.0.0.0/8',
            '::1',
            '100.64.0.0/10',
            '169.254.0.0/16',
            'fe80::/10',
        ];
    }

    public function handle(Request $request, Closure $next)
    {
        $ip = $request->getClientIp();

        if (! is_string($ip)
            || '' === $ip
            || (! Str::isPrivateIp($ip) && ! IpUtils::checkIp($ip, $this->extraIntranetRanges()))
        ) {
            throw new AccessDeniedHttpException('Only allow specified intranet ip access!');
        }

        return $next($request);
    }
}
