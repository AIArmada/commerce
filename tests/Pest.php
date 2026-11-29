<?php

declare(strict_types=1);

require_once __DIR__ . '/src/Engagement/Helpers.php';

if (! class_exists('Facades\\Livewire\\Features\\SupportFileUploads\\GenerateSignedUploadUrl')) {
    require_once __DIR__ . '/Support/Shims/Facades/Livewire/Features/SupportFileUploads/GenerateSignedUploadUrl.php';
}

use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Cart\Conditions\ConditionTarget;
use AIArmada\Cart\Tests\CartEngineTestCase;
use AIArmada\Commerce\Tests\Addressing\AddressingDatabaseTestCase;
use AIArmada\Commerce\Tests\Addressing\AddressingGeographyDataTestCase;
use AIArmada\Commerce\Tests\Addressing\AddressingGeographyTestCase;
use AIArmada\Commerce\Tests\AffiliateNetwork\AffiliateNetworkTestCase;
use AIArmada\Commerce\Tests\Affiliates\AffiliatesTestCase;
use AIArmada\Commerce\Tests\Affiliates\Engine\AffiliatesEngineTestCase;
use AIArmada\Commerce\Tests\Communications\Engine\CommunicationsEngineTestCase;
use AIArmada\Commerce\Tests\CompositeCheckout\CompositeCheckoutTestCase;
use AIArmada\Commerce\Tests\Feedback\FeedbackTestCase;
use AIArmada\Commerce\Tests\FilamentAddressing\FilamentAddressingTestCase;
use AIArmada\Commerce\Tests\FilamentAffiliateNetwork\FilamentAffiliateNetworkTestCase;
use AIArmada\Commerce\Tests\FilamentAuthz\FilamentAuthzTestCase;
use AIArmada\Commerce\Tests\FilamentInventory\FilamentInventoryTestCase;
use AIArmada\Commerce\Tests\FilamentReferences\FilamentReferencesTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Inventory\InventoryTestCase;
use AIArmada\Commerce\Tests\Jnt\JntTestCase;
use AIArmada\Commerce\Tests\Persons\PersonsTestCase;
use AIArmada\Commerce\Tests\Products\ProductsTestCase;
use AIArmada\Commerce\Tests\Tax\TaxTestCase;
use AIArmada\Commerce\Tests\TestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Platform\EventTicketScope;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Tia Engine (Test Impact Analysis)
|--------------------------------------------------------------------------
|
| Run TIA automatically on local machines, skip on CI so pipelines always
| execute the full suite. Fetch the shared baseline recorded by the
| tia-baseline.yml workflow when no local graph exists.
|
*/

pest()->tia()->locally()->baselined();

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
*/

pest()->extend(TestCase::class)->in(
    'src/Ticketing',
    'src/FilamentTicketing',
    'src/FilamentSeating',
    'src/Seating',
    // NOTE: 'src/Addressing' is bound per-subdir (not blanket) so that
    // most of it can use the slim addressing cases below. Only
    // AddressOwnerGuardTest stays here: it boots the events package.
    // New subdirs under src/Addressing MUST be added to the slim binding.
    'src/Addressing/AddressOwnerGuardTest.php',
    'src/Authz',
    // NOTE: 'src/Checkout' is bound by file glob (not blanket) so the
    // engine-race directory can use CheckoutEngineTestCase (opt-in PostgreSQL
    // via CHECKOUT_ENGINE_PGSQL_DATABASE) through an in-file uses() call.
    // New src/Checkout test directories MUST be bound explicitly.
    'src/Checkout/*Test.php',
    'src/Chip',
    'src/CommerceSupport',
    'src/Contacting',
    'src/Docs',
    'src/Events',
    'src/Engagement',
    'src/FilamentEvents',
    'src/FilamentEngagement',
    'src/Growth',
    'src/FilamentCart',
    'src/FilamentCashier',
    'src/FilamentChip',
    'src/FilamentContacting',
    'src/FilamentGrowth',
    'src/FilamentAuthz',
    'src/FilamentAffiliates',
    'src/FilamentPromotions',
    'src/Vouchers',
    'src/Customers',
    // NOTE: 'src/Orders' is bound by file glob (not blanket) so the
    // engine-race directory can use OrdersEngineTestCase (opt-in PostgreSQL
    // via ORDERS_ENGINE_PGSQL_DATABASE) through an in-file uses() call.
    // New src/Orders test directories MUST be bound explicitly.
    'src/Orders/*Test.php',
    'src/Pricing',
    'src/Promotions',
    'src/FilamentCustomers',
    'src/Shipping',
    'src/Support',
    'src/FilamentCommerceSupport',
    // NOTE: 'src/Communications' is bound by file glob (not blanket) so the
    // engine-race directory can use CommunicationsEngineTestCase (opt-in
    // PostgreSQL via COMMUNICATIONS_ENGINE_PGSQL_DATABASE) through an in-file
    // uses() call. New src/Communications test directories MUST be bound
    // explicitly.
    'src/Communications/*Test.php',
    'src/FilamentCommunications',
    'src/FilamentPersons',
    'src/Moderation',
    'src/References',
    'src/Links',
    'src/FilamentLinks',
    'src/Rewards',
    'src/FilamentRewards',
);

