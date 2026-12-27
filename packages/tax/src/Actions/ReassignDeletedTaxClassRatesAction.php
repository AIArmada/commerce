<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Queries\TaxReferenceLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

final readonly class ReassignDeletedTaxClassRatesAction
{
    public function execute(TaxClass $class): void
    {
        $this->assertOwner($class);

        $locked = TaxReferenceLock::lockClassesForDeletion(
            $class->owner_type,
            $class->owner_id,
            $class->getConnection()->getName(),
        );

        $this->executeMany([$class], $locked);
    }

    /**
     * @param  list<TaxClass>  $classes
     * @param  Collection<int, TaxClass>  $locked
     */
    public function executeMany(array $classes, Collection $locked): void
    {
        if ($classes === []) {
            return;
        }

        $first = $classes[0];

        foreach ($classes as $class) {
            if ($class->owner_type !== $first->owner_type || $class->owner_id !== $first->owner_id) {
                throw new InvalidArgumentException('Tax classes in one reassignment must share an owner scope.');
            }
        }

        $targetIds = array_map(static fn (TaxClass $class): string => (string) $class->getKey(), $classes);
        $targetSlugs = array_values(array_unique(array_map(
            static fn (TaxClass $class): string => (string) ($class->getRawOriginal('slug') ?? $class->slug),
            $classes,
        )));

        $replacement = $locked
            ->reject(static fn (TaxClass $class): bool => in_array((string) $class->getKey(), $targetIds, true))
            ->first();

        if ($first->owner_type === null && $first->owner_id === null) {
            $this->reassignGlobalRates($targetSlugs, $replacement);

            return;
        }

        TaxRate::query()
            ->withoutOwnerScope()
            ->whereIn('tax_class', $targetSlugs)
            ->where('owner_type', $first->owner_type)
            ->where('owner_id', $first->owner_id)
            ->update(['tax_class' => $replacement->slug ?? TaxClass::DEFAULT_SLUG]);
    }

    /**
     * @param  list<string>  $targetSlugs
     */
    private function reassignGlobalRates(array $targetSlugs, ?TaxClass $replacement): void
    {
        if ($targetSlugs === []) {
            return;
        }

        TaxRate::query()
            ->withoutOwnerScope()
            ->whereIn('tax_class', $targetSlugs)
            ->whereNull('owner_type')
            ->whereNull('owner_id')
            ->update(['tax_class' => $replacement->slug ?? TaxClass::DEFAULT_SLUG]);

        $conflictingOwners = TaxClass::query()
            ->withoutOwnerScope()
            ->whereIn('slug', $targetSlugs)
            ->whereNotNull('owner_type')
            ->whereNotNull('owner_id')
            ->get(['owner_type', 'owner_id', 'slug']);

        $ownedRates = TaxRate::query()
            ->withoutOwnerScope()
            ->whereIn('tax_class', $targetSlugs)
            ->whereNotNull('owner_type')
            ->whereNotNull('owner_id');

        foreach ($conflictingOwners as $ownerClass) {
            $ownedRates->whereNot(static function (Builder $query) use ($ownerClass): void {
                $query
                    ->where('owner_type', $ownerClass->owner_type)
                    ->where('owner_id', $ownerClass->owner_id)
                    ->where('tax_class', $ownerClass->slug);
            });
        }

        $ownedRates->update(['tax_class' => TaxClass::DEFAULT_SLUG]);
    }

    private function assertOwner(TaxClass $class): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('tax.owner')->enabled) {
            return;
        }

        $owner = OwnerContext::resolve();

        if ($owner === null) {
            if ($class->owner_type !== null || $class->owner_id !== null) {
                throw new AuthorizationException('Cannot delete owned tax classes without an owner context.');
            }

            return;
        }

        if (! $class->belongsToOwner($owner)) {
            throw new AuthorizationException('Cannot delete tax classes outside the current owner scope.');
        }
    }
}
