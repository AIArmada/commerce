<?php

declare(strict_types=1);

require_once __DIR__ . '/src/Engagement/Helpers.php';

if (! class_exists('Facades\\Livewire\\Features\\SupportFileUploads\\GenerateSignedUploadUrl')) {
    require_once __DIR__ . '/Support/Shims/Facades/Livewire/Features/SupportFileUploads/GenerateSignedUploadUrl.php';
}

use AIArmada\AffiliateNetwork\Data\ExternalCommissionOutcome;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\Affiliates\Contracts\PayoutSettlementVerifier;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Cart\Conditions\ConditionTarget;
use AIArmada\Cart\Tests\CartEngineTestCase;
use AIArmada\Commerce\Tests\Addressing\AddressingDatabaseTestCase;
use AIArmada\Commerce\Tests\Addressing\AddressingGeographyDataTestCase;
use AIArmada\Commerce\Tests\Addressing\AddressingGeographyTestCase;
use AIArmada\Commerce\Tests\Addressing\ReferenceExportTestCase;
use AIArmada\Commerce\Tests\AffiliateNetwork\AffiliateNetworkTestCase;
use AIArmada\Commerce\Tests\AffiliateNetwork\AgreementProposalTransactionTestCase;
use AIArmada\Commerce\Tests\AffiliateNetwork\IntegrationDisabledTestCase;
use AIArmada\Commerce\Tests\Affiliates\AffiliatesTestCase;
use AIArmada\Commerce\Tests\Affiliates\Engine\AffiliatesEngineTestCase;
use AIArmada\Commerce\Tests\Authz\AuthzTestCase;
use AIArmada\Commerce\Tests\Cart\CartTestCase;
use AIArmada\Commerce\Tests\Checkout\CheckoutTestCase;
use AIArmada\Commerce\Tests\Chip\ChipContainerTestCase;
use AIArmada\Commerce\Tests\Chip\ChipDatabaseTestCase;
use AIArmada\Commerce\Tests\Communications\CommunicationsTestCase;
use AIArmada\Commerce\Tests\Communications\Engine\CommunicationsEngineTestCase;
use AIArmada\Commerce\Tests\Communications\FencingTransactionTestCase;
use AIArmada\Commerce\Tests\CompositeCheckout\CompositeCheckoutTestCase;
use AIArmada\Commerce\Tests\ContainerTestCase;
use AIArmada\Commerce\Tests\Customers\CustomersTestCase;
use AIArmada\Commerce\Tests\Docs\DocsTestCase;
use AIArmada\Commerce\Tests\Docs\DocumentDeletionTransactionTestCase;
use AIArmada\Commerce\Tests\Engagement\EngagementTestCase;
use AIArmada\Commerce\Tests\Events\EventsTestCase;
use AIArmada\Commerce\Tests\Events\TicketAffiliateCommissionsTestCase;
use AIArmada\Commerce\Tests\Feedback\FeedbackTestCase;
use AIArmada\Commerce\Tests\FilamentAddressing\FilamentAddressingTestCase;
use AIArmada\Commerce\Tests\FilamentAffiliateNetwork\FilamentAffiliateNetworkTestCase;
use AIArmada\Commerce\Tests\FilamentAuthz\FilamentAuthzTestCase;
use AIArmada\Commerce\Tests\FilamentInventory\FilamentInventoryTestCase;
use AIArmada\Commerce\Tests\FilamentReferences\FilamentReferencesTestCase;
use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Growth\GrowthTestCase;
use AIArmada\Commerce\Tests\Inventory\InventoryTestCase;
use AIArmada\Commerce\Tests\Jnt\JntTestCase;
use AIArmada\Commerce\Tests\Links\LinksTestCase;
use AIArmada\Commerce\Tests\Orders\OrdersTestCase;
use AIArmada\Commerce\Tests\Persons\PersonsTestCase;
use AIArmada\Commerce\Tests\Pricing\PricingTestCase;
use AIArmada\Commerce\Tests\Products\ProductsTestCase;
use AIArmada\Commerce\Tests\Promotions\PromotionsTestCase;
use AIArmada\Commerce\Tests\Rewards\RewardsTestCase;
use AIArmada\Commerce\Tests\Seating\SeatingTestCase;
use AIArmada\Commerce\Tests\Shipping\ShippingTestCase;
use AIArmada\Commerce\Tests\Support\FixturePayoutSettlementVerifier;
use AIArmada\Commerce\Tests\Support\LazyDefaultOwnerResolver;
use AIArmada\Commerce\Tests\Tax\TaxContainerTestCase;
use AIArmada\Commerce\Tests\Tax\TaxTestCase;
use AIArmada\Commerce\Tests\TestCase;
use AIArmada\Commerce\Tests\Ticketing\TicketingTestCase;
use AIArmada\Commerce\Tests\Vouchers\VouchersTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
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
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

