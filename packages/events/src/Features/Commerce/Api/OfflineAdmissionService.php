<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Api;

use Illuminate\Contracts\Auth\Authenticatable;

interface OfflineAdmissionService
{
    public function issue(
        string $eventId,
        string $ticketTypeId,
        OfflineAdmissionParticipantInput $participant,
        Authenticatable $actor,
        string $requestId,
        OfflineAdmissionPaymentState $paymentState,
        OfflineAdmissionPaymentMethod $method,
        ?string $paymentReference = null,
        ?string $notes = null,
        ?string $evidenceFingerprint = null,
    ): OfflineAdmissionReceipt;

    public function confirm(
        string $eventId,
        string $orderId,
        Authenticatable $actor,
        OfflineAdmissionPaymentMethod $method,
        ?string $paymentReference = null,
        ?string $notes = null,
    ): OfflineAdmissionReceipt;
}
