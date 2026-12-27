<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\EntryPoints\Listeners;

use AIArmada\Cart\Events\ItemAdded;
use AIArmada\Cart\Events\ItemRemoved;
use AIArmada\Cart\Events\ItemUpdated;
use AIArmada\Cart\Models\CartItem;
use AIArmada\Ticketing\Features\TicketTypes\Actions\AutoAddRequiredTicketBundlesAction;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use AIArmada\Ticketing\Support\Integration\TicketingIntegration;
use Illuminate\Database\Eloquent\Relations\Relation;

final readonly class SyncRequiredTicketBundlesOnCartChange
{
    public function __construct(private AutoAddRequiredTicketBundlesAction $bundles) {}

    public function handle(ItemAdded | ItemUpdated | ItemRemoved $event): void
    {
        if (! TicketingIntegration::productsAvailable()) {
            return;
        }

        foreach ($this->ticketTypeIds($event->item) as $ticketTypeId) {
            $ticketType = TicketType::query()->whereKey($ticketTypeId)->first();

            if ($ticketType instanceof TicketType) {
                $this->bundles->handle($event->cart, $ticketType);
            }
        }
    }

    /** @return list<string> */
    private function ticketTypeIds(CartItem $item): array
    {
        $ids = [];
        $purchasableType = $item->getAttribute('purchasable_type');
        $purchasableId = $item->getAttribute('purchasable_id');

        if (is_string($purchasableType) && is_string($purchasableId) && $this->isTicketTypeMorph($purchasableType)) {
            $ids[] = $purchasableId;
        }

        $bundleTicketTypeId = $item->getAttribute('bundle_ticket_type_id');

        if (is_string($bundleTicketTypeId) && $bundleTicketTypeId !== '') {
            $ids[] = $bundleTicketTypeId;
        }

        return array_values(array_unique($ids));
    }

    private function isTicketTypeMorph(string $type): bool
    {
        $resolved = Relation::getMorphedModel($type) ?? $type;

        return $resolved === TicketType::class
            || (class_exists($resolved) && is_a($resolved, TicketType::class, true));
    }
}
