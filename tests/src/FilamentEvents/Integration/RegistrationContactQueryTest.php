<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Customers\Models\Customer;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationParticipant;
use AIArmada\FilamentEvents\Resources\EventRegistrationResource;
use Carbon\CarbonImmutable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

it('batches registration customer contacts and preserves contact priority and participant fallback', function (): void {
    OwnerContext::withOwner(User::factory()->create(), function (): void {
        $event = Event::factory()->create();
        $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
        $first = Customer::factory()->create();
        $second = Customer::factory()->create();
        $first->addContactMethod(new ContactMethodData(
            type: 'email',
            purpose: 'billing',
            value: 'expired@example.com',
            isPrimary: true,
            sortOrder: 1,
            validUntil: CarbonImmutable::now()->subDay(),
        ));
        $first->addContactMethod(new ContactMethodData(
            type: 'email',
            value: 'secondary@example.com',
            isPrimary: false,
            sortOrder: 1,
        ));
        $first->addContactMethod(new ContactMethodData(
            type: 'email',
            value: 'primary@example.com',
            isPrimary: true,
            sortOrder: 2,
        ));
        $first->addContactMethod(ContactMethodData::phone('+60123456789'));
        $second->addContactMethod(ContactMethodData::email('second@example.com'));

        $registrationIds = collect([$first, $second])->mapWithKeys(function (Customer $customer) use ($event, $occurrence): array {
            $registration = EventRegistration::factory()->create([
                'event_id' => $event->id,
                'event_occurrence_id' => $occurrence->id,
                'registrant_type' => $customer->getMorphClass(),
                'registrant_id' => $customer->id,
            ]);

            return [$customer->id => $registration->id];
        });

        $participant = EventRegistrationParticipant::factory()->create([
            'event_registration_id' => $registrationIds->get($second->id),
            'is_primary' => true,
        ]);
        $participant->addContactMethod(ContactMethodData::phone('+60198765432'));

        $livewire = Mockery::mock(HasTable::class);
        $livewire->shouldReceive('getTableRecordKey')->andReturnUsing(
            fn (EventRegistration $registration): string => $registration->id,
        );
        $table = EventRegistrationResource::table(Table::make($livewire));
        $email = $table->getColumn('registrant.email');
        $phone = $table->getColumn('registrant.phone');
        $contactTable = new ContactMethod()->getTable();

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $registrations = EventRegistrationResource::getEloquentQuery()
                ->whereKey($registrationIds->values()->all())
                ->get()
                ->keyBy('registrant_id');

            $contacts = $registrations->map(fn (EventRegistration $registration): array => [
                $email->record($registration)->getState(),
                $phone->record($registration)->getState(),
            ]);

            $contactQueries = collect(DB::getQueryLog())->filter(
                fn (array $query): bool => str_contains($query['query'], $contactTable),
            );

            expect($contacts->get($first->id))->toBe(['primary@example.com', '+60123456789'])
                ->and($contacts->get($second->id))->toBe(['second@example.com', '+60198765432'])
                ->and($contactQueries)->toHaveCount(2);
        } finally {
            DB::disableQueryLog();
        }
    });
});
