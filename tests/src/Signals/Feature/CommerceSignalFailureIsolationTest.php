<?php

declare(strict_types=1);

use AIArmada\Affiliates\Data\AffiliateConversionData;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Events\AffiliateConversionRecorded;
use AIArmada\Affiliates\Features\Attribution\FeatureServiceProvider;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;
use AIArmada\Commerce\Tests\Support\PostgresTestDatabase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\Orders\Events\OrderPaymentRecorded;
use AIArmada\Orders\Models\Order;
use AIArmada\Signals\Exceptions\CommerceSignalRecordingFailed;
use AIArmada\Signals\Exceptions\CommerceSignalTransactionControlFailed;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;
use AIArmada\Signals\Features\Alerts\Queries\AlertEvaluator;
use AIArmada\Signals\Features\Ingestion\Actions\CommerceSignalsRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

uses(SignalsTestCase::class, FreshPostgresSchema::class);

beforeEach(function (): void {
    config(['affiliates.accounting.single_payer_reference' => 'test-payer']);
    (new FeatureServiceProvider(app()))->register();
    (new AIArmada\Affiliates\Features\Identity\FeatureServiceProvider(app()))->register();
    (new AIArmada\Affiliates\Features\Conversions\FeatureServiceProvider(app()))->register();

    Schema::dropIfExists('affiliate_conversions');
    Schema::dropIfExists('affiliate_attributions');
    Schema::dropIfExists('affiliates');

    Schema::create('affiliates', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('code')->unique();
        $table->string('handle', 40)->unique();
        $table->string('name');
        $table->string('status')->default(Active::class);
        $table->string('commission_type')->default(CommissionType::Percentage->value);
        $table->unsignedInteger('commission_rate')->default(1000);
        $table->string('currency', 3)->default('MYR');
        $table->string('default_voucher_code')->nullable();
        $table->jsonb('metadata')->nullable();
        $table->nullableUuidMorphs('owner');
        $table->timestamps();
    });

    Schema::create('affiliate_attributions', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->foreignUuid('affiliate_id');
        $table->string('affiliate_code');
        $table->string('subject_key')->nullable();
        $table->string('subject_instance')->nullable();
        $table->string('cart_identifier')->nullable()->index();
        $table->string('cart_instance')->default('default');
        $table->string('cookie_value')->nullable()->index();
        $table->string('voucher_code')->nullable();
        $table->string('source')->nullable();
        $table->string('medium')->nullable();
        $table->string('campaign')->nullable();
        $table->string('term')->nullable();
        $table->string('content')->nullable();
        $table->text('landing_url')->nullable();
        $table->text('referrer_url')->nullable();
        $table->foreignUuid('user_id')->nullable();
        $table->nullableUuidMorphs('owner');
        $table->jsonb('metadata')->nullable();
        $table->timestamp('last_seen_at')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamps();
    });

    Schema::create('affiliate_conversions', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('payer_reference');
        $table->foreignUuid('affiliate_id');
        $table->foreignUuid('affiliate_attribution_id')->nullable();
        $table->string('affiliate_code');
        $table->string('subject_key')->nullable();
        $table->string('subject_instance')->nullable();
        $table->string('voucher_code')->nullable();
        $table->string('external_reference')->nullable();
        $table->string('conversion_type')->nullable();
        $table->unsignedBigInteger('subtotal_minor')->default(0);
        $table->unsignedBigInteger('value_minor')->default(0);
        $table->unsignedBigInteger('commission_minor')->default(0);
        $table->string('commission_currency', 3)->default('MYR');
        $table->string('status')->default(ApprovedConversion::class);
        $table->string('channel')->nullable();
        $table->nullableUuidMorphs('owner');
        $table->jsonb('metadata')->nullable();
        $table->timestamp('occurred_at')->nullable();
        $table->timestamp('approved_at')->nullable();
        $table->timestamp('rejected_at')->nullable();
        $table->timestamp('reversed_at')->nullable();
        $table->timestamp('paid_at')->nullable();
        $table->timestamps();
    });

    app()->instance(ExceptionHandler::class, new class implements ExceptionHandler
    {
        /** @var list<Throwable> */
        public array $reported = [];

        public function report(Throwable $e)
        {
            $this->reported[] = $e;
        }

        public function shouldReport(Throwable $e)
        {
            return true;
        }

        public function render($request, Throwable $e)
        {
            throw $e;
        }

        public function renderForConsole($output, Throwable $e)
        {
            throw $e;
        }
    });
});

function malformedConversionData(): AffiliateConversionData
{
    return new AffiliateConversionData(id: '', affiliateId: '', affiliateCode: '');
}

function reportedFailures(): array
{
    return app(ExceptionHandler::class)->reported;
}

it('reports a malformed automatic recording, restores owner context, and continues dispatch', function (): void {
    $before = OwnerContext::resolve();
    $ran = false;

    Event::listen(AffiliateConversionRecorded::class, function () use (&$ran): void {
        $ran = true;
    });

    Event::dispatch(new AffiliateConversionRecorded(malformedConversionData()));

    $failures = reportedFailures();

    expect($failures)->toHaveCount(1)
        ->and($failures[0])->toBeInstanceOf(CommerceSignalRecordingFailed::class)
        ->and($failures[0]->context())->toMatchArray([
            'source_event_class' => AffiliateConversionRecorded::class,
            'recorder_method' => 'recordAffiliateConversionRecorded',
            'phase' => 'recording',
        ])
        ->and($failures[0]->getPrevious())->toBeInstanceOf(InvalidArgumentException::class)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0)
        ->and($ran)->toBeTrue()
        ->and(OwnerContext::resolve()?->getKey())->toBe($before?->getKey())
        ->and(OwnerContext::hasOverride())->toBeFalse();
});

