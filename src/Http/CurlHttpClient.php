<?php

declare(strict_types=1);

namespace GoSuccess\Bunny\Http;

use CurlHandle;
use GoSuccess\Bunny\Exception\TransportException;

/**
 * Default {@see HttpClient} built on PHP's cURL extension.
 *
 * Has no Composer dependencies; only requires `ext-curl`. One instance reuses a
 * single cURL handle, so connections stay alive across requests, and it can be
 * shared by all API clients. Only requests that must not be repeated (POST and
 * PATCH) open a connection of their own. On PHP 8.5+ it additionally shares DNS,
 * connection and TLS session caches across requests of the same worker process
 * through a persistent share handle.
 */
final class CurlHttpClient implements HttpClient
{
    /**
     * Seconds a transfer without a total time limit may stall (below 1 byte/s)
     * before it is aborted.
     */
    private const int STALL_SECONDS = 60;

    /**
     * cURL's CURL_READFUNC_ABORT, for which PHP has no constant.
     */
    private const int ABORT_UPLOAD = 0x10000000;

    private ?CurlHandle $handle = null;

    /**
     * Persistent share handle (PHP 8.5+ only, hence untyped).
     */
    private ?object $share = null;

    /**
     * @param float $timeout               Default maximum duration of a whole request in
     *                                     seconds; a request may override it.
     * @param float $connectTimeout        Maximum duration of the connection phase in seconds.
     * @param bool  $persistentConnections Share DNS, connection and TLS session caches
     *                                     across requests of the worker process (PHP 8.5+).
     */
    public function __construct(
        private readonly float $timeout = 30.0,
        private readonly float $connectTimeout = 10.0,
        private readonly bool $persistentConnections = true,
    ) {}

    public function send(Request $request): Response
    {
        $handle = $this->handle ??= curl_init();
        curl_reset($handle);

        /** @var array<string, string> $headers */
        $headers = [];
        $reasonPhrase = '';
        $body = '';
        $sink = $request->sink;

        $options = [
            \CURLOPT_URL => $request->uri,
            \CURLOPT_CUSTOMREQUEST => $request->method->value,
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_ENCODING => '',
            \CURLOPT_HTTPHEADER => $this->formatHeaders($request->headers),
            \CURLOPT_CONNECTTIMEOUT_MS => $this->milliseconds($this->connectTimeout),
            \CURLOPT_HEADERFUNCTION => static function (CurlHandle $_handle, string $line) use (&$headers, &$reasonPhrase): int {
                $trimmed = trim($line);

                if (str_starts_with($trimmed, 'HTTP/')) {
                    // A new response starts (e.g. after "100 Continue"): drop earlier headers.
                    $headers = [];
                    $reasonPhrase = explode(' ', $trimmed, 3)[2] ?? '';
                } elseif (str_contains($trimmed, ':')) {
                    [$name, $value] = explode(':', $trimmed, 2);
                    $name = strtolower(trim($name));
                    $value = trim($value);
                    $headers[$name] = isset($headers[$name]) ? "{$headers[$name]}, {$value}" : $value;
                }

                return \strlen($line);
            },
            \CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $chunk) use ($sink, &$body): int {
                $status = curl_getinfo($handle, \CURLINFO_RESPONSE_CODE);

                if ($sink === null || !\is_int($status) || $status < 200 || $status >= 300) {
                    $body .= $chunk;

                    return \strlen($chunk);
                }

                return self::writeFully($sink, $chunk) ? \strlen($chunk) : 0;
            },
        ];

        if ($request->method === Method::Head) {
            // Otherwise cURL waits for a body that never comes.
            $options[\CURLOPT_NOBODY] = true;
        }

        if (!$request->method->isIdempotent()) {
            // cURL sends a request again by itself if a reused connection drops
            // before the response, although the server may have processed it.
            $options[\CURLOPT_FRESH_CONNECT] = true;
        }

        $timeout = $request->timeout ?? $this->timeout;
        $options[\CURLOPT_TIMEOUT_MS] = $this->milliseconds($timeout);

        if ($timeout <= 0.0) {
            // No total limit (e.g. large uploads), but never hang on a dead connection.
            $options[\CURLOPT_LOW_SPEED_LIMIT] = 1;
            $options[\CURLOPT_LOW_SPEED_TIME] = self::STALL_SECONDS;
        }

        $sourceStalled = false;
        $this->applyBody($request, $options, $sourceStalled);
        $this->applyShare($options);

