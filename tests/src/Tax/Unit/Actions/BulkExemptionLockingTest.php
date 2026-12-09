<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Tax\Actions\Exemption\ApproveExemptionAction;
use AIArmada\Tax\Actions\Exemption\RejectExemptionAction;
use AIArmada\Tax\Models\TaxExemption;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

it('locks a bulk approval set once without per-record relocking', function (): void {
    $subject = User::factory()->create();
    $exemptions = TaxExemption::factory()->forCustomer((string) $subject->getKey(), $subject->getMorphClass())->pending()->count(3)->create();

    DB::flushQueryLog();
    DB::enableQueryLog();

    app(ApproveExemptionAction::class)->executeMany($exemptions->modelKeys());

    $selects = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query)), 'select') && str_contains($query, 'tax_exemptions'));

    DB::disableQueryLog();

    expect($selects)->toHaveCount(1)
        ->and(TaxExemption::query()->whereKey($exemptions->modelKeys())->where('status', 'approved')->count())->toBe(3);
});

it('locks a bulk rejection set once without per-record relocking', function (): void {
    $subject = User::factory()->create();
    $exemptions = TaxExemption::factory()->forCustomer((string) $subject->getKey(), $subject->getMorphClass())->pending()->count(3)->create();

    DB::flushQueryLog();
    DB::enableQueryLog();

    app(RejectExemptionAction::class)->executeMany($exemptions->modelKeys(), 'Bulk rejected');

    $selects = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query)), 'select') && str_contains($query, 'tax_exemptions'));

    DB::disableQueryLog();

    expect($selects)->toHaveCount(1)
        ->and(TaxExemption::query()->whereKey($exemptions->modelKeys())->where('status', 'rejected')->count())->toBe(3);
});

it('rolls back bulk approval when any requested exemption is not pending or under review', function (): void {
    $subject = User::factory()->create();
    $pending = TaxExemption::factory()->forCustomer((string) $subject->getKey(), $subject->getMorphClass())->pending()->create();
    $rejected = TaxExemption::factory()->forCustomer((string) $subject->getKey(), $subject->getMorphClass())->rejected()->create();

    expect(fn () => app(ApproveExemptionAction::class)->executeMany([$pending->getKey(), $rejected->getKey()]))
        ->toThrow(AuthorizationException::class);

    expect($pending->fresh()->isPending())->toBeTrue()
        ->and($rejected->fresh()->isRejected())->toBeTrue();
});

it('does not expose an unlocked tax exemption state transition', function (): void {
    expect((new ReflectionMethod(ApproveExemptionAction::class, 'executeLocked'))->isPrivate())->toBeTrue()
        ->and((new ReflectionMethod(RejectExemptionAction::class, 'executeLocked'))->isPrivate())->toBeTrue();
});
