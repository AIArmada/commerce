<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Queries;

use AIArmada\Events\Contracts\EventSeatingDriver;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
use AIArmada\Ticketing\Features\Passes\Api\PassScopeData;

final class ResolveEventScopeSeatMapQuery
{
    public function __construct(
        private readonly EventSeatingDriver $seating,
        private readonly PassesApi $passesApi,
    ) {}

    public function forPass(string $passId): ?string
    {
        $passScopeData = $this->passesApi->passScopeData($passId);

        if ($passScopeData === null) {
            return null;
        }

        $scope = $this->passScope($passScopeData);

        if ($scope === null) {
            return null;
        }

        return $this->seating->resolveScopeSeatMapId($scope['type'], $scope['id']);
    }

    public function forScope(string $scopeType, string $scopeId): ?string
    {
        return $this->seating->resolveScopeSeatMapId($scopeType, $scopeId);
    }

    /**
     * @return array{type: string, id: string}|null
     */
    private function passScope(PassScopeData $pass): ?array
    {
        $sessionClass = ModelResolver::sessionClass();
        $occurrenceClass = ModelResolver::occurrenceClass();
        $eventClass = ModelResolver::eventClass();

        $sessionId = $pass->sessionId
            ?? (($pass->ticketableType !== null && $pass->ticketableType === (new $sessionClass)->getMorphClass()) ? $pass->ticketableId : null);

        if ($sessionId !== null) {
            return ['type' => 'session', 'id' => (string) $sessionId];
        }

        $occurrenceId = $pass->occurrenceId
            ?? (($pass->ticketableType !== null && $pass->ticketableType === (new $occurrenceClass)->getMorphClass()) ? $pass->ticketableId : null);

        if ($occurrenceId !== null) {
            return ['type' => 'occurrence', 'id' => (string) $occurrenceId];
        }

        if ($pass->ticketableType !== null && $pass->ticketableType === (new $eventClass)->getMorphClass() && $pass->ticketableId !== null) {
            return ['type' => 'event', 'id' => (string) $pass->ticketableId];
        }

        return null;
    }
}
