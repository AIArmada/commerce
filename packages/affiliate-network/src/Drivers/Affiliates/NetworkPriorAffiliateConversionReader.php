<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Drivers\Affiliates;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\Affiliates\Features\Conversions\Api\PriorAffiliateConversionReader;
use AIArmada\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

final readonly class NetworkPriorAffiliateConversionReader implements PriorAffiliateConversionReader
{
    public function hasPriorAffiliateConversion(?string $ownerType, ?string $ownerId, string $customerType, string $customerId, ?string $programId, CarbonImmutable $occurredAt, int $connectionIdentity): bool
    {
        if ($programId === null || $programId === '' || $customerType === '' || $customerId === '' || ! class_exists(Order::class)) {
            return false;
        }

        $connection = (new NetworkConversionLeg)->getConnection();

        if (spl_object_id($connection) !== $connectionIdentity) {
            throw new LogicException('Prior managed conversion history requires a shared database connection.');
        }

        $legsTable = (new NetworkConversionLeg)->getTable();
        $ordersTable = (new Order)->getTable();

        return NetworkConversionLeg::query()
            ->withoutGlobalScopes()
            ->join($ordersTable, $ordersTable . '.id', '=', $legsTable . '.local_order_id')
            ->where($legsTable . '.managed_program_id', $programId)
            ->whereNull($legsTable . '.parent_leg_id')
            ->whereIn($legsTable . '.status', [LegStatus::Pending->value, LegStatus::Posted->value])
            ->where($ordersTable . '.customer_type', $customerType)
            ->where($ordersTable . '.customer_id', $customerId)
            ->where(function (Builder $query) use ($legsTable, $occurredAt): void {
                $query->whereNull($legsTable . '.occurred_at')->orWhere($legsTable . '.occurred_at', '<=', $occurredAt);
            })
            ->exists();
    }
}
