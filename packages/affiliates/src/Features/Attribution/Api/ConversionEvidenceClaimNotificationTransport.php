<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface ConversionEvidenceClaimNotificationTransport
{
    public function deliver(ConversionEvidenceClaimNotificationRecord $notification): bool;
}
