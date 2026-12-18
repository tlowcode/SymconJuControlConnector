<?php

declare(strict_types=1);

namespace JuControl\Symcon;

use InvalidArgumentException;

final class ActionMapper
{
    private const SCENE_SLUGS = [
        'Shower' => 'shower',
        'Heater' => 'heaterfilling',
        'Watering' => 'watering',
        'Washing' => 'washing',
    ];

    private const SCENE_BY_INDEX = [
        1 => 'Shower',
        2 => 'Heater',
        3 => 'Watering',
        4 => 'Washing',
    ];

    /**
     * Liefert nur die Kontext-Idents, die für die jeweilige Variablen-Aktion tatsächlich benötigt werden.
     *
     * @return list<string>
     */
    public static function contextIdentsFor(string $ident): array
    {
        return match ($ident) {
            'activeScene' => [
                'Hardness_Normal',
                'Hardness_Shower',
                'Hardness_Heater',
                'Hardness_Watering',
                'Hardness_Washing',
                'Time_Shower',
                'Time_Heater',
                'Time_Watering',
                'Time_Washing',
            ],
            'holiday' => ['wsHolidayMode'],
            'microLeakAuto' => ['microLeakAction'],
            'microLeakAction' => ['microLeakAuto'],
            default => [],
        };
    }

    /**
     * Übersetzt eine Variablen-Aktion in einen ExecuteCommand-Befehl.
     * Liefert null, wenn keine Geräteaktion nötig ist (z. B. Regeneration = false).
     *
     * @param array<string, mixed> $current Aktuelle Werte der Kontext-Idents
     * @return array{command: string, value: mixed, context: array<string, mixed>}|null
     * @throws InvalidArgumentException
     */
    public static function map(string $ident, mixed $value, array $current, int $maxSaltKg = 50): ?array
    {
        if ($ident === 'Hardness_Normal') {
            return self::command('set_hardness_normal', self::intInRange($value, 0, 50, $ident));
        }

        if (preg_match('/^Hardness_(Shower|Heater|Watering|Washing)$/', $ident, $matches) === 1) {
            return self::command('set_scene_hardness', [
                'scene' => self::SCENE_SLUGS[$matches[1]],
                'hardness' => self::intInRange($value, 0, 50, $ident),
            ]);
        }

        if (preg_match('/^Time_(Shower|Heater|Watering|Washing)$/', $ident, $matches) === 1) {
            return self::command('set_scene_duration', [
                'scene' => self::SCENE_SLUGS[$matches[1]],
                'hours' => self::intInRange($value, 1, 10, $ident),
            ]);
        }

        switch ($ident) {
            case 'waterStop':
                return self::command('set_water_stop', self::bool($value, $ident));

            case 'Regeneration':
                return self::bool($value, $ident) ? self::command('start_regeneration', true) : null;

            case 'activeScene':
                $scene = self::intInRange($value, 0, 4, $ident);
                $context = ['hardness' => (int) ($current['Hardness_Normal'] ?? 6)];
                if ($scene > 0) {
                    $name = self::SCENE_BY_INDEX[$scene];
                    $context = [
                        'hardness' => (int) ($current['Hardness_' . $name] ?? 6),
                        'durationHours' => (int) ($current['Time_' . $name] ?? 1),
                    ];
                }

                return self::command('set_active_scene', $scene, $context);

            case 'wsMaxPeriodOfUse':
                return self::command('set_max_period_of_use', self::intInRange($value, 0, 600, $ident));

            case 'wsMaxQuantity':
                return self::command('set_max_quantity', self::intInRange($value, 0, 3000, $ident));

            case 'wsMaxWaterFlow':
                return self::command('set_max_water_flow', self::intInRange($value, 0, 5000, $ident));

            case 'wsHolidayMode':
                return self::command('set_holiday_mode', self::intInRange($value, 0, 3, $ident));

            case 'holiday':
                if (!self::bool($value, $ident)) {
                    return self::command('set_holiday_active', false);
                }

                $mode = (int) ($current['wsHolidayMode'] ?? 0);
                if ($mode === 0) {
                    throw new InvalidArgumentException('Select a holiday mode before starting holiday mode.');
                }

                return self::command('set_holiday_active', true, ['holidayMode' => $mode]);

            case 'sleepMode':
                return self::command('set_sleep_mode', self::bool($value, $ident));

            case 'wsSleepModeDuration':
                return self::command('set_sleep_mode_duration', self::intInRange($value, 1, 10, $ident));

            case 'setSaltStock':
                $kg = self::intInRange($value, 0, $maxSaltKg, $ident);

                return self::command('set_salt_stock', $kg * 1000);

            case 'startBatteryTest':
                return self::bool($value, $ident) ? self::command('start_battery_test', true) : null;

            case 'microLeakAuto':
                return self::command('set_micro_leak_config', [
                    'auto' => self::bool($value, $ident),
                    'closeOnLeak' => (bool) ($current['microLeakAction'] ?? false),
                ]);

            case 'microLeakAction':
                return self::command('set_micro_leak_config', [
                    'auto' => (bool) ($current['microLeakAuto'] ?? false),
                    'closeOnLeak' => self::bool($value, $ident),
                ]);

            case 'startMicroLeakTest':
                return self::bool($value, $ident) ? self::command('start_micro_leak_test', true) : null;

            default:
                throw new InvalidArgumentException(sprintf('Variable "%s" cannot be controlled.', $ident));
        }
    }

    /**
     * @return array{command: string, value: mixed, context: array<string, mixed>}
     */
    private static function command(string $command, mixed $value, array $context = []): array
    {
        return [
            'command' => $command,
            'value' => $value,
            'context' => $context,
        ];
    }

    private static function intInRange(mixed $value, int $min, int $max, string $ident): int
    {
        $int = match (true) {
            is_bool($value) => null,
            is_int($value) => $value,
            is_float($value) && floor($value) === $value => (int) $value,
            is_string($value) && preg_match('/^-?\d+$/', $value) === 1 => (int) $value,
            default => null,
        };

        if ($int === null || $int < $min || $int > $max) {
            throw new InvalidArgumentException(sprintf('%s must be an integer between %d and %d.', $ident, $min, $max));
        }

        return $int;
    }

    private static function bool(mixed $value, string $ident): bool
    {
        if (!is_bool($value)) {
            throw new InvalidArgumentException(sprintf('%s must be a boolean.', $ident));
        }

        return $value;
    }
}
