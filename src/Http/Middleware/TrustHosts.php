<?php

/**
 * Created by PhpStorm.
 * User: hugh.li
 * Date: 2022/6/29
 * Time: 16:35.
 */

namespace HughCube\Laravel\Knight\Http\Middleware;

use Illuminate\Http\Middleware\TrustHosts as Middleware;

class TrustHosts extends Middleware
{
    /**
     * Get the host patterns that should be trusted.
     *
     * @return array<int, string|null>
     */
    public function hosts(): array
    {
        if (property_exists(Middleware::class, 'alwaysTrust') && null !== static::$alwaysTrust) {
            return parent::hosts();
        }

        return [
            $this->allSubdomainsOfApplicationUrl(),
        ];
    }
}
