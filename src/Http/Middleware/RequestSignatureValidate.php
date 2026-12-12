<?php

/**
 * Created by PhpStorm.
 * User: hugh.li
 * Date: 2022/7/27
 * Time: 21:44.
 */

namespace HughCube\Laravel\Knight\Http\Middleware;

use Closure;
use HughCube\Laravel\Knight\Contracts\Support\GetUserLoginAccessSecret;
use HughCube\Laravel\Knight\Exceptions\ValidateSignatureException;
use HughCube\Laravel\Knight\Ide\Http\KIdeRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

class RequestSignatureValidate
{
    protected $optional = null;

    /**
     * Handle an incoming request.
     *
     * @param  Request  $request
     * @param  Closure  $next
     * @return Response
     *
     * @throws ValidateSignatureException
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isDisabled() || $this->isOptional($request) || $this->validate($request)) {
            return $next($request);
        }

        throw new ValidateSignatureException();
    }

    protected function isDisabled(): bool
    {
        return true === config('signature.disabled');
    }

    /**
     * Whether signature calculation is allowed when no user access secret is available.
     */
    protected function allowEmptySecret(): bool
    {
        return false;
    }

    /**
     * Maximum allowed clock skew in seconds for request Date header (0 disables timestamp window check).
     */
    protected function getMaxClockSkewSeconds(): int
    {
        return intval(config('signature.max_skew_seconds', 0));
    }

    /**
     * 时区为GMT的RFC1123格式，例如Mon, 02 Jan 2006 15:04:05 GMT.
     *
     * @see https://datatracker.ietf.org/doc/html/rfc1123
     */
    protected function parseRequestDate($request)
    {
        /** @var Request|KIdeRequest $request */
        return $request->getClientDate() ?: $request->getDate() ?: null;
    }

    /**
     * Validate request date clock skew when max clock skew is configured.
     */
    protected function validateTimestamp(Request $request): bool
    {
        $maxSkew = $this->getMaxClockSkewSeconds();
        if ($maxSkew <= 0) {
            return true;
        }

        $date = $this->parseRequestDate($request);
        if (! is_string($date) || '' === trim($date)) {
            return false;
        }

        $timestamp = strtotime($date);
        if (false === $timestamp) {
            return false;
        }

        return abs(time() - $timestamp) <= $maxSkew;
    }

    /**
     * Hook for subclasses to enforce replay protection on nonce values.
     */
    protected function validateNonce(Request $request, string $nonce): bool
    {
        return true;
    }

    /**
     * @param  Request|KIdeRequest  $request
     * @return bool
     *
     * @phpstan-ignore-next-line
     */
    protected function validate(Request $request): bool
    {
        /** @phpstan-ignore-next-line */
        $signature = $request->getClientSignature();
        if (! is_string($signature) || '' === $signature) {
            return false;
        }

        /** @phpstan-ignore-next-line */
        $nonce = $request->getClientNonce();
        if (! is_string($nonce) || 10 > strlen($nonce)) {
            return false;
        }

        if (! $this->validateTimestamp($request) || ! $this->validateNonce($request, $nonce)) {
            return false;
        }

        $expected = $this->makeSignature($request);
        if (! is_string($expected) || '' === $expected) {
            return false;
        }

        return hash_equals($expected, $signature);
    }

    /**
     * @param  Request|KIdeRequest  $request
     *
     * @phpstan-ignore-next-line
     */
    protected function makeSignature(Request $request): ?string
    {
        /** @var null|GetUserLoginAccessSecret $user */
        $user = $request->user();
        $secret = $user instanceof GetUserLoginAccessSecret ? (string) $user->getUserLoginAccessSecret() : '';

        if ('' === $secret && ! $this->allowEmptySecret()) {
            return null;
        }

        $prefix = (string) $request->getClientHeaderPrefix();

        $string = sprintf(
            "%s\n%s\n%s\n%s\n%s\n%s\n%s",
            /** HTTP METHOD */
            strtoupper($request->getMethod()),
            /** HTTP URL */
            $request->getRequestUri(),
            /** HTTP DATE */
            $this->parseRequestDate($request) ?: '',
            /** HTTP CONTENT TYPE */
            $request->headers->get('CONTENT_TYPE', ''),
            /** HTTP CLIENT HEADERS */
            Collection::make($request->getClientHeaders()->all())
                ->forget([
                    /** 签名字符串 */
                    strtolower(sprintf('%sSignature', $prefix)),
                ])
                ->sortKeys()
                ->map(function ($value, $key) {
                    return sprintf('%s=%s', $key, implode(',', Arr::wrap($value)));
                })
                ->implode('&'),
            /** HTTP CONTENT */
            $request->getContent(),
            /** USER ACCESS SECRET */
            $secret
        );

        return md5($string);
    }

    protected function isOptional(Request $request): bool
    {
        $optional = Collection::make($this->getOptional())
            ->map(function ($optional) {
                if (is_string($optional) && '/' !== $optional) {
                    return ltrim($optional, '/');
                }

                return $optional;
            })
            ->values()->all();

        return $request->is($optional) || $request->fullUrlIs($optional);
    }

    protected function getOptional()
    {
        return ($this->optional ?: config('signature.optional')) ?: [];
    }
}
