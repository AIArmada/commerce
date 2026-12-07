<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\EventCheckInService;
use AIArmada\Events\Exceptions\EventCapacityExceededException;
use AIArmada\Events\Features\Attendance\Models\EventAttendance;
use AIArmada\Events\Features\Catalog\Actions\GuardEventOccurrenceDeletionAction;
use AIArmada\Events\Features\Catalog\Actions\SyncEventLanguagesAction;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventLanguage;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Registrations\Actions\RegisterForFreeAction;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Venues\Actions\GuardVenueSpaceDeletionAction;
use AIArmada\Events\Features\Venues\Actions\SyncVenueFacilitiesAction;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\Venue;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('serializes sibling session bookings against the last occurrence place on PostgreSQL', function (): void {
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
        'events.owner.enabled' => true,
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
            '--path' => dirname(__DIR__, 3) . '/packages/events/database/migrations',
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
            $occurrence = EventOccurrence::factory()->create([
                'event_id' => $event->id,
                'capacity' => 1,
            ]);
            [$firstSession, $secondSession] = EventSession::factory()->count(2)->create([
                'event_id' => $event->id,
                'event_occurrence_id' => $occurrence->id,
                'capacity' => 1,
            ])->all();

            $register = app(RegisterForFreeAction::class);
            $bookFirst = fn (): array => $register->execute('session', $firstSession->id, [
                ['name' => 'First registrant'],
            ], options: ['defer_pass_issuance' => true]);
            $bookSecond = fn (): array => $register->execute('session', $secondSession->id, [
                ['name' => 'Second registrant'],
            ], options: ['defer_pass_issuance' => true]);

            $first->transaction(function () use ($bookFirst, $bookSecond): void {
                expect($bookFirst())->toHaveCount(1);

                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect($bookSecond)->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            });

            DB::setDefaultConnection('events_postgres_second');

            expect($bookSecond)->toThrow(EventCapacityExceededException::class)
                ->and(EventRegistration::query()->where('event_occurrence_id', $occurrence->id)->count())->toBe(1);
        });
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('events_postgres_second');
        $first->statement("DROP SCHEMA {$schema} CASCADE");
        DB::purge('events_postgres_first');
    }
});