it('keeps direct recorder calls strict on the same invalid source', function (): void {
    expect(fn (): ?array => app(CommerceSignalsRecorder::class)->recordAffiliateConversionRecorded(malformedConversionData()))
        ->toThrow(InvalidArgumentException::class);
});

it('records a later valid event after a failure', function (): void {
    $owner = User::query()->firstOrFail();

    TrackedProperty::query()->create([
        'name' => 'Isolation Property',
        'slug' => 'isolation-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    $affiliate = Affiliate::query()->create([
        'code' => 'ISOLATION-ALI',
        'name' => 'Isolation Ali',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $affiliate->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    $conversion = AffiliateConversion::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'subject_key' => 'event:isolation',
        'subject_instance' => 'share-link',
        'value_minor' => 28000,
        'status' => ApprovedConversion::class,
        'occurred_at' => now(),
    ]);
    $conversion->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    Event::dispatch(new AffiliateConversionRecorded(malformedConversionData()));
    Event::dispatch(new AffiliateConversionRecorded($conversion->toData()));

    app(ProcessSignalInbox::class)->run();

    expect(SignalEvent::query()->withoutOwnerScope()->sole()->event_name)->toBe('affiliate.conversion.recorded')
        ->and(reportedFailures())->toHaveCount(1);
});

it('rolls back only the recording attempt inside an outer transaction', function (): void {
    $owner = User::query()->firstOrFail();

    TrackedProperty::query()->create([
        'name' => 'Outer Txn Property',
        'slug' => 'outer-txn-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    $affiliate = Affiliate::query()->create([
        'code' => 'TXN-ALI',
        'name' => 'Txn Ali',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $affiliate->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    $conversion = AffiliateConversion::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'value_minor' => 12000,
        'status' => ApprovedConversion::class,
        'occurred_at' => now(),
    ]);
    $conversion->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    DB::transaction(function () use ($conversion): void {
        Event::dispatch(new AffiliateConversionRecorded(malformedConversionData()));
        Event::dispatch(new AffiliateConversionRecorded($conversion->toData()));
    });

    app(ProcessSignalInbox::class)->run();

    expect(SignalEvent::query()->withoutOwnerScope()->sole()->event_name)->toBe('affiliate.conversion.recorded')
        ->and(reportedFailures())->toHaveCount(1);
});

it('keeps the persisted event when immediate alert evaluation fails', function (): void {
    enableThrowingSyncAlertEvaluation();

    $property = TrackedProperty::query()->create([
        'name' => 'Alert Property',
        'slug' => 'alert-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    createFailingAlertRule($property);

    $event = ingestConversionForAlerts('ALERT-ALI');

    $failures = reportedFailures();

    expect($event)->toBeInstanceOf(SignalEvent::class)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(1)
        ->and($failures)->toHaveCount(1)
        ->and($failures[0])->toBeInstanceOf(CommerceSignalRecordingFailed::class)
        ->and($failures[0]->context())->toMatchArray([
            'phase' => 'alert_evaluation',
            'signal_event_id' => $event->getKey(),
        ]);
});

it('keeps the persisted event and later commit callbacks when deferred alert evaluation fails', function (): void {
    enableThrowingSyncAlertEvaluation();

    $property = TrackedProperty::query()->create([
        'name' => 'Deferred Alert Property',
        'slug' => 'deferred-alert-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    createFailingAlertRule($property);

    $afterCommitRan = false;

    DB::transaction(function () use (&$afterCommitRan): void {
        ingestConversionForAlerts('DEFERRED-ALI');

        DB::afterCommit(function () use (&$afterCommitRan): void {
            $afterCommitRan = true;
        });
    });

    $failures = reportedFailures();

    expect($afterCommitRan)->toBeTrue()
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(1)
        ->and($failures)->toHaveCount(1)
        ->and($failures[0]->context())->toMatchArray(['phase' => 'alert_evaluation']);
});

function enableThrowingSyncAlertEvaluation(): void
{
    config()->set('signals.features.alerts.evaluate_on_ingest.enabled', true);
    config()->set('signals.features.alerts.evaluate_on_ingest.queue', false);

    app()->instance(AlertEvaluator::class, new class implements AlertEvaluator
    {
        public function evaluate(SignalAlertRule $rule, ?string $revenueCurrency = null): array
        {
            throw new RuntimeException('alert evaluator boom');
        }
    });
}

function createFailingAlertRule(TrackedProperty $property): void
{
    SignalAlertRule::query()->create([
        'tracked_property_id' => $property->id,
        'name' => 'Failing Rule',
        'slug' => 'failing-rule-' . uniqid(),
        'metric_key' => 'events.total',
        'operator' => '>=',
        'threshold' => 1,
        'timeframe_minutes' => 60,
        'cooldown_minutes' => 0,
        'severity' => 'warning',
        'is_active' => true,
    ]);
}

it('reports mapping-phase failures without touching the recorder', function (): void {
    $laterRan = false;

    Event::listen(OrderPaymentRecorded::class, function () use (&$laterRan): void {
        $laterRan = true;
    });

    Event::dispatch(new OrderPaymentRecorded(new Order, '', 'stripe', 100, now()->toIso8601String()));

    $failures = reportedFailures();

    expect($laterRan)->toBeTrue()
        ->and($failures)->toHaveCount(1)
        ->and($failures[0])->toBeInstanceOf(CommerceSignalRecordingFailed::class)
        ->and($failures[0]->context())->toMatchArray([
            'source_event_class' => OrderPaymentRecorded::class,
            'recorder_method' => 'recordOrderPaid',
            'phase' => 'mapping',
            'integration' => 'orders',
        ])
        ->and($failures[0]->getPrevious())->toBeInstanceOf(InvalidArgumentException::class)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);
});

it('dispatches normally when the exception reporter itself throws', function (): void {
    app()->instance(ExceptionHandler::class, new class implements ExceptionHandler
    {
        public function report(Throwable $e)
        {
            throw new RuntimeException('reporter boom');
        }

        public function shouldReport(Throwable $e)
        {
            return true;
        }

        public function render($request, Throwable $e)
        {
            throw $e;
        }

        public function renderForConsole($output, Throwable $e)
        {
            throw $e;
        }
    });

    $laterRan = false;

    Event::listen(AffiliateConversionRecorded::class, function () use (&$laterRan): void {
        $laterRan = true;
    });

    Event::dispatch(new AffiliateConversionRecorded(malformedConversionData()));

    expect($laterRan)->toBeTrue()
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);
});

it('preserves host writes in an outer transaction around a recording failure', function (): void {
    DB::transaction(function (): void {
        Affiliate::query()->create([
            'code' => 'HOST-WRITE-ALI',
            'name' => 'Host Write Ali',
            'status' => Active::class,
            'commission_type' => CommissionType::Percentage->value,
            'commission_rate' => 1000,
            'currency' => 'MYR',
        ]);

        Event::dispatch(new AffiliateConversionRecorded(malformedConversionData()));
    });

    expect(Affiliate::query()->where('code', 'HOST-WRITE-ALI')->exists())->toBeTrue()
        ->and(reportedFailures())->toHaveCount(1)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);
});

it('rolls recording writes back with an outer transaction rollback', function (): void {
    $owner = User::query()->firstOrFail();

    TrackedProperty::query()->create([
        'name' => 'Rollback Property',
        'slug' => 'rollback-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    $affiliate = Affiliate::query()->create([
        'code' => 'ROLLBACK-ALI',
        'name' => 'Rollback Ali',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $affiliate->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    $conversion = AffiliateConversion::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'value_minor' => 9000,
        'status' => ApprovedConversion::class,
        'occurred_at' => now(),
    ]);
    $conversion->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    try {
        DB::transaction(function () use ($conversion): void {
            Event::dispatch(new AffiliateConversionRecorded($conversion->toData()));

            expect(SignalInbox::query()->withoutOwnerScope()->count())->toBe(1)
                ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);

            throw new RuntimeException('host rollback probe');
        });

        $this->fail('The outer transaction should have rolled back.');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('host rollback probe');
    }

    expect(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);
});

