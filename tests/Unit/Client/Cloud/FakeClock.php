<?php

declare(strict_types=1);

namespace JuControl\Tests\Unit\Client\Cloud;

use JuControl\Client\Cloud\ClockInterface;

final class FakeClock implements ClockInterface
{
    /** @var list<int> */
    public array $sleepsMs = [];

    public function __construct(
        private int $currentTime = 1766060400,
    ) {
    }

    public function now(): int
    {
        return $this->currentTime;
    }

    public function sleepMs(int $milliseconds): void
    {
        $this->sleepsMs[] = $milliseconds;
        $this->currentTime += (int) floor($milliseconds / 1000);
    }
}
