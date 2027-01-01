<?php

declare(strict_types=1);

namespace GoSuccess\Bunny\Http;

use Closure;
use GoSuccess\Bunny\ClientOptions;
use GoSuccess\Bunny\Exception\ApiException;
use GoSuccess\Bunny\Exception\RateLimitException;
use GoSuccess\Bunny\Exception\SerializationException;
use GoSuccess\Bunny\Exception\TransportException;
use GoSuccess\Bunny\RateLimit\Clock;
use GoSuccess\Bunny\RateLimit\RateLimiter;
use GoSuccess\Bunny\RateLimit\SystemClock;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use SensitiveParameter;

/**
 * Mid-level HTTP layer of one API: builds authenticated requests, sends them
 * through the {@see HttpClient}, applies the rate limit, retries transient
 * failures and maps error responses to typed exceptions.
 *
 * @internal
 */
final class Connection
{
    /** Error reports are small; a larger buffered body is not inspected for one. */
    private const int MAX_REPORT_SIZE = 1024 * 1024;

    private const int JSON_ENCODE_FLAGS = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION;

    /**
     * Base URI without a trailing slash, e.g. `https://api.bunny.net`.
     */
    public readonly string $baseUri;

    /**
     * @param string                        $accessKey   Value of the `AccessKey` header.
     * @param (Closure(Response): ?int)|null $errorStatus For APIs whose status codes mislead: returns the
     *                                                    status that classifies the error a response
     *                                                    reports, or null. A successful response with
     *                                                    such a status becomes an error; for an error
     *                                                    response, it picks the exception class.
     */
    public function __construct(
        string $baseUri,
        #[SensitiveParameter]
        private readonly string $accessKey,
        private readonly ClientOptions $options,
        private readonly HttpClient $httpClient,
        private readonly RateLimiter $rateLimiter,
        private readonly Clock $clock = new SystemClock(),
        private readonly ?Closure $errorStatus = null,
    ) {
        $baseUri = rtrim($baseUri, '/');

        if (!preg_match('~^https?://[^/?#]+~i', $baseUri)) {
            throw new InvalidArgumentException("The base URI must be an absolute http(s) URI, got \"{$baseUri}\".");
        }

        if (trim($accessKey) === '') {
            throw new InvalidArgumentException('The access key must not be empty.');
        }

        $this->baseUri = $baseUri;
    }

    /**
     * Send a request with an optional JSON object body and decode the JSON response.
     *
     * @param array<string, mixed>         $query
     * @param array<array-key, mixed>|null $body  Encoded as a JSON object; an empty
     *                                            array becomes `{}`.
     *
     * @return mixed The decoded response, or null for an empty body.
     */
    public function json(Method $method, string $path, array $query = [], ?array $body = null): mixed
    {
        $headers = ['Accept' => 'application/json'];
        $payload = null;

        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = self::encodeJson($body);
        }

