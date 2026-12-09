<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Tracking\Actions;

use AIArmada\Jnt\Data\TrackingData;
use AIArmada\Jnt\Services\JntExpressService;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class TrackParcel
{
    use AsAction;

    public function __construct(
        private JntExpressService $jntService,
    ) {}

    public function handle(?string $orderId = null, ?string $trackingNumber = null): TrackingData
    {
        return $this->jntService->trackParcel($orderId, $trackingNumber);
    }
}
