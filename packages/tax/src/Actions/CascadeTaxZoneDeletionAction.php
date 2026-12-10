<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Persistence\TaxZoneAreaWriter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

final readonly class CascadeTaxZoneDeletionAction
{
    public function __construct(private TaxZoneAreaWriter $areas) {}

    public function execute(TaxZone $zone): void
    {
        if ($zone->getConnection() !== (new TaxRate)->getConnection() || $zone->getConnection() !== (new TaxExemption)->getConnection()) {
            throw new AuthorizationException('Tax zone deletion must use the tax reference connection.');
        }

        if (! is_string($zone->getKey()) || $zone->getKey() !== $zone->getRawOriginal($zone->getKeyName())) {
            throw new AuthorizationException('Invalid tax zone deletion identity.');
        }

        $query = $zone->newQuery()
            ->withoutOwnerScope()
            ->whereKey($zone->getKey());

        if ($zone->owner_type === null && $zone->owner_id === null) {
            $query->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $query->where('owner_type', $zone->owner_type)->where('owner_id', $zone->owner_id);
        }

        $locked = $query->lockForUpdate()->first();

        if ($locked === null) {
            throw new AuthorizationException('Tax zone is not accessible in the current owner scope.');
        }

        $zone = $locked;
        $config = OwnerScopeConfigFactory::forModelClass($zone::class);

        if ($config->enabled) {
            $owner = OwnerContext::resolveConfigured($config);

            if ($owner === null) {
                if ($zone->owner_type !== null || $zone->owner_id !== null || ! OwnerContext::isExplicitGlobal()) {
                    throw new AuthorizationException('Cannot delete tax zones without a matching or explicit global owner context.');
                }
            } elseif (! $zone->belongsToOwner($owner)) {
                throw new AuthorizationException('Cannot delete tax zones outside the current owner scope.');
            }
        }

        if (TaxExemption::query()->withoutOwnerScope()->where('tax_zone_id', $zone->getKey())->exists()) {
            throw ValidationException::withMessages([
                'zone' => 'A tax zone with linked exemptions cannot be deleted. Deactivate the zone instead.',
            ]);
        }

        if ($config->enabled) {
            if ($zone->owner_type === null && $zone->owner_id === null) {
                $hasOwnedRates = TaxRate::query()
                    ->withoutOwnerScope()
                    ->where('zone_id', $zone->id)
                    ->where(static fn (Builder $query): Builder => $query
                        ->whereNotNull('owner_type')
                        ->orWhereNotNull('owner_id'))
                    ->exists();

                if ($hasOwnedRates) {
                    throw new AuthorizationException('Cannot delete a global tax zone while owned rates exist.');
                }

                TaxRate::query()
                    ->withoutOwnerScope()
                    ->where('zone_id', $zone->id)
                    ->whereNull('owner_type')
                    ->whereNull('owner_id')
                    ->delete();

                $this->areas->detachAll($zone);
                $this->deleteZoneRow($zone);

                return;
            }

            $hasForeignRates = TaxRate::query()
                ->withoutOwnerScope()
                ->where('zone_id', $zone->id)
                ->where(static fn (Builder $query): Builder => $query
                    ->whereNull('owner_type')
                    ->orWhereNull('owner_id')
                    ->orWhere('owner_type', '!=', $zone->owner_type)
                    ->orWhere('owner_id', '!=', $zone->owner_id))
                ->exists();

            if ($hasForeignRates) {
                throw new AuthorizationException('Cannot delete an owned tax zone while rates outside its owner scope exist.');
            }

            TaxRate::query()
                ->withoutOwnerScope()
                ->where('zone_id', $zone->id)
                ->where('owner_type', $zone->owner_type)
                ->where('owner_id', $zone->owner_id)
                ->delete();

            $this->areas->detachAll($zone);
            $this->deleteZoneRow($zone);

            return;
        }

        $zone->rates()->delete();
        $this->areas->detachAll($zone);
        $this->deleteZoneRow($zone);
    }

    private function deleteZoneRow(TaxZone $zone): void
    {
        if ($zone->owner_type === null && $zone->owner_id === null) {
            $deleted = $zone->getConnection()->table('tax_zones')
                ->where('id', $zone->getKey())
                ->whereNull('owner_type')
                ->whereNull('owner_id')
                ->delete();
        } else {
            $deleted = $zone->getConnection()->table('tax_zones')
                ->where('id', $zone->getKey())
                ->where('owner_type', $zone->owner_type)
                ->where('owner_id', $zone->owner_id)
                ->delete();
        }

        if ($deleted !== 1) {
            throw new AuthorizationException('Tax zone is not accessible in the current owner scope.');
        }
    }
}