pest()->tia()->locally()->baselined();

$pureUnitTests = [
    __DIR__ . '/src/Addressing/PostalStructure/PostalCodeCsvStructureShard1Test.php',
    __DIR__ . '/src/Addressing/PostalStructure/PostalCodeCsvStructureShard2Test.php',
    __DIR__ . '/src/Addressing/PostalStructure/PostalCodeCsvStructureShard3Test.php',
    __DIR__ . '/src/Addressing/PostalStructure/PostalCodeCsvStructureShard4Test.php',
    __DIR__ . '/src/Cart/Unit/Conditions/ConditionTargetTest.php',
    __DIR__ . '/src/Cart/Unit/Conditions/Pipeline/ConditionPhaseResultTest.php',
    __DIR__ . '/src/Cart/Unit/Conditions/Pipeline/ConditionPipelineResultTest.php',
    __DIR__ . '/src/Cart/Unit/Conditions/TargetTest.php',
    __DIR__ . '/src/Cart/Unit/Contracts/ContractsTest.php',
    __DIR__ . '/src/Cart/Unit/Exceptions/UnknownModelExceptionTest.php',
    __DIR__ . '/src/Chip/Arch/PackageArchTest.php',
    __DIR__ . '/src/CommerceSupport/Architecture/CommerceSupportArchitectureTest.php',
    __DIR__ . '/src/Chip/Unit/ChipPaymentStatusMapperTest.php',
    __DIR__ . '/src/Chip/Unit/Data/BankAccountDataObjectTest.php',
    __DIR__ . '/src/Chip/Unit/Data/ClientDataObjectTest.php',
    __DIR__ . '/src/Chip/Unit/Data/ClientDetailsDataObjectTest.php',
    __DIR__ . '/src/Chip/Unit/Data/CompanyStatementDataObjectTest.php',
    __DIR__ . '/src/Chip/Unit/Data/CurrencyConversionDataObjectTest.php',
    __DIR__ . '/src/Chip/Unit/Data/IssuerDetailsDataObjectTest.php',
    __DIR__ . '/src/Chip/Unit/Data/SendLimitDataObjectTest.php',
    __DIR__ . '/src/Chip/Unit/Data/SendWebhookDataObjectTest.php',
    __DIR__ . '/src/Chip/Unit/Data/TransactionDataObjectTest.php',
    __DIR__ . '/src/Chip/Unit/Enums/AdditionalEnumsTest.php',
    __DIR__ . '/src/Chip/Unit/Enums/EWalletTest.php',
    __DIR__ . '/src/Chip/Unit/Enums/FpxBankTest.php',
    __DIR__ . '/src/Chip/Unit/Enums/PurchaseStatusTest.php',
    __DIR__ . '/src/Chip/Unit/Enums/RequestClientDetailTest.php',
    __DIR__ . '/src/Chip/Unit/Enums/SendInstructionStateTest.php',
    __DIR__ . '/src/Chip/Unit/Models/ChipBaseLoggingCoverageTest.php',
    __DIR__ . '/src/Chip/Unit/ResolveWebhookPurchaseIdTest.php',
    __DIR__ . '/src/Docs/Unit/Enums/ResetFrequencyTest.php',
    __DIR__ . '/src/Jnt/Unit/Data/PrintWaybillDataTest.php',
    __DIR__ . '/src/Jnt/Unit/Enums/CancellationReasonTest.php',
    __DIR__ . '/src/Jnt/Unit/Enums/ErrorCodeTest.php',
    __DIR__ . '/src/Jnt/Unit/Exceptions/JntApiExceptionTest.php',
    __DIR__ . '/src/Jnt/Unit/Exceptions/JntConfigurationExceptionTest.php',
    __DIR__ . '/src/Jnt/Unit/Exceptions/JntNetworkExceptionTest.php',
    __DIR__ . '/src/Jnt/Unit/Exceptions/JntValidationExceptionTest.php',
    __DIR__ . '/src/Jnt/Unit/Support/TypeTransformerTest.php',
    __DIR__ . '/src/Moderation/EnumsTest.php',
    __DIR__ . '/src/Products/MeasurementNormalizerTest.php',
    __DIR__ . '/src/Seating/Unit/AllocationResultTest.php',
    __DIR__ . '/src/Shipping/Unit/Contracts/AddressValidationResultTest.php',
    __DIR__ . '/src/Shipping/Unit/Data/AddressDataTest.php',
    __DIR__ . '/src/Shipping/Unit/Data/LabelDataTest.php',
    __DIR__ . '/src/Shipping/Unit/Data/PackageDataTest.php',
    __DIR__ . '/src/Shipping/Unit/Data/RateQuoteDataTest.php',
    __DIR__ . '/src/Shipping/Unit/Data/ShipmentDataTest.php',
    __DIR__ . '/src/Shipping/Unit/Data/ShipmentItemDataTest.php',
    __DIR__ . '/src/Shipping/Unit/Data/ShipmentResultDataTest.php',
    __DIR__ . '/src/Shipping/Unit/Data/ShippingMethodDataTest.php',
    __DIR__ . '/src/Shipping/Unit/Services/GeoZoneCandidateTest.php',
    __DIR__ . '/src/Ticketing/Unit/PassDataTest.php',
    __DIR__ . '/src/Vouchers/Unit/Compound/CompoundEnumsTest.php',
    __DIR__ . '/src/Vouchers/Unit/Data/VoucherValidationResultTest.php',
    __DIR__ . '/src/Vouchers/Unit/StackingEnumsTest.php',
    __DIR__ . '/src/Vouchers/Unit/VoucherExceptionsTest.php',
    __DIR__ . '/src/Vouchers/Unit/VoucherTypeEnumTest.php',
];

