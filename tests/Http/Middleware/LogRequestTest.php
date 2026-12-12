<?php

namespace HughCube\Laravel\Knight\Tests\Http\Middleware;

use HughCube\Laravel\Knight\Http\Middleware\LogRequest;
use HughCube\Laravel\Knight\Tests\TestCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use TypeError;

class LogRequestTest extends TestCase
{
    /**
     * Create a LogRequest subclass that captures emitted logs in memory.
     *
     * @param  array<int, array<string, mixed>>  $captured
     * @param  array<string, mixed>  $overrides
     * @return LogRequest
     */
    protected function makeCapturingMiddleware(array &$captured, array $overrides = []): LogRequest
    {
        return new class($captured, $overrides) extends LogRequest
        {
            /** @var array<int, array<string, mixed>> */
            public $captured;

            /** @var array<string, mixed> */
            protected $overrides;

            /** @var array<int, Throwable> */
            public $internalExceptions = [];

            /**
             * @param  array<int, array<string, mixed>>  $captured
             * @param  array<string, mixed>  $overrides
             */
            public function __construct(array &$captured, array $overrides = [])
            {
                $this->captured = &$captured;
                $this->overrides = $overrides;
            }

            protected function getMaxBodyBytes(): int
            {
                return isset($this->overrides['max_body_bytes'])
                    ? (int) $this->overrides['max_body_bytes']
                    : parent::getMaxBodyBytes();
            }

            protected function getMaxReadBodyBytes(): int
            {
                return isset($this->overrides['max_read_body_bytes'])
                    ? (int) $this->overrides['max_read_body_bytes']
                    : parent::getMaxReadBodyBytes();
            }

            protected function writeLog(
                string $message,
                array $context,
                Request $request,
                ?Response $response
            ): void {
                if (isset($this->overrides['throw_on_write']) && $this->overrides['throw_on_write'] instanceof Throwable) {
                    throw $this->overrides['throw_on_write'];
                }

                $this->captured[] = [
                    'message' => $message,
                    'context' => $context,
                ];
            }

            protected function onLogException(Throwable $e, Request $request): void
            {
                $this->internalExceptions[] = $e;
            }
        };
    }

    public function testDownstreamCanReadJsonInputQueryAndRawContentIntact()
    {
        $captured = [];
        $middleware = $this->makeCapturingMiddleware($captured);

        $rawJson = '{"item":"book","qty":3,"meta":{"tag":"中文"}}';
        $request = Request::create(
            '/api/orders?page=2&sort=desc',
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CUSTOM' => 'val',
            ],
            $rawJson
        );

        $expectedResponse = new JsonResponse(['ok' => true, 'order_id' => 1001], 201);
        $expectedResponse->headers->set('X-Resp', 'kept');

        $downstreamObserved = [];
        $actualResponse = $middleware->handle($request, function (Request $req) use ($expectedResponse, &$downstreamObserved) {
            $downstreamObserved = [
                'raw_first' => $req->getContent(),
                'raw_second' => $req->getContent(),
                'json' => $req->json()->all(),
                'input_item' => $req->input('item'),
                'query_page' => $req->query('page'),
                'header' => $req->header('X-Custom'),
            ];

            return $expectedResponse;
        });

        // Response instance & content are 100% untouched
        $this->assertSame($expectedResponse, $actualResponse);
        $this->assertSame(201, $actualResponse->getStatusCode());
        $this->assertSame('kept', $actualResponse->headers->get('X-Resp'));
        $this->assertSame('{"ok":true,"order_id":1001}', $actualResponse->getContent());

        // Downstream reads are 100% intact
        $this->assertSame($rawJson, $downstreamObserved['raw_first']);
        $this->assertSame($rawJson, $downstreamObserved['raw_second']);
        $this->assertSame(['item' => 'book', 'qty' => 3, 'meta' => ['tag' => '中文']], $downstreamObserved['json']);
        $this->assertSame('book', $downstreamObserved['input_item']);
        $this->assertSame('2', $downstreamObserved['query_page']);
        $this->assertSame('val', $downstreamObserved['header']);

