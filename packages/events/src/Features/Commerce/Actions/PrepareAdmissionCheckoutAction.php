<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Commerce\Api\AdmissionCheckoutRequest;
use AIArmada\Events\Features\Commerce\Api\PreparedAdmissionCheckout;
use AIArmada\Events\Platform\EventTicketScope;
use AIArmada\Events\Platform\LifecyclePolicy;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Enums\TicketTypeStatus;
use AIArmada\Ticketing\Enums\TicketTypeVisibility;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class PrepareAdmissionCheckoutAction
{
    public function __construct(
        private CartManagerInterface $carts,
        private TicketTypeApi $addTicket,
        private CatalogApi $catalog,
        private LifecyclePolicy $lifecycle,
    ) {}

    /** @param list<string> $supportedCurrencies */
    public function handle(
        string $eventId,
        Model $ticketType,
        Model $buyer,
        AdmissionCheckoutRequest $request,
        string $cartInstance,
        array $supportedCurrencies,
        string $defaultCurrency,
        bool $paidEnabled,
        int $maxParticipants,
    ): PreparedAdmissionCheckout {
        $eventClass = ModelResolver::eventClass();
        $connection = (new $eventClass)->getConnection();

        if ($connection->transactionLevel() < 1 || $buyer->getConnection() !== $connection || $ticketType->getConnection() !== $connection || (new CheckoutSession)->getConnection() !== $connection) {
            throw new RuntimeException('Admission checkout requires a shared active database transaction.');
        }

        $this->catalog->lockEvent($eventId);
        $buyer->newQuery()->whereKey($buyer->getKey())->lockForUpdate()->firstOrFail();
        $ticketTypeClass = ModelClassGuard::assertModelClass($this->addTicket->ticketTypeModelClass());
        $ticketType = $ticketTypeClass::query()->whereKey($ticketType->getKey())->lockForUpdate()->firstOrFail();
        $scopeIds = EventTicketScope::ids($ticketType);

        if ($scopeIds['event_id'] !== $eventId) {
            throw new InvalidArgumentException('The selected ticket does not belong to this event.');
        }

        $statusAttribute = $ticketType->getAttribute('status');
        $status = $statusAttribute instanceof TicketTypeStatus ? $statusAttribute->value : $statusAttribute;
        $visibility = $ticketType->getAttribute('visibility');

        if ($status !== TicketTypeStatus::Active->value || $visibility !== TicketTypeVisibility::Public) {
            throw new InvalidArgumentException('The selected ticket is not available.');
        }

        if ($maxParticipants > 0 && $request->quantity > $maxParticipants) {
            throw new InvalidArgumentException(sprintf('You can register at most %d participants at a time.', $maxParticipants));
        }

        if ((int) $ticketType->getAttribute('price') > 0 && ! $paidEnabled) {
            throw new InvalidArgumentException('Online ticket payment is not available for this event yet.');
        }

        $currency = mb_strtoupper(mb_trim((string) ($ticketType->getAttribute('currency') ?: $defaultCurrency)));

        if (! in_array($currency, $supportedCurrencies, true)) {
            throw new InvalidArgumentException(sprintf('The ticket currency [%s] is not supported.', $currency));
        }

        $fingerprint = $request->fingerprint($eventId, (string) $ticketType->getKey(), $currency);
        $query = CheckoutSession::query();

        if (CheckoutSession::ownerScopeConfig()->enabled) {
            $query->forOwner();
        }

        if ($request->idempotencyKey !== null) {
            $existing = (clone $query)
                ->where('payment_data->event_checkout->idempotency_key', $request->idempotencyKey)
                ->where('payment_data->checkout_actor->type', $buyer->getMorphClass())
                ->where('payment_data->checkout_actor->id', (string) $buyer->getKey())
                ->orderBy('id')->lockForUpdate()->limit(2)->get();

            if ($existing->count() > 1) {
                throw new RuntimeException('Multiple checkout sessions match the same actor and idempotency key.');
            }

            $session = $existing->first();

            if ($session instanceof CheckoutSession) {
                if (data_get($session->payment_data, 'event_checkout.fingerprint') !== $fingerprint) {
                    throw new InvalidArgumentException('The checkout idempotency key belongs to a different event, ticket or checkout request.');
                }

                return new PreparedAdmissionCheckout($session, $currency, $fingerprint);
            }
        }

        foreach (['occurrence' => $scopeIds['event_occurrence_id'], 'session' => $scopeIds['event_session_id']] as $type => $id) {
            if ($id === null) {
                continue;
            }

            $scope = $this->catalog->describeScope($type, $id);

            if ($scope === null || $scope->eventId !== $scopeIds['event_id'] || $scope->status === null
                || ! ($type === 'occurrence' ? $this->lifecycle->canAcceptRegistrations($scope->status) : $this->lifecycle->canAcceptRegistrationsForSession($scope->status))) {
                throw new InvalidArgumentException('The selected event scope is not accepting registrations.');
            }
        }

        $cart = $this->carts->getCartInstance($cartInstance);
        $cartId = $cart->getId();

        if ($cartId !== null && (clone $query)->where('cart_id', $cartId)
            ->whereNotIn('status', ['completed', 'cancelled', 'expired'])
            ->where(fn ($active) => $active->where('status', '!=', 'pending')->orWhere('expires_at', '>', now()))
            ->exists()) {
            throw new InvalidArgumentException('An unfinished checkout already owns this event cart.');
        }

        $cart->clear();
        $context = [
            'agreement' => $request->agreement,
            'buyer_id' => (string) $buyer->getKey(),
            'idempotency_key' => $request->idempotencyKey,
        ];

        $this->addTicket->addTicketTypeToCart(
            cart: $cart,
            ticketTypeId: (string) $ticketType->getKey(),
            quantity: $request->quantity,
            participants: $request->participants,
            extraAttributes: [
                ...$scopeIds,
                'currency' => $currency,
                'event_fulfillment' => 'event_registration',
                'event_checkout' => $context,
            ],
        );

        $cart->setMetadataBatch(array_filter([
            ...$scopeIds,
            'currency' => $currency,
            'promo_code' => $request->discountCode,
            'event_checkout' => $context,
        ], static fn (mixed $value): bool => $value !== null));

        if ($cart->getId() === null) {
            throw new RuntimeException('Unable to create the event checkout cart.');
        }

        return new PreparedAdmissionCheckout($cart, $currency, $fingerprint);
    }
}
