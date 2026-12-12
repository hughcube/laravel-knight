<?php

namespace HughCube\Laravel\Knight\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class IdempotencyGuard
{
    /**
     * @param  Request  $request
     * @param  Closure  $next
     * @param  int|string  $ttl
     * @return Response
     */
    public function handle(Request $request, Closure $next, $ttl = 86400)
    {
        $ttl = intval($ttl);

        if (! $this->shouldApply($request)) {
            return $next($request);
        }

        $idempotencyKey = $this->getIdempotencyKey($request);
        if (null === $idempotencyKey) {
            return $next($request);
        }

        $cacheKey = $this->buildCacheKey($request, $idempotencyKey);
        $cache = $this->getCacheStore();

        $replayed = $this->tryReplayCachedResponse($cache, $cacheKey);
        if (null !== $replayed) {
            return $replayed;
        }

        $lock = $this->acquireLock($cache, $cacheKey);
        if (false === $lock) {
            $replayed = $this->tryReplayCachedResponse($cache, $cacheKey);
            if (null !== $replayed) {
                return $replayed;
            }

            return $this->buildConflictResponse();
        }

        try {
            $replayed = $this->tryReplayCachedResponse($cache, $cacheKey);
            if (null !== $replayed) {
                return $replayed;
            }

            /** @var Response $response */
            $response = $next($request);

            if ($ttl > 0 && $this->shouldCacheResponse($response)) {
                $serialized = $this->serializeResponse($response);
                if (null !== $serialized) {
                    $cache->put($cacheKey, $serialized, $ttl);
                }
            }

            return $response;
        } finally {
            if (null !== $lock) {
                try {
                    $lock->release();
                } catch (Throwable $e) {
                    // Ignore lock release failures
                }
            }
        }
    }

    /**
     * @param  Repository  $cache
     * @param  string  $cacheKey
     * @return Response|null
     */
    protected function tryReplayCachedResponse(Repository $cache, string $cacheKey): ?Response
    {
        $cached = $cache->get($cacheKey);
        if (! is_string($cached) || '' === $cached) {
            return null;
        }

        $response = $this->unserializeResponse($cached);
        if (null === $response) {
            return null;
        }

        $response->headers->set('X-Idempotent-Replayed', 'true');

        return $response;
    }

    /**
     * Acquire a short-lived lock when the underlying cache store supports LockProvider.
     * Returns Lock on acquisition, false on lock contention, or null if locking is unsupported.
     *
     * @param  Repository  $cache
     * @param  string  $cacheKey
     * @return \Illuminate\Contracts\Cache\Lock|false|null
     */
    protected function acquireLock(Repository $cache, string $cacheKey)
    {
        if (! method_exists($cache, 'getStore')) {
            return null;
        }

        $store = $cache->getStore();
        if (! $store instanceof LockProvider) {
            return null;
        }

        $lock = $store->lock($cacheKey.':lock', $this->getLockSeconds());
        if ($lock->get()) {
            return $lock;
        }

        return false;
    }

    /**
     * @return int
     */
    protected function getLockSeconds(): int
    {
        return 30;
    }

    /**
     * @return Response
     */
    protected function buildConflictResponse(): Response
    {
        return new Response('A request with this idempotency key is currently in progress.', 409);
    }

    /**
     * @param  Request  $request
     * @return string|null
     */
    protected function getIdempotencyKey(Request $request): ?string
    {
        $key = $request->header('X-Idempotency-Key');

        return is_string($key) && strlen($key) > 0 ? $key : null;
    }

    /**
     * Build a scoped cache key isolating method, path, authenticated user, and idempotency key.
     *
     * @param  Request  $request
     * @param  string  $idempotencyKey
     * @return string
     */
    protected function buildCacheKey(Request $request, string $idempotencyKey): string
    {
        $scope = sprintf(
            '%s|%s|%s|%s',
            strtoupper($request->method()),
            '/'.ltrim($request->path(), '/'),
            $this->resolveUserScope($request),
            $idempotencyKey
        );

        return $this->getCacheKey($scope);
    }