it('keeps the active owner override intact across a recording failure', function (): void {
    $ownerB = User::query()->create([
        'name' => 'Override Owner B',
        'email' => 'override-owner-b@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($ownerB, function (): void {
        Event::dispatch(new AffiliateConversionRecorded(malformedConversionData()));

        expect(OwnerContext::resolve()?->getKey())->toBe(User::query()->where('email', 'override-owner-b@example.com')->firstOrFail()->getKey())
            ->and(OwnerContext::hasOverride())->toBeTrue();
    });

    expect(OwnerContext::hasOverride())->toBeFalse();
});

it('rolls back recording-side writes and restores context when enrichment fails mid-attempt', function (): void {
    $ownerA = User::query()->firstOrFail();
    $ownerB = User::query()->create([
        'name' => 'Enrichment Owner B',
        'email' => 'enrichment-owner-b@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($ownerB, static function (): void {
        TrackedProperty::query()->create([
            'name' => 'Enrichment Property B',
            'slug' => 'enrichment-property-b',
            'type' => 'website',
            'currency' => 'MYR',
            'timezone' => 'UTC',
            'is_active' => true,
        ]);
    });

    $order = new Order;
    $order->forceFill([
        'grand_total' => 5000,
        'paid_at' => now(),
        'owner_type' => $ownerB->getMorphClass(),
        'owner_id' => $ownerB->getKey(),
    ]);

    $probe = new class
    {
        public ?Model $seenOwner = null;

        public function handle(object $source, TrackedProperty $property, array $properties): array
        {
            $this->seenOwner = OwnerContext::resolve();

            User::query()->create([
                'name' => 'Recording Marker',
                'email' => 'recording-marker@example.com',
                'password' => 'secret',
            ]);

            throw new RuntimeException('enricher boom');
        }
    };

    app()->instance('growth.signal_event_property_enricher', $probe);

    $entryLevel = DB::transactionLevel();
    $laterRan = false;

    Event::listen(OrderPaymentRecorded::class, function () use (&$laterRan): void {
        $laterRan = true;
    });

    DB::transaction(function () use ($order): void {
        User::query()->create([
            'name' => 'Host Writer',
            'email' => 'host-writer@example.com',
            'password' => 'secret',
        ]);

        Event::dispatch(new OrderPaymentRecorded($order, 'txn-marker-1', 'stripe', 5000, now()->toIso8601String()));
    });

    $failures = reportedFailures();

    expect(User::query()->where('email', 'host-writer@example.com')->exists())->toBeTrue()
        ->and(User::query()->where('email', 'recording-marker@example.com')->exists())->toBeFalse()
        ->and($probe->seenOwner?->getKey())->toBe($ownerB->getKey())
        ->and(OwnerContext::resolve()?->getKey())->toBe($ownerA->getKey())
        ->and(DB::transactionLevel())->toBe($entryLevel)
        ->and($laterRan)->toBeTrue()
        ->and($failures)->toHaveCount(1)
        ->and($failures[0]->context())->toMatchArray(['phase' => 'recording'])
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);
});

