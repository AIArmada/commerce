<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use InvalidArgumentException;

final readonly class RenewalEvidenceRecord
{
    public string $renewalOf;

    public ?string $subscriptionReference;

    public ?string $evidenceReference;

    public function __construct(
        string $renewalOf,
        ?string $subscriptionReference = null,
        ?string $evidenceReference = null,
    ) {
        $renewalOf = mb_trim($renewalOf);

        if ($renewalOf === '') {
            throw new InvalidArgumentException('Renewal evidence requires a non-empty authoritative renewal reference.');
        }

        if ($subscriptionReference !== null && mb_trim($subscriptionReference) === '') {
            throw new InvalidArgumentException('Renewal evidence subscription reference must be non-empty when present.');
        }

        if ($evidenceReference !== null && mb_trim($evidenceReference) === '') {
            throw new InvalidArgumentException('Renewal evidence reference must be non-empty when present.');
        }

        $this->renewalOf = $renewalOf;
        $this->subscriptionReference = $subscriptionReference === null ? null : mb_trim($subscriptionReference);
        $this->evidenceReference = $evidenceReference === null ? null : mb_trim($evidenceReference);
    }
}