it('serializes language and facility replacements and deletion guards on PostgreSQL', function (): void {
    if (getenv('EVENTS_POSTGRES_CONCURRENCY') !== 'true') {
        $this->markTestSkipped('Set EVENTS_POSTGRES_CONCURRENCY=true with PostgreSQL DB_* settings.');
    }

    $originalConnection = DB::getDefaultConnection();
    $schema = 'events_sync_' . bin2hex(random_bytes(8));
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
        'events.owner.enabled' => true,
        'events.features.free_only.auto_derive_pricing_from_ticket_types' => false,
        'events.sync.build_search_documents' => false,
    ]);

    $first = DB::connection('events_postgres_first');
    $second = DB::connection('events_postgres_second');
    $first->statement("CREATE SCHEMA {$schema}");

    try {
        DB::setDefaultConnection('events_postgres_first');
        expect(Artisan::call('migrate', [
            '--database' => 'events_postgres_first',
            '--path' => dirname(__DIR__, 3) . '/packages/events/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0);
        $second->statement("SET lock_timeout = '1s'");

        OwnerContext::withOwner(null, function () use ($first): void {
            $venue = Venue::factory()->create();
            $event = Event::factory()->free()->published()->create();
            $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
            $session = EventSession::factory()->create(['event_id' => $event->id, 'event_occurrence_id' => $occurrence->id]);
            $facilities = app(SyncVenueFacilitiesAction::class);
            $languages = app(SyncEventLanguagesAction::class);

            $operations = [
                fn (): int => $facilities->handle(Venue::query()->findOrFail($venue->id), []),
                fn (): int => $languages->handle(Event::query()->findOrFail($event->id), []),
                fn (): int => $languages->handle(EventOccurrence::query()->findOrFail($occurrence->id), []),
                fn (): int => $languages->handle(EventSession::query()->findOrFail($session->id), []),
            ];

            foreach ($operations as $operation) {
                $first->transaction(function () use ($operation): void {
                    expect($operation())->toBe(0);
                    DB::setDefaultConnection('events_postgres_second');

                    try {
                        expect($operation)->toThrow(QueryException::class, '55P03');
                    } finally {
                        DB::setDefaultConnection('events_postgres_first');
                    }
                });

                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect($operation())->toBe(0);
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            }

            $sibling = EventOccurrence::factory()->create(['event_id' => $event->id]);
            $guard = app(GuardEventOccurrenceDeletionAction::class);
            $first->transaction(function () use ($guard, $occurrence, $sibling): void {
                $guard->handle(EventOccurrence::query()->findOrFail($sibling->id));
                EventOccurrence::query()->whereKey($sibling->id)->delete();

                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect(fn () => DB::transaction(fn () => $guard->handle(EventOccurrence::query()->findOrFail($occurrence->id))))
                        ->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            });

            DB::setDefaultConnection('events_postgres_second');

            try {
                expect(fn () => DB::transaction(fn () => $guard->handle(EventOccurrence::query()->findOrFail($occurrence->id))))
                    ->toThrow(ValidationException::class);
            } finally {
                DB::setDefaultConnection('events_postgres_first');
            }

            $space = VenueSpace::factory()->create();
            $spaceGuard = app(GuardVenueSpaceDeletionAction::class);
            $attach = fn (): EventLocation => EventLocation::factory()->create([
                'event_id' => $event->id,
                'venue_space_id' => $space->id,
            ]);

            $first->transaction(function () use ($attach, $space, $spaceGuard): void {
                $attach();
                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect(fn () => DB::transaction(fn () => $spaceGuard->handle(VenueSpace::query()->findOrFail($space->id))))
                        ->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            });

            DB::setDefaultConnection('events_postgres_second');

            try {
                expect(fn () => DB::transaction(fn () => $spaceGuard->handle(VenueSpace::query()->findOrFail($space->id))))
                    ->toThrow(ValidationException::class);
            } finally {
                DB::setDefaultConnection('events_postgres_first');
            }

            EventLocation::query()->where('venue_space_id', $space->id)->delete();

            $first->transaction(function () use ($attach, $space, $spaceGuard): void {
                $spaceGuard->handle(VenueSpace::query()->findOrFail($space->id));
                VenueSpace::query()->whereKey($space->id)->delete();

                DB::setDefaultConnection('events_postgres_second');

                try {
                    expect($attach)->toThrow(QueryException::class, '55P03');
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            });

            DB::setDefaultConnection('events_postgres_second');

            try {
                expect($attach)->toThrow(ValidationException::class);
            } finally {
                DB::setDefaultConnection('events_postgres_first');
            }

            expect($languages->handle($event, ['en', 'ms']))->toBe(2)
                ->and($languages->handle($occurrence, ['ar']))->toBe(1)
                ->and(EventLanguage::query()->where('event_id', $event->id)->count())->toBe(3);
        });
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('events_postgres_second');
        $first->statement("DROP SCHEMA {$schema} CASCADE");
        DB::purge('events_postgres_first');
    }
});

it('serializes attendance checkout and cancellation in both orderings on PostgreSQL', function (): void {
    if (getenv('EVENTS_POSTGRES_CONCURRENCY') !== 'true') {
        $this->markTestSkipped('Set EVENTS_POSTGRES_CONCURRENCY=true with PostgreSQL DB_* settings.');
    }

    $originalConnection = DB::getDefaultConnection();
    $schema = 'events_attendance_' . bin2hex(random_bytes(8));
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
        'events.owner.enabled' => true,
        'events.features.free_only.auto_derive_pricing_from_ticket_types' => false,
        'events.sync.build_search_documents' => false,
    ]);

    $first = DB::connection('events_postgres_first');
    $second = DB::connection('events_postgres_second');
    $first->statement("CREATE SCHEMA {$schema}");

    try {
        DB::setDefaultConnection('events_postgres_first');
        expect(Artisan::call('migrate', [
            '--database' => 'events_postgres_first',
            '--path' => dirname(__DIR__, 3) . '/packages/events/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0)
            ->and($first->selectOne('SELECT pg_backend_pid() AS pid')->pid)
            ->not->toBe($second->selectOne('SELECT pg_backend_pid() AS pid')->pid);

        $second->statement("SET lock_timeout = '1s'");

        OwnerContext::withOwner(null, function () use ($first): void {
            $event = Event::factory()->free()->published()->create();
            $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
            $service = app(EventCheckInService::class);

            foreach ([true, false] as $checkoutFirst) {
                $attendance = $service->checkIn([
                    'event_id' => $event->id,
                    'event_occurrence_id' => $occurrence->id,
                    'attendance_type' => 'walk_in',
                ]);

                $checkout = fn () => $service->checkOut($attendance->id);
                $cancel = fn () => $service->cancelCheckIn($attendance->id, 'Concurrent cancellation');

                $first->transaction(function () use ($checkoutFirst, $checkout, $cancel): void {
                    $winner = $checkoutFirst ? $checkout : $cancel;
                    $contender = $checkoutFirst ? $cancel : $checkout;
                    $winner();

                    DB::setDefaultConnection('events_postgres_second');

                    try {
                        expect($contender)->toThrow(QueryException::class, '55P03');
                    } finally {
                        DB::setDefaultConnection('events_postgres_first');
                    }
                });

                DB::setDefaultConnection('events_postgres_second');

                try {
                    if ($checkoutFirst) {
                        $checkout();
                        $cancel();
                    } else {
                        expect($checkout)->toThrow(InvalidArgumentException::class, 'Only an active check-in');
                    }

                    $cancel();

                    $model = EventAttendance::query()->findOrFail($attendance->id);

                    expect($model->cancelled_at)->not->toBeNull()
                        ->and($model->logs()->where('action', 'cancelled_check_in')->count())->toBe(1)
                        ->and($model->logs()->where('action', 'checked_out')->count())->toBe($checkoutFirst ? 1 : 0)
                        ->and($model->logs()->count())->toBe($checkoutFirst ? 3 : 2);
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            }
        });
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('events_postgres_second');
        $first->statement("DROP SCHEMA {$schema} CASCADE");
        DB::purge('events_postgres_first');
    }
});

it('serializes event status locks and cancellation in both orderings on PostgreSQL', function (): void {
    if (getenv('EVENTS_POSTGRES_CONCURRENCY') !== 'true') {
        $this->markTestSkipped('Set EVENTS_POSTGRES_CONCURRENCY=true with PostgreSQL DB_* settings.');
    }

    $originalConnection = DB::getDefaultConnection();
    $schema = 'events_status_' . bin2hex(random_bytes(8));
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
        'events.owner.enabled' => true,
        'events.features.free_only.auto_derive_pricing_from_ticket_types' => false,
        'events.sync.build_search_documents' => false,
    ]);

    $first = DB::connection('events_postgres_first');
    $second = DB::connection('events_postgres_second');
    $first->statement("CREATE SCHEMA {$schema}");

    try {
        DB::setDefaultConnection('events_postgres_first');
        expect(Artisan::call('migrate', [
            '--database' => 'events_postgres_first',
            '--path' => dirname(__DIR__, 3) . '/packages/events/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0)
            ->and($first->selectOne('SELECT pg_backend_pid() AS pid')->pid)
            ->not->toBe($second->selectOne('SELECT pg_backend_pid() AS pid')->pid);

        $second->statement("SET lock_timeout = '1s'");

        OwnerContext::withOwner(null, function () use ($first): void {
            $catalog = app(CatalogApi::class);

            foreach ([true, false] as $allocationFirst) {
                $event = Event::factory()->free()->published()->create();
                $lock = fn (): array => DB::transaction(fn (): array => $catalog->lockEventStatuses(
                    [$event->id], spl_object_id(DB::connection()),
                ));
                $cancel = fn (): int => DB::transaction(fn (): int => Event::query()
                    ->whereKey($event->id)->update(['status' => 'cancelled']));

                $first->transaction(function () use ($allocationFirst, $lock, $cancel, $event): void {
                    if ($allocationFirst) {
                        expect($lock())->toBe([$event->id => 'published']);
                    } else {
                        expect($cancel())->toBe(1);
                    }

                    DB::setDefaultConnection('events_postgres_second');

                    try {
                        expect($allocationFirst ? $cancel : $lock)->toThrow(QueryException::class, '55P03');
                    } finally {
                        DB::setDefaultConnection('events_postgres_first');
                    }
                });

                DB::setDefaultConnection('events_postgres_second');

                try {
                    if ($allocationFirst) {
                        expect($cancel())->toBe(1);
                    }

                    expect($lock())->toBe([$event->id => 'cancelled']);
                } finally {
                    DB::setDefaultConnection('events_postgres_first');
                }
            }
        });
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('events_postgres_second');
        $first->statement("DROP SCHEMA {$schema} CASCADE");
        DB::purge('events_postgres_first');
    }
});
