<?php

declare(strict_types=1);

namespace JuControl\Symcon;

final class StateMapper
{
    /**
     * Übersetzt den normalisierten Gerätezustand (DeviceState::toArray()['State']) in Werte je Variablen-Ident.
     * Unbekannte oder ungültige Werte werden ausgelassen, damit ein Teil-Update nie einen Typfehler auslöst.
     *
     * @param array<string, mixed> $state
     * @return array<string, bool|int|float|string>
     */
    public static function map(array $state, string $family): array
    {
        if (is_array($state['activeWarnings'] ?? null)) {
            $keys = [];
            foreach ($state['activeWarnings'] as $warning) {
                if (is_array($warning) && is_string($warning['key'] ?? null)) {
                    $keys[] = $warning['key'];
                }
            }
            $state['activeWarning'] = implode(', ', array_values(array_unique($keys)));
        }

        $values = [];
        foreach (VariableCatalog::forFamily($family) as $definition) {
            if (!array_key_exists($definition->ident, $state) || $state[$definition->ident] === null) {
                continue;
            }

            $coerced = self::coerce($definition->type, $state[$definition->ident]);
            if ($coerced !== null) {
                $values[$definition->ident] = $coerced;
            }
        }

        return $values;
    }

    private static function coerce(int $type, mixed $value): bool|int|float|string|null
    {
        return match ($type) {
            VariableCatalog::TYPE_BOOLEAN => (is_bool($value) || is_int($value)) ? (bool) $value : null,
            VariableCatalog::TYPE_INTEGER => is_bool($value) ? (int) $value : (is_numeric($value) ? (int) $value : null),
            VariableCatalog::TYPE_FLOAT => is_numeric($value) ? (float) $value : null,
            VariableCatalog::TYPE_STRING => is_scalar($value) ? (string) $value : null,
            default => null,
        };
    }
}
