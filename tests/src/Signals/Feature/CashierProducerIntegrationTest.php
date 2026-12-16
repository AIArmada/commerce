<?php

declare(strict_types=1);

use AIArmada\Cashier\Actions\CreatePayment;
use AIArmada\Cashier\Contracts\GatewayContract;
use AIArmada\Cashier\Contracts\PaymentContract;
use AIArmada\Cashier\Exceptions\Payment\PaymentFailedException;
use AIArmada\Cashier\Facades\Cashier;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\Fixtures\SignalBillable;
use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\CommerceSignalsIntegrationRegistrar;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

uses(SignalsTestCase::class);

it('observes actual payment success and failure without counting revenue or authorizing an external charge through analytics', function (): void {
    Queue::fake();
    config()->set('signals.integrations.cashier.enabled', true);
    config()->set('cashier.models.billable', SignalBillable::class);
    config()->set('cashier.gateways.test-gateway', ['driver' => 'test-gateway']);
    app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    app(CommerceSignalsIntegrationRegistrar::class)->boot();

    Schema::create('signal_billables', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->nullableUuidMorphs('owner');
        $table->string('name');
        $table->string('email');
        $table->timestampsTz();
    });

    $owner = User::query()->firstOrFail();
    OwnerContext::withOwner($owner, function (): void {
        $property = TrackedProperty::query()->create(['name' => 'Cashier producer', 'slug' => 'cashier-producer']);
        $billable = SignalBillable::query()->create(['name' => 'Private customer', 'email' => 'private@example.com']);
        $gateway = Mockery::mock(GatewayContract::class);
        Cashier::shouldReceive('gateway')->with('test-gateway')->andReturn($gateway);

        $payment = static function (string $id, bool $succeeded): PaymentContract {
            $result = Mockery::mock(PaymentContract::class);
            $result->shouldReceive('id')->andReturn($id);
            $result->shouldReceive('isSucceeded')->andReturn($succeeded);
            $result->shouldReceive('isFailed')->andReturn(! $succeeded);
            $result->shouldReceive('errorCode')->andReturn($succeeded ? null : 'private_provider_error');

            return $result;
        };

        $denied = $payment('denied', true);
        $allowed = $payment('allowed', true);
        $failed = $payment('failed', false);
        $withdrawn = $payment('withdrawn', true);
        $gateway->shouldReceive('charge')->with($billable, 5000, 'private-payment-method', [])->times(6)
            ->andReturn($denied, $allowed, $allowed, $allowed, $failed, $withdrawn);
        $charge = static fn (): PaymentContract => CreatePayment::run($billable, 5000, 'private-payment-method', 'test-gateway');

        expect($charge())->toBe($denied)
            ->and($property->events()->count())->toBe(0);

        $consent = app(ManageSignalConsent::class);
        request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'payment-subject', ['analytics'], CarbonImmutable::now()->addDay()));

        expect(fn () => DB::transaction(function () use ($charge, $allowed, $property): void {
            expect($charge())->toBe($allowed)
                ->and(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(1);

            throw new RuntimeException('rollback payment observation');
        }))->toThrow(RuntimeException::class, 'rollback payment observation');
        expect($property->events()->count())->toBe(0);

        expect($charge())->toBe($allowed)
            ->and($charge())->toBe($allowed);
        expect(fn () => $charge())->toThrow(PaymentFailedException::class);

        app(ProcessSignalInbox::class)->run();

        foreach (['cashier.payment.succeeded' => 'allowed', 'cashier.payment.failed' => 'failed'] as $name => $id) {
            $signal = $property->events()->where('event_name', $name)->sole();
            expect($signal->source_event_id)->toBe(hash('sha256', json_encode(['test-gateway', $id], JSON_THROW_ON_ERROR)))
                ->and($signal->owner_id)->toBe($property->owner_id)
                ->and($signal->owner_type)->toBe($property->owner_type)
                ->and($signal->properties)->toBeNull()
                ->and($signal->revenue_minor)->toBe(0)
                ->and($signal->refunded_minor)->toBe(0);
        }

        $consent->withdraw($property->id, 'payment-subject');
        expect($charge())->toBe($withdrawn)
            ->and($property->events()->count())->toBe(2);
    });
});
