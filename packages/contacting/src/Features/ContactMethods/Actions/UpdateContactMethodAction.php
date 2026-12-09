<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\ContactMethods\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Contacting\Contracts\ContactMethodNormalizer;
use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Contacting\Data\MissingValue;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use RuntimeException;

final readonly class UpdateContactMethodAction
{
    public function __construct(
        private ContactMethodNormalizer $normalizer,
        private ValidateContactMethodData $validate,
        private SynchronizePrimaryContactMethodAction $synchronize,
    ) {}

    private static function toImmutable(DateTimeInterface | string | null $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        return $value instanceof CarbonImmutable ? $value : CarbonImmutable::parse($value);
    }

    /** @param ContactMethodData|array<array-key, mixed> $data */
    public function execute(ContactMethod $contactMethod, ContactMethodData | array $data): ContactMethod
    {
        $data = $this->validate->execute($data);

        return $contactMethod->getConnection()->transaction(function () use ($contactMethod, $data): ContactMethod {
            $ownerEnabled = ContactMethod::ownerScopeConfig()->enabled;
            $contactMethod = $ownerEnabled
                ? OwnerWriteGuard::findOrFailForOwner(ContactMethod::class, $contactMethod->getKey())
                : ContactMethod::query()->whereKey($contactMethod->getKey())->firstOrFail();

            $parent = $contactMethod->contactable()->lockForUpdate()->firstOrFail();
            $contactMethod = $ownerEnabled
                ? OwnerWriteGuard::findOrFailForOwner(ContactMethod::class, $contactMethod->getKey(), lockForUpdate: true)
                : ContactMethod::query()->whereKey($contactMethod->getKey())->lockForUpdate()->firstOrFail();

            if ((string) $contactMethod->contactable_id !== (string) $parent->getKey()
                || $contactMethod->contactable_type !== $parent->getMorphClass()) {
                throw new RuntimeException('The contact method parent changed while locking.');
            }

            $countryCode = $data->countryCode instanceof MissingValue
                ? $contactMethod->country_code
                : $data->countryCode;

            $result = $this->normalizer->normalize(
                $data->type,
                $data->value,
                $countryCode ?? config('contacting.defaults.country_code'),
            );

            $contactMethod->type = $data->type;

            if (! $data->purpose instanceof MissingValue) {
                $contactMethod->purpose = $data->purpose;
            }

            $contactMethod->label = $data->label instanceof MissingValue ? $contactMethod->label : $data->label;
            $contactMethod->value = $data->value;
            $contactMethod->country_code = $countryCode;
            $contactMethod->normalized_value = $result['normalized_value'];

            if (! $data->displayValue instanceof MissingValue && $data->displayValue !== null) {
                $contactMethod->display_value = $data->displayValue;
            } elseif ($contactMethod->isDirty(['type', 'value', 'country_code']) || $contactMethod->display_value === null) {
                $contactMethod->display_value = $result['display_value'];
            }

            if (! $data->isPrimary instanceof MissingValue) {
                $contactMethod->is_primary = $data->isPrimary;
            }

            $contactMethod->is_public = $data->isPublic ?? $contactMethod->is_public;

            if (! $data->isVerified instanceof MissingValue) {
                $contactMethod->is_verified = $data->isVerified;
            }

            if ($data->verifiedAt !== null && ! $data->verifiedAt instanceof MissingValue) {
                $contactMethod->verified_at = $data->verifiedAt;
            }

            if ($data->validFrom !== null) {
                $contactMethod->valid_from = self::toImmutable($data->validFrom);
            }

            if ($data->validUntil !== null) {
                $contactMethod->valid_until = self::toImmutable($data->validUntil);
            }

            if ($data->sortOrder !== null) {
                $contactMethod->sort_order = $data->sortOrder;
            }

            if (! $data->metadata instanceof MissingValue) {
                $contactMethod->metadata = $data->metadata;
            }

            if (! $this->synchronize->execute($contactMethod)) {
                throw new RuntimeException('The contact write was cancelled.');
            }

            return $contactMethod->refresh();
        }, attempts: 3);
    }
}
