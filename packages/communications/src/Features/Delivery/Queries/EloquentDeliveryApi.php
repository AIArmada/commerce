<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Queries;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Features\Delivery\Actions\RetryCommunicationDeliveryAction;
use AIArmada\Communications\Features\Delivery\Api\DeliveryApi;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Models\CommunicationEvent;
use AIArmada\Communications\Models\Communication;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final readonly class EloquentDeliveryApi implements DeliveryApi
{
    public function __construct(
        private RetryCommunicationDeliveryAction $retryDelivery,
    ) {}

    /** @return class-string<Model> */
    public function deliveryModelClass(): string
    {
        return CommunicationDelivery::class;
    }

    /** @return class-string<Model> */
    public function eventModelClass(): string
    {
        return CommunicationEvent::class;
    }

    public function retryDelivery(string $deliveryId, mixed $actor): string
    {
        $delivery = CommunicationDelivery::ownerScopeConfig()->enabled
            ? OwnerWriteGuard::findOrFailForOwner(
                CommunicationDelivery::class,
                $deliveryId,
                includeGlobal: false,
            )
            : CommunicationDelivery::query()->whereKey($deliveryId)->firstOrFail();

        $communication = Communication::ownerScopeConfig()->enabled
            ? OwnerWriteGuard::findOrFailForOwner(
                Communication::class,
                $delivery->communication_id,
                includeGlobal: false,
            )
            : Communication::query()->findOrFail($delivery->communication_id);

        Gate::forUser($actor)->authorize('retry', $communication);

        $attempt = $this->retryDelivery->handle($deliveryId);

        return (string) $attempt->getKey();
    }

    /**
     * @return array{pending: int, sent: int, delivered: int, failed: int, suppressed: int}
     */
    public function deliveryStatusTotals(): array
    {
        $model = new CommunicationDelivery;
        $counts = OwnerUiScope::apply(CommunicationDelivery::query(), includeGlobal: false)
            ->select('status', $model->getConnection()->raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $totals = [
            'pending' => 0,
            'sent' => 0,
            'delivered' => 0,
            'failed' => 0,
            'suppressed' => 0,
        ];

        foreach ($counts as $status => $count) {
            $bucket = match ($status) {
                DeliveryStatus::Pending->value,
                DeliveryStatus::Scheduled->value,
                DeliveryStatus::Queued->value,
                DeliveryStatus::Sending->value => 'pending',
                DeliveryStatus::Sent->value,
                DeliveryStatus::Accepted->value,
                DeliveryStatus::Received->value => 'sent',
                DeliveryStatus::Delivered->value,
                DeliveryStatus::Opened->value,
                DeliveryStatus::Read->value,
                DeliveryStatus::Clicked->value,
                DeliveryStatus::Replied->value => 'delivered',
                DeliveryStatus::Failed->value,
                DeliveryStatus::Bounced->value,
                DeliveryStatus::Complained->value,
                DeliveryStatus::Expired->value => 'failed',
                DeliveryStatus::Suppressed->value,
                DeliveryStatus::Unsubscribed->value,
                DeliveryStatus::Cancelled->value => 'suppressed',
                default => null,
            };

            if ($bucket !== null) {
                $totals[$bucket] += (int) $count;
            }
        }

        return $totals;
    }
}
