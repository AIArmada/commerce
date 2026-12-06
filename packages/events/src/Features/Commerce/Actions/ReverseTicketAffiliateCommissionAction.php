<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\Affiliates\Exceptions\OpenPayoutReservationException;
use AIArmada\Affiliates\Features\Conversions\Actions\ReverseAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Queries\ReadConversionPayoutReservation;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\Events\Features\Registrations\Models\EventRegistration as PackageEventRegistration;
use AIArmada\Events\Features\Commerce\Api\TicketCommissionReversalResult;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Orders\Models\Order;

final readonly class ReverseTicketAffiliateCommissionAction
{
    public function __construct(
        private ReverseAffiliateConversion $reverseAffiliateConversion,
        private ReadConversionPayoutReservation $reservations,
    ) {}

    public function reverse(string $registrationId, string $reason): TicketCommissionReversalResult
    {
        $registration = ModelResolver::registrationClass()::query()->whereKey($registrationId)->first();

        if (! $registration instanceof PackageEventRegistration) {
            return new TicketCommissionReversalResult;
        }

        return $this->handle($registration, $reason);
    }

    public function hasOpenPayoutReservation(string $conversionId): bool
    {
        $conversion = AffiliateConversion::query()
            ->withoutOwnerScope()
            ->whereKey($conversionId)
            ->first();

        if (! $conversion instanceof AffiliateConversion) {
            return false;
        }

        $tuple = OwnerTupleParser::fromRow($conversion, OwnerTupleColumns::forModelClass(AffiliateConversion::class), allowMalformed: true);
        if ($tuple->isUnresolved()) {
            return false;
        }

        return OwnerContext::withOwner($tuple->toOwnerModel(), fn (): bool => $this->reservations->isOpen($conversionId));
    }

    private function handle(PackageEventRegistration $registration, string $reason): TicketCommissionReversalResult
    {
        $orderId = $registration->external_order_id;

        if (! is_string($orderId) || $orderId === '' || $registration->external_order_type !== Order::class) {
            return new TicketCommissionReversalResult;
        }

        $externalReference = sprintf('ticket:%s:registration:%s', $orderId, $registration->getKey());

        $conversion = AffiliateConversion::query()
            ->withoutOwnerScope()
            ->where('external_reference', $externalReference)
            ->where('conversion_type', 'purchase')
            ->where('origin', 'event_ticket_checkout')
            ->first();

        if (! $conversion instanceof AffiliateConversion
            || (string) data_get($conversion->metadata ?? [], 'order_id', '') !== $orderId
            || (string) data_get($conversion->metadata ?? [], 'registration_id', '') !== (string) $registration->getKey()) {
            return new TicketCommissionReversalResult;
        }

        $tuple = OwnerTupleParser::fromRow($conversion, OwnerTupleColumns::forModelClass(AffiliateConversion::class), allowMalformed: true);

        if ($tuple->isUnresolved()) {
            return new TicketCommissionReversalResult;
        }

        $owner = $tuple->toOwnerModel();

        try {
            /** @var AffiliateConversion $reversal */
            $reversal = OwnerContext::withOwner(
                $owner,
                fn (): AffiliateConversion => $this->reverseAffiliateConversion->handle($conversion, $reason),
            );

            return new TicketCommissionReversalResult(reversalId: (string) $reversal->getKey());
        } catch (OpenPayoutReservationException) {
            return new TicketCommissionReversalResult(
                deferredConversionId: (string) $conversion->getKey(),
                orderId: $orderId,
            );
        }
    }
}
