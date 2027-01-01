<?php

declare(strict_types=1);

namespace GoSuccess\Bunny\RateLimit;

/**
 * Default {@see Clock} implementation backed by the real system clock.
 */
final class SystemClock implements Clock
{
    public function now(): float
    {
        return microtime(true);
    }

    public function sleep(float $seconds): void
    {
        $end = hrtime(true) + $seconds * 1e9;

        // A signal ends usleep() early, so go on until the time is over.
        while (($remaining = $end - hrtime(true)) > 0) {
            usleep((int) ceil($remaining / 1000));
        }
    }
}
