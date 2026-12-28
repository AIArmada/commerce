<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\Events\Platform\EventWriteGuard;
use InvalidArgumentException;

final class FinalizeOccurredEventOrdersAction
{
    private const int CHUNK_SIZE = 200;

    public function __construct(
        private readonly CatalogApi $catalog,
        private readonly RegistrationsApi $registrations,
        private readonly FulfillEventOrderItemAction $fulfillItem,
    ) {}

    public function handle(string $scopeType, string $scopeId): void
    {
        $scope = $this->catalog->describeScope($scopeType, $scopeId);

        if ($scope === null) {
            throw new InvalidArgumentException(sprintf('Unknown event scope [%s:%s].', $scopeType, $scopeId));
        }

        EventWriteGuard::findOrFail($scope->eventId);

        $registrationIds = $this->registrations->registrationIdsWithOrderLink($scopeType, $scopeId);

        foreach (array_chunk($registrationIds, self::CHUNK_SIZE) as $chunk) {
            $summaries = [];

            foreach ($this->registrations->summarizeMany($chunk) as $summary) {
                $summaries[$summary->id] = $summary;
            }

            $itemsByRegistration = $this->registrations->orderItemsForRegistrations($chunk);

            foreach ($chunk as $registrationId) {
                $summary = $summaries[$registrationId] ?? null;

                if ($summary === null) {
                    continue;
                }

                EventWriteGuard::findOrFail($summary->eventId);

                foreach ($itemsByRegistration[$registrationId] ?? [] as $item) {
                    $this->fulfillItem->handle($item->id);
                }
            }
        }
    }
}
