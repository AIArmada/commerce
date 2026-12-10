<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Enrollment\Api;

interface EnrollmentWriteApi
{
    public function deleteForOffer(string $offerId): void;
}