        curl_setopt_array($handle, $options);

        $succeeded = curl_exec($handle) !== false;

        if ($sourceStalled) {
            throw new TransportException("The stream to upload to {$this->redact($request->uri)} stopped delivering data before its end.");
        }

        if (!$succeeded) {
            throw new TransportException(
                "cURL error while requesting {$this->redact($request->uri)}: " . curl_error($handle),
                curl_errno($handle),
            );
        }

        $status = curl_getinfo($handle, \CURLINFO_RESPONSE_CODE);

        return new Response(
            statusCode: \is_int($status) ? $status : 0,
            body: $body,
            headers: $headers,
            reasonPhrase: $reasonPhrase,
        );
    }

    /**
     * @param array<int, mixed> $options
     * @param bool              $stalled Set to true once the body stream stops before its end.
     */
    private function applyBody(Request $request, array &$options, bool &$stalled): void
    {
        $body = $request->body;

        if ($body instanceof Stream) {
            $resource = $body->resource;
            // A stream with a size sends exactly that many bytes, e.g. one chunk of a file.
            $size = $body->size;
            $remaining = $size;
            $options[\CURLOPT_UPLOAD] = true;
            $options[\CURLOPT_READFUNCTION] = static function (CurlHandle $_handle, mixed $_input, int $length) use ($resource, &$remaining, &$stalled): string|int {
                if ($length < 1 || ($remaining !== null && $remaining < 1)) {
                    return '';
                }

                $chunk = fread($resource, $remaining === null ? $length : min($length, $remaining));

                if (($chunk === false || $chunk === '') && !feof($resource)) {
                    // E.g. a read timeout; ending the body here would upload a truncated file.
                    $stalled = true;

                    return self::ABORT_UPLOAD;
                }

                if ($chunk === false) {
                    return '';
                }

                if ($remaining !== null) {
                    $remaining -= \strlen($chunk);
                }

                return $chunk;
            };

            if ($size !== null) {
                $options[\CURLOPT_INFILESIZE] = $size;
            }

            return;
        }

        if ($body !== null) {
            $options[\CURLOPT_POSTFIELDS] = $body;

            return;
        }

        if (!$request->method->isIdempotent() || $request->method === Method::Put) {
            // Send an explicit "Content-Length: 0"; some endpoints reject a
            // body-less POST without it (411 Length Required).
            $options[\CURLOPT_POSTFIELDS] = '';
        }
    }

    /**
     * @param array<int, mixed> $options
     */
    private function applyShare(array &$options): void
    {
        if (!$this->persistentConnections || !\function_exists('curl_share_init_persistent')) {
            return;
        }

        if ($this->share === null) {
            $share = curl_share_init_persistent([
                \CURL_LOCK_DATA_DNS,
                \CURL_LOCK_DATA_CONNECT,
                \CURL_LOCK_DATA_SSL_SESSION,
            ]);

            if (!\is_object($share)) {
                return;
            }

            $this->share = $share;
        }

        $options[\CURLOPT_SHARE] = $this->share;
    }

    private static function writeFully(Stream $sink, string $chunk): bool
    {
        while ($chunk !== '') {
            $written = fwrite($sink->resource, $chunk);

            if ($written === false || $written === 0) {
                return false;
            }

            $chunk = substr($chunk, $written);
        }

        return true;
    }

    /**
     * Convert seconds to whole milliseconds for cURL.
     *
     * A non-positive value means "no limit" (cURL's 0). A small positive value
     * is rounded up to at least 1ms so it never collapses to "no limit".
     */
    private function milliseconds(float $seconds): int
    {
        if ($seconds <= 0.0) {
            return 0;
        }

        return max(1, (int) round($seconds * 1000));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return list<string>
     */
    private function formatHeaders(array $headers): array
    {
        $formatted = [];
        $hasContentType = false;

        foreach ($headers as $name => $value) {
            $formatted[] = "{$name}: {$value}";
            $hasContentType = $hasContentType || strtolower($name) === 'content-type';
        }

        if (!$hasContentType) {
            // cURL would otherwise label every body as a form submission.
            $formatted[] = 'Content-Type:';
        }

        // Disable "Expect: 100-continue", which costs a round trip on uploads.
        $formatted[] = 'Expect:';

        return $formatted;
    }

    /**
     * Drop the query string, which may carry signed tokens, from error messages.
     */
    private function redact(string $uri): string
    {
        return explode('?', $uri, 2)[0];
    }
}
