<?php

namespace HughCube\Laravel\Knight\Tests\Http\Middleware;

use HughCube\Laravel\Knight\Http\Middleware\ETagMiddleware;
use HughCube\Laravel\Knight\Tests\TestCase;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ETagMiddlewareTest extends TestCase
{
    public function testGetRequestReturnsETagHeader()
    {
        $middleware = new ETagMiddleware();
        $request = Request::create('/test', 'GET');

        $response = $middleware->handle($request, function () {
            return new Response('hello world', 200);
        });

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($response->headers->get('ETag'));
        $this->assertSame('"'.md5('hello world').'"', $response->headers->get('ETag'));
    }

    public function testMatchingIfNoneMatchReturns304()
    {
        $middleware = new ETagMiddleware();
        $etag = '"'.md5('hello world').'"';

        $request = Request::create('/test', 'GET');
        $request->headers->set('If-None-Match', $etag);

        $response = $middleware->handle($request, function () {
            return new Response('hello world', 200);
        });

        $this->assertSame(304, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
    }

    public function testNonMatchingIfNoneMatchReturns200()
    {
        $middleware = new ETagMiddleware();

        $request = Request::create('/test', 'GET');
        $request->headers->set('If-None-Match', '"oldetag"');

        $response = $middleware->handle($request, function () {
            return new Response('hello world', 200);
        });

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('hello world', $response->getContent());
    }

    public function testPostRequestDoesNotAddETag()
    {
        $middleware = new ETagMiddleware();
        $request = Request::create('/test', 'POST');

        $response = $middleware->handle($request, function () {
            return new Response('created', 200);
        });

        $this->assertNull($response->headers->get('ETag'));
    }

    public function testNon200ResponseDoesNotAddETag()
    {
        $middleware = new ETagMiddleware();
        $request = Request::create('/test', 'GET');

        $response = $middleware->handle($request, function () {
            return new Response('not found', 404);
        });

        $this->assertNull($response->headers->get('ETag'));
    }

    public function testHeadRequestReturnsETag()
    {
        $middleware = new ETagMiddleware();
        $request = Request::create('/test', 'HEAD');

        $response = $middleware->handle($request, function () {
            return new Response('content', 200);
        });

        $this->assertNotNull($response->headers->get('ETag'));
    }

    public function testFalseContentDoesNotAddETag()
    {
        $middleware = new ETagMiddleware();
        $request = Request::create('/test', 'GET');

        $response = $middleware->handle($request, function () {
            return new StreamedResponse(function () {
                echo 'ignored';
            }, 200);
        });

        $this->assertNull($response->headers->get('ETag'));
    }

    public function testSupportsWeakETagMultiListWildcardAndPreservesExistingETag()
    {
        $middleware = new ETagMiddleware();
        $etag = '"'.md5('hello world').'"';

        // Weak ETag match (e.g. Nginx gzip)
        $weakReq = Request::create('/test', 'GET');
        $weakReq->headers->set('If-None-Match', 'W/'.$etag);
        $weakResp = $middleware->handle($weakReq, function () {
            return new Response('hello world', 200, ['Content-Type' => 'text/plain', 'Content-Length' => '11']);
        });
        $this->assertSame(304, $weakResp->getStatusCode());
        $this->assertSame('', $weakResp->getContent());
        $this->assertNull($weakResp->headers->get('Content-Length'));
        $this->assertNull($weakResp->headers->get('Content-Type'));

        // Multi-ETag list match
        $listReq = Request::create('/test', 'GET');
        $listReq->headers->set('If-None-Match', '"other", W/'.$etag.', "another"');
        $listResp = $middleware->handle($listReq, function () {
            return new Response('hello world', 200);
        });
        $this->assertSame(304, $listResp->getStatusCode());

        // Wildcard *
        $wildReq = Request::create('/test', 'GET');
        $wildReq->headers->set('If-None-Match', '*');
        $wildResp = $middleware->handle($wildReq, function () {
            return new Response('hello world', 200);
        });
        $this->assertSame(304, $wildResp->getStatusCode());

        // Existing downstream ETag is preserved
        $customReq = Request::create('/test', 'GET');
        $customResp = $middleware->handle($customReq, function () {
            return new Response('hello world', 200, ['ETag' => '"custom-v1"']);
        });
        $this->assertSame('"custom-v1"', $customResp->headers->get('ETag'));
    }
}