        // Logged request & response match accurately
        $this->assertCount(1, $captured);
        $ctx = $captured[0]['context'];
        $this->assertSame('POST', $ctx['method']);
        $this->assertSame(201, $ctx['status']);
        $this->assertSame($rawJson, $ctx['request']['body']);
        $this->assertSame(strlen($rawJson), $ctx['request']['body_size']);
        $this->assertFalse($ctx['request']['body_truncated']);
        $this->assertSame('{"ok":true,"order_id":1001}', $ctx['response']['body']);
        $this->assertFalse($ctx['response']['body_truncated']);
    }

    public function testDoesNotCallGetContentBeforeNextAndSupportsResourceStreamConsumption()
    {
        $captured = [];
        $middleware = $this->makeCapturingMiddleware($captured);

        $streamPayload = '{"stream":"payload-data-123"}';
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $streamPayload);
        rewind($stream);

        $request = new class() extends Request
        {
            public $getContentCalls = 0;

            public $throwAfterResourceConsumed = false;

            public $resourceConsumed = false;

            public function getContent(bool $asResource = false)
            {
                $this->getContentCalls++;

                if ($asResource) {
                    $this->resourceConsumed = true;

                    return parent::getContent(true);
                }

                if ($this->throwAfterResourceConsumed && $this->resourceConsumed) {
                    throw new LogicException('getContent() can only be called once when using the resource return type.');
                }

                return parent::getContent(false);
            }
        };
        $request->throwAfterResourceConsumed = true;
        $request->initialize([], [], [], [], [], [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/api/stream-input',
            'CONTENT_TYPE' => 'application/json',
        ], $stream);

        $callsBeforeNext = null;
        $downstreamRead = null;

        $response = $middleware->handle($request, function ($req) use (&$callsBeforeNext, &$downstreamRead) {
            $callsBeforeNext = $req->getContentCalls;
            $res = $req->getContent(true);
            $downstreamRead = stream_get_contents($res);

            return new Response('stream-ok', 200);
        });

        // Middleware MUST NOT call getContent() before $next runs
        $this->assertSame(0, $callsBeforeNext, 'Middleware must not call getContent() prior to downstream handler');
        // Downstream read the entire resource stream cleanly
        $this->assertSame($streamPayload, $downstreamRead);
        $this->assertSame('stream-ok', $response->getContent());

        // Middleware gracefully degrades when stream cannot be re-read after resource consumption
        $this->assertCount(1, $captured);
        $this->assertStringContainsString('stream already consumed', $captured[0]['context']['request']['body']);
        $this->assertSame('stream-ok', $captured[0]['context']['response']['body']);

        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    public function testDownstreamUploadedFileContentAndMoveAreCompletelyUnaffected()
    {
        $captured = [];
        $middleware = $this->makeCapturingMiddleware($captured);

        $binaryContent = "\x89PNG\r\n\x1a\n" . str_repeat("raw-image-bytes-\x00\xFF", 200);
        $tmpFile1 = tempnam(sys_get_temp_dir(), 'knight_up_1_');
        $tmpFile2 = tempnam(sys_get_temp_dir(), 'knight_up_2_');
        $destDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'knight_move_' . uniqid();
        mkdir($destDir, 0777, true);
        file_put_contents($tmpFile1, $binaryContent);
        file_put_contents($tmpFile2, 'second-file-content');

        try {
            $uploaded1 = new UploadedFile($tmpFile1, 'avatar.png', 'image/png', UPLOAD_ERR_OK, true);
            $uploaded2 = new UploadedFile($tmpFile2, 'doc.pdf', 'application/pdf', UPLOAD_ERR_OK, true);

            $request = new class() extends Request
            {
                public $getContentCalled = false;

                public $allFilesCalledBeforeNext = false;

                public $inNext = false;

                public function getContent(bool $asResource = false)
                {
                    $this->getContentCalled = true;

                    return parent::getContent($asResource);
                }

                public function allFiles()
                {
                    if (! $this->inNext) {
                        $this->allFilesCalledBeforeNext = true;
                    }

                    return parent::allFiles();
                }
            };
            $request->initialize(
                [],
                ['title' => 'Profile'],
                [],
                [],
                ['avatar' => $uploaded1, 'attachments' => [$uploaded2]],
                [
                    'REQUEST_METHOD' => 'POST',
                    'REQUEST_URI' => '/api/upload',
                    'CONTENT_TYPE' => 'multipart/form-data; boundary=----Boundary123',
                    'CONTENT_LENGTH' => (string) (strlen($binaryContent) + 1024),
                ],
                'raw-multipart-bytes-must-not-be-read'
            );

            $movedPath = null;
            $downstreamFileBytes = null;

            $response = $middleware->handle($request, function ($req) use ($destDir, &$movedPath, &$downstreamFileBytes) {
                $req->inNext = true;
                $file = $req->file('avatar');
                $downstreamFileBytes = file_get_contents($file->getPathname());
                $moved = $file->move($destDir, 'saved_avatar.png');
                $movedPath = $moved->getPathname();

                return new JsonResponse(['uploaded' => true]);
            });

            $this->assertSame(200, $response->getStatusCode());
            $this->assertFalse($request->getContentCalled, 'getContent() must never be called for multipart uploads');
            $this->assertFalse($request->allFilesCalledBeforeNext, 'allFiles() should not be triggered before $next');

            // Downstream read & moved file bytes are 100% identical to original
            $this->assertSame($binaryContent, $downstreamFileBytes);
            $this->assertNotNull($movedPath);
            $this->assertFileExists($movedPath);
            $this->assertSame($binaryContent, file_get_contents($movedPath));

            // Log captured accurate pre-move metadata
            $this->assertCount(1, $captured);
            $reqCtx = $captured[0]['context']['request'];
            $this->assertSame('{"title":"Profile"}', $reqCtx['body']);
            $this->assertSame('avatar.png', $reqCtx['files']['avatar']['original_name']);
            $this->assertSame('image/png', $reqCtx['files']['avatar']['client_mime']);
            $this->assertSame(strlen($binaryContent), $reqCtx['files']['avatar']['size']);
            $this->assertTrue($reqCtx['files']['avatar']['valid']);
            $this->assertSame('doc.pdf', $reqCtx['files']['attachments'][0]['original_name']);
            $this->assertSame(strlen('second-file-content'), $reqCtx['files']['attachments'][0]['size']);
        } finally {
            foreach ([$tmpFile1, $tmpFile2, $destDir . DIRECTORY_SEPARATOR . 'saved_avatar.png'] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            if (is_dir($destDir)) {
                @rmdir($destDir);
            }
        }
    }

    public function testDownstreamInputMutationDoesNotCorruptPreSnapshotAndIsNotReverted()
    {
        $captured = [];
        $middleware = $this->makeCapturingMiddleware($captured);

        $request = Request::create(
            '/api/form',
            'POST',
            ['name' => 'original'],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
                'HTTP_X_ORIG' => '1',
            ]
        );

        $middleware->handle($request, function (Request $req) {
            $req->merge(['name' => 'mutated', 'extra' => 'added']);
            $req->headers->set('X-Added', 'yes');

            return new Response('ok');
        });

        // Downstream mutations remain intact on the request object
        $this->assertSame('mutated', $request->input('name'));
        $this->assertSame('added', $request->input('extra'));
        $this->assertSame('yes', $request->headers->get('X-Added'));

        // Log preserved original client input and headers
        $this->assertCount(1, $captured);
        $this->assertSame('{"name":"original"}', $captured[0]['context']['request']['body']);
        $this->assertArrayHasKey('x-orig', $captured[0]['context']['request']['headers']);
        $this->assertArrayNotHasKey('x-added', $captured[0]['context']['request']['headers']);
    }

    public function testHardReadLimitPreventsCallingGetContentOnHugeRequest()
    {
        $captured = [];
        $middleware = $this->makeCapturingMiddleware($captured, [
            'max_read_body_bytes' => 1024,
        ]);

        $request = new class() extends Request
        {
            public $getContentCalled = false;

            public function getContent(bool $asResource = false)
            {
                $this->getContentCalled = true;

                return parent::getContent($asResource);
            }
        };
        $request->initialize([], [], [], [], [], [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/api/huge',
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => '5242880',
        ], 'should-never-be-read');

        $response = $middleware->handle($request, function () {
            return new Response('accepted', 202);
        });

        $this->assertSame(202, $response->getStatusCode());
        $this->assertFalse($request->getContentCalled, 'getContent() must not be called when Content-Length exceeds hard limit');
        $this->assertCount(1, $captured);

        $reqCtx = $captured[0]['context']['request'];
        $this->assertSame(5242880, $reqCtx['body_size']);
        $this->assertTrue($reqCtx['body_truncated']);
        $this->assertStringContainsString('exceeds limit', $reqCtx['body']);
    }

    public function testMultiMegabyteResponseIsReturnedIntactWhileLogIsSafelyTruncated()
    {
        $captured = [];
        $middleware = $this->makeCapturingMiddleware($captured, [
            'max_body_bytes' => 256,
        ]);

        // ~2MB multi-byte UTF-8 response body
        $largeBody = str_repeat('超大响应体数据测试1234567890', 60000);
        $largeSize = strlen($largeBody);

        $response = $middleware->handle(Request::create('/api/export', 'GET'), function () use ($largeBody) {
            return new Response($largeBody, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        });

        // Client receives complete uncorrupted 2MB response
        $this->assertSame($largeSize, strlen($response->getContent()));
        $this->assertSame($largeBody, $response->getContent());

        // Log contains bounded, valid UTF-8 truncated snippet with exact original size
        $this->assertCount(1, $captured);
        $respCtx = $captured[0]['context']['response'];
        $this->assertTrue($respCtx['body_truncated']);
        $this->assertSame($largeSize, $respCtx['body_size']);
        $this->assertLessThanOrEqual(256 + strlen('...(truncated)'), strlen($respCtx['body']));
        $this->assertTrue(mb_check_encoding($respCtx['body'], 'UTF-8'));
    }

    public function testHugeFormWithManyFieldsAndDeepNestingIsBoundedWithoutAffectingDownstream()
    {
        $captured = [];
        $middleware = $this->makeCapturingMiddleware($captured, [
            'max_body_bytes' => 512,
        ]);

        $fields = [];
        for ($i = 0; $i < 1500; $i++) {
            $fields['k_' . $i] = 'value_' . $i;
        }
        $fields['huge_base64'] = str_repeat('X', 100000);

        // 15-level nested array
        $deep = 'leaf';
        for ($d = 0; $d < 15; $d++) {
            $deep = ['nested' => $deep];
        }
        $fields['deep'] = $deep;

        $request = Request::create(
            '/api/huge-form',
            'POST',
            $fields,
            [],
            [],
            ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']
        );

        $downstreamCount = 0;
        $downstreamHugeLen = 0;
        $middleware->handle($request, function (Request $req) use (&$downstreamCount, &$downstreamHugeLen) {
            $downstreamCount = count($req->request->all());
            $downstreamHugeLen = strlen((string) $req->input('huge_base64'));

            return new Response('ok');
        });

        // Downstream still sees all original fields intact
        $this->assertSame(1502, $downstreamCount);
        $this->assertSame(100000, $downstreamHugeLen);

        // Log body is bounded and marked truncated
        $this->assertCount(1, $captured);
        $reqCtx = $captured[0]['context']['request'];
        $this->assertTrue($reqCtx['body_truncated']);
        $this->assertLessThanOrEqual(512 + strlen('...(truncated)'), strlen($reqCtx['body']));
        $this->assertTrue(mb_check_encoding($reqCtx['body'], 'UTF-8'));
    }

    public function testUtf8BoundaryTruncationAlwaysProducesValidUtf8AcrossAllByteOffsets()
    {
        // Mix of 1-byte ASCII, 3-byte CJK, and 4-byte emoji
        $payload = 'A你好🚀世界B🎉测试';

        for ($limit = 1; $limit <= 16; $limit++) {
            $captured = [];
            $middleware = $this->makeCapturingMiddleware($captured, [
                'max_body_bytes' => $limit,
            ]);

            $middleware->handle(
                Request::create('/api/utf8', 'POST', [], [], [], ['CONTENT_TYPE' => 'text/plain'], $payload),
                function () use ($payload) {
                    return new Response($payload, 200, ['Content-Type' => 'text/plain']);
                }
            );

            $this->assertCount(1, $captured);
            $reqBody = $captured[0]['context']['request']['body'];
            $respBody = $captured[0]['context']['response']['body'];

            $this->assertTrue(mb_check_encoding($reqBody, 'UTF-8'), "Invalid UTF-8 on request at limit={$limit}");
            $this->assertTrue(mb_check_encoding($respBody, 'UTF-8'), "Invalid UTF-8 on response at limit={$limit}");
            $this->assertStringContainsString('...(truncated)', $reqBody);
            $this->assertStringContainsString('...(truncated)', $respBody);
        }
    }

    public function testStreamedResponseAndBinaryFileResponseRemainCompletelyIntact()
    {
        $captured = [];
        $middleware = $this->makeCapturingMiddleware($captured);

        // 1. StreamedResponse: callback must run 0 times during middleware, and exactly 1 time on sendContent()
        $callbackRuns = 0;
        $streamed = new StreamedResponse(function () use (&$callbackRuns) {
            $callbackRuns++;
            echo 'chunk-1|chunk-2';
        }, 200, ['Content-Type' => 'text/event-stream']);

        $returnedStream = $middleware->handle(Request::create('/stream', 'GET'), function () use ($streamed) {
            return $streamed;
        });

        $this->assertSame($streamed, $returnedStream);
        $this->assertSame(0, $callbackRuns, 'StreamedResponse callback must not execute inside middleware');

        ob_start();
        $returnedStream->sendContent();
        $streamOutput = ob_get_clean();
        $this->assertSame(1, $callbackRuns);
        $this->assertSame('chunk-1|chunk-2', $streamOutput);

        // 2. BinaryFileResponse: file must remain untouched and readable
        $tmpFile = tempnam(sys_get_temp_dir(), 'knight_dl_');
        $fileBytes = "%PDF-1.7\x00\xFFbinary-pdf-body";
        file_put_contents($tmpFile, $fileBytes);

        try {
            $binaryResp = new BinaryFileResponse($tmpFile, 200, ['Content-Type' => 'application/pdf']);
            $returnedBinary = $middleware->handle(Request::create('/download', 'GET'), function () use ($binaryResp) {
                return $binaryResp;
            });

            $this->assertSame($binaryResp, $returnedBinary);
            $this->assertFileExists($tmpFile);
            $this->assertSame($fileBytes, file_get_contents($tmpFile));

            // 3. RedirectResponse
            $redirectResp = new RedirectResponse('https://example.com/target', 302);
            $returnedRedirect = $middleware->handle(Request::create('/redirect', 'GET'), function () use ($redirectResp) {
                return $redirectResp;
            });
            $this->assertSame($redirectResp, $returnedRedirect);

            $this->assertCount(3, $captured);
            $this->assertStringContainsString('streamed response omitted', $captured[0]['context']['response']['body']);
            $this->assertStringContainsString('binary file response', $captured[1]['context']['response']['body']);
            $this->assertSame(strlen($fileBytes), $captured[1]['context']['response']['body_size']);
            $this->assertSame('[redirect: https://example.com/target]', $captured[2]['context']['response']['body']);
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    public function testBinaryEncodedAndNonUtf8PayloadsAreSafelyOmitted()
    {
        $captured = [];
        $middleware = $this->makeCapturingMiddleware($captured);

        $middleware->handle(
            Request::create('/api/bin', 'PUT', [], [], [], [
                'CONTENT_TYPE' => 'application/octet-stream',
                'CONTENT_LENGTH' => '1000',
            ], "\x00\x01\x02\xFF"),
            function () {
                return new Response("\x89PNG\r\n\x1a\n", 200, ['Content-Type' => 'image/png']);
            }
        );

        $middleware->handle(
            Request::create('/api/gzip', 'POST', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_CONTENT_ENCODING' => 'gzip',
                'CONTENT_LENGTH' => '512',
            ], gzencode('{"a":1}')),
            function () {
                return new Response(gzencode('{"ok":true}'), 200, [
                    'Content-Type' => 'application/json',
                    'Content-Encoding' => 'gzip',
                ]);
            }
        );

        $middleware->handle(
            Request::create('/api/raw-non-utf8', 'POST', [], [], [], [], "\x00\xFF\xFE\x01"),
            function () {
                return new Response("\xFF\xFE\x00\x01", 200);
            }
        );

        $this->assertCount(3, $captured);
        $this->assertStringContainsString('binary body omitted', $captured[0]['context']['request']['body']);
        $this->assertStringContainsString('binary response omitted', $captured[0]['context']['response']['body']);

        $this->assertStringContainsString('encoded body omitted', $captured[1]['context']['request']['body']);
        $this->assertStringContainsString('encoded response omitted', $captured[1]['context']['response']['body']);

        $this->assertStringContainsString('non-utf8 binary content omitted', $captured[2]['context']['request']['body']);
        $this->assertStringContainsString('non-utf8 binary content omitted', $captured[2]['context']['response']['body']);
    }

    public function testInvalidUploadedFileDoesNotBreakRequestOrLogging()
    {
        $captured = [];
        $middleware = $this->makeCapturingMiddleware($captured);

        $failedUpload = new UploadedFile('', 'too_big.zip', 'application/zip', UPLOAD_ERR_INI_SIZE, true);
        $request = Request::create(
            '/api/upload-fail',
            'POST',
            ['note' => 'retry'],
            [],
            ['archive' => $failedUpload],
            ['CONTENT_TYPE' => 'multipart/form-data; boundary=---x']
        );

        $response = $middleware->handle($request, function () {
            return new Response('handled', 422);
        });

        $this->assertSame(422, $response->getStatusCode());
        $this->assertCount(1, $captured);
        $fileMeta = $captured[0]['context']['request']['files']['archive'];
        $this->assertSame('too_big.zip', $fileMeta['original_name']);
        $this->assertSame(UPLOAD_ERR_INI_SIZE, $fileMeta['error']);
        $this->assertFalse($fileMeta['valid']);
        $this->assertNull($fileMeta['size']);
    }

    public function testMalformedHostHeaderDoesNotBreakMiddlewareOrLogging()
    {
        $captured = [];
        $middleware = $this->makeCapturingMiddleware($captured);

        $request = Request::create('/api/malformed-host?a=1', 'GET', [], [], [], [
            'HTTP_HOST' => 'bad/host:invalid',
            'REMOTE_ADDR' => '127.0.0.1',
        ]);

        $response = $middleware->handle($request, function () {
            return new Response('still-works', 200);
        });

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('still-works', $response->getContent());
        $this->assertCount(1, $captured);
        $this->assertStringContainsString('/api/malformed-host', $captured[0]['context']['uri']);
    }

    public function testDownstreamExceptionIsLoggedAndRethrownAsExactSameInstance()
    {
        $captured = [];
        $middleware = $this->makeCapturingMiddleware($captured);
        $originalException = new RuntimeException('Downstream failure', 503);

        $caught = null;
        try {
            $middleware->handle(Request::create('/throws', 'POST'), function () use ($originalException) {
                throw $originalException;
            });
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame($originalException, $caught);
        $this->assertCount(1, $captured);
        $this->assertStringContainsString('EXCEPTION(RuntimeException)', $captured[0]['message']);
        $this->assertSame(RuntimeException::class, $captured[0]['context']['exception']['class']);
        $this->assertSame('Downstream failure', $captured[0]['context']['exception']['message']);
    }

    public function testLoggingExceptionOrErrorNeverImpactsBusinessResponse()
    {
        foreach ([new RuntimeException('Disk full'), new TypeError('Bad log formatter')] as $error) {
            $captured = [];
            $middleware = $this->makeCapturingMiddleware($captured, [
                'throw_on_write' => $error,
            ]);

            $expected = new JsonResponse(['paid' => true], 200);
            $actual = $middleware->handle(Request::create('/api/pay', 'POST'), function () use ($expected) {
                return $expected;
            });

            $this->assertSame($expected, $actual);
            $this->assertSame('{"paid":true}', $actual->getContent());
            $this->assertCount(1, $middleware->internalExceptions);
            $this->assertSame($error, $middleware->internalExceptions[0]);
        }
    }

    public function testLaravelRouterEndToEndPipelineIntegration()
    {
        $handler = $this->setupTestLogHandler();
        $initialCount = null !== $handler ? count($handler->getRecords()) : 0;

        Route::middleware([LogRequest::class])->post('/knight-e2e-echo', function (Request $request) {
            return response()->json([
                'received' => $request->input('hello'),
                'raw_len' => strlen((string) $request->getContent()),
            ], 200);
        });

        $res = $this->postJson('/knight-e2e-echo', ['hello' => 'world']);

        $res->assertStatus(200);
        $res->assertExactJson([
            'received' => 'world',
            'raw_len' => strlen('{"hello":"world"}'),
        ]);

        if (null !== $handler) {
            $records = $handler->getRecords();
            $this->assertGreaterThan($initialCount, count($records));
            $last = end($records);
            $this->assertStringContainsString('HTTP POST', $last['message']);
            $this->assertStringContainsString('/knight-e2e-echo', $last['message']);
            $this->assertSame('{"hello":"world"}', $last['context']['request']['body']);
            $this->assertSame(200, $last['context']['status']);
        }
    }
}
