<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Promotions\Models\Promotion;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;

final readonly class DeletePromotion
{
    public function handle(Promotion $promotion): bool
    {
        return $promotion->getConnection()->transaction(fn (): bool => $this->deleteLocked((string) $promotion->getKey()));
    }

    /** @param Collection<int, Promotion> $records */
    public function handleMany(Collection $records): void
    {
        $ids = $records->map(static fn (Promotion $record): string => (string) $record->getKey())
            ->unique()
            ->sort()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        (new Promotion)->getConnection()->transaction(function () use ($ids): void {
            foreach ($ids as $id) {
                if (! $this->deleteLocked($id)) {
                    throw new RuntimeException('Unable to delete promotion in the selected batch.');
                }
            }
        });
    }

    private function deleteLocked(string $promotionId): bool
    {
        $locked = OwnerScopeConfigFactory::fromConfig('promotions.owner')->enabled
            ? OwnerWriteGuard::findOrFailForOwner(Promotion::class, $promotionId, lockForUpdate: true)
            : Promotion::query()->whereKey($promotionId)->lockForUpdate()->first();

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
