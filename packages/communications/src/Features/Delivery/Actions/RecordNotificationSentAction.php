<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Actions;

use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Support\NotificationDeliveryTransition;

final class RecordNotificationSentAction
{
    public function __construct(
        private readonly NotificationDeliveryTransition $transition,
    ) {}

    public function handle(
        string $communicationId,
        string $deliveryId,
        ?string $providerMessageId = null,
    ): CommunicationDelivery {
        return $this->transition->handle(
            $communicationId,
            $deliveryId,
            DeliveryStatus::Sent,
            static function (CommunicationDelivery $delivery) use ($providerMessageId): void {
                $delivery->provider_message_id = $providerMessageId ?? $delivery->provider_message_id;
            },
        );
    }
}