        return self::decodeJson($this->send($method, $path, $query, $payload, $headers)->body);
    }

    /**
     * Send a request and return the raw response (e.g. for text or binary bodies).
     *
     * A {@see Stream} body or a sink marks the request as a transfer, which is
     * subject to {@see ClientOptions::$transferTimeout} instead of the regular
     * timeout.
     *
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers Extra headers, overriding the defaults.
     *
     * @throws ApiException       On an error response once all retries are used up.
     * @throws TransportException On a network failure once all retries are used up.
     */
    public function send(
        Method $method,
        string $path,
        array $query = [],
        string|Stream|null $body = null,
        array $headers = [],
        ?Stream $sink = null,
    ): Response {
        $isTransfer = $body instanceof Stream || $sink !== null;
        // Where a success may report an error, the sink must not receive it: the
        // body is buffered and only passed on once it turned out to be none.
        [$bufferSink, $buffer] = $sink === null || $this->errorStatus === null ? [null, null] : self::buffer();
        $request = new Request(
            method: $method,
            uri: $this->buildUri($path, $query),
            headers: [
                'AccessKey' => $this->accessKey,
                'Accept' => 'application/json',
                'User-Agent' => $this->options->userAgent,
                ...$headers,
            ],
            body: $body,
            sink: $bufferSink ?? $sink,
            timeout: $isTransfer ? $this->options->transferTimeout : $this->options->timeout,
        );

        $bodyStart = $body instanceof Stream ? $body->position() : null;
        $sinkStart = $request->sink === null ? null : self::writePosition($request->sink);
        $attempt = 0;

        while (true) {
            $this->rateLimiter->acquire();

            try {
                $response = $this->httpClient->send($request);
            } catch (TransportException $e) {
                // The request may have reached the server, so only repeat it if
                // doing so cannot duplicate a write.
                if ($method->isIdempotent() && $attempt < $this->options->maxRetries && $this->rewind($request, $bodyStart, $sinkStart)) {
                    $this->clock->sleep($this->backoffDelay($attempt++));

                    continue;
                }

                throw $e;
            }

            if ($response->isSuccessful) {
                $report = $buffer === null ? $response : self::withBufferedBody($response, $buffer);
                $errorStatus = $this->errorStatus === null ? null : ($this->errorStatus)($report);

                if ($errorStatus !== null) {
                    throw ApiException::fromResponse($report, $request, $errorStatus);
                }

                if ($buffer !== null && $sink !== null) {
                    self::copy($buffer, $sink);
                }

                return $response;
            }

            if ($this->isRetryable($response->statusCode, $method) && $attempt < $this->options->maxRetries && $this->rewind($request, $bodyStart, $sinkStart)) {
                $this->clock->sleep($this->retryDelay($response, $attempt++));

                continue;
            }

            throw ApiException::fromResponse($response, $request, $this->errorStatus === null ? null : ($this->errorStatus)($response));
        }
    }

    /**
     * @param array<array-key, mixed> $body
     */
    public static function encodeJson(array $body): string
    {
        if ($body === []) {
            return '{}';
        }

        try {
            return json_encode($body, self::JSON_ENCODE_FLAGS);
        } catch (JsonException $e) {
            throw new SerializationException("Failed to encode the request body as JSON: {$e->getMessage()}", 0, $e);
        }
    }

    public static function decodeJson(string $body): mixed
    {
        if (trim($body) === '') {
            return null;
        }

        try {
            return json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SerializationException("Failed to decode the JSON response: {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * Hide the access key from var_dump() and print_r().
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['baseUri' => $this->baseUri, 'accessKey' => '********'];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return non-empty-string
     */
    private function buildUri(string $path, array $query): string
    {
        $uri = "{$this->baseUri}/" . ltrim($path, '/');
        $queryString = Query::build($query);

        return $queryString === '' ? $uri : "{$uri}?{$queryString}";
    }

    /**
     * A temporary file with separate streams to write and to read it, as an
     * {@see HttpClient} may close the stream it writes to. The file is removed
     * once the first one is closed.
     *
     * @return array{Stream, Stream}
     */
    private static function buffer(): array
    {
        $file = tmpfile();

        if ($file === false) {
            throw new RuntimeException('Unable to open a temporary file.');
        }

        return [new Stream($file), Stream::fromFile(stream_get_meta_data($file)['uri'] ?? '')];
    }

    /**
     * The response with the body it has in the buffer, unless that is too large for an error report.
     */
    private static function withBufferedBody(Response $response, Stream $buffer): Response
    {
        if ($buffer->size > self::MAX_REPORT_SIZE) {
            return $response;
        }

        rewind($buffer->resource);

        return new Response($response->statusCode, $buffer->contents(), $response->headers, $response->reasonPhrase);
    }

    private static function copy(Stream $buffer, Stream $sink): void
    {
        rewind($buffer->resource);

        if (stream_copy_to_stream($buffer->resource, $sink->resource) !== $buffer->size) {
            throw new TransportException('Unable to write the response to the given stream.');
        }
    }

    /**
     * Where the next write to the sink goes, or null if that is unknown.
     *
     * A stream opened for appending always writes to its end, while PHP reports
     * the position 0 until the first write.
     *
     * @return int<0, max>|null
     */
    private static function writePosition(Stream $sink): ?int
    {
        if (!str_starts_with(stream_get_meta_data($sink->resource)['mode'], 'a')) {
            return $sink->position();
        }

        $stat = fstat($sink->resource);

        return $stat === false ? null : max(0, $stat['size']);
    }

    /**
     * Reset streamed bodies and sinks before a retry. Returns false if a stream
     * cannot be rewound, in which case the request must not be repeated.
     *
     * @param int<0, max>|null $bodyStart
     * @param int<0, max>|null $sinkStart
     */
    private function rewind(Request $request, ?int $bodyStart, ?int $sinkStart): bool
    {
        if ($request->body instanceof Stream) {
            if ($bodyStart === null || !$request->body->isSeekable || fseek($request->body->resource, $bodyStart) !== 0) {
                return false;
            }
        }

        if ($request->sink !== null) {
            $resource = $request->sink->resource;

            if ($sinkStart === null || !$request->sink->isSeekable || !ftruncate($resource, $sinkStart) || fseek($resource, $sinkStart) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * A `429` is always safe to retry (the request was rejected, not processed),
     * unless the caller turned that off. A `5xx` may have been processed, so it is
     * only retried for idempotent methods.
     */
    private function isRetryable(int $status, Method $method): bool
    {
        if ($status === 429) {
            return $this->options->retryOnRateLimit;
        }

        return $status >= 500 && $method->isIdempotent();
    }

    private function retryDelay(Response $response, int $attempt): float
    {
        if ($response->statusCode === 429) {
            $retryAfter = RateLimitException::parseRetryAfter($response->header('retry-after'));

            if ($retryAfter !== null) {
                return min((float) $retryAfter, $this->options->maxRetryDelay);
            }
        }

        return $this->backoffDelay($attempt);
    }

    private function backoffDelay(int $attempt): float
    {
        return min($this->options->retryBaseDelay * (2 ** $attempt), $this->options->maxRetryDelay);
    }
}
