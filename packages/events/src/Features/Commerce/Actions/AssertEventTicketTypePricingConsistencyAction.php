<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Exceptions\InconsistentTicketTypePricingException;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Data\PricingMode;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Illuminate\Database\Eloquent\Model;
use Throwable;

final readonly class AssertEventTicketTypePricingConsistencyAction
{
    public function __construct(
        private CatalogApi $catalog,
        private TicketTypeApi $ticketTypes,
    ) {}

    public function handle(string $ticketTypeId): void
    {
        $ticketTypeClass = ModelClassGuard::assertModelClass($this->ticketTypes->ticketTypeModelClass());
        $ticketType = $ticketTypeClass::query()->whereKey($ticketTypeId)->first();

        if (! $ticketType instanceof Model) {
            return;
        }

        try {
            $ticketType->loadMissing('ticketable');
        } catch (Throwable) {
            return;
        }

        $ticketable = $ticketType->getRelationValue('ticketable');

        if (! $ticketable instanceof Model) {
            return;
        }

        $scopeType = $this->scopeType($ticketable);

        if ($scopeType === null) {
            return;
        }

        $pricingMode = $this->catalog->describeScope($scopeType, (string) $ticketable->getKey())?->pricingMode;

        if ($pricingMode === null) {
            return;
        }

        $isPaid = (int) $ticketType->getAttribute('price') > 0;
        $isFree = (int) $ticketType->getAttribute('price') === 0;

        if ($pricingMode === PricingMode::Free->value && $isPaid) {
            throw new InconsistentTicketTypePricingException(
                'Ticket type ' . $ticketType->getKey() . ' cannot have a non-zero price in a free pricing scope.',
            );
        }

        if ($pricingMode === PricingMode::Paid->value && $isFree) {
            throw new InconsistentTicketTypePricingException(
                'Ticket type ' . $ticketType->getKey() . ' cannot have a zero price in a paid pricing scope.',
            );
        }
    }

    private function scopeType(Model $ticketable): ?string
    {
        $eventClass = ModelResolver::eventClass();
        $occurrenceClass = ModelResolver::occurrenceClass();
        $sessionClass = ModelResolver::sessionClass();

        return match (true) {
            $ticketable instanceof $sessionClass => 'session',
            $ticketable instanceof $occurrenceClass => 'occurrence',
            $ticketable instanceof $eventClass => 'event',
            default => null,
        };
    }
}
