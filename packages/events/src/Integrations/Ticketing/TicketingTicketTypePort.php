<?php

declare(strict_types=1);

namespace AIArmada\Events\Integrations\Ticketing;

use AIArmada\Cart\Cart;
use AIArmada\Events\Contracts\TicketTypePort;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final class TicketingTicketTypePort implements TicketTypePort
{
    public function __construct(
        private readonly Application $app,
    ) {}

    public function ensureTicketType(string $targetType, string $targetId, array $attributes = []): string
    {
        $ticketTypeApi = $this->api();

        $modelClass = $this->scopeModelClass($targetType);

        return $ticketTypeApi->ensureTicketType(
            (new $modelClass)->getMorphClass(),
            $targetId,
            $attributes,
        );
    }

    public function deleteTicketTypesForTicketable(string $ticketableType, string $ticketableId): void
    {
        $this->api()->deleteTicketTypesForTicketable($ticketableType, $ticketableId);
    }

    public function addRequiredBundles(Cart $cart, string $ticketTypeId): void
    {
        if (! interface_exists(TicketTypeApi::class) || ! $this->app->bound(TicketTypeApi::class)) {
            return;
        }

        $this->app->make(TicketTypeApi::class)->addRequiredBundles($cart, $ticketTypeId);
    }

    public function ticketTypeIdIfTicketType(string $type, string | int $id): ?string
    {
        if (! interface_exists(TicketTypeApi::class) || ! $this->app->bound(TicketTypeApi::class)) {
            return null;
        }

        return $this->app->make(TicketTypeApi::class)->isTicketType($type) ? (string) $id : null;
    }

    private function api(): TicketTypeApi
    {
        if (! interface_exists(TicketTypeApi::class) || ! $this->app->bound(TicketTypeApi::class)) {
            throw new RuntimeException('The AIArmada ticketing integration is unavailable.');
        }

        return $this->app->make(TicketTypeApi::class);
    }

    /**
     * @return class-string<Model>
     */
    private function scopeModelClass(string $scopeType): string
    {
        return match ($scopeType) {
            'event' => ModelResolver::eventClass(),
            'occurrence' => ModelResolver::occurrenceClass(),
            'session' => ModelResolver::sessionClass(),
            default => throw new InvalidArgumentException(sprintf('Unsupported event scope type [%s].', $scopeType)),
        };
    }
}
