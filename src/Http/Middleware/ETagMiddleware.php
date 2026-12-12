<?php

namespace HughCube\Laravel\Knight\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ETagMiddleware
{
    /**
     * @param  Request  $request
     * @param  Closure  $next
     * @return Response
     */
    public function handle(Request $request, Closure $next)
    {
        /** @var Response $response */
        $response = $next($request);

        if (! $this->shouldProcess($request, $response)) {
            return $response;
        }

        $etag = $response->headers->get('ETag');
        if (! is_string($etag) || '' === $etag) {
            $content = $response->getContent();
            if (false === $content) {
                return $response;
            }

            $etag = $this->generateETag($content);
            $response->headers->set('ETag', $etag);
        }

        $ifNoneMatch = $request->headers->get('If-None-Match');
        if (is_string($ifNoneMatch) && $this->matchesIfNoneMatch($ifNoneMatch, $etag)) {
            $response->setStatusCode(304);
            $response->setContent('');
            $response->headers->remove('Content-Length');
            $response->headers->remove('Content-Type');
        }

        return $response;
    }

    /**
     * Match If-None-Match header against current ETag per RFC 9110 (supports *, multi-ETag list, and weak ETag W/).
     *
     * @param  string  $ifNoneMatch
     * @param  string  $etag
     * @return bool
     */
    protected function matchesIfNoneMatch(string $ifNoneMatch, string $etag): bool
    {
        $trimmed = trim($ifNoneMatch);
        if ('' === $trimmed) {
            return false;
        }

        if ('*' === $trimmed) {
            return true;
        }

        $normalizedTarget = $this->normalizeETag($etag);
        foreach (explode(',', $trimmed) as $candidate) {
            $candidate = trim($candidate);
            if ('*' === $candidate) {
                return true;
            }
            if ('' !== $candidate && $this->normalizeETag($candidate) === $normalizedTarget) {
                return true;
            }
        }

        return false;
    }

    /**
     * Strip optional weak ETag prefix (W/) for weak comparison.
     *
     * @param  string  $etag
     * @return string
     */
    protected function normalizeETag(string $etag): string
    {
        if (0 === strpos($etag, 'W/') || 0 === strpos($etag, 'w/')) {
            return substr($etag, 2);
        }

        return $etag;
    }

    /**
     * @param  Request  $request
     * @param  Response  $response
     * @return bool
     */
    protected function shouldProcess(Request $request, Response $response): bool
    {
        if (! in_array(strtoupper($request->method()), ['GET', 'HEAD'], true)) {
            return false;
        }

        if ($response->getStatusCode() !== 200) {
            return false;
        }

        return true;
    }

    /**
     * @param  string  $content
     * @return string
     */
    protected function generateETag(string $content): string
    {
        return '"'.md5($content).'"';
    }
}