pest()->extend(CompositeCheckoutTestCase::class)->in('src/CompositeCheckout');

// NOTE: 'src/Cart' is bound per-subdir (not blanket) so that the engine-race
// directory can use CartEngineTestCase (opt-in PostgreSQL via
// CART_ENGINE_PGSQL_DATABASE). New src/Cart test directories MUST be added
// here or bound below.
pest()->extend(TestCase::class)->in(
    'src/Cart/Feature/CheckoutableTest.php',
    'src/Cart/Feature/SnapshotLifecycleActionTest.php',
    'src/Cart/Feature/ConditionOwnerScopingContractTest.php',
    'src/Cart/Feature/OwnerFillableTest.php',
    'src/Cart/Feature/OwnerScopedCartManagerIsolationTest.php',
    'src/Cart/Feature/Concurrency',
    'src/Cart/Feature/Conditions',
    'src/Cart/Feature/Console',
    'src/Cart/Feature/Core',
    'src/Cart/Feature/Database',
    'src/Cart/Feature/Events',
    'src/Cart/Feature/LiveCart',
    'src/Cart/Feature/Metadata',
    'src/Cart/Feature/Migration',
    'src/Cart/Feature/Money',
    'src/Cart/Feature/PaymentIntent',
    'src/Cart/Unit',
);

pest()->extend(CartEngineTestCase::class)->in('src/Cart/Feature/Engine');

pest()->extend(CommunicationsEngineTestCase::class)->in('src/Communications/Engine');

pest()->extend(AffiliateNetworkTestCase::class)->in('src/AffiliateNetwork');

pest()->extend(AffiliatesTestCase::class)->in(
    'src/Affiliates/Feature',
    'src/Affiliates/Integration',
    'src/Affiliates/Unit',
);

pest()->extend(AffiliatesEngineTestCase::class)->in('src/Affiliates/Engine');

pest()->extend(FilamentAffiliateNetworkTestCase::class)->in('src/FilamentAffiliateNetwork');

pest()->extend(PersonsTestCase::class)->in('src/Persons');

pest()->extend(ProductsTestCase::class)->in('src/Products');

pest()->extend(JntTestCase::class)->in('src/Jnt');

pest()->extend(InventoryTestCase::class)->in('src/Inventory');

pest()->extend(TaxTestCase::class)->in('src/Tax');

pest()->extend(FilamentInventoryTestCase::class)->in('src/FilamentInventory');

pest()->extend(FilamentAddressingTestCase::class)->in('src/FilamentAddressing');
pest()->extend(FilamentReferencesTestCase::class)->in('src/FilamentReferences');

pest()->extend(FilamentAuthzTestCase::class)->in('src/FilamentAuthzScoped');

pest()->extend(FeedbackTestCase::class)->in('src/Feedback');

pest()->extend(AddressingGeographyTestCase::class)->in('src/Addressing/Geography');

// The consolidated country datasets assert pure provider logic (formatter output,
// type labels, area names) and never touch persisted rows, so they sit in their
// own folder bound to a case that skips the per-test schema rebuild.
pest()->extend(AddressingGeographyDataTestCase::class)->in('src/Addressing/GeographyData');

pest()->extend(AddressingDatabaseTestCase::class)->in(
    'src/Addressing/Actions',
    'src/Addressing/Casts',
    'src/Addressing/Data',
    'src/Addressing/GooglePlaces',
    'src/Addressing/Models',
    'src/Addressing/Rules',
    'src/Addressing/Support',
    'src/Addressing/Traits',
    'src/Addressing/AddressAreaSearchTest.php',
    'src/Addressing/OwnerScopingTest.php',
);

// CashierChip tests use their own CashierChipTestCase via uses() in each test file
// Cashier (unified) tests use their own CashierTestCase via uses() in each test file

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
*/

// expect()->extend('toBeCartable', function () {
//     return $this->toBeInstanceOf(AIArmada\Cart\Contracts\CartableInterface::class);
// });

expect()->extend('toHaveValidCartStructure', function () {
    return $this->toHaveKeys(['items', 'conditions', 'metadata']);
});

/*
|--------------------------------------------------------------------------
| Test Helpers
|--------------------------------------------------------------------------
*/

/**
 * Create a test user with optional roles assigned.
 *
 * @param  array<string>  $roles  Role names to assign to the user
 */
