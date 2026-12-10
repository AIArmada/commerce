<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class RewardCapWindows
{
    /**
     * @return array{cap_key: string, window_key: string}
     */
    public static function keysFor(
        string $scope,
        string $familyKey,
        string $programId,
        string $recipientKey,
        string $sourceBusinessKey,
        string $component,
        CarbonImmutable $decision,
    ): array {
        $decision = $decision->setTimezone('UTC');

        return match ($scope) {
            'recipient_source_component' => [
                'cap_key' => "rsc:{$recipientKey}:" . self::digest($sourceBusinessKey) . ":{$component}",
                'window_key' => 'per-source',
            ],
            'recipient_program_day' => [
                'cap_key' => "rpd:{$recipientKey}:{$programId}",
                'window_key' => $decision->format('Y-m-d'),
            ],
            'recipient_program_month' => [
                'cap_key' => "rpm:{$recipientKey}:{$programId}",
                'window_key' => $decision->format('Y-m'),
            ],
            'program_day' => [
                'cap_key' => "pd:{$programId}",
                'window_key' => $decision->format('Y-m-d'),
            ],
            'program_total' => [
                'cap_key' => "pt:{$programId}",
                'window_key' => 'total',
            ],
            'family_source_component' => [
                'cap_key' => 'fsc:*:' . self::digest($sourceBusinessKey) . ":{$component}",
                'window_key' => 'per-source',
            ],
            default => throw new InvalidArgumentException("Unknown cap scope [{$scope}]."),
        };
    }

    public static function recipientKey(string $recipientType, string $recipientId): string
    {
        return "{$recipientType}:{$recipientId}";
    }

    private static function digest(string $value): string
    {
        return mb_substr(hash('sha256', $value), 0, 32);
    }
}
