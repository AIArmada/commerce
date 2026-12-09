<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\Events\Contracts\EventOrderItemFulfillmentResolver;

final readonly class FulfillEventOrderItemAction
{
    public function __construct(
        private EventOrderItemFulfillmentResolver $fulfillmentResolver,
    ) {}

    public function handle(string $registrationItemId): void
    {
        $this->fulfillmentResolver->resolve($registrationItemId);
    }
}