    /**
     * @param  Request  $request
     * @return string
     */
    protected function resolveUserScope(Request $request): string
    {
        try {
            $user = $request->user();
            if ($user instanceof Authenticatable) {
                $id = $user->getAuthIdentifier();
                if (is_int($id) || is_string($id)) {
                    return get_class($user).':'.$id;
                }
            } elseif (is_object($user) && isset($user->id) && (is_int($user->id) || is_string($user->id))) {
                return get_class($user).':'.$user->id;
            }
        } catch (Throwable $e) {
            // Ignore auth resolution failures
        }

        return 'guest';
    }

    /**
     * @param  string  $idempotencyKey
     * @return string
     */
    protected function getCacheKey(string $idempotencyKey): string
    {
        return 'knight_idempotency:'.md5($idempotencyKey);
    }

    /**
     * @return Repository
     */
    protected function getCacheStore()
    {
        return Cache::store();
    }

    /**
     * @param  Request  $request
     * @return bool
     */
    protected function shouldApply(Request $request): bool
    {
        return in_array(strtoupper($request->method()), ['POST', 'PUT', 'PATCH'], true);
    }

    /**
     * Only cache replayable non-streamed responses with 2xx status codes.
     *
     * @param  Response  $response
     * @return bool
     */
    protected function shouldCacheResponse(Response $response): bool
    {
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return false;
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            return false;
        }

        return false !== $response->getContent();
    }

    /**
     * Headers stripped before caching to avoid leaking session cookies or hop-by-hop headers.
     *
     * @return array<int, string>
     */
    protected function getExcludedHeaders(): array
    {
        return [
            'set-cookie',
            'connection',
            'keep-alive',
            'transfer-encoding',
            'te',
            'trailer',
            'upgrade',
        ];
    }

    /**
     * @param  Response  $response
     * @return string|null
     */
    protected function serializeResponse(Response $response): ?string
    {
        $content = $response->getContent();
        if (! is_string($content)) {
            return null;
        }

        $excluded = array_flip($this->getExcludedHeaders());
        $headers = [];
        foreach ($response->headers->all() as $name => $values) {
            if (isset($excluded[strtolower((string) $name)])) {
                continue;
            }
            $headers[$name] = $values;
        }

        $encoded = json_encode([
            'v' => 2,
            'status' => $response->getStatusCode(),
            'headers' => $headers,
            'content_b64' => base64_encode($content),
        ]);

        return is_string($encoded) ? $encoded : null;
    }

    /**
     * Safely decode a cached response payload without allowing PHP object instantiation.
     *
     * @param  string  $data
     * @return Response|null
     */
    protected function unserializeResponse(string $data): ?Response
    {
        $decoded = json_decode($data, true);
        if (JSON_ERROR_NONE === json_last_error() && is_array($decoded) && isset($decoded['v']) && 2 === $decoded['v']) {
            if (! isset($decoded['status'], $decoded['headers'], $decoded['content_b64'])
                || ! is_int($decoded['status'])
                || ! is_array($decoded['headers'])
                || ! is_string($decoded['content_b64'])
            ) {
                return null;
            }

            $content = base64_decode($decoded['content_b64'], true);
            if (false === $content) {
                return null;
            }

            return new Response($content, $decoded['status'], $decoded['headers']);
        }

        // Backward-compatible fallback for legacy PHP-serialized entries, strictly disabling object instantiation.
        $legacy = @unserialize($data, ['allowed_classes' => false]);
        if (! is_array($legacy)
            || ! isset($legacy['status'], $legacy['headers'])
            || ! array_key_exists('content', $legacy)
            || ! is_int($legacy['status'])
            || ! is_array($legacy['headers'])
            || ! is_string($legacy['content'])
        ) {
            return null;
        }

        return new Response($legacy['content'], $legacy['status'], $legacy['headers']);
    }
}
