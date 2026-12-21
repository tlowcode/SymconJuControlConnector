<?php

declare(strict_types=1);

namespace JuControl\Symcon;

use Closure;

final class PresentationFactory
{
    /**
     * @param Closure(string): string $translate
     * @param int|null $max Device-specific maximum, overrides the maximum of the definition
     * @return array<string, mixed>
     */
    public static function build(VariableDefinition $definition, Closure $translate, ?int $max = null): array
    {
        return match ($definition->presentation) {
            VariableCatalog::PRESENTATION_SWITCH => [
                'PRESENTATION' => VARIABLE_PRESENTATION_SWITCH,
            ],
            VariableCatalog::PRESENTATION_SLIDER => [
                'PRESENTATION' => VARIABLE_PRESENTATION_SLIDER,
                'MIN' => $definition->min,
                'MAX' => $max ?? $definition->max,
                'STEP_SIZE' => $definition->step,
                'SUFFIX' => self::suffix($definition->suffix, $translate),
            ],
            VariableCatalog::PRESENTATION_VALUE => [
                'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
                'SUFFIX' => self::suffix($definition->suffix, $translate),
                'DIGITS' => $definition->digits,
            ],
            VariableCatalog::PRESENTATION_ENUMERATION => [
                'PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
                'OPTIONS' => json_encode(
                    array_map(
                        static fn (array $option): array => [
                            'Value' => $option['value'],
                            'Caption' => $translate($option['caption']),
                            'IconActive' => false,
                            'IconValue' => '',
                            'Color' => -1,
                        ],
                        $definition->enumOptions ?? [],
                    ),
                    JSON_THROW_ON_ERROR,
                ),
            ],
            VariableCatalog::PRESENTATION_DATE_TIME => [
                'PRESENTATION' => VARIABLE_PRESENTATION_DATE_TIME,
            ],
            default => [
                'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            ],
        };
    }

    /**
     * Suffixe mit führendem "@" werden übersetzt (z. B. "@days" -> " days" / " Tage").
     *
     * @param Closure(string): string $translate
     */
    private static function suffix(?string $suffix, Closure $translate): string
    {
        if ($suffix === null) {
            return '';
        }
        if (str_starts_with($suffix, '@')) {
            return $translate(' ' . substr($suffix, 1));
        }

        return $suffix;
    }
}
