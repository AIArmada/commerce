<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class CreateOccurrenceCartLineAction
{
    public function __construct(
        private CatalogApi $catalog,
        private AddEventTicketTypeToCartAction $addToCart,
        private TicketTypeApi $ticketTypes,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(string $scopeType, string $scopeId, array $data = []): void
    {
        $ticketTypeId = $data['ticket_type_id'] ?? null;

        if (! is_string($ticketTypeId) || $ticketTypeId === '') {
            throw new InvalidArgumentException('Missing ticket_type_id in data.');
        }

        $scope = $this->catalog->describeScope($scopeType, $scopeId);

        if ($scope === null) {
            throw new InvalidArgumentException(sprintf('Unknown event scope [%s:%s].', $scopeType, $scopeId));
        }

        $ticketTypeClass = ModelClassGuard::assertModelClass($this->ticketTypes->ticketTypeModelClass());
        $ticketType = $ticketTypeClass::query()
            ->where('ticketable_type', $scope->morphClass)
            ->where('ticketable_id', $scopeId)
            ->whereKey($ticketTypeId)
            ->first();

        if (! $ticketType instanceof Model) {
            throw new InvalidArgumentException(sprintf(
                'Ticket type %s not found for the selected event scope %s.',
                $ticketTypeId,
                $scopeId,
            ));
        }

        $cart = app(CartManagerInterface::class)->getCurrentCart();

        if (! $cart instanceof Cart) {
            throw new RuntimeException('The current cart could not be resolved.');
        }

        $quantity = max(1, (int) ($data['quantity'] ?? 1));
        $participants = $data['participants'] ?? [];

        $this->addToCart->handle(
            cart: $cart,
            ticketType: $ticketType,
            quantity: $quantity,
            participants: is_array($participants) ? $participants : [],
        );
    }
}
