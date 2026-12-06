<?php

declare(strict_types=1);

namespace AIArmada\Promotions\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Promotions\Models\Promotion;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use RuntimeException;

final readonly class DeletePromotion
{
    public function handle(Promotion $promotion): bool
    {
        return $promotion->delete() === true;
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

            if (
                OwnerScopeConfigFactory::fromConfig('promotions.owner')->enabled
                && $connection !== (new Promotion)->getConnection()
            ) {
                throw new AuthorizationException('Promotion connection differs from the owner write connection.');
            }
        }

        $ordered = $records->unique(fn (Promotion $record): string => (string) $record->getKey())
            ->sortBy(fn (Promotion $record): string => (string) $record->getKey())
            ->values();

        $connection->transaction(function () use ($ordered): void {
            foreach ($ordered as $record) {
                if (! $this->handle($record)) {
                    throw new RuntimeException('Unable to delete promotion in the selected batch.');
                }
            }
        });
    }
}
