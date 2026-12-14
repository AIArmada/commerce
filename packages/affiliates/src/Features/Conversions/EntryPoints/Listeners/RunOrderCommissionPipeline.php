<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\EntryPoints\Listeners;

use AIArmada\Affiliates\Features\Conversions\Api\OrderCommissionPipeline;
use AIArmada\Orders\Contracts\OrderCommissionAttributionExecutor;
use AIArmada\Orders\Events\CommissionAttributionRequired;

final readonly class RunOrderCommissionPipeline
{
    public function __construct(
        private OrderCommissionPipeline $pipeline,
        private OrderCommissionAttributionExecutor $executor,
    ) {}

    public function handle(CommissionAttributionRequired $event): void
    {
        $this->executor->execute($event, $event->owner_type, $event->owner_id, function (CommissionAttributionRequired $attribution): void {
            $this->pipeline->handle($attribution);
        });
    }
}
