<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Seating\Exceptions\InsufficientSeatsException;
use AIArmada\Seating\Features\Maps\Actions\ManageSeatMapAttachment;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Seating\Features\Maps\Queries\ResolveSeatMapForHostAction;
use AIArmada\Seating\Features\Reservations\Actions\EnsureSeatHoldAction;
use AIArmada\Seating\Features\Reservations\Models\SeatHold;
use AIArmada\Ticketing\Features\TicketTypes\Actions\AttachTicketTypeSeatSection;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketTypeSeatingOption;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('serializes seat holds against detachment and layout deletion in both directions on PostgreSQL', function (): void {
    if (getenv('EVENTS_POSTGRES_CONCURRENCY') !== 'true') {
        $this->markTestSkipped('Set EVENTS_POSTGRES_CONCURRENCY=true with PostgreSQL DB_* settings.');
    }

    $originalConnection = DB::getDefaultConnection();
    $schema = 'events_test_' . bin2hex(random_bytes(8));
    $connection = [
        'driver' => 'pgsql',
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '5432',
        'database' => getenv('DB_DATABASE') ?: 'commerce_test',
        'username' => getenv('DB_USERNAME') ?: 'postgres',
        'password' => getenv('DB_PASSWORD') ?: '',
        'search_path' => $schema,
    ];

    config([
        'database.connections.events_postgres_first' => $connection,
        'database.connections.events_postgres_second' => $connection,
        'events.owner.enabled' => false,
        'seating.owner.enabled' => false,
        'ticketing.owner.enabled' => false,
        'events.features.free_only.auto_derive_pricing_from_ticket_types' => false,
        'events.sync.build_search_documents' => false,
    ]);

    $first = DB::connection('events_postgres_first');
    $second = DB::connection('events_postgres_second');
    $first->statement("CREATE SCHEMA {$schema}");

    try {
        DB::setDefaultConnection('events_postgres_first');

        $exitCode = Artisan::call('migrate', [
            '--database' => 'events_postgres_first',
            '--path' => [
                dirname(__DIR__, 3) . '/packages/events/database/migrations',
                dirname(__DIR__, 3) . '/packages/seating/database/migrations',
                dirname(__DIR__, 3) . '/packages/ticketing/database/migrations',
            ],
            '--realpath' => true,
            '--force' => true,
        ]);

        expect($exitCode)->toBe(0)
            ->and($first->getDriverName())->toBe('pgsql')
            ->and($first->selectOne('SELECT pg_backend_pid() AS pid')->pid)
            ->not->toBe($second->selectOne('SELECT pg_backend_pid() AS pid')->pid);

        $second->statement("SET lock_timeout = '1s'");

        OwnerContext::withOwner(null, function () use ($first): void {
            $event = Event::factory()->free()->published()->create();
            $map = SeatMap::factory()->create(['seatable_type' => $event->getMorphClass(), 'seatable_id' => $event->id, 'status' => 'active']);
            $section = SeatSection::factory()->create(['seat_map_id' => $map->id]);
            Seat::factory()->available()->create(['seat_section_id' => $section->id]);

            $detach = fn () => app(ManageSeatMapAttachment::class)->detach(Event::query()->findOrFail($event->id), $map->id);
            $reserve = fn () => DB::transaction(function () use ($map): void {
                $snapshot = clone $map;
                $snapshot->setConnection(DB::getDefaultConnection());
                app(ResolveSeatMapForHostAction::class)->lockUnchangedAttachment($snapshot);
                expect(app(EnsureSeatHoldAction::class)->handle($map->id, 1, SeatingMode::Assigned))->toHaveCount(1);
            });

            $first->transaction(function () use ($reserve, $detach): void {
                $reserve();
                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect($detach)->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            });

            expect($detach)->toThrow(ValidationException::class);
            SeatHold::query()->delete();

            $first->transaction(function () use ($reserve, $detach): void {
                $detach();
                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect($reserve)->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            });

            DB::setDefaultConnection('events_postgres_second');
            expect($reserve)->toThrow(ModelNotFoundException::class)
                ->and(SeatHold::query()->count())->toBe(0);

            DB::setDefaultConnection('events_postgres_first');

            $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
            $ticket = createEventTicketType($occurrence, ['price' => 0]);
            $referenceMap = SeatMap::factory()->create(['seatable_type' => $event->getMorphClass(), 'seatable_id' => $event->id]);
            $referenceSection = SeatSection::factory()->create(['seat_map_id' => $referenceMap->id]);
            $attach = fn () => app(AttachTicketTypeSeatSection::class)->handle(
                EventOccurrence::query()->findOrFail($occurrence->id),
                Event::query()->findOrFail($event->id),
                $ticket->id,
                $referenceMap->id,
                $referenceSection->id,
            );
            $deleteSection = fn () => SeatSection::query()->findOrFail($referenceSection->id)->delete();
            $saveOption = fn () => TicketTypeSeatingOption::query()->create([
                'ticket_type_id' => $ticket->id,
                'seat_section_id' => $referenceSection->id,
            ]);

            $first->transaction(function () use ($saveOption, $deleteSection): void {
                $saveOption();
                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect($deleteSection)->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            });

            expect($deleteSection)->toThrow(ValidationException::class);
            TicketTypeSeatingOption::query()->where('ticket_type_id', $ticket->id)->delete();

            $first->transaction(function () use ($attach, $saveOption, $deleteSection): void {
                expect($deleteSection())->toBeTrue();
                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect($attach)->toThrow(QueryException::class, '55P03')
                        ->and($saveOption)->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            });

            DB::setDefaultConnection('events_postgres_second');

            try {
                expect($attach)->toThrow(ModelNotFoundException::class)
                    ->and($saveOption)->toThrow(AuthorizationException::class)
                    ->and(TicketTypeSeatingOption::query()->where('ticket_type_id', $ticket->id)->exists())->toBeFalse();
            } finally {
                DB::setDefaultConnection('events_postgres_first');
            }

            foreach (['seat', 'section'] as $target) {
                $deletionMap = SeatMap::factory()->create(['status' => 'active']);
                $deletionSection = SeatSection::factory()->create(['seat_map_id' => $deletionMap->id]);
                $deletionSeat = Seat::factory()->available()->create(['seat_section_id' => $deletionSection->id]);

                $delete = $target === 'seat'
                    ? fn () => Seat::query()->findOrFail($deletionSeat->id)->delete()
                    : fn () => SeatSection::query()->findOrFail($deletionSection->id)->delete();
                $hold = fn () => app(EnsureSeatHoldAction::class)->handle($deletionMap->id, 1, SeatingMode::Assigned);

                $first->transaction(function () use ($hold, $delete): void {
                    expect($hold())->toHaveCount(1);
                    DB::setDefaultConnection('events_postgres_second');

                    try {
                        expect($delete)->toThrow(QueryException::class, '55P03');
                    } finally {
                        DB::setDefaultConnection('events_postgres_first');
                    }
                });

                expect($delete)->toThrow(ValidationException::class)
                    ->and(SeatHold::query()->where('seat_id', $deletionSeat->id)->count())->toBe(1);

                SeatHold::query()->where('seat_id', $deletionSeat->id)->delete();

                $first->transaction(function () use ($hold, $delete): void {
                    expect($delete())->toBeTrue();
                    DB::setDefaultConnection('events_postgres_second');

                    try {
                        expect($hold)->toThrow(QueryException::class, '55P03');
                    } finally {
                        DB::setDefaultConnection('events_postgres_first');
                    }
                });

                DB::setDefaultConnection('events_postgres_second');
                expect($hold)->toThrow(InsufficientSeatsException::class)
                    ->and(SeatHold::query()->where('seat_id', $deletionSeat->id)->exists())->toBeFalse();
                DB::setDefaultConnection('events_postgres_first');
            }
        });
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('events_postgres_second');
        $first->statement("DROP SCHEMA {$schema} CASCADE");
        DB::purge('events_postgres_first');
    }
});
