<?php

declare(strict_types=1);

namespace AIArmada\Membership\Contracts;

use AIArmada\Membership\Data\InvitationDeliveryData;

interface InvitationChannel
{
    public function channel(): string;

    public function label(): string;

    public function normalize(string $identifier): string;

    public function deliver(InvitationDeliveryData $delivery): void;
}