function createUserWithRoles(array $roles = []): User
{
    $user = User::create([
        'name' => 'Test User',
        'email' => 'test' . uniqid() . '@example.com',
        'password' => bcrypt('password'),
    ]);

    if ($roles === []) {
        return $user;
    }

    OwnerContext::withOwner($user, function () use ($roles, $user): void {
        foreach ($roles as $roleName) {
            $role = Role::firstOrCreate(
                ['name' => $roleName, 'guard_name' => 'web']
            );
            $user->assignRole($role);
        }
    });

    return $user;
}

function createSampleCartData(): array
{
    return [
        [
            'id' => 'test-product-1',
            'name' => 'Test Product 1',
            'price' => 99.99,
            'quantity' => 2,
            'attributes' => ['color' => 'red', 'size' => 'large'],
        ],
        [
            'id' => 'test-product-2',
            'name' => 'Test Product 2',
            'price' => 149.99,
            'quantity' => 1,
            'attributes' => ['brand' => 'TestBrand'],
        ],
    ];
}

function createSampleConditionData(): array
{
    return [
        'discount' => [
            'name' => 'Test Discount',
            'type' => 'discount',
            'target' => 'cart@grand_total/aggregate',
            'target_definition' => ConditionTarget::from('cart@grand_total/aggregate')->toArray(),
            'value' => '-10%',
        ],
        'tax' => [
            'name' => 'Test Tax',
            'type' => 'tax',
            'target' => 'cart@grand_total/aggregate',
            'target_definition' => ConditionTarget::from('cart@grand_total/aggregate')->toArray(),
            'value' => '+8.5%',
        ],
        'shipping' => [
            'name' => 'Test Shipping',
            'type' => 'shipping',
            'target' => 'cart@shipping/aggregate',
            'target_definition' => ConditionTarget::from('cart@shipping/aggregate')->toArray(),
            'value' => '+15.00',
        ],
    ];
}

function conditionTargetDefinition(string $dsl): array
{
    return ConditionTarget::from($dsl)->toArray();
}

function createTestAffiliate(array $attributes = []): Affiliate
{
    return Affiliate::create(array_merge([
        'code' => 'AFF' . uniqid(),
        'name' => 'Test Affiliate',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ], $attributes));
}

function ticketingHost(): User
{
    if (! app()->bound('ticketing.test.host')) {
        app()->instance('ticketing.test.host', User::factory()->create());
    }

    return app('ticketing.test.host');
}

function createEventTicketType(Event | EventOccurrence | EventSession $target, array $attributes = []): TicketType
{
    return TicketType::factory()->create(array_merge([
        'ticketable_type' => $target->getMorphClass(),
        'ticketable_id' => $target->getKey(),
    ], $attributes));
}

function createEventPass(TicketType $ticketType, ?EventRegistration $registration = null, array $attributes = []): Pass
{
    $ticketType->loadMissing('ticketable');

    $scopeIds = EventTicketScope::ids($ticketType);

    return Pass::factory()->create(array_merge([
        'ticketable_type' => $ticketType->ticketable_type,
        'ticketable_id' => $ticketType->ticketable_id,
        'ticket_type_id' => $ticketType->getKey(),
        'registration_type' => $registration?->getMorphClass(),
        'registration_id' => $registration?->getKey(),
        'occurrence_id' => $registration?->event_occurrence_id ?? $scopeIds['event_occurrence_id'],
        'session_id' => $registration?->event_session_id ?? $scopeIds['event_session_id'],
        'status' => 'issued',
        'issued_at' => now(),
    ], $attributes));
}

beforeEach(function (): void {
    config()->set('customers.features.owner.enabled', true);
    config()->set('customers.features.owner.include_global', false);
})->in('src/Customers'); // @phpstan-ignore method.notFound

/**
 * Capture after-commit callbacks at the transaction manager, including
 * those registered directly on the model's database connection.
 *
 * @return Closure(): void
 */
function captureAfterCommitHooks(): Closure
{
    $afterCommitCallbacks = [];
    $connection = DB::connection();
    $manager = app('db.transactions');

    $spy = Mockery::mock($manager)->makePartial();
    $spy->shouldReceive('addCallback')->andReturnUsing(
        function (callable $callback) use (&$afterCommitCallbacks): void {
            $afterCommitCallbacks[] = $callback;
        }
    );
    $connection->setTransactionManager($spy);

    return function () use (&$afterCommitCallbacks, $connection, $manager): void {
        $connection->setTransactionManager($manager);
        $callbacks = $afterCommitCallbacks;
        $afterCommitCallbacks = [];

        foreach ($callbacks as $callback) {
            $callback();
        }
    };
}

/**
 * Drain the Filament notification mailbox written during the current test.
 *
 * @return array<int, array<string, mixed>>
 */
function sent_filament_notifications(): array
{
    $mailbox = app(NotificationMailbox::class);
    $mailbox->flush();

    return $mailbox->pull();
}

/**
 * Discard any notifications still pending in the mailbox for the current test.
 */
function forget_filament_notifications(): void
{
    $mailbox = app(NotificationMailbox::class);
    $mailbox->flush();
    $mailbox->pull();
}
