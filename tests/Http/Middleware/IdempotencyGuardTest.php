<?php

namespace HughCube\Laravel\Knight\Tests\Http\Middleware;

use HughCube\Laravel\Knight\Http\Middleware\IdempotencyGuard;
use HughCube\Laravel\Knight\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use stdClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IdempotencyGuardTest extends TestCase
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('cache', [
            'default' => 'array',
            'stores' => [
                'array' => [
                    'driver' => 'array',
                    'serialize' => true,
                ],
            ],
        ]);
    }

    public function testPostWithIdempotencyKeyCachesResponse()
    {
        $middleware = new IdempotencyGuard();
        $request = Request::create('/api/orders', 'POST');
        $request->headers->set('X-Idempotency-Key', 'unique-key-123');

        $callCount = 0;
        $handler = function () use (&$callCount) {
            $callCount++;

            return new Response('created', 201);
        };

        // 第一次请求
        $response = $middleware->handle($request, $handler);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('created', $response->getContent());
        $this->assertNull($response->headers->get('X-Idempotent-Replayed'));
        $this->assertSame(1, $callCount);

        // 第二次请求（重复）
        $response2 = $middleware->handle($request, $handler);
        $this->assertSame(201, $response2->getStatusCode());
        $this->assertSame('created', $response2->getContent());
        $this->assertSame('true', $response2->headers->get('X-Idempotent-Replayed'));
        $this->assertSame(1, $callCount); // handler没有再被调用
    }

    public function testGetRequestPassesThrough()
    {
        $middleware = new IdempotencyGuard();
        $request = Request::create('/api/orders', 'GET');
        $request->headers->set('X-Idempotency-Key', 'get-key-123');

        $response = $middleware->handle($request, function () {
            return new Response('list', 200);
        });

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('list', $response->getContent());
    }

    public function testPostWithoutIdempotencyKeyPassesThrough()
    {
        $middleware = new IdempotencyGuard();
        $request = Request::create('/api/orders', 'POST');

        $callCount = 0;
        $handler = function () use (&$callCount) {
            $callCount++;

            return new Response('created', 201);
        };

        $middleware->handle($request, $handler);
        $middleware->handle($request, $handler);

        $this->assertSame(2, $callCount);
    }

    public function testPutRequestWithIdempotencyKey()
    {
        $middleware = new IdempotencyGuard();
        $request = Request::create('/api/orders/1', 'PUT');
        $request->headers->set('X-Idempotency-Key', 'put-key-123');

        $callCount = 0;
        $handler = function () use (&$callCount) {
            $callCount++;

            return new Response('updated', 200);
        };

        $middleware->handle($request, $handler);
        $response2 = $middleware->handle($request, $handler);

        $this->assertSame(1, $callCount);
        $this->assertSame('true', $response2->headers->get('X-Idempotent-Replayed'));
    }

    public function testShouldApply()
    {
        $middleware = new IdempotencyGuard();

        $this->assertTrue($this->callMethod($middleware, 'shouldApply', [Request::create('/', 'POST')]));
        $this->assertTrue($this->callMethod($middleware, 'shouldApply', [Request::create('/', 'PUT')]));
        $this->assertTrue($this->callMethod($middleware, 'shouldApply', [Request::create('/', 'PATCH')]));
        $this->assertFalse($this->callMethod($middleware, 'shouldApply', [Request::create('/', 'GET')]));
        $this->assertFalse($this->callMethod($middleware, 'shouldApply', [Request::create('/', 'DELETE')]));
    }

    public function testCacheKeyIsolatesUsersPathsAndMethods()
    {
        $middleware = new IdempotencyGuard();

        $reqA = Request::create('/api/orders', 'POST');
        $reqA->headers->set('X-Idempotency-Key', 'shared-key');
        $reqA->setUserResolver(function () {
            $u = new stdClass();
            $u->id = 1;

            return $u;
        });

        $reqB = Request::create('/api/orders', 'POST');
        $reqB->headers->set('X-Idempotency-Key', 'shared-key');
        $reqB->setUserResolver(function () {
            $u = new stdClass();
            $u->id = 2;

            return $u;
        });

        $reqOtherPath = Request::create('/api/payments', 'POST');
        $reqOtherPath->headers->set('X-Idempotency-Key', 'shared-key');
        $reqOtherPath->setUserResolver($reqA->getUserResolver());

        $resA = $middleware->handle($reqA, function () {
            return new Response('user-1-order', 201);
        });
        $resB = $middleware->handle($reqB, function () {
            return new Response('user-2-order', 201);
        });
        $resPath = $middleware->handle($reqOtherPath, function () {
            return new Response('user-1-payment', 201);
        });

        $this->assertSame('user-1-order', $resA->getContent());
        $this->assertSame('user-2-order', $resB->getContent());
        $this->assertNull($resB->headers->get('X-Idempotent-Replayed'));
        $this->assertSame('user-1-payment', $resPath->getContent());
        $this->assertNull($resPath->headers->get('X-Idempotent-Replayed'));
    }

    public function testDoesNotCacheErrorOrStreamedOrBinaryResponsesAndStripsSetCookie()
    {
        $middleware = new IdempotencyGuard();

        // 500 error should not be cached
        $calls = 0;
        $reqErr = Request::create('/api/err', 'POST');
        $reqErr->headers->set('X-Idempotency-Key', 'err-key');
        $middleware->handle($reqErr, function () use (&$calls) {
            $calls++;

            return new Response('fail', 500);
        });
        $middleware->handle($reqErr, function () use (&$calls) {
            $calls++;

            return new Response('ok', 200);
        });
        $this->assertSame(2, $calls);

        // StreamedResponse must not crash on replay
        $streamCalls = 0;
        $reqStream = Request::create('/api/stream', 'POST');
        $reqStream->headers->set('X-Idempotency-Key', 'stream-key');
        $streamHandler = function () use (&$streamCalls) {
            $streamCalls++;

            return new StreamedResponse(function () {
                echo 'streamed';
            }, 200);
        };
        $middleware->handle($reqStream, $streamHandler);
        $middleware->handle($reqStream, $streamHandler);
        $this->assertSame(2, $streamCalls);

        // BinaryFileResponse must not crash on replay
        $tmp = tempnam(sys_get_temp_dir(), 'knight_idem_');
        file_put_contents($tmp, 'bin');
        try {
            $binCalls = 0;
            $reqBin = Request::create('/api/bin', 'POST');
            $reqBin->headers->set('X-Idempotency-Key', 'bin-key');
            $binHandler = function () use (&$binCalls, $tmp) {
                $binCalls++;

                return new BinaryFileResponse($tmp, 200);
            };
            $middleware->handle($reqBin, $binHandler);
            $middleware->handle($reqBin, $binHandler);
            $this->assertSame(2, $binCalls);
        } finally {
            @unlink($tmp);
        }

        // Set-Cookie must be stripped from replayed responses
        $reqCookie = Request::create('/api/cookie', 'POST');
        $reqCookie->headers->set('X-Idempotency-Key', 'cookie-key');
        $middleware->handle($reqCookie, function () {
            $resp = new Response('ok', 200);
            $resp->headers->set('Set-Cookie', 'session=secret');

            return $resp;
        });
        $replayed = $middleware->handle($reqCookie, function () {
            return new Response('should-not-run', 200);
        });
        $this->assertSame('true', $replayed->headers->get('X-Idempotent-Replayed'));
        $this->assertNull($replayed->headers->get('Set-Cookie'));
    }

    public function testCorruptedOrUntrustedSerializedCacheFallsBackSafely()
    {
        $middleware = new IdempotencyGuard();
        $request = Request::create('/api/corrupt', 'POST');
        $request->headers->set('X-Idempotency-Key', 'corrupt-key');

        $cacheKey = $this->callMethod($middleware, 'buildCacheKey', [$request, 'corrupt-key']);
        Cache::store()->put($cacheKey, serialize(new stdClass()), 60);

        $response = $middleware->handle($request, function () {
            return new Response('fresh', 200);
        });

        $this->assertSame('fresh', $response->getContent());
        $this->assertNull($response->headers->get('X-Idempotent-Replayed'));
    }

    public function testConcurrentLockContentionReturns409()
    {
        $middleware = new IdempotencyGuard();
        $request = Request::create('/api/lock', 'POST');
        $request->headers->set('X-Idempotency-Key', 'lock-key');

        $cacheKey = $this->callMethod($middleware, 'buildCacheKey', [$request, 'lock-key']);
        $lock = Cache::store()->getStore()->lock($cacheKey.':lock', 30);
        $this->assertTrue($lock->get());

        try {
            $executed = false;
            $response = $middleware->handle($request, function () use (&$executed) {
                $executed = true;

                return new Response('ok', 200);
            });

            $this->assertFalse($executed);
            $this->assertSame(409, $response->getStatusCode());
        } finally {
            $lock->release();
        }
    }
}
