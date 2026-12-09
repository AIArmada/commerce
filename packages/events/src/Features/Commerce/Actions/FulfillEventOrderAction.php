<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\Events\Platform\EventWriteGuard;

final readonly class FulfillEventOrderAction
{
    public function __construct(
        private RegistrationsApi $registrations,
        private FulfillEventOrderItemAction $fulfillItem,
    ) {}

    public function handle(string $registrationId): void
    {
        $summary = $this->registrations->summarize($registrationId);

        if ($summary === null) {
            return;
        }

        EventWriteGuard::findOrFail($summary->eventId);

        foreach ($this->registrations->orderItemsForRegistration($registrationId) as $item) {
            $this->fulfillItem->handle($item->id);
        }
    }
}
