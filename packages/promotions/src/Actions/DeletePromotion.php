<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Promotions\Models\Promotion;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use RuntimeException;

final readonly class DeletePromotion
{
    public function handle(Promotion $promotion): bool
    {
        $this->assertOwnerWriteConnection($promotion);

        return $promotion->getConnection()->transaction(
            fn (): bool => $this->deleteLocked((string) $promotion->getKey(), $promotion->getConnectionName())
        );
    }

    /** @param Collection<int, Promotion> $records */
    public function handleMany(Collection $records): void
    {
        $first = $records->first();

        if ($first === null) {
            return;
        }

        $connection = $first->getConnection();

        foreach ($records as $record) {
            if ($record->getConnection() !== $connection) {
                throw new InvalidArgumentException('Cannot delete promotions from multiple connections in a single batch.');
            }

            $this->assertOwnerWriteConnection($record);
        }

        $ids = $records->map(static fn (Promotion $record): string => (string) $record->getKey())
            ->unique()
            ->sort()
            ->values();

        $connection->transaction(function () use ($ids, $first): void {
            foreach ($ids as $id) {
                if (! $this->deleteLocked($id, $first->getConnectionName())) {
                    throw new RuntimeException('Unable to delete promotion in the selected batch.');
                }
            }
        });
    }

    private function assertOwnerWriteConnection(Promotion $promotion): void
    {
        if (
            OwnerScopeConfigFactory::fromConfig('promotions.owner')->enabled
            && $promotion->getConnection() !== (new Promotion)->getConnection()
        ) {
            throw new AuthorizationException('Promotion connection differs from the owner write connection.');
        }
    }

    private function deleteLocked(string $promotionId, ?string $connectionName): bool
    {
        $locked = OwnerScopeConfigFactory::fromConfig('promotions.owner')->enabled
            ? OwnerWriteGuard::findOrFailForOwner(Promotion::class, $promotionId, lockForUpdate: true)
            : Promotion::on($connectionName)->whereKey($promotionId)->lockForUpdate()->first();

        if (! $locked instanceof Promotion || $locked->delete() !== true) {
            return false;
        }

        $locked->getConnection()
            ->table((string) config('promotions.database.tables.promotionables', 'promotionables'))
            ->where('promotion_id', $promotionId)
            ->delete();

        return true;
    }
}
