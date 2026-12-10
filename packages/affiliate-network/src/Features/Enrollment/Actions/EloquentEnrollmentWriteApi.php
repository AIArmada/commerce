<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Actions;

use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentWriteApi;

final readonly class EloquentEnrollmentWriteApi implements EnrollmentWriteApi
{
    public function __construct(
        private readonly DeleteOfferEnrollments $deleteOfferEnrollments,
    ) {}

    public function deleteForOffer(string $offerId): void
    {
        $this->deleteOfferEnrollments->execute($offerId);
    }
}
