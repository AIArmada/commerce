<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Notifications;

use Illuminate\Notifications\RoutesNotifications;

final class ShipmentEmailRecipient
{
    use RoutesNotifications;

    public function __construct(public readonly string $email) {}

    public function getKey(): string
    {
        return $this->email;
    }

    public function routeNotificationForMail(): string
    {
        return $this->email;
    }
}
