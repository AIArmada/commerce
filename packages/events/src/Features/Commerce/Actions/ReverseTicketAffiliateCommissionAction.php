<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\Affiliates\Exceptions\OpenPayoutReservationException;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Api\TicketCommissionConversionCriteria;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Commerce\Api\TicketCommissionReversalResult;
use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class ReverseTicketAffiliateCommissionAction
{
    public function __construct(
        private ConversionAdministration $conversions,
        private AffiliateProfileReader $affiliates,
        private RegistrationsApi $registrations,
    ) {}

    public function reverse(string $registrationId, string $reason): TicketCommissionReversalResult
    {
        return $this->reverseRegistration($registrationId, $reason, null, null);
    }

    public function reverseDeferred(
        string $registrationId,
        string $conversionId,
        string $orderId,
        string $reason,
    ): TicketCommissionReversalResult {
        if (! Str::isUuid($conversionId) || ! Str::isUuid($orderId)) {
            return new TicketCommissionReversalResult;
        }

        return $this->reverseRegistration($registrationId, $reason, $conversionId, $orderId);
    }

    private function reverseRegistration(
        string $registrationId,
        string $reason,
        ?string $expectedConversionId,
        ?string $expectedOrderId,
    ): TicketCommissionReversalResult {
        if (! Str::isUuid($registrationId) || mb_trim($reason) === '') {
            return new TicketCommissionReversalResult;
        }

        $class = ModelResolver::registrationClass();
        $connection = (new $class)->getConnection();

        foreach ([Order::class, OrderItem::class, ModelClassGuard::assertModelClass($this->conversions->conversionModelClass())] as $relatedClass) {
            if ((new $relatedClass)->getConnection() !== $connection) {
                throw new RuntimeException('Ticket commission reversal requires a shared database connection.');
            }
        }

        return $connection->transaction(function () use ($registrationId, $reason, $expectedConversionId, $expectedOrderId, $connection, $class): TicketCommissionReversalResult {
            $snapshot = $this->registrations->lockOrderLinks([$registrationId], spl_object_id($connection))[0] ?? null;

            if ($snapshot === null) {
                return new TicketCommissionReversalResult;
            }

            $registration = $snapshot->registration;

            if ($registration->externalOrderType !== Order::class
                || $registration->externalOrderId === null
                || ($expectedOrderId !== null && $expectedOrderId !== $registration->externalOrderId)) {
                return new TicketCommissionReversalResult;
            }

            $order = Order::query()->whereKey($registration->externalOrderId)->first();

            if (! $order instanceof Order) {
                return new TicketCommissionReversalResult;
            }

            $frozen = data_get($order->metadata, 'payment_data.affiliate_commission');

            if (! is_array($frozen) || ($frozen['strategy'] ?? null) !== 'registration_lines' || ($frozen['commercial_purpose'] ?? null) !== true) {
                return new TicketCommissionReversalResult;
            }

            $affiliateId = $frozen['affiliate_id'] ?? null;
            $attributionId = $frozen['attribution_id'] ?? null;
            $programId = $frozen['affiliate_program_id'] ?? null;

            if (! is_string($affiliateId) || ! Str::isUuid($affiliateId)
                || ! is_string($attributionId) || ! Str::isUuid($attributionId)
                || ! is_string($programId) || ! Str::isUuid($programId)) {
                return new TicketCommissionReversalResult;
            }

            $profile = $this->affiliates->find($affiliateId, spl_object_id($connection), includeGlobal: true);

            if ($profile === null) {
                return new TicketCommissionReversalResult;
            }

            $owner = OwnerContext::fromTypeAndIdOrFail($profile->reference->ownerType, $profile->reference->ownerId);
            $orderId = (string) $order->getKey();
            $lineIds = [];

            foreach ($snapshot->items as $item) {
                if ($item->externalOrderItemType === OrderItem::class && $item->externalOrderItemId !== null) {
                    $lineIds[$item->externalOrderItemId] = true;
                }
            }

            $lineIds = array_keys($lineIds);

            if (count($lineIds) !== 1 || ! OrderItem::query()->where('order_id', $orderId)->whereKey($lineIds[0])->exists()) {
                return new TicketCommissionReversalResult;
            }

            $externalReference = sprintf('ticket:%s:registration:%s', $orderId, $registrationId);

            return OwnerContext::withOwner($owner, function () use ($profile, $affiliateId, $attributionId, $programId, $orderId, $registrationId, $lineIds, $externalReference, $expectedConversionId, $reason, $class): TicketCommissionReversalResult {
                $conversionId = $this->conversions->findTicketCommissionConversionId(new TicketCommissionConversionCriteria(
                    ownerType: $profile->reference->ownerType,
                    ownerId: $profile->reference->ownerId,
                    affiliateId: $affiliateId,
                    attributionId: $attributionId,
                    programId: $programId,
                    externalReference: $externalReference,
                    subjectType: $class,
                    subjectKey: $registrationId,
                    orderId: $orderId,
                    registrationId: $registrationId,
                    orderItemId: $lineIds[0],
                ));

                if ($conversionId === null || ($expectedConversionId !== null && $expectedConversionId !== $conversionId)) {
                    return new TicketCommissionReversalResult;
                }

                try {
                    $reversalId = $this->conversions->reverseTicketCommission($conversionId, $reason);

                    return new TicketCommissionReversalResult(reversalId: $reversalId);
                } catch (OpenPayoutReservationException) {
                    return new TicketCommissionReversalResult(
                        deferredConversionId: $conversionId,
                        orderId: $orderId,
                    );
                }
            });
        });
    }
}
