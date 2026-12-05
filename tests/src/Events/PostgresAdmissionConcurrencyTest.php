<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Seating\Features\Maps\Actions\ManageSeatMapAttachment;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Seating\Features\Maps\Queries\ResolveSeatMapForHostAction;
use AIArmada\Seating\Features\Reservations\Actions\EnsureSeatHoldAction;
use AIArmada\Seating\Features\Reservations\Models\SeatHold;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('serializes seat holds and detachment in both directions on PostgreSQL', function (): void {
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
        });
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('events_postgres_second');
        $first->statement("DROP SCHEMA {$schema} CASCADE");
        DB::purge('events_postgres_first');
    }
});
