<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Actions;

use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Support\NotificationDeliveryTransition;

final class RecordNotificationFailureAction
{
    public function __construct(
        private readonly NotificationDeliveryTransition $transition,
    ) {}

    public function handle(
        string $communicationId,
        string $deliveryId,
        string $failureMessage,
        ?string $failureCode = null,
    ): CommunicationDelivery {
        return $this->transition->handle(
            $communicationId,
            $deliveryId,
            DeliveryStatus::Failed,
            static function (CommunicationDelivery $delivery) use ($failureMessage, $failureCode): void {
                $delivery->failure_message = $failureMessage;
                $delivery->failure_code = $failureCode;
            },
        );
    }
}