$containerTests = [
    __DIR__ . '/src/Chip/Unit/ChipOwnerTupleTest.php',
    __DIR__ . '/src/Chip/Unit/Exceptions/ExceptionsTest.php',
    __DIR__ . '/src/Chip/Unit/ExceptionsAndHealthTest.php',
    __DIR__ . '/src/CommerceSupport/OwnerTupleParserTest.php',
    __DIR__ . '/src/Pricing/PriceResultDTOTest.php',
    __DIR__ . '/src/Promotions/PromotionTypeEnumTest.php',
    __DIR__ . '/src/Shipping/Unit/Data/TrackingDataTest.php',
    __DIR__ . '/src/Shipping/Unit/Data/TrackingEventDataTest.php',
    __DIR__ . '/src/Shipping/Unit/Services/FreeShippingResultTest.php',
    __DIR__ . '/src/Vouchers/Unit/VoucherDataMoneyTest.php',
];

$chipContainerTests = [
    __DIR__ . '/src/Chip/Feature/NativeFeatureProviderTest.php',
    __DIR__ . '/src/Chip/Feature/CollectOperationBindingsTest.php',
    __DIR__ . '/src/Chip/Feature/PackageBootstrapTest.php',
    __DIR__ . '/src/Chip/Unit/Builders/PurchaseBuilderInterfaceTest.php',
    __DIR__ . '/src/Chip/Unit/Builders/PurchaseBuilderTest.php',
    __DIR__ . '/src/Chip/Unit/Clients/ChipCollectClientTest.php',
    __DIR__ . '/src/Chip/Unit/Clients/ChipSendClientTest.php',
];

