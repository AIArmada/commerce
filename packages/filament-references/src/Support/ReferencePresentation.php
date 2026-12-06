<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Support;

use AIArmada\References\Enums\ReferenceContributorRole;
use AIArmada\References\Enums\ReferencePartType;
use AIArmada\References\Enums\ReferenceRecordKind;
use AIArmada\References\Enums\ReferenceStatus;
use AIArmada\References\Enums\ReferenceType;

final class ReferencePresentation
{
    /** @param class-string<ReferenceType|ReferenceStatus|ReferenceRecordKind|ReferenceContributorRole|ReferencePartType> $enum */
    public static function label(string $enum, mixed $state): string
    {
        $value = $state instanceof $enum ? $state : (is_string($state) ? $enum::tryFrom($state) : null);

        return match (true) {
            $value instanceof ReferenceRecordKind => $value->name,
            $value instanceof ReferenceType, $value instanceof ReferenceStatus, $value instanceof ReferenceContributorRole, $value instanceof ReferencePartType => $value->label(),
            default => is_string($state) ? $state : '',
        };
    }

    public static function statusColor(mixed $state): string
    {
        $status = $state instanceof ReferenceStatus ? $state : (is_string($state) ? ReferenceStatus::tryFrom($state) : null);

        return match ($status) {
            ReferenceStatus::Published, ReferenceStatus::Verified => 'success',
            ReferenceStatus::Pending, ReferenceStatus::Archived => 'warning',
            ReferenceStatus::Rejected => 'danger',
            default => 'gray',
        };
    }
}
