<?php

/**
 * Created by PhpStorm.
 * User: hugh.li
 * Date: 2022/6/29
 * Time: 16:54.
 */

namespace HughCube\Laravel\Knight\Http\Middleware;

use Symfony\Component\HttpFoundation\Response;

class CheckForAnyAbility extends \Laravel\Sanctum\Http\Middleware\CheckForAnyAbility
{
    public function handle($request, $next, ...$abilities): Response
    {
        $user = $request->user();
        if (! is_object($user) || ! method_exists($user, 'currentAccessToken') || ! $user->currentAccessToken()) {
            return $next($request);
        }

        return parent::handle($request, $next, ...$abilities);
    }
}