$taxContainerTests = [
    __DIR__ . '/src/Tax/Unit/Data/TaxResultDataTest.php',
    __DIR__ . '/src/Tax/Unit/Services/ExactRateApplierTest.php',
    __DIR__ . '/src/Tax/Unit/Services/TaxCountryRegistryTest.php',
];

$lightweightTests = [...$pureUnitTests, ...$containerTests, ...$chipContainerTests, ...$taxContainerTests];

pest()->extend(PHPUnitTestCase::class)->in(...$pureUnitTests);
pest()->extend(ContainerTestCase::class)->in(...$containerTests);
pest()->extend(ChipContainerTestCase::class)->in(...$chipContainerTests);
pest()->extend(ChipDatabaseTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Chip', $lightweightTests));

$filamentIntegrationTests = [
    __DIR__ . '/src/Authz/Unit/SuperAdminCommandTest.php',
    __DIR__ . '/src/CommerceSupport/CommerceHealthWidgetTest.php',
    __DIR__ . '/src/CommerceSupport/CommerceNavigationTest.php',
    __DIR__ . '/src/CommerceSupport/FilamentPermissionTest.php',
    __DIR__ . '/src/CommerceSupport/SupportServiceProviderTest.php',
    __DIR__ . '/src/CommerceSupport/OwnerScopedIdsTest.php',
    __DIR__ . '/src/CommerceSupport/OwnerUiScopeTest.php',
    __DIR__ . '/src/CommerceSupport/VerifiesRecordOwnerContextTest.php',
    __DIR__ . '/src/CommerceSupport/VerifiesRelationManagerOwnerContextTest.php',
    __DIR__ . '/src/CommerceSupport/OctaneLifecycleTest.php',
    __DIR__ . '/src/Communications/NotificationInboxTest.php',
    __DIR__ . '/src/Growth/ExperimentContextSupportTest.php',
    __DIR__ . '/src/Orders/FulfillmentHandlerTest.php',
    __DIR__ . '/src/Rewards/Ledgers/RewardAdminRecipientLabelPostgresTest.php',
    __DIR__ . '/src/Seating/Feature/SeatMapLivewireTest.php',
    __DIR__ . '/src/Seating/Feature/SeatMapInteractionTest.php',
    __DIR__ . '/src/Seating/Feature/SeatOwnershipTest.php',
];

pest()->extend(FilamentTestCase::class)->in(
    'src/FilamentTicketing',
    'src/FilamentSeating',
    'src/FilamentEvents',
    'src/FilamentEngagement',
    'src/FilamentCart',
    'src/FilamentCashier',
    'src/FilamentChip',
    'src/FilamentContacting',
    'src/FilamentGrowth',
    'src/FilamentAuthz',
    'src/FilamentAffiliates',
    'src/FilamentPromotions',
    'src/FilamentCustomers',
    'src/FilamentCommerceSupport',
    'src/FilamentCommunications',
    'src/FilamentPersons',
    'src/FilamentLinks',
    'src/FilamentRewards',
    ...$filamentIntegrationTests,
);

pest()->extend(TestCase::class)->in(
    'src/Addressing/AddressOwnerGuardTest.php',
    'src/Contacting',
    'src/Support',
    'src/References',
    ...commerceDatabaseHarnessPaths(__DIR__ . '/src/CommerceSupport', [...$lightweightTests, ...$filamentIntegrationTests]),
    ...commerceDatabaseHarnessPaths(__DIR__ . '/src/Moderation', $lightweightTests),
);

pest()->extend(TicketingTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Ticketing', $lightweightTests));

pest()->extend(SeatingTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Seating', [...$lightweightTests, ...$filamentIntegrationTests]));

pest()->extend(AuthzTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Authz', $filamentIntegrationTests));

pest()->extend(CheckoutTestCase::class)->in('src/Checkout/*Test.php');

pest()->extend(DocsTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Docs', [...$lightweightTests, __DIR__ . '/src/Docs/Feature/DocumentDeletionTransactionTest.php']));

pest()->extend(DocumentDeletionTransactionTestCase::class)->in('src/Docs/Feature/DocumentDeletionTransactionTest.php');

pest()->extend(EventsTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Events', [__DIR__ . '/src/Events/RecordTicketAffiliateCommissionsActionTest.php']));

pest()->extend(TicketAffiliateCommissionsTestCase::class)->in('src/Events/RecordTicketAffiliateCommissionsActionTest.php');

pest()->extend(EngagementTestCase::class)->in('src/Engagement');

pest()->extend(GrowthTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Growth', $filamentIntegrationTests));

pest()->extend(VouchersTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Vouchers', $lightweightTests));

pest()->extend(CustomersTestCase::class)->in('src/Customers');

pest()->extend(OrdersTestCase::class)->in(...commerceHarnessTestFiles(__DIR__ . '/src/Orders/*Test.php', $filamentIntegrationTests));

pest()->extend(PricingTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Pricing', $lightweightTests));

pest()->extend(PromotionsTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Promotions', $lightweightTests));

pest()->extend(ShippingTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Shipping', $lightweightTests));

pest()->extend(CommunicationsTestCase::class)->in(...commerceHarnessTestFiles(__DIR__ . '/src/Communications/*Test.php', [...$filamentIntegrationTests, __DIR__ . '/src/Communications/FencingTransactionTest.php']));

pest()->extend(FencingTransactionTestCase::class)->in('src/Communications/FencingTransactionTest.php');

pest()->extend(LinksTestCase::class)->in('src/Links');

pest()->extend(RewardsTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Rewards', $filamentIntegrationTests));

pest()->extend(CompositeCheckoutTestCase::class)->in('src/CompositeCheckout');

pest()->extend(CartTestCase::class)->in(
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
    ...commerceDatabaseHarnessPaths(__DIR__ . '/src/Cart/Unit', $lightweightTests),
);

pest()->extend(CartEngineTestCase::class)->in('src/Cart/Feature/Engine');

pest()->extend(CommunicationsEngineTestCase::class)->in('src/Communications/Engine');

pest()->extend(AffiliateNetworkTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/AffiliateNetwork', [__DIR__ . '/src/AffiliateNetwork/AgreementProposalTransactionTest.php', __DIR__ . '/src/AffiliateNetwork/IntegrationSelectionTest.php', __DIR__ . '/src/AffiliateNetwork/Unit/NotificationsTest.php']));

pest()->extend(AgreementProposalTransactionTestCase::class)->in('src/AffiliateNetwork/AgreementProposalTransactionTest.php');
pest()->extend(IntegrationDisabledTestCase::class)->in('src/AffiliateNetwork/IntegrationSelectionTest.php', 'src/AffiliateNetwork/Unit/NotificationsTest.php');

pest()->extend(AffiliatesTestCase::class)->in(
    'src/Affiliates/Feature',
    'src/Affiliates/Integration',
    'src/Affiliates/Unit',
);

pest()->extend(AffiliatesEngineTestCase::class)->in('src/Affiliates/Engine');

pest()->in(
    'src/Affiliates/Feature/PayoutCompletionGuardsTest.php',
    'src/Affiliates/Feature/PayoutReconciliationLeaseTest.php',
    'src/Affiliates/Unit/PayoutHomogeneityTest.php',
    'src/Affiliates/Unit/PayoutProviderIdempotencyTest.php',
    'src/Affiliates/Unit/PayoutReversalLeaseTest.php',
    'src/Affiliates/Unit/PayoutReconciliationServiceTest.php',
    'src/Affiliates/Unit/PayoutStatusGateTest.php',
    'src/Affiliates/Unit/RegressionTest.php',
    'src/FilamentAffiliates/Unit/AffiliatePayoutsTableTest.php',
    'src/FilamentAffiliates/Unit/BulkPayoutActionTest.php',
    'src/FilamentAffiliates/Unit/CreateAffiliatePayoutPageTest.php',
    'src/FilamentAffiliates/Unit/ProcessAffiliatePayoutTest.php',
)->beforeEach(function (): void {
    app()->instance(PayoutSettlementVerifier::class, new FixturePayoutSettlementVerifier);
});

pest()->extend(FilamentAffiliateNetworkTestCase::class)->in('src/FilamentAffiliateNetwork');

pest()->extend(PersonsTestCase::class)->in('src/Persons');

pest()->extend(ProductsTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Products', $lightweightTests));

pest()->extend(JntTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Jnt', $lightweightTests));

pest()->extend(InventoryTestCase::class)->in('src/Inventory');

pest()->extend(TaxContainerTestCase::class)->in(...$taxContainerTests);
pest()->extend(TaxTestCase::class)->in(...commerceDatabaseHarnessPaths(__DIR__ . '/src/Tax', $taxContainerTests));

pest()->extend(FilamentInventoryTestCase::class)->in('src/FilamentInventory');

pest()->extend(FilamentAddressingTestCase::class)->in('src/FilamentAddressing');
pest()->extend(FilamentReferencesTestCase::class)->in('src/FilamentReferences');

pest()->extend(FilamentAuthzTestCase::class)->in('src/FilamentAuthzScoped');

pest()->extend(FeedbackTestCase::class)->in('src/Feedback');

pest()->extend(AddressingGeographyTestCase::class)->in('src/Addressing/Geography', 'FullScale/Addressing');

pest()->extend(AddressingGeographyDataTestCase::class)->in('src/Addressing/GeographyData');

pest()->extend(ReferenceExportTestCase::class)->in('src/Addressing/ReferenceIntegrity');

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

function commerceHarnessTestFiles(string $pattern, array $excluded): array
{
    $files = glob($pattern, GLOB_ERR);

    if ($files === false) {
        throw new RuntimeException('Cannot enumerate test harness files: ' . $pattern);
    }

    return array_values(array_diff($files, $excluded));
}

function commerceDatabaseHarnessPaths(string $directory, array $excluded): array
{
    $entries = glob($directory . '/*', GLOB_ERR);

    if ($entries === false) {
        throw new RuntimeException('Cannot enumerate test harness paths: ' . $directory);
    }

    $paths = [];

    foreach ($entries as $entry) {
        if (in_array($entry, $excluded, true)) {
            continue;
        }

        if (is_dir($entry) && array_any($excluded, static fn (string $path): bool => str_starts_with($path, $entry . DIRECTORY_SEPARATOR))) {
            $paths = [...$paths, ...commerceDatabaseHarnessPaths($entry, $excluded)];
        } else {
            $paths[] = $entry;
        }
    }

    return $paths;
}

expect()->extend('toHaveValidCartStructure', function () {
    return $this->toHaveKeys(['items', 'conditions', 'metadata']);
});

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

function defaultTestOwner(): User
{
    $resolver = app(OwnerResolverInterface::class);

    if (! $resolver instanceof LazyDefaultOwnerResolver) {
        throw new LogicException('The lazy default owner resolver is not bound.');
    }

    return $resolver->owner();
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

pest()->in('src/Customers')->beforeEach(function (): void {
    config()->set('customers.owner.enabled', true);
    config()->set('customers.owner.include_global', false);
});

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

function externalNetworkCommission(string $offerId, string $reference, int $commissionMinor, string $currency, string $eventType = 'purchase'): ExternalCommissionOutcome
{
    $offer = AffiliateOffer::query()->withoutGlobalScopes()->findOrFail($offerId);

    return new ExternalCommissionOutcome((string) $offer->site_id, $reference, $eventType, $commissionMinor, $currency, 'EVID-' . mb_substr(hash('sha256', $reference . ':' . $eventType), 0, 32));
}

function manageNetworkOffer(AffiliateOffer $offer, Affiliate $affiliate): void
{
    $program = AffiliateProgram::create([
        'name' => 'Managed test program ' . $offer->getKey(),
        'status' => ProgramStatus::Active,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'MYR',
        'requires_approval' => false,
    ]);

    AffiliateProgramMembership::create([
        'program_id' => $program->getKey(),
        'affiliate_id' => $affiliate->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => now()->subMinutes(2),
        'approved_at' => now()->subMinute(),
    ]);

    $offer->update(['managed_program_id' => $program->getKey(), 'currency' => 'MYR']);
}
