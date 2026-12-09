<?php

declare(strict_types=1);

namespace AIArmada\Events\Integrations\Ticketing;

use AIArmada\Cart\Cart;
use AIArmada\Events\Contracts\TicketTypePort;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Features\TicketTypes\Actions\AutoAddRequiredTicketBundlesAction;
use AIArmada\Ticketing\Features\TicketTypes\Actions\DeleteTicketType;
use AIArmada\Ticketing\Features\TicketTypes\Actions\EnsureTicketTypeAction;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final class TicketingTicketTypePort implements TicketTypePort
{
    public function ensureTicketType(string $targetType, string $targetId, array $attributes = []): string
    {
        $this->ensureAvailable();

        $ticketType = app(EnsureTicketTypeAction::class)->handle($this->scopeModel($targetType, $targetId), $attributes);

        return (string) $ticketType->getKey();
    }

    public function deleteTicketTypesForTicketable(string $ticketableType, string $ticketableId): void
    {
        $this->ensureAvailable();

        TicketType::query()
            ->where('ticketable_type', $ticketableType)
            ->where('ticketable_id', $ticketableId)
            ->chunkById(200, function (iterable $ticketTypes): void {
                foreach ($ticketTypes as $ticketType) {
                    app(DeleteTicketType::class)->handle($ticketType);
                }
            });
    }

    public function addRequiredBundles(Cart $cart, string $ticketTypeId): void
    {
        if (! class_exists(TicketType::class) || ! class_exists(AutoAddRequiredTicketBundlesAction::class)) {
            return;
        }

        $ticketType = TicketType::query()->find($ticketTypeId);

        if (! $ticketType instanceof TicketType) {
            return;
        }

        app(AutoAddRequiredTicketBundlesAction::class)->handle($cart, $ticketType);
    }

    public function ticketTypeIdIfTicketType(string $type, string | int $id): ?string
    {
        if (! interface_exists(TicketTypeApi::class) || ! app()->bound(TicketTypeApi::class)) {
            return null;
        }

        return app(TicketTypeApi::class)->isTicketType($type) ? (string) $id : null;
    }

    private function ensureAvailable(): void
    {
        if (! class_exists(TicketType::class)) {
            throw new RuntimeException('The AIArmada ticketing integration is unavailable.');
        }
    }

    private function scopeModel(string $scopeType, string $scopeId): Model
    {
        $modelClass = $this->scopeModelClass($scopeType);

        return $modelClass::query()->findOrFail($scopeId);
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
