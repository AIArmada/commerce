<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use AIArmada\Affiliates\Data\PostedConversion;

interface VerifiedServicePosting
{
    public const string SOURCE = 'verified-service';

    public function postVerifiedService(string $scopeReference, string $externalReference, string $eventType): PostedConversion;

    public function correctVerifiedService(string $scopeReference, string $externalReference, string $eventType, string $correctionReference): PostedConversion;
}
