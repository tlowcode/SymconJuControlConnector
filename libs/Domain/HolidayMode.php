<?php

declare(strict_types=1);

namespace JuControl\Domain;

enum HolidayMode: int
{
    case None = 0;
    case Mode1 = 1;
    case Mode2 = 2;
    case ShutOff = 3;

    public static function fromOptiSoftCode(int $code): self
    {
        return match ($code) {
            3 => self::Mode1,
            5 => self::Mode2,
            9 => self::ShutOff,
            default => self::None,
        };
    }

    public function toConfigBit(): ?int
    {
        return match ($this) {
            self::None => null,
            self::Mode1 => 1,
            self::Mode2 => 2,
            self::ShutOff => 3,
        };
    }

    public function toStartValue(): int
    {
        return match ($this) {
            self::None => 0,
            self::Mode1 => 3,
            self::Mode2 => 5,
            self::ShutOff => 9,
        };
    }
}
