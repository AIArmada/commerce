<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Api;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;

interface OfflineAdmissionService
{
    /**
     * @param  array<string, mixed>  $participant
     * @param  (Closure(string, array<string, mixed>): void)|null  $recorded
     */
    public function issue(
        string $eventId,
        string $ticketTypeId,
        array $participant,
        Authenticatable $actor,
        string $requestId,
        string $paymentState,
        OfflineAdmissionPaymentMethod $method,
        ?string $paymentReference = null,
        ?string $notes = null,
        ?Closure $recorded = null,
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
