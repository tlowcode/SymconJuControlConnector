<?php

declare(strict_types=1);

namespace JuControl\Domain;

enum WaterScene: int
{
    case Normal = 0;
    case Shower = 1;
    case Heater = 2;
    case Watering = 3;
    case Washing = 4;

    public function apiSlug(): string
    {
        return match ($this) {
            self::Normal => 'normal',
            self::Shower => 'shower',
            self::Heater => 'heaterfilling',
            self::Watering => 'watering',
            self::Washing => 'washing',
        };
    }

    public function writeIndex(): int
    {
        return match ($this) {
            self::Normal => 201,
            self::Shower => 202,
            self::Watering => 203,
            self::Heater => 204,
            self::Washing => 205,
        };
    }

    public static function fromApiSlug(string $slug): self
    {
        return match (strtolower(trim($slug))) {
            'shower', 'duschen' => self::Shower,
            'heater', 'heaterfilling', 'heizung' => self::Heater,
            'watering', 'garden', 'garten' => self::Watering,
            'washing', 'waschen' => self::Washing,
            default => self::Normal,
        };
    }
}
