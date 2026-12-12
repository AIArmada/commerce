<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Isolated;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\SupportServiceProvider;
use AIArmada\Shipping\Features\Returns\Actions\PackageReturns;
use AIArmada\Shipping\Features\Returns\Api\ApproveReturn;
use AIArmada\Shipping\Features\Returns\Api\ManageReturnAuthorization;
use AIArmada\Shipping\Features\Returns\Api\PackageReturnWorkflow;
use AIArmada\Shipping\Features\Returns\Api\RejectReturn;
use AIArmada\Shipping\Features\Returns\Models\ReturnAuthorization;
use AIArmada\Shipping\Features\Returns\Models\ReturnAuthorizationItem;
use AIArmada\Shipping\Features\Returns\States\RmaApproved;
use AIArmada\Shipping\ShippingServiceProvider;
use Composer\InstalledVersions;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;

final class ShippingWithoutOrdersOwner extends Model
{
    public function getTable(): string
    {
        return 'shipping_without_orders_owners';
    }

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = [];
}

final class ShippingWithoutOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [
            SupportServiceProvider::class,
            ShippingServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('database.connections.pgsql.host', getenv('DB_HOST') !== false ? getenv('DB_HOST') : '127.0.0.1');
        $app['config']->set('database.connections.pgsql.port', getenv('DB_PORT') !== false ? getenv('DB_PORT') : '5432');
        $app['config']->set('database.connections.pgsql.database', getenv('DB_DATABASE') !== false ? getenv('DB_DATABASE') : 'shipping_isolated_test');
        $app['config']->set('database.connections.pgsql.username', getenv('DB_USERNAME') !== false ? getenv('DB_USERNAME') : 'postgres');
        $app['config']->set('database.connections.pgsql.password', getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : '');
        $app['config']->set('shipping.owner.enabled', false);
        $app['config']->set('audit.enabled', false);
        $app['config']->set('activitylog.enabled', false);
    }

    protected function defineDatabaseMigrations(): void
    {
        $root = dirname(__DIR__, 2);

        $this->loadMigrationsFrom($root . '/packages/shipping/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('shipping_without_orders_owners')) {
            Schema::create('shipping_without_orders_owners', function (Blueprint $table): void {
                $table->uuid('id')->primary();
            });
        }
    }

    public function test_orders_package_is_not_installed(): void
    {
        self::assertFalse(InstalledVersions::isInstalled('aiarmada/orders'));
        self::assertFalse(interface_exists('AIArmada\\Orders\\Contracts\\PackageReturnVerifier'));
        self::assertFalse(trait_exists('AIArmada\\Orders\\Support\\AssertsOrderOwnerBoundary'));
        self::assertFalse(class_exists('AIArmada\\Orders\\Models\\Order'));
    }

    public function test_direct_package_return_resolution_fails_without_orders(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Package returns require the aiarmada/orders package.');

        app(PackageReturns::class);
    }

    public function test_ordinary_rma_lifecycle_works_without_orders(): void
    {
        $id = app(ManageReturnAuthorization::class)->create([
            'type' => 'return',
            'reason' => 'defective',
        ]);

        $approvedId = app(ApproveReturn::class)->execute($id, 'Looks valid');

        $approved = ReturnAuthorization::query()->findOrFail($approvedId);
        self::assertTrue($approved->isApproved());
        self::assertNotNull($approved->approved_at);

        $secondId = app(ManageReturnAuthorization::class)->create([
            'type' => 'return',
            'reason' => 'defective',
        ]);

        app(RejectReturn::class)->execute($secondId, 'Outside window');

        $rejected = ReturnAuthorization::query()->findOrFail($secondId);
        self::assertTrue($rejected->isRejected());
        self::assertNotNull($rejected->rejected_at);
    }

    public function test_crafted_package_fields_fail_with_domain_exception_and_no_write(): void
    {
        $record = new ReturnAuthorization([
            'type' => 'refund',
            'reason' => 'damaged',
        ]);
        $record->forceFill([
            'order_item_id' => (string) Str::uuid(),
            'package_unit_ordinal' => 1,
        ]);
        $record->setAttribute('status', 'pending');

        try {
            $record->save();
            self::fail('Expected a DomainException for a package return without Orders.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('aiarmada/orders', $exception->getMessage());
        }

        self::assertSame(0, ReturnAuthorization::query()->count());
    }

    public function test_persisted_package_return_entry_points_fail_without_partial_writes(): void
    {
        $rma = $this->persistPackageReturn();
        $item = ReturnAuthorizationItem::query()->create([
            'return_authorization_id' => $rma->id,
            'name' => 'Component',
            'quantity_requested' => 1,
        ]);

        try {
            app(ApproveReturn::class)->execute($rma->id);
            self::fail('Expected a DomainException when approving a package return without Orders.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('aiarmada/orders', $exception->getMessage());
        }

        $afterApprove = ReturnAuthorization::query()->findOrFail($rma->id);
        self::assertTrue($afterApprove->isPending());
        self::assertSame(0, (int) $item->refresh()->quantity_approved);

        try {
            app(RejectReturn::class)->execute($rma->id, 'No longer wanted');
            self::fail('Expected a DomainException when rejecting a package return without Orders.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('aiarmada/orders', $exception->getMessage());
        }

        $afterReject = ReturnAuthorization::query()->findOrFail($rma->id);
        self::assertTrue($afterReject->isPending());
        self::assertNull($afterReject->rejected_at);

        $direct = ReturnAuthorization::query()->findOrFail($rma->id);

        try {
            $direct->status->transitionTo(RmaApproved::class);
            $direct->save();
            self::fail('Expected a DomainException when saving a package return status without Orders.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('aiarmada/orders', $exception->getMessage());
        }

        self::assertTrue(ReturnAuthorization::query()->findOrFail($rma->id)->isPending());
    }

    public function test_package_return_workflow_fails_with_domain_exception_without_orders(): void
    {
        $rma = $this->persistPackageReturn();
        $workflow = app(PackageReturnWorkflow::class);

        self::assertInstanceOf(PackageReturnWorkflow::class, $workflow);

        foreach ([
            fn (): array => $workflow->shippedUnits((string) Str::uuid()),
            fn (): string => $workflow->request((string) Str::uuid(), (string) Str::uuid(), 1, 'damaged'),
            fn (): string => $workflow->receive($rma->id, []),
            fn (): string => $workflow->complete($rma->id),
        ] as $call) {
            try {
                $call();
                self::fail('Expected a DomainException for a package return workflow call without Orders.');
            } catch (DomainException $exception) {
                self::assertStringContainsString('aiarmada/orders', $exception->getMessage());
            }
        }

        self::assertTrue(ReturnAuthorization::query()->findOrFail($rma->id)->isPending());
    }

    public function test_cross_owner_package_return_is_not_found_before_capability_failure(): void
    {
        config(['shipping.owner.enabled' => true]);

        $owner = ShippingWithoutOrdersOwner::query()->create(['id' => (string) Str::uuid()]);
        $other = ShippingWithoutOrdersOwner::query()->create(['id' => (string) Str::uuid()]);

        $rma = OwnerContext::withOwner($owner, fn (): ReturnAuthorization => $this->persistPackageReturn($owner));

        OwnerContext::withOwner($other, function () use ($rma): void {
            try {
                app(ApproveReturn::class)->execute($rma->id);
                self::fail('Expected AuthorizationException for a cross-owner approve attempt.');
            } catch (AuthorizationException) {
                self::addToAssertionCount(1);
            }
        });

        OwnerContext::withOwner($other, function () use ($rma): void {
            try {
                app(PackageReturnWorkflow::class)->receive($rma->id, []);
                self::fail('Expected AuthorizationException for a cross-owner receive attempt.');
            } catch (AuthorizationException) {
                self::addToAssertionCount(1);
            }
        });

        OwnerContext::withOwner($owner, function () use ($rma): void {
            try {
                app(ApproveReturn::class)->execute($rma->id);
                self::fail('Expected a DomainException for the owning caller without Orders.');
            } catch (DomainException $exception) {
                self::assertStringContainsString('aiarmada/orders', $exception->getMessage());
            }
        });
    }

    private function persistPackageReturn(?ShippingWithoutOrdersOwner $owner = null): ReturnAuthorization
    {
        $id = (string) Str::uuid();
        $now = now();

        DB::table('return_authorizations')->insert([
            'id' => $id,
            'owner_type' => $owner?->getMorphClass(),
            'owner_id' => $owner?->getKey(),
            'rma_number' => 'RMA-' . Str::upper((string) Str::ulid()),
            'original_shipment_id' => null,
            'order_item_id' => (string) Str::uuid(),
            'package_unit_ordinal' => 1,
            'order_reference' => null,
            'customer_id' => null,
            'status' => 'pending',
            'type' => 'refund',
            'reason' => 'damaged',
            'reason_details' => null,
            'approved_by' => null,
            'rejected_by' => null,
            'approved_at' => null,
            'rejected_at' => null,
            'received_at' => null,
            'completed_at' => null,
            'cancelled_at' => null,
            'expires_at' => null,
            'metadata' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return ReturnAuthorization::query()->findOrFail($id);
    }
}
