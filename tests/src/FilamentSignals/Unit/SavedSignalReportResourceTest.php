<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\FilamentSignalsTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Policies\SavedSignalReportPolicy;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Resources\SavedSignalReportResource;
use AIArmada\FilamentSignals\Platform\SignalFormOptionLists;
use AIArmada\Signals\Features\Ingestion\Api\EventCatalog;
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
        'report_type' => 'page_view',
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

it('discovers event choices from the canonical catalog', function (): void {
    $definitions = app(EventCatalog::class)->definitions();
    $definitions['custom.host.instrumented'] = ['producer' => 'host', 'sources' => ['trusted'], 'properties' => []];
    config()->set('signals.ingestion.event_definitions', $definitions);

    $names = array_keys($definitions);
    sort($names, SORT_STRING);

    expect(SignalFormOptionLists::eventNames())->toBe($names)
        ->toContain('cart.snapshot.synced', 'checkout.completed', 'affiliate.conversion.recorded', 'custom.performance.metric', 'custom.mobile.screen', 'custom.host.instrumented');
});
