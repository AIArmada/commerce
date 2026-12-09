<?php

declare(strict_types=1);

namespace AIArmada\Events\Drivers;

use AIArmada\Events\Contracts\EventTicketingDriver;
use AIArmada\Events\Contracts\PassPort;
use AIArmada\Events\Contracts\TicketStockPort;
use AIArmada\Events\Contracts\TicketTypePort;
use AIArmada\Events\Data\EventPassIssuanceData;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Contracts\PassDeliveryServiceInterface;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final class TicketingDriver implements EventTicketingDriver
{
    public function __construct(
        private readonly ?TicketTypePort $ticketTypes = null,
        private readonly ?PassPort $passes = null,
        private readonly ?TicketStockPort $stock = null,
        private readonly ?PassDeliveryServiceInterface $passDelivery = null,
    ) {}

    public function ensureTicketType(string $targetType, string $targetId, array $attributes = []): string
    {
        $quota = $attributes['quota'] ?? null;
        unset($attributes['quota']);

        $ticketTypeId = $this->ticketTypePort()->ensureTicketType($targetType, $targetId, $attributes);

        if (is_numeric($quota) && (int) $quota > 0) {
            $this->syncQuota($ticketTypeId, (int) $quota);
        }

        return $ticketTypeId;
    }

    public function syncQuota(string $ticketTypeId, int $quantity): void
    {
        $this->stockPort()->syncQuota($ticketTypeId, $quantity);
    }

    public function issuePasses(EventPassIssuanceData $issuance): array
    {
        return $this->passPort()->issuePasses($issuance);
    }

    public function revokePasses(string $registrationType, string $registrationId, ?string $reason = null): int
    {
        return $this->passPort()->revokePasses($registrationType, $registrationId, $reason);
    }

    public function revokePassesByIds(array $passIds, string $reason): int
    {
        return $this->passPort()->revokePassesByIds($passIds, $reason);
    }

    public function countPassesForRegistrationTicket(string $registrationType, string $registrationId, string $ticketTypeId): int
    {
        return $this->passPort()->countPassesForRegistrationTicket($registrationType, $registrationId, $ticketTypeId);
    }

    public function deliverPasses(array $passIds): void
    {
        if ($passIds === []) {
            return;
        }

        $delivery = $this->passDelivery;

        if ($delivery === null) {
            return;
        }

        $delivery->deliverMany($passIds);
    }

    public function shipInventory(string $ticketTypeId, int $quantity, string $reason, ?string $reference = null): void
    {
        if ($quantity < 1) {
            return;
        }

        $this->stockPort()->ship($ticketTypeId, $quantity, $reason, $reference);
    }

    public function restoreRefundedRegistrationItemInventory(
        string $orderId,
        ?string $orderNumber,
        string $registrationItemId,
        string $ticketTypeId,
        int $quantity,
    ): void {
        if ($quantity < 1) {
            return;
        }

        $this->stockPort()->restoreRefundedRegistrationItemInventory(
            $orderId,
            $orderNumber,
            $registrationItemId,
            $ticketTypeId,
            $quantity,
        );
    }

    public function deleteScopeChildren(string $scopeType, string $scopeId, ?string $morphClass = null): void
    {
        if ($scopeType === 'registration') {
            $registrationClass = ModelResolver::registrationClass();
            $type = $morphClass ?? (new $registrationClass)->getMorphClass();

            $this->passPort()->deletePassesForRegistration($type, $scopeId);

            return;
        }

        $modelClass = $this->scopeModelClass($scopeType);
        $type = $morphClass ?? (new $modelClass)->getMorphClass();

        $this->ticketTypePort()->deleteTicketTypesForTicketable($type, $scopeId);
        $this->passPort()->deletePassesForTicketable($type, $scopeId);
    }

    private function ticketTypePort(): TicketTypePort
    {
        return $this->ticketTypes ?? throw new RuntimeException('The AIArmada ticketing integration is unavailable.');
    }

    private function passPort(): PassPort
    {
        return $this->passes ?? throw new RuntimeException('The AIArmada ticketing integration is unavailable.');
    }

    private function stockPort(): TicketStockPort
    {
        return $this->stock ?? throw new RuntimeException('The AIArmada inventory integration is unavailable.');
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
