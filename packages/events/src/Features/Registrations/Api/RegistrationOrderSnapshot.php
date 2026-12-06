<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Api;

final readonly class RegistrationOrderSnapshot
{
    /**
     * @param  list<EventRegistrationOrderItemRef>  $items
     */
    public function __construct(
        public RegistrationSummary $registration,
        public array $items,
    ) {}
}
