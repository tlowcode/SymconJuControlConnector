<?php

declare(strict_types=1);

namespace JuControl\Client\Cloud;

interface ClockInterface
{
    public function now(): int;

    public function sleepMs(int $milliseconds): void;
}
