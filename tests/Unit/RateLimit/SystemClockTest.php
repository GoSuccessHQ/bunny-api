<?php

declare(strict_types=1);

namespace GoSuccess\Bunny\Tests\Unit\RateLimit;

use GoSuccess\Bunny\RateLimit\SlidingWindowRateLimiter;
use GoSuccess\Bunny\RateLimit\SystemClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[CoversClass(SystemClock::class)]
final class SystemClockTest extends TestCase
{
    #[RequiresPhpExtension('pcntl')]
    public function testASignalDoesNotEndTheWaitEarly(): void
    {
        $async = pcntl_async_signals(true);
        $handler = pcntl_signal_get_handler(\SIGALRM);
        $signals = 0;
        pcntl_signal(\SIGALRM, static function () use (&$signals): void {
            ++$signals;
        });

        try {
            $limiter = new SlidingWindowRateLimiter(1, 1.3);
            $limiter->acquire();
            $start = hrtime(true);
            pcntl_alarm(1);
            $limiter->acquire();

            self::assertSame(1, $signals);
            self::assertGreaterThan(1.25, (hrtime(true) - $start) / 1e9);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(\SIGALRM, $handler);
            pcntl_async_signals($async);
        }
    }

    public function testDoesNotWaitForANonPositiveTime(): void
    {
        $start = hrtime(true);
        new SystemClock()->sleep(0.0);
        new SystemClock()->sleep(-5.0);

        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
    }
}
