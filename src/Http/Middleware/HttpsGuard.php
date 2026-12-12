<?php

/**
 * Created by PhpStorm.
 * User: hugh.li
 * Date: 2021/12/24
 * Time: 15:56.
 */

namespace HughCube\Laravel\Knight\Http\Middleware;

use HughCube\PUrl\Url as PUrl;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class HttpsGuard
{
    /**
     * @var callable[]
     */
    protected static $excepts = [];

    /**
     * The application instance.
     *
     * @var Container
     */
    protected $app;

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
     * @param  int|string  $status
     * @param  string|null  $hsts
     * @return Response
     */
    public function handle(
        Request $request,
        callable $next,
        $status = 301,
        ?string $hsts = 'max-age=31536000'
    ): Response {
        $redirectStatus = $this->normalizeRedirectStatus($status);

        if (! $request->isSecure()
            && $this->isHostRequest($request)
            && $this->isSecureApplicationUrl()
            && ! $this->isExcept($request)
        ) {
            $redirectUrl = $this->buildHttpsRedirectUrl($request);
            if (null !== $redirectUrl) {
                return redirect()->to($redirectUrl, $redirectStatus);
            }
        }

        /** @var Response $response */
        $response = $next($request);

        /**
         * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Strict-Transport-Security
         */
        $normalizedHsts = $this->normalizeHstsHeader($hsts);
        if (null !== $normalizedHsts && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', $normalizedHsts);
        }

        return $response;
    }

    /**
     * @param  int|string  $status
     * @return int
     */
    protected function normalizeRedirectStatus($status): int
    {
        if (is_int($status) || (is_string($status) && ctype_digit(trim($status)))) {
            $code = (int) $status;
            if (in_array($code, [301, 302, 303, 307, 308], true)) {
                return $code;
            }
        }

        return 301;
    }

    /**
     * @param  string|null  $hsts
     * @return string|null
     */
    protected function normalizeHstsHeader(?string $hsts): ?string
    {
        if (null === $hsts) {
            return null;
        }

        $trimmed = trim($hsts);
        if ('' === $trimmed || in_array(strtolower($trimmed), ['false', 'null', '0', 'off', 'none'], true)) {
            return null;
        }

        return $trimmed;
    }

    /**
     * @param  Request  $request
     * @return string|null
     */
    protected function buildHttpsRedirectUrl(Request $request): ?string
    {
        try {
            $url = PUrl::instance($request->getUri())->withScheme('https');
            if (80 === $url->getPort()) {
                $url = $url->withPort(null);
            }

            return $url->toString();
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @param  Request  $request
     * @return bool
     */
    protected function isExcept(Request $request): bool
    {
        foreach (static::$excepts as $except) {
            if ($except($request)) {
                return true;
            }
        }

        return false;
    }

    protected function isSecureApplicationUrl(): bool
    {
        $url = $this->app['config']->get('app.url');
        if (empty($url)) {
            return false;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (! is_string($scheme)) {
            return false;
        }

        return 'https' === strtolower($scheme);
    }

    protected function isHostRequest(Request $request): bool
    {
        try {
            $host = $request->getHost();
        } catch (Throwable $e) {
            return false;
        }

        return ! empty($host) && false === filter_var($host, FILTER_VALIDATE_IP);
    }

    public static function customExcept($name, callable $except)
    {
        static::$excepts[$name] = $except;
    }

    public static function resetCustomExcepts()
    {
        static::$excepts = [];
    }
}
