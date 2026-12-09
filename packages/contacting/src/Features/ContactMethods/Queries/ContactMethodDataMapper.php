<?php

declare(strict_types=1);

namespace AIArmada\Contacting\Features\ContactMethods\Queries;

use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;

final readonly class ContactMethodDataMapper
{
    public function fromContactMethod(ContactMethod $contactMethod): ContactMethodData
    {
        return new ContactMethodData(
            id: (string) $contactMethod->id,
            type: $contactMethod->type,
            purpose: $contactMethod->purpose,
            label: $contactMethod->label,
            value: $contactMethod->value,
            displayValue: $contactMethod->display_value,
            countryCode: $contactMethod->country_code,
            isPrimary: (bool) $contactMethod->is_primary,
            isPublic: $contactMethod->is_public !== null ? (bool) $contactMethod->is_public : null,
            isVerified: (bool) $contactMethod->is_verified,
            verifiedAt: $contactMethod->verified_at,
            metadata: $contactMethod->metadata ?? [],
            validFrom: $contactMethod->valid_from,
            validUntil: $contactMethod->valid_until,
            sortOrder: $contactMethod->sort_order !== null ? (int) $contactMethod->sort_order : null,
        );
    }
}
