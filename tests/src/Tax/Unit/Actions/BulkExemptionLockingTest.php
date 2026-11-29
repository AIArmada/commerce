<?php

declare(strict_types=1);

use AIArmada\Tax\Actions\Exemption\ApproveExemptionsAction;
use AIArmada\Tax\Actions\Exemption\RejectExemptionsAction;
use AIArmada\Tax\Models\TaxExemption;
use Illuminate\Support\Facades\DB;

it('locks a bulk approval set once without per-record relocking', function (): void {
    $exemptions = TaxExemption::factory()->pending()->count(3)->create();

    DB::flushQueryLog();
    DB::enableQueryLog();

    app(ApproveExemptionsAction::class)->execute($exemptions->modelKeys());

    $selects = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query)), 'select') && str_contains($query, 'tax_exemptions'));

    DB::disableQueryLog();

    expect($selects)->toHaveCount(1)
        ->and(TaxExemption::query()->whereKey($exemptions->modelKeys())->where('status', 'approved')->count())->toBe(3);
});

it('locks a bulk rejection set once without per-record relocking', function (): void {
    $exemptions = TaxExemption::factory()->pending()->count(3)->create();

    DB::flushQueryLog();
    DB::enableQueryLog();

    app(RejectExemptionsAction::class)->execute($exemptions->modelKeys(), 'Bulk rejected');

    $selects = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query)), 'select') && str_contains($query, 'tax_exemptions'));

    DB::disableQueryLog();

    expect($selects)->toHaveCount(1)
        ->and(TaxExemption::query()->whereKey($exemptions->modelKeys())->where('status', 'rejected')->count())->toBe(3);
});

it('rolls back bulk approval when any requested exemption is not pending or under review', function (): void {
    $pending = TaxExemption::factory()->pending()->create();
    $rejected = TaxExemption::factory()->rejected()->create();

    expect(fn () => app(ApproveExemptionsAction::class)->execute([$pending->getKey(), $rejected->getKey()]))
        ->toThrow(\Illuminate\Auth\Access\AuthorizationException::class);

    expect($pending->fresh()->isPending())->toBeTrue()
        ->and($rejected->fresh()->isRejected())->toBeTrue();
});

it('does not expose an unlocked tax exemption state transition', function (): void {
    expect((new ReflectionMethod(\AIArmada\Tax\Actions\Exemption\ApproveExemptionAction::class, 'executeLocked'))->isPrivate())->toBeTrue()
        ->and((new ReflectionMethod(\AIArmada\Tax\Actions\Exemption\RejectExemptionAction::class, 'executeLocked'))->isPrivate())->toBeTrue();
});
