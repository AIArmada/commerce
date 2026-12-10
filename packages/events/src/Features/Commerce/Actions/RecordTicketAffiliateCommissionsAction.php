<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\Affiliates\Data\AffiliateConversionData;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionLookup;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAdministration;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\MembershipAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\Cart\Cart;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\Events\Features\Registrations\Api\RegistrationSummary;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class RecordTicketAffiliateCommissionsAction
{
    public function __construct(
        private CartManagerInterface $cartManager,
        private CartConversionRecording $recordAffiliateConversion,
        private RegistrationsApi $registrations,
        private CatalogApi $catalog,
        private AttributionLookup $attributionLookup,
        private AffiliateProfileReader $affiliateProfiles,
        private ProgramReferenceReader $programReferences,
        private ProgramMembershipReader $memberships,
        private AffiliateAdministration $affiliateAdministration,
        private ProgramAdministration $programAdministration,
        private MembershipAdministration $membershipAdministration,
        private ConversionAdministration $conversionAdministration,
    ) {}

    /**
     * @param  list<string>  $registrationIds
     * @return list<string>
     */
    public function recordForCheckout(string $checkoutSessionId, array $registrationIds): array
    {
        return $this->handle(CheckoutSession::query()->findOrFail($checkoutSessionId), $registrationIds);
    }

    /**
     * @param  array<int, string>  $registrationIds
     * @return list<string>
     */
    public function handle(CheckoutSession $session, array $registrationIds): array
    {
        $order = $session->order;

        if (! $order instanceof Order || ! $order->isPaid() || (int) $order->grand_total <= 0) {
            return [];
        }

        $orderMetadata = is_array($order->metadata) ? $order->metadata : [];

        if ((string) data_get($orderMetadata, 'checkout_session_id', '') !== (string) $session->getKey()) {
            return [];
        }

        $ownerType = is_string($order->owner_type) ? $order->owner_type : null;
        $ownerId = is_string($order->owner_id) ? $order->owner_id : null;

        $connection = $session->getConnection();

        foreach ([Order::class, OrderItem::class, ModelClassGuard::assertModelClass($this->attributionLookup->attributionModelClass()), ModelClassGuard::assertModelClass($this->affiliateAdministration->affiliateModelClass()), ModelClassGuard::assertModelClass($this->programAdministration->programModelClass()), ModelClassGuard::assertModelClass($this->membershipAdministration->membershipModelClass()), ModelClassGuard::assertModelClass($this->conversionAdministration->conversionModelClass())] as $class) {
            if ((new $class)->getConnection() !== $connection) {
                throw new RuntimeException('Ticket commission recording requires a shared database connection.');
            }
        }

        return $connection->transaction(function () use ($ownerType, $ownerId, $order, $registrationIds, $session): array {
            $order = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! $order->isPaid() || (int) $order->grand_total <= 0 || $ownerType !== $order->owner_type || $ownerId !== $order->owner_id) {
                return [];
            }

            $orderMetadata = $order->metadata ?? [];

            if ((string) data_get($orderMetadata, 'checkout_session_id', '') !== (string) $session->getKey()) {
                return [];
            }

            $record = fn (): array => $this->recordWithinOwnerScope(
                order: $order,
                orderMetadata: $orderMetadata,
                registrationIds: $registrationIds,
            );

            if ($ownerType === null && $ownerId === null) {
                return $record();
            }

            if ($ownerType === null || $ownerId === null) {
                return [];
            }

            $owner = OwnerTupleParser::fromTypeAndId($ownerType, $ownerId)->toOwnerModel();

            /** @var list<string> $recorded */
            $recorded = OwnerContext::withOwner($owner, $record);

            return $recorded;
        });
    }

    /**
     * @param  array<string, mixed>  $orderMetadata
     * @param  array<int, string>  $registrationIds
     * @return list<string>
     */
    private function recordWithinOwnerScope(
        Order $order,
        array $orderMetadata,
        array $registrationIds,
    ): array {
        $frozen = data_get($orderMetadata, 'payment_data.affiliate_commission');

        if (! is_array($frozen) || ($frozen['strategy'] ?? null) !== 'registration_lines') {
            return [];
        }

        if (($frozen['commercial_purpose'] ?? false) !== true) {
            return [];
        }

        $attributionId = $frozen['attribution_id'] ?? null;
        $affiliateId = $frozen['affiliate_id'] ?? null;
        $programId = $frozen['affiliate_program_id'] ?? null;

        if (! is_string($attributionId) || ! Str::isUuid($attributionId)
            || ! is_string($affiliateId) || ! Str::isUuid($affiliateId)
            || ! is_string($programId) || ! Str::isUuid($programId)) {
            return [];
        }

        $frozenOwnerType = $frozen['owner_type'] ?? null;
        $frozenOwnerId = $frozen['owner_id'] ?? null;

        if (! $this->attributionLookup->attributionExistsForAffiliateProgram(
            $attributionId,
            $affiliateId,
            $programId,
            is_scalar($frozenOwnerType) ? (string) $frozenOwnerType : null,
            is_scalar($frozenOwnerId) ? (string) $frozenOwnerId : null,
        )) {
            return [];
        }

        $eligibility = $this->affiliateProfiles->commissionEligibility($affiliateId);
        $membership = $this->memberships->find($affiliateId, $programId);

        if ($eligibility === null || ! $eligibility->eligible
            || ! $this->programReferences->isActiveProgram($programId)
            || $membership === null || ! $membership->active) {
            return [];
        }

        $actor = data_get($orderMetadata, 'payment_data.checkout_actor');

        if (! is_array($actor)
            || ! is_string($actor['type'] ?? null)
            || ! is_string($actor['id'] ?? null)
            || $actor['id'] === '') {
            return [];
        }

        if ($actor['type'] === $eligibility->ownerType
            && $actor['id'] === $eligibility->ownerId) {
            return [];
        }

        $cartId = data_get($orderMetadata, 'cart_id');

        if (! is_string($cartId) || $cartId === '') {
            return [];
        }

        $cart = $this->cartManager->getById($cartId);

        if (! $cart instanceof Cart || ! $cart->exists()) {
            return [];
        }

        $registrationIds = array_values(array_unique(array_filter(
            $registrationIds,
            static fn (string $registrationId): bool => Str::isUuid($registrationId),
        )));

        if ($registrationIds === []) {
            return [];
        }

        $registrationModel = ModelResolver::registrationClass();

        $registrationRefs = OwnerScopeOverride::withoutIncludeGlobal(
            fn (): array => $this->registrations->forOrder((string) $order->getKey(), Order::class, $registrationIds),
        );
        $eventIds = array_values(array_unique(array_map(
            static fn (RegistrationSummary $registration): string => $registration->eventId,
            $registrationRefs,
        )));
        $eventStatuses = $this->catalog->lockEventStatuses($eventIds, spl_object_id($order->getConnection()));

        $registrations = $this->registrations->lockOrderLinks(
            $registrationIds,
            spl_object_id($order->getConnection()),
            (string) $order->getKey(),
            Order::class,
        );

        $lineRegistrationIds = [];
        $ineligible = [];

        foreach ($registrations as $snapshot) {
            $registration = $snapshot->registration;

            $eventStatus = $eventStatuses[$registration->eventId] ?? null;

            if ($eventStatus === null) {
                throw new RuntimeException('Ticket commission registration event changed or is unavailable.');
            }

            if (in_array($registration->status, ['cancelled', 'rejected', 'refunded', 'expired'], true)
                || in_array($eventStatus, ['cancelled', 'voided'], true)) {
                $ineligible[$registration->id] = true;
            }

            $lineIds = [];

            foreach ($snapshot->items as $item) {
                if ($item->externalOrderItemType === OrderItem::class && $item->externalOrderItemId !== null) {
                    $lineIds[$item->externalOrderItemId] = true;
                }
            }

            if (count($lineIds) !== 1) {
                continue;
            }

            $lineRegistrationIds[(string) array_key_first($lineIds)][] = $registration->id;
        }

        if ($lineRegistrationIds === []) {
            return [];
        }

        $orderItems = OrderItem::query()
            ->where('order_id', $order->getKey())
            ->whereIn('id', array_keys($lineRegistrationIds))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (OrderItem $item): string => (string) $item->getKey());

        $occurredAt = $order->paid_at instanceof CarbonInterface ? $order->paid_at : now();
        $recorded = [];

        ksort($lineRegistrationIds);

        foreach ($lineRegistrationIds as $orderItemId => $lineRegistrations) {
            $orderItem = $orderItems->get($orderItemId);

            if (! $orderItem instanceof OrderItem || count($lineRegistrations) !== (int) $orderItem->quantity) {
                continue;
            }

            sort($lineRegistrations, SORT_STRING);

            $lineNet = max(
                0,
                ((int) $orderItem->unit_price * (int) $orderItem->quantity)
                    - (int) ($orderItem->discount_amount ?? 0),
            );

            if ($lineNet === 0) {
                continue;
            }

            $baseAmount = intdiv($lineNet, count($lineRegistrations));
            $remainder = $lineNet % count($lineRegistrations);

            foreach ($lineRegistrations as $index => $registrationId) {
                $netAmount = $baseAmount + ($index < $remainder ? 1 : 0);

                if ($netAmount <= 0 || isset($ineligible[$registrationId])) {
                    continue;
                }

                $externalReference = sprintf('ticket:%s:registration:%s', $order->getKey(), $registrationId);
                $conversion = $this->recordAffiliateConversion->recordFrozen(
                    $cart,
                    $attributionId,
                    [
                        'idempotency_key' => hash('sha256', $externalReference),
                        'affiliate_id' => $affiliateId,
                        'affiliate_program_id' => $programId,
                        'external_reference' => $externalReference,
                        'conversion_type' => 'purchase',
                        'subtotal' => $netAmount,
                        'total' => $netAmount,
                        'commission_currency' => (string) ($orderItem->currency ?: $order->currency),
                        'subject_type' => $registrationModel,
                        'subject_key' => $registrationId,
                        'subject_id' => $registrationId,
                        'source_ref' => $externalReference,
                        'origin' => 'event_ticket_checkout',
                        'occurred_at' => $occurredAt,
                        'metadata' => [
                            'order_id' => (string) $order->getKey(),
                            'order_item_id' => (string) $orderItem->getKey(),
                            'registration_id' => $registrationId,
                            'commission_basis' => 'paid_line_net_after_discount_excluding_tax',
                            'line_unit_price_minor' => (int) $orderItem->unit_price,
                            'line_quantity' => (int) $orderItem->quantity,
                            'line_discount_minor' => (int) ($orderItem->discount_amount ?? 0),
                            'line_tax_minor_excluded' => (int) ($orderItem->tax_amount ?? 0),
                            'registration_net_minor' => $netAmount,
                        ],
                    ],
                );

                if ($conversion instanceof AffiliateConversionData) {
                    $recorded[] = $registrationId;
                }
            }
        }

        return array_values(array_unique($recorded));
    }
}
