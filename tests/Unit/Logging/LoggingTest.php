<?php

declare(strict_types=1);

namespace GoSuccess\Bunny\Tests\Unit\Logging;

use DateTimeImmutable;
use DateTimeZone;
use GoSuccess\Bunny\Http\Response;
use GoSuccess\Bunny\Http\Stream;
use GoSuccess\Bunny\Logging\LoggingClient;
use GoSuccess\Bunny\Logging\Model\LegacyLog;
use GoSuccess\Bunny\Logging\Model\LegacyLogEntry;
use GoSuccess\Bunny\Logging\Pagination;
use GoSuccess\Bunny\Tests\Support\MockHttpClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LegacyLog::class)]
#[CoversClass(LegacyLogEntry::class)]
#[CoversClass(Pagination::class)]
final class LoggingTest extends TestCase
{
    private const string LOG = "HIT|200|1507167062421|412|390|163.172.53.0|-|https://example.b-cdn.net/video.mp4|WA|Mozilla/5.0|322b688bd63fb63f2babe9de30a5d262|DE\n"
        . "\n"
        . "-|404|1507167062500|98|390|0.0.0.0|https://example.com/|https://example.b-cdn.net/missing|DE|-|a1b2|-|40|bytes=0-10|Bearer x\n";

    public function testLegacyStreamsTheDayInUtcAndParsesEveryLine(): void
    {
        $http = new MockHttpClient(new Response(200, self::LOG));
        $date = new DateTimeImmutable('2026-09-18 00:30:00', new DateTimeZone('Europe/Berlin'));

        $log = new LoggingClient('secret', httpClient: $http)->logs->legacy(390, $date, sort: 'asc', status: '4,5');

        self::assertSame('https://logging.bunnycdn.com/09-17-26/390.log?sort=asc&status=4%2C5', $http->requests[0]->uri);
        self::assertNotNull($http->requests[0]->sink);

        $entries = iterator_to_array($log);
        self::assertCount(2, $entries);

        $hit = $entries[0];
        self::assertSame('HIT', $hit->cacheStatus);
        self::assertSame(200, $hit->statusCode);
        self::assertSame('2017-10-05T01:31:02.421+00:00', $hit->timestamp?->format('Y-m-d\TH:i:s.vP'));
        self::assertSame(412, $hit->bytesSent);
        self::assertSame(390, $hit->pullZoneId);
        self::assertSame('163.172.53.0', $hit->remoteIp);
        self::assertNull($hit->referer);
        self::assertSame('https://example.b-cdn.net/video.mp4', $hit->url);
        self::assertSame('WA', $hit->edgeLocation);
        self::assertSame('Mozilla/5.0', $hit->userAgent);
        self::assertSame('322b688bd63fb63f2babe9de30a5d262', $hit->requestId);
        self::assertSame('DE', $hit->countryCode);
        self::assertNull($hit->bodyBytesSent);

        $miss = $entries[1];
        self::assertNull($miss->cacheStatus);
        self::assertSame('https://example.com/', $miss->referer);
        self::assertNull($miss->userAgent);
        self::assertNull($miss->countryCode);
        self::assertSame(40, $miss->bodyBytesSent);
        self::assertSame('bytes=0-10', $miss->rangeHeader);
        self::assertSame('Bearer x', $miss->authorizationHeader);

        // Iterating again starts over.
        self::assertCount(2, iterator_to_array($log));
    }

    public function testTheRawLegacyLogCanBeCopied(): void
    {
        $http = new MockHttpClient(new Response(200, self::LOG));
        $log = new LoggingClient('secret', httpClient: $http)->logs->legacy(390, new DateTimeImmutable('yesterday'));

        self::assertSame(self::LOG, $log->stream->contents(), 'right after the download');

        iterator_to_array($log);
        self::assertSame(self::LOG, $log->stream->contents(), 'after an iteration');

        foreach ($log as $_) {
            break;
        }

        self::assertSame(self::LOG, $log->stream->contents(), 'after an iteration ended early');
    }

    public function testIterationsOfALegacyLogAreIndependent(): void
    {
        $log = new LegacyLog(Stream::fromString("HIT|200\nMISS|200\n\nSTALE|200\n"));
        $pairs = [];

        foreach ($log as $outer) {
            foreach ($log as $inner) {
                $pairs[] = "{$outer->cacheStatus}-{$inner->cacheStatus}";

                // Never more than the nine pairs, should the iterations restart each other.
                if (\count($pairs) > 9) {
                    break 2;
                }
            }
        }

        self::assertSame(['HIT-HIT', 'HIT-MISS', 'HIT-STALE', 'MISS-HIT', 'MISS-MISS', 'MISS-STALE', 'STALE-HIT', 'STALE-MISS', 'STALE-STALE'], $pairs);
    }

    public function testAllKeepsTheTimeRangeAcrossPages(): void
    {
        $page = static fn(int $offset, bool $more): Response => new Response(200, '{"data":[{"requestId":"r"}],"pagination":{"offset":' . $offset . ',"limit":1,"returned":1,"hasMore":' . ($more ? 'true' : 'false') . '}}');
        $http = new MockHttpClient($page(0, true), $page(1, true), $page(2, false), $page(0, false));
        $logs = new LoggingClient('secret', httpClient: $http)->logs;
        $before = time();

        iterator_to_array($logs->all(390, limit: 1));
        $ends = [];

        foreach ($http->requests as $request) {
            parse_str((string) parse_url($request->uri, \PHP_URL_QUERY), $query);
            self::assertIsString($query['to'] ?? null);
            $ends[] = $query['to'];
        }

        // Left open, the range would move with every page while the offset stays.
        self::assertCount(3, $ends);
        self::assertCount(1, array_unique($ends));
        self::assertEqualsWithDelta($before, strtotime($ends[0]), 5);

        // A given end is kept.
        iterator_to_array($logs->all(390, to: new DateTimeImmutable('2026-09-18T12:00:00Z')));
        self::assertStringContainsString('to=2026-09-18T12%3A00%3A00Z', $http->requests[3]->uri);
    }

    public function testOffsetPaginationAdvancesByTheLimit(): void
    {
        $page = Pagination::offset(['pagination' => ['offset' => 200, 'limit' => 100, 'returned' => 3, 'hasMore' => true]], ['a', 'b', 'c']);
        self::assertSame(300, $page->next);

        // Rows are filtered after fetching, so an empty page may still announce more.
        self::assertSame(100, Pagination::offset(['pagination' => ['offset' => 0, 'limit' => 100, 'returned' => 0, 'hasMore' => true]], [])->next);

        self::assertNull(Pagination::offset(['pagination' => ['offset' => 0, 'limit' => 100, 'hasMore' => false]], ['a'])->next);
    }
}
