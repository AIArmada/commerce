<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Actions;

use AIArmada\Communications\Features\Delivery\Api\DeliveryRetention;
use AIArmada\Communications\Features\Delivery\Models\CommunicationAttempt;
use AIArmada\Communications\Features\Delivery\Models\CommunicationEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

final readonly class PruneDeliveryData implements DeliveryRetention
{
    public function prune(CarbonImmutable $before, bool $dryRun): array
    {
        return [
            'attempts' => $dryRun
                ? CommunicationAttempt::query()->where('created_at', '<', $before)->count()
                : $this->deleteAttempts($before),
            'events' => $dryRun
                ? CommunicationEvent::query()->where('created_at', '<', $before)->count()
                : $this->deleteEvents($before),
        ];
    }

    private function deleteAttempts(CarbonImmutable $before): int
    {
        $deleted = 0;

        CommunicationAttempt::query()->where('created_at', '<', $before)
            ->chunkById(100, function (Collection $records) use (&$deleted): void {
                $deleted += CommunicationAttempt::query()->whereKey($records->modelKeys())->delete();
            });

        return $deleted;
    }

    private function deleteEvents(CarbonImmutable $before): int
    {
        $deleted = 0;

        CommunicationEvent::query()->where('created_at', '<', $before)
            ->chunkById(100, function (Collection $records) use (&$deleted): void {
                $deleted += CommunicationEvent::query()->whereKey($records->modelKeys())->delete();
            });

        return $deleted;
    }
}
