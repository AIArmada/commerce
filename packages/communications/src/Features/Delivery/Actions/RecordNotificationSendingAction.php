<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Actions;

use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Support\NotificationDeliveryTransition;

final class RecordNotificationSendingAction
{
    public function __construct(
        private readonly NotificationDeliveryTransition $transition,
    ) {}

    public function handle(string $communicationId, string $deliveryId): CommunicationDelivery
    {
        return $this->transition->handle($communicationId, $deliveryId, DeliveryStatus::Sending);
    }
}
