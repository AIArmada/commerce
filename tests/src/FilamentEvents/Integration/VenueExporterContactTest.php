<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Events\Features\Venues\Models\Venue;
use AIArmada\FilamentEvents\Actions\Exporter\VenueExporter;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config()->set('events.features.owner.enabled', false);
});

it('resolves venue export contacts from the eager-loaded primary contact projection', function (): void {
    config()->set('events.features.owner.enabled', true);
    config()->set('events.features.owner.include_global', false);
    config()->set('events.features.owner.auto_assign_on_create', true);

    OwnerContext::withOwner(null, function (): void {
        $first = Venue::factory()->create(['name' => 'First Export Venue']);
        $second = Venue::factory()->create(['name' => 'Second Export Venue']);

        $first->addContactMethod(new ContactMethodData(
            type: 'phone',
            value: '+60123456789',
            isPrimary: true,
            sortOrder: 1,
        ));
        $first->addContactMethod(new ContactMethodData(
            type: 'email',
            value: 'first@example.com',
            isPrimary: true,
            sortOrder: 1,
        ));
        $second->addContactMethod(new ContactMethodData(
            type: 'phone',
            value: '+60198765432',
            isPrimary: true,
            sortOrder: 1,
        ));
        $second->addContactMethod(new ContactMethodData(
            type: 'email',
            value: 'second@example.com',
            isPrimary: true,
            sortOrder: 1,
        ));

        $venues = VenueExporter::modifyQuery(
            Venue::query()->whereKey([$first->id, $second->id])->orderBy('name')
        )->get();

        $expected = Venue::query()
            ->whereKey([$first->id, $second->id])
            ->orderBy('name')
            ->get()
            ->mapWithKeys(static fn (Venue $venue): array => [
                $venue->id => ['phone' => $venue->phone, 'email' => $venue->email],
            ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $resolved = $venues->mapWithKeys(static fn (Venue $venue): array => [
            $venue->id => [
                'phone' => VenueExporter::contactValue($venue, 'phone'),
                'email' => VenueExporter::contactValue($venue, 'email'),
            ],
        ]);

        $queries = DB::getQueryLog();

        expect($resolved->all())->toBe($expected->all())
            ->and($queries)->toHaveCount(0);
    });
});
