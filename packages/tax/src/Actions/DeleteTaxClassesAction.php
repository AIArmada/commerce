<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\Queries\TaxReferenceLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class DeleteTaxClassesAction
{
    /**
     * @param  list<int|string>  $ids
     */
    public function execute(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        DB::transaction(function () use ($ids): void {
            $owner = TaxOwnerScope::resolve([]);
            $classes = TaxReferenceLock::lockAllClassesForDeletion(
                $owner?->getMorphClass(),
                $owner === null ? null : (string) $owner->getKey(),
            )->keyBy(static fn (TaxClass $class): string => (string) $class->getKey());

            $targets = [];

            foreach (array_values(array_unique(array_map('strval', $ids))) as $id) {
                $target = $classes->get($id);

                if (! $target instanceof TaxClass) {
                    throw new AuthorizationException('Tax record is not accessible in the current owner scope.');
                }

                $targets[] = $target;
            }

            foreach ($targets as $record) {
                if ($record->delete() !== true) {
                    throw new RuntimeException('Tax class deletion was cancelled.');
                }
            }
        });
    }
}
