<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Policies\SavedSignalReportPolicy;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource;
use AIArmada\Signals\Features\Reporting\Models\SavedSignalReport;
use Illuminate\Support\Facades\Gate;

uses(FilamentSignalsTestCase::class);

it('registers the saved signal report policy', function (): void {
    expect(Gate::getPolicyFor(SavedSignalReport::class))->toBeInstanceOf(SavedSignalReportPolicy::class);
});

it('scopes saved signal reports to the current owner', function (): void {
    /** @var User $ownerA */
    $ownerA = User::query()->create([
        'name' => 'Saved Report Owner A',
        'email' => 'saved-report-owner-a@signals.test',
        'password' => 'secret',
    ]);

    /** @var User $ownerB */
    $ownerB = User::query()->create([
        'name' => 'Saved Report Owner B',
        'email' => 'saved-report-owner-b@signals.test',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    $reportA = SavedSignalReport::query()->create([
        'name' => 'Owner A Report',
        'slug' => 'owner-a-report',
        'report_type' => 'page_views',
    ]);
    $reportA->assignOwner($ownerA)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    $reportB = SavedSignalReport::query()->create([
        'name' => 'Owner B Report',
        'slug' => 'owner-b-report',
        'report_type' => 'live_activity',
    ]);
    $reportB->assignOwner($ownerB)->save();

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerA));

    expect(SavedSignalReportResource::getEloquentQuery()->pluck('id')->all())->toBe([$reportA->id]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($ownerB));

    expect(SavedSignalReportResource::getEloquentQuery()->pluck('id')->all())->toBe([$reportB->id]);
});
