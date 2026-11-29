<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\Support;

use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerJobContextMapper;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class OwnerContextOptions
{
    public const string KEY = '__filament_events_owner_context';

    /** @return array<string, mixed> */
    public static function forCurrentOwner(): array
    {
        $owner = OwnerContext::resolve();

        if ($owner instanceof Model) {
            return [self::KEY => self::encode(OwnerJobContextMapper::fromModel($owner))];
        }

        if (OwnerContext::isExplicitGlobal()) {
            return [self::KEY => self::encode(OwnerJobContext::explicitGlobal())];
        }

        return [];
    }

    /** @return array<string, mixed> */
    public static function explicitGlobal(): array
    {
        return [self::KEY => self::encode(OwnerJobContext::explicitGlobal())];
    }

    /** @param array<string, mixed> $options */
    public static function fromOptions(array $options): OwnerJobContext
    {
        $value = $options[self::KEY] ?? null;

        if ($value === null) {
            return new OwnerJobContext(ownerType: null, ownerId: null);
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException('The captured owner context is invalid.');
        }

        $ownerIsGlobal = $value['global'] ?? false;

        if (! is_bool($ownerIsGlobal)) {
            throw new InvalidArgumentException('The captured owner context is invalid.');
        }

        $ownerType = $value['type'] ?? null;
        $ownerId = $value['id'] ?? null;

        if ($ownerType !== null && ! is_string($ownerType)) {
            throw new InvalidArgumentException('The captured owner context is invalid.');
        }

        if ($ownerId !== null && ! is_string($ownerId) && ! is_int($ownerId)) {
            throw new InvalidArgumentException('The captured owner context is invalid.');
        }

        return new OwnerJobContext(
            ownerType: $ownerType,
            ownerId: $ownerId,
            ownerIsGlobal: $ownerIsGlobal,
        );
    }

    /** @return array<string, mixed> */
    private static function encode(OwnerJobContext $context): array
    {
        return [
            'type' => $context->ownerType,
            'id' => $context->ownerId,
            'global' => $context->ownerIsGlobal,
        ];
    }
}
