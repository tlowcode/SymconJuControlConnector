<?php

declare(strict_types=1);

namespace JuControl\Client\Cloud;

final class SystemClock implements ClockInterface
{
    public function now(): int
    {
        return time();
    }

    public function sleepMs(int $milliseconds): void
    {
        if ($milliseconds > 0) {
            usleep($milliseconds * 1000);
        }
    }
}
