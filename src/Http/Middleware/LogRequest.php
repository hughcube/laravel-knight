<?php

/**
 * Created by PhpStorm.
 * User: hugh.li
 * Date: 2021/10/28
 * Time: 11:34.
 */

namespace HughCube\Laravel\Knight\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class LogRequest
{
    /**
     * Handle an incoming request and safely log both request and response.
     *
     * Design invariants:
     * - Never consumes or alters request streams before downstream handlers run.
     * - Never alters request attributes, parsed files, or response objects.
     * - Never throws logging failures back into application traffic.
     *
     * @param  Request  $request
     * @param  callable  $next
     * @return Response
     *
     * @throws Throwable
     */
    public function handle(Request $request, callable $next): Response
    {
        $startTime = hrtime(true);
        $requestSnapshot = [];

        try {
            $requestSnapshot = $this->capturePreRequestSnapshot($request);
        } catch (Throwable $e) {
            $this->onLogException($e, $request);
        }

        $response = null;
        $exception = null;

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $exception = $e;
            throw $e;
        } finally {
            $this->safeLog($request, $response, $exception, $startTime, $requestSnapshot);
        }

        return $response;
    }

    /**
     * Maximum bytes kept for logged request/response body before UTF-8 safe truncation.
     *
     * @return int
     */
    protected function getMaxBodyBytes(): int
    {
        return 8192;
    }

    /**
     * Hard byte limit above which raw request body is not read into memory.
     *
     * @return int
     */
    protected function getMaxReadBodyBytes(): int
    {
        return 1048576;
    }

    /**
     * Maximum recursion depth when inspecting nested uploaded files or form arrays.
     *
     * @return int
     */
    protected function getMaxRecursionDepth(): int
    {
        return 10;
    }

    /**
     * Finalize context and write log without ever breaking the main request.
     *
     * @param  Request  $request
     * @param  Response|null  $response
     * @param  Throwable|null  $exception
     * @param  int|float  $startTime
     * @param  array<string, mixed>  $requestSnapshot
     * @return void
     */
    protected function safeLog(Request $request, ?Response $response, ?Throwable $exception, $startTime, array $requestSnapshot): void
    {
        try {
            $durationMs = round((hrtime(true) - $startTime) / 1000000, 2);
            $uri = $requestSnapshot['uri'] ?? $this->safeGetUri($request);
            $method = $requestSnapshot['method'] ?? strtoupper($request->getMethod());
            $files = $requestSnapshot['files'] ?? [];

            $bodyInfo = isset($requestSnapshot['body_info']) ? $requestSnapshot['body_info'] : $this->extractDeferredRequestBody($request, ! empty($files));

            $context = [
                'method' => $method,
                'uri' => $uri,
                'ip' => array_key_exists('ip', $requestSnapshot) ? $requestSnapshot['ip'] : $this->safeGetIp($request),
                'duration_ms' => $durationMs,
                'request' => [
                    'headers' => $requestSnapshot['headers'] ?? $request->headers->all(),
                    'body' => $bodyInfo['body'],
                    'body_size' => $bodyInfo['body_size'],
                    'body_truncated' => $bodyInfo['body_truncated'],
                ],
            ];

            if (! empty($files)) {
                $context['request']['files'] = $files;
            }

            if (null !== $response) {
                $context['status'] = $response->getStatusCode();
                $context['response'] = $this->extractResponseData($response);
            }

            if (null !== $exception) {
                $context['exception'] = [
                    'class' => get_class($exception),
                    'code' => $exception->getCode(),
                    'message' => $this->truncateText($exception->getMessage(), 1024),
                ];
            }

            $message = $this->formatMessage($method, $uri, $response, $exception, $durationMs);

            $this->writeLog($message, $context, $request, $response);
        } catch (Throwable $e) {
            $this->onLogException($e, $request);
        }
    }

    /**
     * Format a concise single-line log message.
     *
     * @param  string  $method
     * @param  string  $uri
     * @param  Response|null  $response
     * @param  Throwable|null  $exception
     * @param  float  $durationMs
     * @return string
     */
    protected function formatMessage(string $method, string $uri, ?Response $response, ?Throwable $exception, float $durationMs): string
    {
        if (null !== $exception) {
            return sprintf('HTTP %s %s EXCEPTION(%s) %.2fms', $method, $uri, get_class($exception), $durationMs);
        }

        $status = null !== $response ? $response->getStatusCode() : 0;

        return sprintf('HTTP %s %s %d %.2fms', $method, $uri, $status, $durationMs);
    }

    /**
     * Capture only lightweight, non-stream request metadata before calling $next.
     *
     * Raw stream reading via $request->getContent() is intentionally deferred until after $next
     * so downstream handlers remain free to consume the request as a resource stream or reject
     * unauthorized payloads without premature memory allocation.
     *
     * @param  Request  $request
     * @return array<string, mixed>
     */
    protected function capturePreRequestSnapshot(Request $request): array
    {
        // Read directly from FileBag to avoid triggering Request::allFiles() lazy mutation.
        $files = $this->extractUploadedFiles($request->files->all());
        $contentType = $this->normalizeContentType($request->headers->get('Content-Type'));
        $contentLength = $this->parseContentLength($request->headers->get('Content-Length'));

        $snapshot = [
            'method' => strtoupper($request->getMethod()),
            'uri' => $this->safeGetUri($request),
            'ip' => $this->safeGetIp($request),
            'headers' => $request->headers->all(),
            'files' => $files,
        ];

        // Multipart/file uploads: never touch php://input; snapshot parsed form fields before $next.
        // URL-encoded forms: snapshot parsed fields only when non-empty, otherwise fall back to deferred raw body
        // (e.g., POST requests sent with default form content-type whose raw payload was not parsed into $_POST).
        if ('multipart/form-data' === $contentType || ! empty($files)) {
            $snapshot['body_info'] = $this->formatFormPayload($request->request->all(), $contentLength);
        } elseif ('application/x-www-form-urlencoded' === $contentType && ! empty($request->request->all())) {
            $snapshot['body_info'] = $this->formatFormPayload($request->request->all(), $contentLength);
        }

        return $snapshot;
    }

    /**
     * Safely read raw request body after $next has executed.
     *
     * @param  Request  $request
     * @param  bool  $hasFiles
     * @return array{body: string, body_size: int|null, body_truncated: bool}
     */
    protected function extractDeferredRequestBody(Request $request, bool $hasFiles): array
    {
        $contentLength = $this->parseContentLength($request->headers->get('Content-Length'));
        $contentType = $this->normalizeContentType($request->headers->get('Content-Type'));

        if ('multipart/form-data' === $contentType || $hasFiles) {
            return $this->formatFormPayload($request->request->all(), $contentLength);
        }

        if ('application/x-www-form-urlencoded' === $contentType && ! empty($request->request->all())) {
            return $this->formatFormPayload($request->request->all(), $contentLength);
        }

        $contentEncoding = strtolower(trim((string) $request->headers->get('Content-Encoding', '')));
        if ('' !== $contentEncoding && 'identity' !== $contentEncoding) {
            return [
                'body' => sprintf('[encoded body omitted: %s]', $contentEncoding),
                'body_size' => $contentLength,
                'body_truncated' => false,
            ];
        }

        if ('' !== $contentType && ! $this->isTextContentType($contentType)) {
            return [
                'body' => sprintf('[binary body omitted: %s]', $contentType),
                'body_size' => $contentLength,
                'body_truncated' => false,
            ];
        }

        $hardLimit = $this->getMaxReadBodyBytes();
        if (null !== $contentLength && $hardLimit > 0 && $contentLength > $hardLimit) {
            return [
                'body' => sprintf('[body omitted: content-length %d exceeds limit %d]', $contentLength, $hardLimit),
                'body_size' => $contentLength,
                'body_truncated' => true,
            ];
        }

        try {
            $raw = $request->getContent();
        } catch (Throwable $e) {
            return [
                'body' => '[request body unavailable: stream already consumed]',
                'body_size' => $contentLength,
                'body_truncated' => false,
            ];
        }

        if (! is_string($raw) || '' === $raw) {
            return ['body' => '', 'body_size' => 0, 'body_truncated' => false];
        }

        return $this->formatTextPayload($raw);
    }

    /**
     * Safely extract response headers and body.
     *
     * @param  Response  $response
     * @return array<string, mixed>
     */
    protected function extractResponseData(Response $response): array
    {
        $bodyInfo = $this->extractResponseBody($response);

        return [
            'status' => $response->getStatusCode(),
            'headers' => $response->headers->all(),
            'body' => $bodyInfo['body'],
            'body_size' => $bodyInfo['body_size'],
            'body_truncated' => $bodyInfo['body_truncated'],
        ];
    }

    /**
     * Safely extract response body, protecting binary files, streams, redirects, and huge responses.
     *
     * @param  Response  $response
     * @return array{body: string, body_size: int|null, body_truncated: bool}
     */
    protected function extractResponseBody(Response $response): array
    {
        $contentLength = $this->parseContentLength($response->headers->get('Content-Length'));

        if ($response instanceof BinaryFileResponse) {
            return $this->extractBinaryFileResponseBody($response, $contentLength);
        }

        if ($response instanceof StreamedResponse) {
            $contentType = $this->normalizeContentType($response->headers->get('Content-Type'));

            return [
                'body' => sprintf('[streamed response omitted: %s]', '' !== $contentType ? $contentType : 'unknown'),
                'body_size' => $contentLength,
                'body_truncated' => false,
            ];
        }

        if ($response instanceof RedirectResponse) {
            return [
                'body' => sprintf('[redirect: %s]', $response->getTargetUrl()),
                'body_size' => $contentLength,
                'body_truncated' => false,
            ];
        }

        $contentEncoding = strtolower(trim((string) $response->headers->get('Content-Encoding', '')));
        if ('' !== $contentEncoding && 'identity' !== $contentEncoding) {
            $size = null !== $contentLength
                ? $contentLength
                : (null !== ($raw = $this->safeGetResponseContent($response)) ? strlen($raw) : null);

            return [
                'body' => sprintf('[encoded response omitted: %s]', $contentEncoding),
                'body_size' => $size,
                'body_truncated' => false,
            ];
        }

        $contentType = $this->normalizeContentType($response->headers->get('Content-Type'));
        if ('' !== $contentType && ! $this->isTextContentType($contentType)) {
            $size = null !== $contentLength
                ? $contentLength
                : (null !== ($raw = $this->safeGetResponseContent($response)) ? strlen($raw) : null);

            return [
                'body' => sprintf('[binary response omitted: %s]', $contentType),
                'body_size' => $size,
                'body_truncated' => false,
            ];
        }

        $raw = $this->safeGetResponseContent($response);
        if (null === $raw || '' === $raw) {
            return ['body' => '', 'body_size' => 0, 'body_truncated' => false];
        }

        return $this->formatTextPayload($raw);
    }

    /**
     * Safely read response content string without throwing on custom Response subclasses.
     *
     * @param  Response  $response
     * @return string|null
     */
    protected function safeGetResponseContent(Response $response): ?string
    {
        try {
            $content = $response->getContent();

            return is_string($content) ? $content : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Extract metadata summary for BinaryFileResponse without reading file contents.
     *
     * @param  BinaryFileResponse  $response
     * @param  int|null  $contentLength
     * @return array{body: string, body_size: int|null, body_truncated: bool}
     */
    protected function extractBinaryFileResponseBody(BinaryFileResponse $response, ?int $contentLength): array
    {
        $fileName = 'unknown';
        $fileSize = $contentLength;
        $mimeType = $this->normalizeContentType($response->headers->get('Content-Type'));

        try {
            $file = $response->getFile();
            $fileName = $file->getFilename();
            $path = $file->getPathname();
            if ('' !== $path && is_file($path) && is_readable($path)) {
                $size = $file->getSize();
                if (false !== $size) {
                    $fileSize = $size;
                }
            }
        } catch (Throwable $e) {
            // Ignore stat errors on temporary files
        }

        return [
            'body' => sprintf(
                '[binary file response: file=%s, mime=%s]',
                $fileName,
                '' !== $mimeType ? $mimeType : 'unknown'
            ),
            'body_size' => $fileSize,
            'body_truncated' => false,
        ];
    }

    /**
     * Recursively extract metadata for uploaded files without reading file bytes.
     *
     * @param  array<mixed>  $files
     * @param  int  $depth
     * @return array<mixed>
     */
    protected function extractUploadedFiles(array $files, int $depth = 0): array
    {
        if ($depth >= $this->getMaxRecursionDepth()) {
            return ['[max depth reached]'];
        }

        $result = [];

        foreach ($files as $key => $file) {
            if ($file instanceof UploadedFile) {
                $result[$key] = $this->extractSingleUploadedFile($file);
            } elseif (is_array($file)) {
                $result[$key] = $this->extractUploadedFiles($file, $depth + 1);
            }
        }

        return $result;
    }

    /**
     * Extract metadata for a single UploadedFile without reading file contents.
     *
     * @param  UploadedFile  $file
     * @return array<string, mixed>
     */
    protected function extractSingleUploadedFile(UploadedFile $file): array
    {
        $valid = false;
        $size = null;

        try {
            $valid = $file->isValid();
        } catch (Throwable $e) {
            $valid = false;
        }

        try {
            $path = $file->getPathname();
            if ('' !== $path && is_file($path)) {
                $fileSize = $file->getSize();
                if (is_int($fileSize)) {
                    $size = $fileSize;
                }
            }
        } catch (Throwable $e) {
            $size = null;
        }

        return [
            'original_name' => $file->getClientOriginalName(),
            'client_mime' => $file->getClientMimeType(),
            'size' => $size,
            'error' => $file->getError(),
            'valid' => $valid,
        ];
    }

    /**
     * Format parsed form/multipart fields with per-field and total byte-size caps.
     *
     * @param  array<mixed>  $fields
     * @param  int|null  $contentLength
     * @return array{body: string, body_size: int|null, body_truncated: bool}
     */
    protected function formatFormPayload(array $fields, ?int $contentLength): array
    {
        if (empty($fields)) {
            return [
                'body' => '',
                'body_size' => null !== $contentLength ? $contentLength : 0,
                'body_truncated' => false,
            ];
        }

        $maxBytes = $this->getMaxBodyBytes();
        $truncated = false;
        $budget = $maxBytes > 0 ? $maxBytes * 2 : 0;
        $boundedFields = $this->boundArrayValues($fields, $maxBytes, $truncated, $budget);

        $encoded = json_encode(
            $boundedFields,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        $encoded = is_string($encoded) ? $encoded : '';
        $encodedSize = strlen($encoded);
        $reportedSize = null !== $contentLength ? $contentLength : $encodedSize;

        if ($maxBytes > 0 && $encodedSize > $maxBytes) {
            return [
                'body' => $this->truncateText($encoded, $maxBytes),
                'body_size' => $reportedSize,
                'body_truncated' => true,
            ];
        }

        return [
            'body' => $encoded,
            'body_size' => $reportedSize,
            'body_truncated' => $truncated,
        ];
    }

    /**
     * Bound nested form field sizes, total budget, and recursion depth before json_encode.
     *
     * @param  array<mixed>  $data
     * @param  int  $maxBytes
     * @param  bool  $truncated
     * @param  int  $remainingBudget
     * @param  int  $depth
     * @return array<mixed>
     */
    protected function boundArrayValues(array $data, int $maxBytes, bool &$truncated, int &$remainingBudget, int $depth = 0): array
    {
        if ($depth >= $this->getMaxRecursionDepth()) {
            $truncated = true;

            return ['[max depth reached]'];
        }

        $hasBudget = $maxBytes > 0;
        $result = [];

        foreach ($data as $key => $value) {
            if ($hasBudget && $remainingBudget <= 0) {
                $truncated = true;
                break;
            }

            if ($hasBudget) {
                $remainingBudget -= strlen((string) $key) + 6;
            }

            if (is_array($value)) {
                $result[$key] = $this->boundArrayValues($value, $maxBytes, $truncated, $remainingBudget, $depth + 1);
            } elseif (is_string($value)) {
                $formatted = $this->formatTextPayload($value);
                if ($formatted['body_truncated']) {
                    $truncated = true;
                }
                $result[$key] = $formatted['body'];
                if ($hasBudget) {
                    $remainingBudget -= strlen($formatted['body']);
                }
            } elseif (is_scalar($value) || null === $value) {
                $result[$key] = $value;
                if ($hasBudget) {
                    $remainingBudget -= strlen((string) $value);
                }
            } elseif (is_object($value)) {
                $placeholder = sprintf('[object %s]', get_class($value));
                $result[$key] = $placeholder;
                if ($hasBudget) {
                    $remainingBudget -= strlen($placeholder);
                }
            } else {
                $placeholder = sprintf('[%s]', gettype($value));
                $result[$key] = $placeholder;
                if ($hasBudget) {
                    $remainingBudget -= strlen($placeholder);
                }
            }
        }

        return $result;
    }

    /**
     * Validate UTF-8 text and truncate in O(maxBodyBytes) time without scanning entire huge strings.
     *
     * @param  string  $raw
     * @return array{body: string, body_size: int, body_truncated: bool}
     */
    protected function formatTextPayload(string $raw): array
    {
        $size = strlen($raw);
        $maxBytes = $this->getMaxBodyBytes();

        if ($maxBytes > 0 && $size > $maxBytes) {
            // Take only maxBytes + 4 bytes (max UTF-8 char length) to avoid scanning multi-MB strings.
            $sample = substr($raw, 0, $maxBytes + 4);
            if (false !== strpos($sample, "\0")) {
                return [
                    'body' => sprintf('[non-utf8 binary content omitted: %d bytes]', $size),
                    'body_size' => $size,
                    'body_truncated' => false,
                ];
            }

            $cut = mb_strcut($sample, 0, $maxBytes, 'UTF-8');
            if (! mb_check_encoding($cut, 'UTF-8')) {
                return [
                    'body' => sprintf('[non-utf8 binary content omitted: %d bytes]', $size),
                    'body_size' => $size,
                    'body_truncated' => false,
                ];
            }

            return [
                'body' => $cut.'...(truncated)',
                'body_size' => $size,
                'body_truncated' => true,
            ];
        }

        if (false !== strpos($raw, "\0") || ! mb_check_encoding($raw, 'UTF-8')) {
            return [
                'body' => sprintf('[non-utf8 binary content omitted: %d bytes]', $size),
                'body_size' => $size,
                'body_truncated' => false,
            ];
        }

        return [
            'body' => $raw,
            'body_size' => $size,
            'body_truncated' => false,
        ];
    }

    /**
     * Safely resolve request URI, falling back to raw REQUEST_URI if Host header is invalid.
     *
     * @param  Request  $request
     * @return string
     */
    protected function safeGetUri(Request $request): string
    {
        try {
            return $request->getUri();
        } catch (Throwable $e) {
            return $request->getRequestUri();
        }
    }

    /**
     * Safely resolve client IP, falling back to REMOTE_ADDR if proxy headers conflict.
     *
     * @param  Request  $request
     * @return string|null
     */
    protected function safeGetIp(Request $request): ?string
    {
        try {
            return $request->ip();
        } catch (Throwable $e) {
            $remote = $request->server->get('REMOTE_ADDR');

            return is_string($remote) ? $remote : null;
        }
    }

    /**
     * Truncate text along UTF-8 character boundaries.
     *
     * @param  string  $text
     * @param  int  $maxBytes
     * @return string
     */
    protected function truncateText(string $text, int $maxBytes): string
    {
        if ($maxBytes <= 0 || strlen($text) <= $maxBytes) {
            return $text;
        }

        return mb_strcut($text, 0, $maxBytes, 'UTF-8').'...(truncated)';
    }

    /**
     * Normalize a Content-Type header to lowercase media type without parameters.
     *
     * @param  string|null  $contentType
     * @return string
     */
    protected function normalizeContentType(?string $contentType): string
    {
        if (null === $contentType || '' === trim($contentType)) {
            return '';
        }

        $semiPos = strpos($contentType, ';');
        if (false !== $semiPos) {
            $contentType = substr($contentType, 0, $semiPos);
        }

        return strtolower(trim($contentType));
    }

    /**
     * Determine whether a normalized media type represents text content.
     *
     * @param  string  $contentType
     * @return bool
     */
    protected function isTextContentType(string $contentType): bool
    {
        if ('' === $contentType || 0 === strpos($contentType, 'text/')) {
            return true;
        }

        if (in_array($contentType, [
            'application/json',
            'application/xml',
            'application/xhtml+xml',
            'application/soap+xml',
            'application/javascript',
            'application/x-javascript',
            'application/graphql',
            'application/x-www-form-urlencoded',
        ], true)) {
            return true;
        }

        return 0 === strpos($contentType, 'application/')
            && ('+json' === substr($contentType, -5) || '+xml' === substr($contentType, -4));
    }

    /**
     * Parse Content-Length header to a non-negative integer, or null if absent/invalid.
     *
     * @param  string|null  $headerValue
     * @return int|null
     */
    protected function parseContentLength(?string $headerValue): ?int
    {
        if (null === $headerValue) {
            return null;
        }

        $trimmed = trim($headerValue);

        return ('' !== $trimmed && ctype_digit($trimmed)) ? (int) $trimmed : null;
    }

    /**
     * Write the log entry.
     *
     * @param  string  $message
     * @param  array<string, mixed>  $context
     * @param  Request  $request
     * @param  Response|null  $response
     * @return void
     */
    protected function writeLog(
        string $message,
        array $context,
        Request $request,
        ?Response $response
    ): void {
        Log::info($message, $context);
    }

    /**
     * Handle any internal logging exception so logging never impacts application traffic.
     *
     * @param  Throwable  $e
     * @param  Request  $request
     * @return void
     */
    protected function onLogException(Throwable $e, Request $request): void
    {
        // Intentionally silent by default.
    }
}
