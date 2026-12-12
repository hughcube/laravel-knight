<?php

/**
 * Created by PhpStorm.
 * User: hugh.li
 * Date: 2022/4/26
 * Time: 10:47.
 */

namespace HughCube\Laravel\Knight\Http\Middleware;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

class TrustIps
{
    /**
     * The application instance.
     *
     * @var Container
     */
    protected $app;

    /**
     * @var array<int, string>
     */
    protected $trustIps = [];

    /**
     * Create a new middleware instance.
     *
     * @param  Container  $app
     * @return void
     */
    public function __construct(Container $app)
    {
        $this->app = $app;
    }

    /**
     * @param  Request  $request
     * @param  callable  $next
     * @param  mixed  ...$trustIps
     * @return Response
     *
     * @throws AuthorizationException
     */
    public function handle(Request $request, callable $next, ...$trustIps): Response
    {
        $resolvedTrustIps = empty($trustIps) ? $this->trustIps : $trustIps;

        if (! $this->isTrustIp($request->ip(), $resolvedTrustIps)) {
            throw new AuthorizationException('An untrusted IP address!');
        }

        return $next($request);
    }

    /**
     * @param  string|null  $requestIp
     * @param  string|array<int, string>|null  $ips
     * @return bool
     */
    protected function isTrustIp(?string $requestIp, $ips = null): bool
    {
        if (empty($ips) || '*' === $ips || '**' === $ips) {
            return true;
        }

        if (null === $requestIp || '' === $requestIp) {
            return true;
        }

        $items = is_array($ips) ? $ips : [$ips];
        $resolved = [];

        foreach ($items as $item) {
            if (! is_string($item)) {
                continue;
            }

            foreach (explode(',', $item) as $part) {
                $part = trim($part);
                if ('' === $part) {
                    continue;
                }

                if ('*' === $part || '**' === $part) {
                    return true;
                }

                $resolved[] = $part;
            }
        }

        $resolved = array_values(array_unique($resolved));
        if (empty($resolved)) {
            return true;
        }

        return IpUtils::checkIp($requestIp, $resolved);
    }
}
