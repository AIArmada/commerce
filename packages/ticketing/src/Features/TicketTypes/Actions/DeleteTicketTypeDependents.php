<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketTypeComponent;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketTypeProduct;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketTypeSeatingOption;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

final readonly class DeleteTicketTypeDependents
{
    public function __construct(private PassesApi $passes) {}

    public function handle(TicketType $ticketType): void
    {
        $connection = $ticketType->getConnection();

        foreach ([new TicketType, new Pass, new TicketTypeComponent, new TicketTypeProduct, new TicketTypeSeatingOption] as $model) {
            if ($model->getConnection() !== $connection) {
                throw new LogicException('Ticket type deletion requires a shared database connection.');
            }
        }

        $connection->transaction(function () use ($ticketType): void {
            OwnerScopeOverride::withoutIncludeGlobal(function () use ($ticketType): void {
                $persisted = OwnerUiScope::apply(TicketType::query(), includeGlobal: false)
                    ->whereKey($ticketType->getKey())->lockForUpdate()->firstOrFail();

                if ($persisted->owner_type !== $ticketType->owner_type
                    || (string) $persisted->owner_id !== (string) $ticketType->owner_id) {
                    throw new AuthorizationException('The ticket type owner does not match the persisted record.');
                }

                $key = (string) $persisted->getKey();

                $this->passes->detachPassesFromTicketType($key, $persisted->owner_type, $persisted->owner_id);

                TicketTypeComponent::query()
                    ->where(fn (Builder $query): Builder => $query->where('parent_ticket_type_id', $key)
                        ->orWhere('component_ticket_type_id', $key))
                    ->delete();

                TicketTypeProduct::query()->where('ticket_type_id', $key)->delete();
                TicketTypeSeatingOption::query()->where('ticket_type_id', $key)->delete();
            });
        });
    }
}