it('refuses to swallow a failure after the connection is replaced mid-attempt', function (): void {
    $owner = User::query()->firstOrFail();

    $property = TrackedProperty::query()->create([
        'name' => 'Disconnect Property',
        'slug' => 'disconnect-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    app(ConsentTokenResolver::class)->resolve($property->id, []);

    $order = new Order;
    $order->forceFill([
        'grand_total' => 5000,
        'paid_at' => now(),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);

    $probe = new class
    {
        public bool $disconnected = false;

        public function handle(object $source, TrackedProperty $property, array $properties): array
        {
            DB::disconnect();
            $this->disconnected = true;

            return $properties;
        }
    };

    app()->instance('growth.signal_event_property_enricher', $probe);

    try {
        DB::transaction(function () use ($order): void {
            Event::dispatch(new OrderPaymentRecorded($order, 'txn-disc-1', 'stripe', 5000, now()->toIso8601String()));
        });

        $this->fail('The listener should have refused to swallow the failure.');
    } catch (CommerceSignalRecordingFailed $e) {
        expect($e->context())->toMatchArray([
            'source_event_class' => OrderPaymentRecorded::class,
            'recorder_method' => 'recordOrderPaid',
            'phase' => 'recording',
        ])->and($e->context())->toHaveKeys([
            'entry_transaction_level',
            'exit_transaction_level',
            'entry_server_transaction',
            'exit_server_transaction',
            'entry_connection_id',
            'exit_connection_id',
        ])->and($e->getPrevious())->toBeInstanceOf(RuntimeException::class)
            ->and($e->getPrevious()?->getMessage())->toBe('Database transaction state changed during automatic signal recording.');
    }

    expect($probe->disconnected)->toBeTrue()
        ->and(reportedFailures())->toHaveCount(0);
});

function ingestConversionForAlerts(string $code): ?SignalEvent
{
    $owner = User::query()->firstOrFail();

    $affiliate = Affiliate::query()->create([
        'code' => $code,
        'name' => 'Alert Affiliate',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage->value,
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $affiliate->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    $conversion = AffiliateConversion::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'value_minor' => 12000,
        'status' => ApprovedConversion::class,
        'occurred_at' => now(),
    ]);
    $conversion->forceFill([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ])->save();

    $receipt = app(CommerceSignalsRecorder::class)->recordAffiliateConversionRecorded(
        $conversion->toData()
    );

    app(ProcessSignalInbox::class)->run();

    if ($receipt === null || $receipt['receipt_id'] === null) {
        return null;
    }

    $row = SignalInbox::query()->withoutOwnerScope()->find($receipt['receipt_id']);

    return $row !== null && $row->event_id !== null
        ? SignalEvent::query()->withoutOwnerScope()->find($row->event_id)
        : null;
}

function isolationConcurrencyFailure(): QueryException
{
    $pdo = new PDOException('could not serialize access due to concurrent update');

    // Real PDO drivers carry string SQLSTATE codes internally.
    (new ReflectionProperty(PDOException::class, 'code'))->setValue($pdo, '40001');

    return new QueryException('pgsql', 'update "probe" set "name" = ?', ['probe'], $pdo);
}

function rollbackTestingTransactionToZero(): User
{
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    Schema::dropIfExists('users');
    Schema::create('users', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->timestamps();
    });

    $owner = User::query()->create([
        'name' => 'Level Zero Owner',
        'email' => 'level-zero-owner@example.com',
        'password' => 'secret',
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    return $owner;
}

function isolationOrder(Model $owner): Order
{
    $order = new Order;
    $order->forceFill([
        'grand_total' => 5000,
        'paid_at' => now(),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);

    return $order;
}

it('propagates marked transaction-control failures unreported inside an outer transaction', function (): void {
    $owner = User::query()->firstOrFail();

    TrackedProperty::query()->create([
        'name' => 'Marker Property',
        'slug' => 'marker-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    $marker = CommerceSignalTransactionControlFailed::fromControlFailure(new RuntimeException('savepoint boom'));

    $probe = new class($marker)
    {
        public function __construct(private readonly CommerceSignalTransactionControlFailed $marker) {}

        public function handle(object $source, TrackedProperty $property, array $properties): array
        {
            throw $this->marker;
        }
    };

    app()->instance('growth.signal_event_property_enricher', $probe);

    $entryLevel = DB::transactionLevel();

    try {
        DB::transaction(function (): void {
            User::query()->create([
                'name' => 'Marker Host Writer',
                'email' => 'marker-host-writer@example.com',
                'password' => 'secret',
            ]);

            Event::dispatch(new OrderPaymentRecorded(isolationOrder(User::query()->firstOrFail()), 'txn-marker-outer-1', 'stripe', 5000, now()->toIso8601String()));
        });

        $this->fail('The marked failure should have propagated.');
    } catch (CommerceSignalTransactionControlFailed $e) {
        expect($e)->toBe($marker);
    }

    expect(reportedFailures())->toHaveCount(0)
        ->and(User::query()->where('email', 'marker-host-writer@example.com')->exists())->toBeFalse()
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe($entryLevel);
});

it('propagates marked failures unreported without an outer transaction', function (): void {
    $owner = rollbackTestingTransactionToZero();

    expect(DB::transactionLevel())->toBe(0);

    TrackedProperty::query()->create([
        'name' => 'Marker No Outer Property',
        'slug' => 'marker-no-outer-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    $marker = CommerceSignalTransactionControlFailed::fromControlFailure(new RuntimeException('begin boom'));

    $probe = new class($marker)
    {
        public function __construct(private readonly CommerceSignalTransactionControlFailed $marker) {}

        public function handle(object $source, TrackedProperty $property, array $properties): array
        {
            throw $this->marker;
        }
    };

    app()->instance('growth.signal_event_property_enricher', $probe);

    $laterRan = false;

    Event::listen(OrderPaymentRecorded::class, function () use (&$laterRan): void {
        $laterRan = true;
    });

    try {
        Event::dispatch(new OrderPaymentRecorded(isolationOrder($owner), 'txn-marker-no-outer-1', 'stripe', 5000, now()->toIso8601String()));

        $this->fail('The marked failure should have propagated.');
    } catch (CommerceSignalTransactionControlFailed $e) {
        expect($e)->toBe($marker);
    }

    expect(reportedFailures())->toHaveCount(0)
        ->and($laterRan)->toBeFalse()
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe(0);
});

it('retries the host transaction without intermediate reports on concurrency', function (): void {
    $owner = rollbackTestingTransactionToZero();

    TrackedProperty::query()->create([
        'name' => 'Concurrency Retry Property',
        'slug' => 'concurrency-retry-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    $probe = new class
    {
        public int $calls = 0;

        public function handle(object $source, TrackedProperty $property, array $properties): array
        {
            $this->calls++;

            if ($this->calls === 1) {
                throw isolationConcurrencyFailure();
            }

            return $properties;
        }
    };

    app()->instance('growth.signal_event_property_enricher', $probe);

    $laterRan = false;

    Event::listen(OrderPaymentRecorded::class, function () use (&$laterRan): void {
        $laterRan = true;
    });

    $attempts = 0;

    DB::transaction(function () use ($owner, &$attempts): void {
        $attempts++;

        Event::dispatch(new OrderPaymentRecorded(isolationOrder($owner), 'txn-conc-retry-1', 'stripe', 5000, now()->toIso8601String()));
    }, 3);

    app(ProcessSignalInbox::class)->run();

    expect($attempts)->toBe(2)
        ->and($probe->calls)->toBe(2)
        ->and(SignalEvent::query()->withoutOwnerScope()->sole()->event_name)->toBe('order.paid')
        ->and(reportedFailures())->toHaveCount(0)
        ->and($laterRan)->toBeTrue()
        ->and(DB::transactionLevel())->toBe(0);
});

it('reports once and continues when no-outer retries are exhausted', function (): void {
    $owner = rollbackTestingTransactionToZero();

    TrackedProperty::query()->create([
        'name' => 'Exhaustion Property',
        'slug' => 'exhaustion-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    $invocations = 0;

    DB::beforeExecuting(function (string $query) use (&$invocations): void {
        if (str_contains($query, 'insert into "signal_inbox"')) {
            $invocations++;

            throw isolationConcurrencyFailure();
        }
    });

    $laterRan = false;

    Event::listen(OrderPaymentRecorded::class, function () use (&$laterRan): void {
        $laterRan = true;
    });

    Event::dispatch(new OrderPaymentRecorded(isolationOrder($owner), 'txn-exhaust-1', 'stripe', 5000, now()->toIso8601String()));

    $failures = reportedFailures();

    expect($invocations)->toBe(5)
        ->and($failures)->toHaveCount(1)
        ->and($failures[0])->toBeInstanceOf(CommerceSignalRecordingFailed::class)
        ->and($failures[0]->getPrevious())->toBeInstanceOf(QueryException::class)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0)
        ->and($laterRan)->toBeTrue()
        ->and(DB::transactionLevel())->toBe(0);
});

it('marks deeper savepoint creation failures and propagates them unreported', function (): void {
    $owner = User::query()->firstOrFail();

    $property = TrackedProperty::query()->create([
        'name' => 'Savepoint Creation Property',
        'slug' => 'savepoint-creation-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    app(ConsentTokenResolver::class)->resolve($property->id, []);

    $entryLevel = DB::transactionLevel();
    $hookFailure = new RuntimeException('savepoint boom');
    $hookFired = false;

    DB::beforeStartingTransaction(function () use ($entryLevel, $hookFailure, &$hookFired): void {
        if (DB::transactionLevel() <= $entryLevel + 1) {
            return;
        }

        $hookFired = true;

        throw $hookFailure;
    });

    try {
        DB::transaction(function () use ($owner): void {
            Event::dispatch(new OrderPaymentRecorded(isolationOrder($owner), 'txn-sp-create-1', 'stripe', 5000, now()->toIso8601String()));
        });

        $this->fail('The savepoint failure should have propagated.');
    } catch (CommerceSignalTransactionControlFailed $e) {
        expect($e->getPrevious())->toBe($hookFailure)
            ->and($e->context())->not->toHaveKey('callback_failure_class');
    }

    expect($hookFired)->toBeTrue()
        ->and(reportedFailures())->toHaveCount(0)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe($entryLevel);
});

it('marks recording commit failures when server state diverges', function (): void {
    $owner = rollbackTestingTransactionToZero();

    TrackedProperty::query()->create([
        'name' => 'Commit Divergence Property',
        'slug' => 'commit-divergence-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    DB::beforeExecuting(function (string $query): void {
        if (str_contains($query, 'insert into "signal_inbox"')) {
            DB::getPdo()?->rollBack();
        }
    });

    try {
        Event::dispatch(new OrderPaymentRecorded(isolationOrder($owner), 'txn-commit-diverge-1', 'stripe', 5000, now()->toIso8601String()));

        $this->fail('The commit failure should have propagated.');
    } catch (CommerceSignalTransactionControlFailed $e) {
        expect($e->getPrevious())->toBeInstanceOf(PDOException::class)
            ->and($e->context())->toMatchArray(['control_failure_class' => PDOException::class])
            ->and($e->context())->not->toHaveKey('callback_failure_class');
    }

    expect(reportedFailures())->toHaveCount(0)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe(0);
});

it('propagates listener rollback failures raw when the savepoint is gone', function (): void {
    $owner = User::query()->firstOrFail();

    TrackedProperty::query()->create([
        'name' => 'Rollback Cascade Property',
        'slug' => 'rollback-cascade-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    $entryLevel = DB::transactionLevel();

    $probe = new class
    {
        public function handle(object $source, TrackedProperty $property, array $properties): array
        {
            // Release the listener's own savepoint, then fail: the
            // listener rollback masks the recording failure, and the
            // stuck level makes the test rollback miss the same way.
            // Failed rollbacks skip level assignment, so a cascade
            // masks everything beneath it — the raw infrastructure
            // failure is the honest outcome. The savepoint name follows
            // Laravel's trans{N} convention.
            DB::statement('RELEASE trans' . DB::transactionLevel());

            throw new RuntimeException('recording boom');
        }
    };

    app()->instance('growth.signal_event_property_enricher', $probe);

    try {
        DB::transaction(function () use ($owner): void {
            Event::dispatch(new OrderPaymentRecorded(isolationOrder($owner), 'txn-rb-cascade-1', 'stripe', 5000, now()->toIso8601String()));
        });

        $this->fail('The rollback failure should have propagated.');
    } catch (PDOException $e) {
        expect((string) $e->getCode())->toBe('3B001');
    } finally {
        if (DB::transactionLevel() > $entryLevel) {
            DB::rollBack($entryLevel);
        }
    }

    expect(reportedFailures())->toHaveCount(0)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0);
});

it('propagates listener savepoint creation failures raw and unreported', function (): void {
    $owner = User::query()->firstOrFail();

    TrackedProperty::query()->create([
        'name' => 'Listener Savepoint Property',
        'slug' => 'listener-savepoint-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    $entryLevel = DB::transactionLevel();
    $hookFailure = new RuntimeException('listener savepoint boom');
    $hookFired = false;

    DB::beforeStartingTransaction(function () use ($entryLevel, $hookFailure, &$hookFired): void {
        if (DB::transactionLevel() <= $entryLevel) {
            return;
        }

        $hookFired = true;

        throw $hookFailure;
    });

    try {
        DB::transaction(function () use ($owner): void {
            Event::dispatch(new OrderPaymentRecorded(isolationOrder($owner), 'txn-lsp-1', 'stripe', 5000, now()->toIso8601String()));
        });

        $this->fail('The savepoint failure should have propagated.');
    } catch (RuntimeException $e) {
        expect($e)->toBe($hookFailure);
    }

    expect($hookFired)->toBeTrue()
        ->and(reportedFailures())->toHaveCount(0)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe($entryLevel);
});

it('propagates control-originated lost connections unreported without an outer transaction', function (): void {
    $owner = rollbackTestingTransactionToZero();

    expect(DB::transactionLevel())->toBe(0);

    TrackedProperty::query()->create([
        'name' => 'Marker Lost No Outer Property',
        'slug' => 'marker-lost-no-outer-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    $lost = new QueryException('pgsql', 'ROLLBACK', [], new RuntimeException('SQLSTATE[08006]: Connection failure: server closed the connection unexpectedly'));
    $marker = CommerceSignalTransactionControlFailed::fromControlFailure($lost, new RuntimeException('callback boom'));

    $probe = new class($marker)
    {
        public function __construct(private readonly CommerceSignalTransactionControlFailed $marker) {}

        public function handle(object $source, TrackedProperty $property, array $properties): array
        {
            throw $this->marker;
        }
    };

    app()->instance('growth.signal_event_property_enricher', $probe);

    try {
        Event::dispatch(new OrderPaymentRecorded(isolationOrder($owner), 'txn-marker-lost-no-outer-1', 'stripe', 5000, now()->toIso8601String()));

        $this->fail('The marked failure should have propagated.');
    } catch (CommerceSignalTransactionControlFailed $e) {
        expect($e)->toBe($marker);
    }

    expect(reportedFailures())->toHaveCount(0)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe(0);
});

it('marks a lost connection thrown from rollback during ingestion', function (): void {
    $owner = rollbackTestingTransactionToZero();

    expect(DB::transactionLevel())->toBe(0);

    TrackedProperty::query()->create([
        'name' => 'Lost Rollback Property',
        'slug' => 'lost-rollback-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    // A lost connection during rollback escapes as a different object
    // than the callback failure, so provenance marks it even though
    // the failure itself is recognized. Laravel resets the bookkeeping
    // to zero for lost rollbacks, which is what makes the restored
    // state meaningful here.
    $lost = new RuntimeException('SQLSTATE[08006]: Connection failure: server closed the connection unexpectedly');
    $callbackFired = false;

    DB::beforeExecuting(function (string $query) use (&$callbackFired): void {
        if (str_contains($query, 'insert into "signal_inbox"')) {
            $callbackFired = true;

            throw new LogicException('callback boom');
        }
    });

    $real = DB::getPdo();

    $spy = new class($real, $lost) extends PDO
    {
        public int $rollbackCalls = 0;

        public function __construct(private readonly PDO $real, private readonly Throwable $rollbackFailure) {}

        public function beginTransaction(): bool
        {
            return $this->real->beginTransaction();
        }

        public function commit(): bool
        {
            return $this->real->commit();
        }

        public function rollBack(): bool
        {
            $this->rollbackCalls++;

            $this->real->rollBack();

            throw $this->rollbackFailure;
        }

        public function inTransaction(): bool
        {
            return $this->real->inTransaction();
        }

        public function exec(string $statement): int | false
        {
            return $this->real->exec($statement);
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement | false
        {
            return $this->real->query($query, $fetchMode, ...$fetchModeArgs);
        }

        public function prepare(string $query, array $options = []): PDOStatement | false
        {
            return $this->real->prepare($query, $options);
        }

        public function lastInsertId(?string $name = null): string | false
        {
            return $this->real->lastInsertId($name);
        }
    };

    DB::connection()->setPdo($spy);

    try {
        Event::dispatch(new OrderPaymentRecorded(isolationOrder($owner), 'txn-lost-rollback-1', 'stripe', 5000, now()->toIso8601String()));

        $this->fail('The marked failure should have propagated.');
    } catch (CommerceSignalTransactionControlFailed $e) {
        expect($e->getPrevious())->toBe($lost)
            ->and($e->context())->toMatchArray([
                'control_failure_class' => RuntimeException::class,
                'callback_failure_class' => LogicException::class,
            ])
            // The bookkeeping is fully restored — level zero, and Laravel
            // discards the lost connection so the next query reconnects —
            // yet the marked failure still propagates instead of being
            // swallowed.
            ->and(DB::transactionLevel())->toBe(0)
            ->and(DB::getPdo())->toBeNull();
    } finally {
        DB::connection()->setPdo($real);
    }

    expect($callbackFired)->toBeTrue()
        ->and($spy->rollbackCalls)->toBe(1)
        ->and(reportedFailures())->toHaveCount(0)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe(0)
        ->and($real->inTransaction())->toBeFalse();
});

function useIsolatedWeakConnection(User $owner): void
{
    config()->set('database.connections.testing_weak', PostgresTestDatabase::isolatedConfiguration());

    DB::purge('testing_weak');
    DB::setDefaultConnection('testing_weak');
    Schema::clearResolvedInstance('db.schema');

    Schema::create('users', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->timestampsTz();
    });

    DB::table('users')->insert([
        'id' => $owner->getKey(),
        'name' => $owner->name,
        'email' => $owner->email,
        'password' => $owner->getAuthPassword(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Schema::create(config('signals.database.tables.tracked_properties', 'signal_tracked_properties'), function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->nullableUuidMorphs('owner');
        $table->string('owner_scope')->default('global');
        $table->string('name');
        $table->string('slug');
        $table->string('write_key')->unique();
        $table->string('domain')->nullable();
        $table->string('type')->default(config('signals.defaults.property_type', 'website'));
        $table->string('timezone')->default(config('signals.defaults.timezone', 'UTC'));
        $table->string('currency', 3)->default(config('signals.defaults.currency', 'MYR'));
        $table->boolean('is_active')->default(true);
        $table->jsonb('settings')->nullable();
        $table->timestampsTz();

        $table->unique(['owner_scope', 'slug']);
    });

    Schema::create(config('signals.database.tables.consents', 'signal_consents'), function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->uuid('tracked_property_id');
        $table->nullableUuidMorphs('owner');
        $table->string('subject_hash', 64);
        $table->string('token_hash', 64)->nullable()->unique();
        $table->string('status', 20);
        $table->jsonb('purposes');
        $table->string('policy_version', 64)->nullable();
        $table->string('decision_method', 32)->nullable();
        $table->string('locale', 16)->nullable();
        $table->string('jurisdiction', 32)->nullable();
        $table->string('legal_basis', 32)->default('consent');
        $table->timestampTz('decided_at');
        $table->timestampTz('expires_at')->nullable();
        $table->timestampTz('withdrawn_at')->nullable();
        $table->timestampTz('erased_at')->nullable();
        $table->timestampsTz();

        $table->unique(['tracked_property_id', 'subject_hash']);
        $table->index(['status', 'expires_at']);
    });

    Schema::create(config('signals.database.tables.consent_events', 'signal_consent_events'), function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->foreignUuid('tracked_property_id');
        $table->foreignUuid('consent_id');
        $table->nullableUuidMorphs('owner');
        $table->string('subject_hash', 64);
        $table->string('event_type', 20);
        $table->string('previous_status', 20)->nullable();
        $table->string('status', 20);
        $table->jsonb('previous_purposes')->nullable();
        $table->jsonb('purposes');
        $table->string('policy_version', 64)->nullable();
        $table->string('decision_method', 32)->nullable();
        $table->string('locale', 16)->nullable();
        $table->string('jurisdiction', 32)->nullable();
        $table->string('legal_basis', 32)->nullable();
        $table->timestampTz('expires_at')->nullable();
        $table->timestampTz('occurred_at');
        $table->timestampTz('created_at');

        $table->index(['tracked_property_id', 'consent_id', 'occurred_at']);
        $table->index(['tracked_property_id', 'subject_hash', 'occurred_at']);
        $table->index(['occurred_at']);
    });
}

function restoreDefaultConnection(): void
{
    DB::purge('testing_weak');
    DB::setDefaultConnection('testing');
    Schema::clearResolvedInstance('db.schema');
}

it('detects a released connection replaced with matching nesting and presence', function (): void {
    $owner = User::query()->firstOrFail();

    useIsolatedWeakConnection($owner);

    try {
        DB::table(config('signals.database.tables.tracked_properties', 'signal_tracked_properties'))->insert([
            'id' => (string) str()->uuid(),
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
            'name' => 'Replaced Connection Property',
            'slug' => 'replaced-connection-property',
            'write_key' => str()->random(40),
            'type' => 'website',
            'currency' => 'MYR',
            'timezone' => 'UTC',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $probe = new class
        {
            public ?int $entryConnectionId = null;

            public ?int $exitConnectionId = null;

            public bool $swapped = false;

            public bool $entrySurvivedDisconnect = false;

            public function handle(object $source, TrackedProperty $property, array $properties): array
            {
                if (! $this->swapped) {
                    $entry = WeakReference::create(DB::getPdo());
                    $this->entryConnectionId = spl_object_id(DB::getPdo());

                    $connection = DB::connection();
                    $connection->disconnect();
                    gc_collect_cycles();

                    $replacement = (new PostgresConnector)->connect(PostgresTestDatabase::configuration());
                    $connection->setPdo($replacement);
                    $this->exitConnectionId = spl_object_id($replacement);
                    $this->entrySurvivedDisconnect = $entry->get() !== null;
                    $this->swapped = true;
                }

                return $properties;
            }
        };

        app()->instance('growth.signal_event_property_enricher', $probe);

        try {
            $order = isolationOrder($owner);
            $order->setRelation('owner', $owner);

            OwnerContext::withOwner($owner, fn (): mixed => Event::dispatch(new OrderPaymentRecorded($order, 'txn-replaced-conn-1', 'stripe', 5000, now()->toIso8601String())));

            $this->fail('The listener should have refused to swallow the failure.');
        } catch (CommerceSignalRecordingFailed $e) {
            expect($e->context())->toMatchArray([
                'source_event_class' => OrderPaymentRecorded::class,
                'recorder_method' => 'recordOrderPaid',
                'phase' => 'recording',
                'entry_transaction_level' => 0,
                'exit_transaction_level' => 0,
                'entry_server_transaction' => false,
                'exit_server_transaction' => false,
            ])->and($e->context())->toHaveKeys([
                'entry_connection_id',
                'exit_connection_id',
            ])->and($e->getPrevious())->toBeInstanceOf(CommerceSignalRecordingFailed::class);
        }

        expect($probe->swapped)->toBeTrue()
            ->and($probe->entrySurvivedDisconnect)->toBeTrue()
            ->and($probe->entryConnectionId)->not->toBeNull()
            ->and($probe->exitConnectionId)->not->toBeNull()
            ->and($probe->exitConnectionId)->not->toBe($probe->entryConnectionId)
            ->and(reportedFailures())->toHaveCount(1)
            ->and(DB::transactionLevel())->toBe(0);
    } finally {
        restoreDefaultConnection();
    }
});

it('detects a replaced connection inside an outer transaction by instance', function (): void {
    $owner = User::query()->firstOrFail();

    useIsolatedWeakConnection($owner);

    DB::beginTransaction();

    try {
        DB::table(config('signals.database.tables.tracked_properties', 'signal_tracked_properties'))->insert([
            'id' => (string) str()->uuid(),
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
            'name' => 'Replaced Outer Connection Property',
            'slug' => 'replaced-outer-connection-property',
            'write_key' => str()->random(40),
            'type' => 'website',
            'currency' => 'MYR',
            'timezone' => 'UTC',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $probe = new class
        {
            public bool $swapped = false;

            public bool $entrySurvivedDisconnect = false;

            public function handle(object $source, TrackedProperty $property, array $properties): array
            {
                if (! $this->swapped) {
                    $entry = WeakReference::create(DB::getPdo());
                    $depth = DB::transactionLevel();

                    $connection = DB::connection();
                    $connection->disconnect();
                    gc_collect_cycles();
                    $connection->setPdo((new PostgresConnector)->connect(PostgresTestDatabase::configuration()));

                    for ($i = 0; $i < $depth; $i++) {
                        DB::beginTransaction();
                    }

                    $this->entrySurvivedDisconnect = $entry->get() !== null;
                    $this->swapped = true;
                }

                return $properties;
            }
        };

        app()->instance('growth.signal_event_property_enricher', $probe);

        try {
            $order = isolationOrder($owner);
            $order->setRelation('owner', $owner);

            OwnerContext::withOwner($owner, fn (): mixed => Event::dispatch(new OrderPaymentRecorded($order, 'txn-replaced-outer-conn-1', 'stripe', 5000, now()->toIso8601String())));

            $this->fail('The listener should have refused to swallow the failure.');
        } catch (CommerceSignalRecordingFailed $e) {
            expect($e->context())->toMatchArray([
                'source_event_class' => OrderPaymentRecorded::class,
                'recorder_method' => 'recordOrderPaid',
                'phase' => 'recording',
                'entry_transaction_level' => 1,
                'exit_transaction_level' => 1,
                'entry_server_transaction' => true,
                'exit_server_transaction' => true,
            ])->and($e->context())->toHaveKeys([
                'entry_connection_id',
                'exit_connection_id',
            ])->and($e->getPrevious())->toBeInstanceOf(CommerceSignalRecordingFailed::class);
        }

        expect($probe->swapped)->toBeTrue()
            ->and($probe->entrySurvivedDisconnect)->toBeTrue()
            ->and(reportedFailures())->toHaveCount(1)
            ->and(DB::transactionLevel())->toBe(1);
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        restoreDefaultConnection();
    }
});

it('propagates lost connections raw and unreported inside an outer transaction', function (): void {
    $owner = User::query()->firstOrFail();

    TrackedProperty::query()->create([
        'name' => 'Lost Connection Property',
        'slug' => 'lost-connection-property',
        'type' => 'website',
        'currency' => 'MYR',
        'timezone' => 'UTC',
        'is_active' => true,
    ]);

    $lost = new QueryException('pgsql', 'select * from "probe"', [], new RuntimeException('SQLSTATE[08006]: Connection failure: server closed the connection unexpectedly'));

    $probe = new class($lost)
    {
        public function __construct(private readonly QueryException $lost) {}

        public function handle(object $source, TrackedProperty $property, array $properties): array
        {
            throw $this->lost;
        }
    };

    app()->instance('growth.signal_event_property_enricher', $probe);

    $entryLevel = DB::transactionLevel();

    try {
        DB::transaction(function () use ($owner): void {
            Event::dispatch(new OrderPaymentRecorded(isolationOrder($owner), 'txn-lost-1', 'stripe', 5000, now()->toIso8601String()));
        });

        $this->fail('The lost connection should have propagated.');
    } catch (QueryException $e) {
        expect($e)->toBe($lost);
    }

    expect(reportedFailures())->toHaveCount(0)
        ->and(SignalEvent::query()->withoutOwnerScope()->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe($entryLevel);
});
