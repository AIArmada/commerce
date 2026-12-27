<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Models\Order;
use AIArmada\Ticketing\Data\PassIssuanceContext;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeIssuanceData;
use Illuminate\Database\Eloquent\Model;

final readonly class IssuePassesForOrderAction
{
    public function __construct(
        private IssuePassesAction $issuePasses,
        private TicketTypeApi $ticketTypes,
    ) {}

    public function handle(Order $order): void
    {
        $owner = OwnerContext::fromTypeAndIdOrFail($order->owner_type, $order->owner_id);

        OwnerContext::withOwner($owner, function () use ($order): void {
            foreach ($order->items as $item) {
                $ticketableType = $item->getAttribute('purchasable_type');
                $ticketableId = $item->getAttribute('purchasable_id');

                if (! is_string($ticketableType) || $ticketableType === '' || $ticketableId === null) {
                    continue;
                }

                $ticketType = $this->ticketTypes->issuanceDataFor($ticketableType, (string) $ticketableId);

                if (! $ticketType instanceof TicketTypeIssuanceData) {
                    continue;
                }

                $options = $item->getAttribute('options') ?? [];

                if (is_array($options) && ($options['event_fulfillment'] ?? null) === 'event_registration') {
                    continue;
                }

                $this->issueRemainderForItem($order->getKey(), $item, $ticketType);
            }
        });
    }

    private function issueRemainderForItem(mixed $orderId, Model $item, TicketTypeIssuanceData $ticketType): void
    {
        $item->getConnection()->transaction(function () use ($orderId, $item, $ticketType): void {
            $locked = $item->newQuery()->whereKey($item->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Model) {
                return;
            }

            $issued = $this->issuedCount($locked->getKey());
            $quantity = (int) $locked->getAttribute('quantity') - $issued;

            if ($quantity <= 0) {
                return;
            }

            $options = $locked->getAttribute('options') ?? [];
            $holderAttributes = is_array($options) && is_array($options['participants'] ?? null)
                ? $options['participants']
                : [];

            if (array_is_list($holderAttributes)) {
                $holderAttributes = array_slice($holderAttributes, $issued);
            }

            $maxQuantity = (int) config('ticketing.issuance.max_quantity', 500);
            $remaining = $quantity;
            $offset = 0;

            while ($remaining > 0) {
                $chunkQuantity = $maxQuantity > 0 ? min($remaining, $maxQuantity) : $remaining;
                $chunkHolderAttributes = array_is_list($holderAttributes)
                    ? array_slice($holderAttributes, $offset, $chunkQuantity)
                    : $holderAttributes;

                $this->issuePasses->handle(new PassIssuanceContext(
                    ticketTypeId: $ticketType->id,
                    quantity: $chunkQuantity,
                    holderAttributes: $chunkHolderAttributes,
                    metadata: ['order_id' => $orderId, 'order_item_id' => $locked->getKey()],
                ));

                $remaining -= $chunkQuantity;
                $offset += $chunkQuantity;

                if ($maxQuantity <= 0) {
                    break;
                }
            }
        });
    }

    private function issuedCount(mixed $itemId): int
    {
        return Pass::query()->where('metadata->order_item_id', (string) $itemId)->count();
    }
}
