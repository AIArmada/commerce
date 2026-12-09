<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Support;

use AIArmada\Cart\Conditions\ConditionTarget;
use Throwable;

final class ConditionTargetDisplay
{
    public static function dsl(mixed $definition): string
    {
        if (is_array($definition)) {
            try {
                return ConditionTarget::from($definition)->toDsl();
            } catch (Throwable) {
            }
        }

        return ConditionTargetPreset::default()->dsl() ?? '';
    }

    /**
     * @return array<string, mixed>
     */
    public static function definition(mixed $definition): array
    {
        if (is_array($definition)) {
            try {
                ConditionTarget::from($definition);

                return $definition;
            } catch (Throwable) {
            }
        }

        $default = ConditionTargetPreset::default()->target()?->toArray();

        if (is_array($default)) {
            return $default;
        }

        $dsl = ConditionTargetPreset::default()->dsl();

        if (is_string($dsl)) {
            try {
                return ConditionTarget::from($dsl)->toArray();
            } catch (Throwable) {
            }
        }

        return [];
    }

    public static function presetLabel(mixed $definition): string
    {
        $preset = ConditionTargetPreset::detect(self::dsl($definition));

        return ($preset ?? ConditionTargetPreset::Custom)->label();
    }
}
