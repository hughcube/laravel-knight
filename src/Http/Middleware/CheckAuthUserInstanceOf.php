<?php

/**
 * Created by PhpStorm.
 * User: hugh.li
 * Date: 2022/6/29
 * Time: 16:50.
 */

namespace HughCube\Laravel\Knight\Http\Middleware;

use HughCube\Laravel\Knight\Exceptions\AuthUserInstanceExpectException;
use Symfony\Component\HttpFoundation\Response;

class CheckAuthUserInstanceOf
{
    /**
     * @throws AuthUserInstanceExpectException
     */
    public function handle($request, $next, ...$expects): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        foreach ($expects as $expect) {
            if (is_string($expect)
                && (class_exists($expect) || interface_exists($expect))
                && $user instanceof $expect
            ) {
                return $next($request);
            }
        }

        throw new AuthUserInstanceExpectException();
    }
}
