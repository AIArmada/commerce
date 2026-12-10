<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

final readonly class WebhookOwnerTuple
{
    public function __construct(
        public ?string $ownerType,
        public ?string $ownerId,
    ) {}
}
