# PR #87 — Test support and configuration audit

Baseline: `ca0660bbb52d50c7a8dbcf36abbe8f62780acb01`. Inventory: 154 non-`*Test.php` blobs in `tests/` and `demo/tests/`, including configuration, migrations, helpers, fixtures and workers. Conventional test coverage is tracked separately in PR87_TEST_MANUAL_AUDIT.md.

This pass read 38 complete source files. Seven redundant/empty Pest configurations removed; one demo configuration simplified. No conventional test declarations or production code changed. Retained fixture source reviews are not proof of usage; explicitly deferred usage checks remain outstanding. Dedicated test configurations are preserved where they differ from root registration. Pending runtime validation.

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/FilamentCashierChip/Pest.php` | `174d7fd709f4ad85548fd2de5cbbfa973033b2a7` | Remove | Empty configuration; no registrations or hooks. |
| `tests/src/FilamentInventory/Pest.php` | `174d7fd709f4ad85548fd2de5cbbfa973033b2a7` | Remove | Empty configuration; specialized base class registered in tests/Pest.php. |
| `tests/src/FilamentAffiliates/Pest.php` | `b8e6add20aed7e99a4c99206de184f04b48e1e19` | Remove | Identical shared TestCase mapping already registered in tests/Pest.php. |
| `tests/src/FilamentCashier/Pest.php` | `b8e6add20aed7e99a4c99206de184f04b48e1e19` | Remove | Identical shared TestCase mapping already registered in tests/Pest.php. |
| `tests/src/FilamentCustomers/Pest.php` | `b8e6add20aed7e99a4c99206de184f04b48e1e19` | Remove | Identical shared TestCase mapping already registered in tests/Pest.php. |
| `tests/src/Inventory/Pest.php` | `e0247599ced7289d43ae6747648f7cf2fdbde32c` | Remove | Identical InventoryTestCase mapping already registered in tests/Pest.php. |
| `tests/src/Customers/Pest.php` | `a2f70e76e5715376c11dcc4b2648ff7dfe8a005e` | Remove | Identical owner enabled/include_global beforeEach already registered in tests/Pest.php. |
| `tests/Pest.php` | `5868862f4b6e2d716d22ff450a4bb2479ce419fc` | Retain | Canonical root suite registration, owner hooks, domain fixtures and notification utilities; retain. |
| `tests/src/FilamentDocs/Pest.php` | `b8e6add20aed7e99a4c99206de184f04b48e1e19` | Retain | Suite-specific base registration not present in root. |
| `tests/src/FilamentFeedback/Pest.php` | `b8e6add20aed7e99a4c99206de184f04b48e1e19` | Retain | Suite-specific base registration not present in root. |
| `tests/src/FilamentPricing/Pest.php` | `b8e6add20aed7e99a4c99206de184f04b48e1e19` | Retain | Suite-specific base registration not present in root. |
| `tests/src/FilamentTax/Pest.php` | `b8e6add20aed7e99a4c99206de184f04b48e1e19` | Retain | Suite-specific base registration not present in root. |
| `tests/src/FilamentVouchers/Pest.php` | `b8e6add20aed7e99a4c99206de184f04b48e1e19` | Retain | Suite-specific base registration not present in root. |
| `tests/src/FilamentChip/Pest.php` | `1cf65e3d586c451d8935fcf5da988abaf79c95f1` | Retain | Specialized local base differs from root; retain. |
| `tests/src/FilamentJnt/Pest.php` | `9dfc137c1305c8b86d115f3357388d50a1c434aa` | Retain | Specialized local test case. |
| `tests/src/FilamentChip/phpunit.xml` | `809706e728bb2fd4c3029e8cb7bd604643e6f136` | Retain | Dedicated suite entrypoint with its own source coverage. |
| `tests/src/FilamentChip/TestCase.php` | `74e22d187961ed6fa30c5c31219c7b4de839fb46` | Retain | Isolated provider registration and database configuration. |
| `tests/src/FilamentCashierChip/TestCase.php` | `acfaa1889b96a567351dd25312e9c08280569868` | Retain | Isolated fake payment lifecycle, schema and panel configuration. |
| `tests/src/FilamentInventory/FilamentInventoryTestCase.php` | `327fb71c820d8d52887515706343814dc8c3d027` | Retain | Extends inventory setup with Filament provider. |
| `demo/tests/TestCase.php` | `53411164c4e7f3abc85700c72e22466464737e74` | Retain | Demo Laravel base test class. |
| `demo/tests/CreatesApplication.php` | `117f0c91c316c41528743d9ed495d9c6d5f94b83` | Retain | Bootstraps the demo application. |
| `tests/src/Events/Helpers.php` | `66a5c05e57510796ef4899f945e3a0d51b08b095` | Retain | Creates real event owner fixture; usage check deferred. |
| `tests/src/Engagement/Helpers.php` | `291b85d47a61d2cd44834567c3f1b071114d7a08` | Retain | Three distinct persisted engagement identities; required from root Pest file. |
| `tests/src/Cashier/Fixtures/ShadowUser.php` | `98700b545de20969e90facf6d6c212a113eeb112` | Retain | Distinct model identity for custom relation/morph boundary; usage check deferred. |
| `tests/src/Cashier/Fixtures/ChiplessBillableUser.php` | `cebb5db138101833d65a0b72a7ef8815307a7c14` | Retain | Separate billable table without CHIP fields; usage check deferred. |
| `tests/src/Cashier/Fixtures/Tenant.php` | `90f0fb7a220f014393079e124a99bfd700a18e9f` | Retain | Dedicated tenant identity and timestamp behavior; usage check deferred. |
| `tests/src/Addressing/ReferenceExportTestCase.php` | `f652705dc3250a2507714737e0f07260c7d394c5` | Retain | Disables test transactions for reference export; registered by root. |
| `tests/src/Cashier/Fixtures/UnscopedRecord.php` | `8c0f410cc05176355588c373dacdd64f1c22d8d9` | Retain | Negative control without owner trait; usage check deferred. |
| `tests/src/Customers/Fixtures/CustomersTestOwner.php` | `c98f8815d331f8af49f84c608a69e5f3d3d1599f` | Retain | Distinct UUID owner fixture; usage check deferred. |
| `tests/src/FilamentOrders/Fixtures/TestOwner.php` | `ae02d766f610f18047b61e7fc09d1b4eda57aaf2` | Retain | Suite-specific owner model identity; do not collapse polymorphic types without verifying consumers. |
| `tests/src/FilamentSeating/Fixtures/TestOwner.php` | `cc442ff3d9a6599fe4b643609ce081f610f7e7c0` | Retain | Suite-specific owner model identity; do not collapse polymorphic types without verifying consumers. |
| `tests/src/FilamentProducts/Fixtures/TestOwner.php` | `d46bcbf0ee2d4eba58a63de412aed0a61d043e2f` | Retain | Suite-specific owner model identity; do not collapse polymorphic types without verifying consumers. |
| `tests/src/Cashier/Fixtures/PlainOwnerScopedRecord.php` | `bd69576e8ee38b5ecd27acae21539951cabd125f` | Retain | Generic owner-scoped record independent of billable models; usage check deferred. |
| `tests/src/CommerceSupport/Fixtures/TestOwner.php` | `71beedf836f802d088be5625700ee6641cd8337b` | Retain | Base UUID owner fixture inherited by several suites. |
| `tests/src/FilamentInventory/Fixtures/TestOwner.php` | `697a0a1aea2f6ff6dc081c3720cc86007000088f` | Retain | Dedicated inventory owner table; usage check deferred. |
| `tests/src/Fixtures/FilamentAddressingPanelUser.php` | `753ee933dc187120af3dfcd43eb5201b11a87a80` | Retain | Panel authorization fixture; usage check deferred. |
| `tests/src/Cashier/Fixtures/ShadowSubscription.php` | `8ae28a1c6b8c04da50f178fe6755a77338f95bd1` | Retain | Custom subscription table and relation to shadow user; usage check deferred. |
| `demo/tests/Pest.php` | `d8b6c294f5ffbedd5b02ea266bf09fa6ac3982cf` | Simplify | Remove unused starter expectation and empty helper; checked all 23 current demo test files for both names. Retain Feature base mapping. |
| `tests/database/migrations/commerce-support/1970_01_01_000008_create_languages_table.php` | `fd5b2173e0f3b21fd7c13641189ef206f4c7f3c9` | Retain | Loads canonical package migration stub; not duplicate schema. |
| `tests/database/migrations/commerce-support/1970_01_01_000010_create_timezones_table.php` | `6bdbbab1549f692b818a1e01c0e6a257b55b24ed` | Retain | Loads canonical package migration stub; not duplicate schema. |
| `tests/database/migrations/commerce-support/1970_01_01_000009_create_currencies_table.php` | `7b44228741265e60ade1fd9629933efd342439ff` | Retain | Loads canonical package migration stub; not duplicate schema. |
| `tests/Support/OctaneEventShims.php` | `64ee66b566a2d7e9ec432cdab9d034dc9f9ed7f8` | Retain | Provides absent optional Octane event types for test dispatch; verify consumers and installed dependency before removal. |
| `tests/src/Fixtures/FilamentReferencesTestPanelProvider.php` | `c7bca76d6c0ff48c4fab8b85393512f2e03869e0` | Retain | Registers references plugin on shared panel. |
| `tests/src/CashierChip/Fixtures/UserFactory.php` | `281d8beccd74155586359eab8ec829b4a564ccf7` | Retain | Factory for package-specific user identity. |
| `tests/src/Fixtures/FilamentAddressingTestPanelProvider.php` | `4e1f4fd89ab2e7fa912890eb0102f5e8a8fdbb1e` | Retain | Registers addressing plugin on shared panel. |
| `tests/src/FilamentAuthz/Fixtures/AuthzUser.php` | `8f85bc125b1eeee8cc4a191fa2104b5783068e3e` | Retain | Independent authz user table and UUID model. |
| `tests/src/Cashier/Fixtures/OwnerKeySubscription.php` | `4742b728e000ca78eaa2d1d53232ee634226b278` | Retain | Custom relation uses email rather than standard owner key. |
| `tests/src/FilamentFeedback/FilamentFeedbackTestCase.php` | `355240457fa5a704d3bdcbef3ed2e43d6ff22131` | Retain | Adds feedback UI provider to specialized feedback base; usage verification needed. |
| `tests/src/Inventory/Fixtures/InventoryItem.php` | `812c9b29f6bc8941f5d371d30b3ff6b53ec2e537` | Retain | Real inventoryable model with dedicated test table. |
| `tests/src/FilamentCashierChip/Fixtures/User.php` | `14563dc79da3412c591318f119fb7fb015870a21` | Retain | CHIP billable contract, trial cast and UUID fixture. |
| `tests/src/CommerceSupport/OwnerResolvers/StaticOwnerResolver.php` | `e4138b6944f5089bf0abe8c25df072af69b3ea46` | Retain | Mutable static owner resolver for lifecycle tests; distinct from fixed instance resolver. |
| `tests/src/FilamentJnt/FilamentJntTestCase.php` | `290dab2cc05e96b122098b43ac1581b9bf16a792` | Retain | Enables carrier webhooks and migrations; registered by local Pest. |
| `tests/src/Membership/Fixtures/TestSubject.php` | `384ab1193a528d82b539476cc3d678c7f22f0512` | Retain | Deletion veto and membership relationship fixture. |
| `tests/src/FilamentOrganizations/FilamentOrganizationsTestCase.php` | `043d80d8686f5c544e6d01eb1c837008944040c9` | Retain | Adds organization UI provider to isolated base. |
| `tests/src/Persons/PersonsTestCase.php` | `48bfbc04153695a1e2dff1b5fba14033c46f3b86` | Retain | Person-specific migration/provider setup; registered by root. |
| `tests/src/CommerceSupport/OwnerResolvers/FixedOwnerResolver.php` | `f656818ea19a64f928d7589fe833ae63f3294077` | Retain | Canonical fixed-instance test resolver. |
| `tests/src/FilamentInventory/Fixtures/TestOwnerResolver.php` | `5c22a55ba8f0b0cabd113eb49975c19ec6d0bdbd` | Candidate | Exact behavioral duplicate of FixedOwnerResolver; candidate to consolidate after verifying every reference on current branch. |
| `tests/src/AffiliateCashPosting/Support/CashPostingRaceWorkerBoot.php` | `200a0be5f64232813247ca38f2a4dcb121785539` | Retain | Concrete harness for independent OS-process worker; not direct Pest test. |
| `tests/Support/Shims/Facades/Livewire/Features/SupportFileUploads/GenerateSignedUploadUrl.php` | `92f5a26b506ff9afb9b20c5ec1e496c44481b8f8` | Retain | Root conditional bootstrap avoids missing real-time facade during CI; retain pending runtime proof. |
| `tests/database/migrations/create_test_products_table.php` | `9ee87e74d371ac597dd5539134b580a1def0d2b4` | Retain | Dedicated test product schema; distinct from production model. |
| `tests/src/FilamentAffiliateNetwork/Fixtures/AffiliateNetworkTestPanelProvider.php` | `cbd356bb2a1ef51f97c6a4bc77e9221c096d8dda` | Retain | Panel with real authentication middleware and affiliate-network plugin. |
| `tests/src/Cashier/Fixtures/OwnerScopedUser.php` | `7b16f83315c341fc54db602c615ccf8b6bbf8424` | Retain | Actual Billable trait and owner-scope configuration. |
| `tests/src/Cashier/Fixtures/OwnerScopedBillableUser.php` | `5701fba216a53e6de86599f1ed59c3810f52d7be` | Retain | Contract-only billable implementation isolates custom relation and owner tests from real gateway calls. |
| `tests/src/FilamentCashier/Fixtures/TenantRecord.php` | `a23e9c97a343f1dac048e4825dc64e08870e2b85` | Retain | UUID record with actual belongs-to relation to tenant billable. |
| `tests/src/FilamentCashier/Fixtures/ChipBillableUser.php` | `384b4bc2f0aed9a22d88063813a8320a45e7892e` | Retain | Distinct native and normalized CHIP payment/invoice shapes and mutation recording; provider boundary. |
| `tests/src/FilamentCashier/Fixtures/TenantBillableUser.php` | `44f30839b36163faeee1d177ef61e34780dc1bd1` | Retain | Owner-scoped tenant fixture with dedicated table and explicit enabled policy. |
| `tests/src/FilamentTicketing/Fixtures/OwnedTicketable.php` | `5a04faba8ca8d29f12eafbc8f8b80b64fc011e4d` | Retain | Owner-scoped ticketable with real morph relations and pricing mode. |

Follow-up at `134bc0d643efc97d20854b6bc5b19b7ee78d4ae2`: 29 additional complete source reviews; 87 support/configuration files remain unread. Retained fixtures and helpers still require usage verification unless a consumer has been identified. FixedOwnerResolver and FilamentInventory TestOwnerResolver are a concrete consolidation candidate; no deletion until all current-branch consumers are accounted for.

Follow-up at `67a8eb59fedf6a30a0247ffb43cb2fbde5ac91a8`: 50 additional complete source reviews. Consolidated the duplicate fixed owner resolver after checking all 16 files in the FilamentInventory subtree and default-branch code search; only three suite consumers needed edits. Root composer autoload maps the shared resolver namespace. Removed three no-value setup fragments. No test assertions or production behavior changed. 37 support files remain unread; fixture usage verification remains pending (default branch search alone does not prove branch-wide absence).

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/Inventory/Fixtures/SerializedInventoryItem.php` | `1b905ecfac84678207b83f7c831229201585cdd1` | Retain | Serial-number trait distinguishes serialized inventory from plain item. |
| `tests/src/Cashier/Fixtures/CustomTupleRecord.php` | `a762998a83248a781ee10fcd5294bdaef3975281` | Retain | Exercises custom owner tuple column configuration. |
| `tests/src/Fixtures/Factories/UserFactory.php` | `8cd16dae0eba8430867f085ae792fc6705b5cafc` | Retain | Shared authenticated user factory with roles-compatible model. |
| `tests/src/FilamentReferences/FilamentReferencesTestCase.php` | `e23ccc4233c4a7764abb15e99a4ff127b846fc3d` | Retain | Replaces default panel provider to register references. |
| `tests/src/Membership/Fixtures/RegistersFakeInvitationChannel.php` | `9f53dfd887e84d86a49ea09c7c9719cd1eefdb09` | Retain | Installs both fake delivery and verifier boundaries. |
| `tests/src/CashierChip/Fixtures/User.php` | `302143b016f99336dd5179008c5a5db990a46e85` | Retain | Factory-enabled UUID CHIP billable model. |
| `tests/src/Membership/Fixtures/FakeInvitationRecipientVerifier.php` | `a6c5eb2982f39eb442df7b8779aded5d5c602753` | Retain | Distinct recipient identity verification and negative cases. |
| `tests/src/CommerceSupport/SupportValidationHook.php` | `7072fc240291088857fb476a28d1d939328ea7a6` | Retain | Normalizes and restores Livewire view error bags; retain pending runtime validation. |
| `tests/src/Jnt/JntTestCase.php` | `a350bbf9764e82af80dc7397d111897313847ba0` | Retain | Real carrier migrations and conditional webhook table bootstrap. |
| `tests/src/Fixtures/Models/User.php` | `71c52c6dfb2f3bcd8b10f9d4d58c611140c3f735` | Retain | Shared role-enabled UUID authenticatable fixture. |
| `tests/src/Organizations/OrganizationsTestCase.php` | `b1c60e5499bc05188c79d86da5494521b4936d66` | Retain | Organization/member provider and migration setup. |
| `tests/database/migrations/create_stock_transactions_table.php` | `5a51b3acdc16b26e4161e7fda88071671112a8e8` | Retain | Dedicated fixture schema; check actual migration consumers before removing. |
| `tests/src/VouchersEngine/VoucherSchemaEngineTestCase.php` | `f58715866110f19a107e10ba1b3dfbf7d5d4ae24` | Retain | Isolated real voucher/promotion migration harness. |
| `tests/src/Feedback/FeedbackTestCase.php` | `063e717dddd6d8c35a90d36b5fe54003310d557e` | Retain | Feedback owner policy and migrations. |
| `tests/src/LivewireTestingServiceProvider.php` | `2a884e4a4052ca111712a393ecb80c5893b1cf4b` | Retain | Initializes error bags on renders and islands; differs from view sharing hook. |
| `tests/src/Membership/Fixtures/FakeInvitationChannel.php` | `d0d4937bfd7393b63dabb29b1c74df7449c570cb` | Retain | Validates E.164 input and records actual delivery requests. |
| `tests/src/Addressing/Geography/Postal/PostalCsvCodeSampledSource.php` | `52464aff02d037e2ba200631a694d21d00886e5f` | Retain | Samples by complete postcode rather than truncating links; preserves primary-link invariant. |
| `tests/src/FilamentAddressing/FilamentAddressingTestCase.php` | `5d6ff767b31c45cc2d1fe795a728974458857b21` | Retain | Enables address/snapshot resources and substitutes panel. |
| `tests/src/FilamentSignals/FilamentSignalsTestCase.php` | `b91ea7c74b699a348bd89198c913b1720c6e0dd6` | Retain | Registers UI providers over signals harness. |
| `tests/database/migrations/create_carts_table.php` | `8f89eab07d30fcca1657bb0c593f1ae7b43b632f` | Retain | Fixture storage schema including version and scope uniqueness; usage verification pending. |
| `tests/src/Inventory/InventoryTestCase.php` | `6c485432cf9c78c10ecaf30e6b0ad4a375c6b6a5` | Simplify | Remove pass-through setUp override; retain actual provider, migrations and dedicated fixture table. |
| `tests/Support/CreativeRaceFilesystemAdapter.php` | `14fb9d95a6a92ef463d4f8eadfe91068083c02ba` | Retain | Independent filesystem synchronization gate for race tests. |
| `tests/src/CompositeCheckout/CompositeCheckoutTestCase.php` | `a1504d67638a4ffc8111d5da971b5c558da15a89` | Retain | Real provider integration including ordering-dependent action registration. |
| `tests/src/CashierChip/CashierChipWithStripeTestCase.php` | `2f8e6da0250c031f788cdeb1859d1317463eaacc` | Retain | Dual-provider migration isolation; distinct from CHIP-only harness. |
| `tests/src/Engagement/Fixtures/EngagementActor.php` | `8404510e4a73a894a1ccc2e5b72f0a055ebbffe6` | Retain | Distinct interaction actor and morph identity. |
| `tests/src/Engagement/Fixtures/EngagementContextSubject.php` | `4a20733c9903bf07947b01d5baa54c1020f40c6b` | Retain | Explicit subscription matching context separate from simple subject. |
| `tests/src/Addressing/AddressingGeographyDataTestCase.php` | `9adfe984901ce78051f999729399b70b9cb2c682` | Retain | Lean no-schema provider harness for data-only geography tests. |
| `tests/src/Rewards/Ledgers/Support/FakeRewardReservationResolver.php` | `d3c28b68fe5b3662f29db372659f48c641f206d1` | Retain | Scripted attestation and key reads preserve reversal negative controls. |
| `tests/src/Rewards/Ledgers/Support/ScriptedPayoutExecutor.php` | `d5764a18bea5f4128678cd622e8940069ccd98ef` | Retain | Queued strict payout outcomes, cancellation/status and settlement recording. |
| `tests/src/Cashier/Fixtures/User.php` | `f09bc2eebc6679dc98761f20d1ad46a164ce29e0` | Retain | Real unified Billable trait with currency and CHIP accessors. |
| `tests/src/Chip/Feature/FeatureTestCase.php` | `4410715bfc374f550c0df9b667a82542a8a7d5b8` | Retain | Provider config, webhook schema and payload signing helper. |
| `tests/src/FilamentAffiliateNetwork/FilamentAffiliateNetworkTestCase.php` | `880f610f777d3ac573b3305d4755a44cd4e25e4f` | Retain | UI provider set and isolated network panel. |
| `tests/src/FilamentReferrals/FilamentReferralsTestCase.php` | `b2d2e1cbfe531491f526d9e538532f77aff38f32` | Retain | Provider substitution, owner fixture binding and package autoload; retain pending autoload review. |
| `tests/src/FilamentCashierChip/Fixtures/TestPanelProvider.php` | `b13462debba870aec1fa19a6fe6d7d1034f11cce` | Retain | Explicit billing feature and middleware setup. |
| `tests/src/Rewards/Core/Support/RewardCoreTestFixtures.php` | `5a7faf7207587fb145f01372453beb31000c4807` | Retain | Valid preset rules/terms and real published version fixture. |
| `tests/src/FilamentChip/Fixtures/TestPanelProvider.php` | `ccf4f3ca6b9f84bd4e3659b9e7ef1c05a559d214` | Simplify | Remove discovery calls to nonexistent test directories and empty widget registration; retain actual plugin, dashboard and middleware. |
| `tests/src/Rewards/Ledgers/Support/InspectingPayoutExecutor.php` | `294145cd4c41e5dd0e0de31e9df1d187c9a3113c` | Retain | Records durable state at external cancel and settlement boundaries; distinct from strict scripted executor. |
| `tests/src/Products/EnsureProductBySlugRaceWorker.php` | `fb1a89955308b7bc5859fd92de2258832b02f0b0` | Retain | Independent worker with validated schema and real concurrent action. |
| `tests/src/Rewards/Support/RewardRaceWorkerBoot.php` | `b554f08f96a5b3864dbf08152bb6a553db6a5498` | Retain | Lean isolated worker providers and reward configuration. |
| `tests/src/AffiliateCashPosting/Support/CashPostingFailureInjector.php` | `b6feb807150c820afde3d57a6d0830df25aec3f5` | Retain | Separate pre-write and post-mutation failure controls for money rollback. |
| `tests/src/Rewards/Ledgers/Support/FakeRewardSourceFactReader.php` | `1aaee674f9e38b1412ee02b12514dd5de3d50ccc` | Retain | Scripted facts with batch/read-count observability. |
| `tests/src/TestPanelProvider.php` | `49f995bd2788ef06526c2549a26bcf8a79ad1304` | Retain | Shared admin panel registration, plugins and middleware. |
| `tests/src/Tax/TaxTestCase.php` | `200b66cf2a359b4a2707bafec5c0a44c3cc6603a` | Simplify | Seed geography and settings; remove duplicate assignment of the same database repository configuration. |
| `tests/src/Chip/Fixtures/WebhookFixtures.php` | `d077df29f6cdb6e03c0062c283acca6bc41870b1` | Retain | Raw fixture decoding, payload override and event creation; usage verification pending. |
| `tests/src/Support/PostgresOrderLockWorker.php` | `cb2365448a70800e16b9f71ff557bd2fb3b19b63` | Retain | Actual independent PDO transaction contention and timeout result. |
| `tests/database/migrations/create_documents_tables.php` | `a903321c8a860290c1f145a6d2a1cbdc907b104f` | Retain | Dedicated document fixture schema; compare actual consumers before deleting. |
| `tests/src/AffiliateCashPosting/Support/FixtureAffiliateAwardPolicy.php` | `79a2fd2ef7d0deab6ac266bdaa2366000f5d5d68` | Retain | Positive/negative host decisions and transaction lock observation. |
| `tests/database/migrations/create_vouchers_tables.php` | `ae68d0a590a350287af6358b7ba87914922a49c3` | Retain | Fixture schema differs from canonical production money/ID layout; potential stale fixture, verify consumers before deletion. |
| `tests/src/Rewards/Ledgers/Support/FakeRewardBenefitCouponFulfillment.php` | `1cf2037234163ad27f9b0f410bee8aeeb70e815d` | Retain | Deterministic issue/usage/revoke boundary with independent negative cases. |
| `tests/src/AffiliateCashPosting/Support/cash-post-race-worker.php` | `886d9f569d1bf53a7604f85986dd11b1b9a330a3` | Retain | Independent process performs real award posting behind start gate. |
| `tests/src/FilamentInventory/Fixtures/TestOwnerResolver.php` | `5c22a55ba8f0b0cabd113eb49975c19ec6d0bdbd` | Remove | Identical implementation to shared FixedOwnerResolver; all three identified consumers migrated. |

Follow-up at `8c3efbbfd6ab61ec9a55ca4d67fe544b14735080`: 15 additional complete support source reviews; 124/146 current files reviewed, 22 remain unread. Fixture usage checks remain outstanding. No conventional test declarations or production code changed.

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/Addressing/AddressingDatabaseTestCase.php` | `127e1a6966d14cff04d480552eaa389e3b2b662c` | Retain | Lean database harness with dedicated owner and model tables; distinct from geography data case. |
| `tests/src/AffiliateNetwork/AffiliateNetworkTestCase.php` | `46fcdc55ad7de20ed1ddeb8dd67d542725abf1d4` | Retain | Isolated network migrations, media and owner fixture. |
| `tests/src/Affiliates/AffiliatesTestCase.php` | `f9a9282d6d5423a8018b6e66b89b8e7fc1cfaae5` | Retain | Distinct affiliate, cart and order fixture scope. |
| `tests/src/Cashier/CashierTestCase.php` | `b0e827f5f4a65c63de5a91c02f194c129816a726` | Retain | Wrapper gateway configuration and independent integer-key billing schema. |
| `tests/src/Engagement/Fixtures/EngagementSubject.php` | `6b10eb9a6af49057ddc71b84ddbc36aea0602bbb` | Retain | Implements seven engagement contracts with distinct morph identity and policy controls. |
| `tests/src/FilamentAuthz/FilamentAuthzTestCase.php` | `4a8122683adc1a942368a2db338a8bf481d638a3` | Retain | Scoped authorization schema and permission configuration. |
| `tests/src/Fixtures/TaxGeography.php` | `364a72fafc717b6902c64bce32e08f745ba6df1b` | Retain | Real geographic reference subsets and special Malaysian territory links. |
| `tests/src/Growth/PresentationTestSupport.php` | `03ce6e00f2cffc12c67057656fe6063c7835ef4b` | Retain | Owner-scoped experiment, identity and request/session fixtures. |
| `tests/src/Signals/SignalsTestCase.php` | `ebd4a08dae14b48589307d292b0ef60418b804e3` | Retain | Lean signals integration with browser middleware and owner policies. |
| `tests/src/Support/PostgresTestDatabase.php` | `ed1366805e029e603b34038f01948f4c44191986` | Retain | Critical disposable database guard, PostgreSQL 19 validation and worker schema isolation. |
| `tests/src/Rewards/Core/RewardCoreRaceWorker.php` | `773bd346847b033cae86a089a95cebe124292680` | Retain | Independent process publishes, enrolls and reaccepts under contention. |
| `tests/src/Rewards/Ledgers/RewardPayoutRaceWorker.php` | `86ea1fe1590cb4981ed429f9f11e80ff601222b7` | Retain | Independent payout request, confirmation and cancellation races. |
| `tests/src/Rewards/Core/Support/RewardCoreWorkerDb.php` | `85d306ca5d6037c9b0079b70855b02774c304b81` | Retain | Similar to ledger harness, but separate database namespace and configuration; candidate for deliberate shared implementation, not deletion. |
| `tests/src/Rewards/Ledgers/Support/RewardLedgerWorkerDb.php` | `c6916b454fbd3717392d92818e486fed6a333ede` | Retain | Distinct ledger namespace, suffix length and explicit timezone; preserve destructive-operation guards. |
| `tests/src/CashierChip/CashierChipTestCase.php` | `ba8140e7b3a57f413f3d26ba9b5532809f834ce9` | Simplify | Use canonical FixedOwnerResolver instead of equivalent anonymous implementation; remove unreachable factory includes (wrong parent path), both factories are present and Composer PSR-4 autoloads them. |

Follow-up at `f846b17dcc7f5d85ed1f53da7da48fdef5dad90b`: all 22 remaining support files inspected (20 source files and two parsed JSON data/configuration files). Current support inventory: 146/146 path/blob pairs reviewed; zero unread. Conventional test inventory unchanged. Three targeted changes: obsolete customer schema repair removed; browser login assertion and persisted postal primary-link identity assertion strengthened. No production files or shard definitions changed. Fixture usage verification and runtime verification remain open; this source audit does not prove absence of branch-wide consumers or equivalence of copied fixture schemas.

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `demo/tests/chrome/affiliate-surfaces.mjs` | `032d018283d7058bebc620823bae0564063c528e` | Simplify/strengthen | Require actual dashboard path rather than any URL containing /admin (including failed login). Retain real-browser flow and money/reversal assertions. |
| `tests/.pest/shards.json` | `0b28edfe2ff3b5bc146ab35c0917bbfc66d321d8` | Retain | Parsed complete generated timing object and metadata; retain shard-balancing data. No manual timing edits; regenerate with measured timings only. |
| `tests/Support/Cart/InMemoryStorage.php` | `10309cf2cd34f1ce7eead0046a01d7961511fb9d` | Retain | Independent revision-aware test double; retain compare-and-swap and merge rollback paths. ArrayObject enumeration and owner partition fidelity merit a separate test-double correctness review. |
| `tests/Support/EngineRace.php` | `e47c338e80d5f2faeb2525316ff4545959561925` | Retain | Actual forked processes, barrier, database reconnection, timeouts and cleanup; retain. |
| `tests/src/Addressing/AddressingGeographyTestCase.php` | `f36b1f027ec7bbcb72094e0fb2f30035f9c15730` | Retain | Country-specific provider setup, persisted geographic relationship and metadata counts; retain. |
| `tests/src/Addressing/Geography/Postal/PostalCsvSamples.php` | `765da1d79039c259d84bdbdf85070b3c92e8599d` | Simplify/strengthen | Retain full structural scan and sampled real importer; assert exact persisted primary-link postcode IDs, not merely source expectations and counts. |
| `tests/src/AffiliateCashPosting/CashPostingTestCase.php` | `601163393b0398f031648121cdabd5f00b7904c2` | Retain | Guarded opt-in independent database and original migrations; preserve committed state needed by race workers. |
| `tests/src/Affiliates/Engine/AffiliatesEngineTestCase.php` | `15a4cccd5e5d45bb38f45b8e8dd3ed9062c3f9ef` | Retain | Per-test schema and independent race-worker connection; preserve isolated affiliate identity race setup. |
| `tests/src/Cart/CartEngineTestCase.php` | `d6c0725af4c0484c66beeb1f4afc960339fd63a5` | Retain | Dedicated database and migration lock with owner fixture and real storage; retain. |
| `tests/src/Cart/Support/InterleavingStorage.php` | `3cfec59267cef2d01c8182eb56cb136b80d7af76` | Retain | Deterministic competing mutation decorator and storage contract; retain. |
| `tests/src/Checkout/CheckoutEngineTestCase.php` | `a0248f4966e3c8e18e0881fd496c05a48677a525` | Retain | Per-test schema, gateway event/charge ledger and guarded teardown; retain. |
| `tests/src/Chip/Fixtures/webhook-purchase-paid.json` | `fb832f03aebb621927fcf70d8429fb4acca91d0e` | Retain | Parsed complete JSON fixture; retains realistic nested paid purchase and payment fields. No provider payload changes. |
| `tests/src/Communications/Engine/CommunicationsEngineTestCase.php` | `431a87472408a419d1bf21b89be221f2f31f2e5d` | Retain | Per-test schema, owner scope and independent race markers; retain ordering-sensitive provider configuration. |
| `tests/src/Membership/MembershipTestCase.php` | `d2bf00ceed5baf832a7d9ad9b96419e82c762c61` | Retain | Membership-specific invite/application lifecycle fixtures, permission registrar reset and fixture schema; retain. |
| `tests/src/Orders/OrdersEngineTestCase.php` | `86dfac4bce38b7faec71fa0f1e11072dbe786da2` | Retain | Independent real-engine payment/refund/outbox setup with early integration switches; retain. |
| `tests/src/Products/ProductsTestCase.php` | `177aabc757052aa7dc671812eabd812d9735a2ff` | Retain | Real product migrations, dedicated media/tag and owner fixtures; retain. |
| `tests/src/Referrals/ReferralsTestCase.php` | `8b228529f961d531667cccce5c63030e32a1db71` | Retain | Explicit referral package autoload (absent from root mappings), lifecycle fixtures and schema; retain. |
| `tests/src/Rewards/Ledgers/RewardLedgerRaceWorker.php` | `830d1980e5ca07e276c0a159acd54549e309fcc0` | Retain | Independent worker with distinct entitlement, point, appeal, correction and milestone operation modes; retain. |
| `tests/src/Rewards/Ledgers/Support/RewardLedgerFixtures.php` | `fc4b9556c535a56db80ea4bdf1bbc75d08bf8dfe` | Retain | Coherent reward policy/consent/source snapshots, lifecycle fixtures and distinct owned/global setup; retain. |
| `tests/src/Signals/SignalsEngineTestCase.php` | `45ba1389cdcb1e50f1e4a540aad76795a89393bf` | Retain | Two physical connections and explicit isolation-level control; retain. |
| `tests/src/Support/PostgresOrderSplitEnvironment.php` | `d28e88b21b47ae516e2b5f46f6e62b23e49b2bb5` | Retain | Separate orders and child databases, real migrations and restoration; retain cross-database regression harness. |
| `tests/src/TestCase.php` | `a524814091924b01098e823f3bf23dd6bdcbb066` | Simplify/strengthen | Remove obsolete is_guest repair: both the loaded canonical customers base migration and local fallback table already define is_guest. Retain remaining fixture schemas pending separate schema-parity verification. |

## Usage verification follow-up

At `d84340f37d34f1e3161519c0e3cc89d10ea14a01`, scanned all 59 Cashier and 96 CHIP PHP files by exact branch blob, the complete 942-file PR patch (only the large audit ledger lacked patch text), and indexed default-branch references for the candidate names. The indexed revision `7d7a6bc7` was one commit ahead of the reported PR base `c78acb5d`; that intervening commit changed five CI/configuration files, with no removed references to the PHP fixture candidates. Verified 26 indexed test migration-loader files on the PR head, root Pest/bootstrap/testbench configuration, and the migration-stub architecture test. The latter scans migration source for JSONB conventions, not runtime loading. No loader for the five top-level test migration candidates was identified; the three commerce-support wrapper migrations are retained. This is scoped source verification plus repository index and full diff evidence, not an exhaustive checkout-wide grep; full runtime CI remains required.

| Removed path | Last reviewed blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/Cashier/Fixtures/OwnerScopedUser.php` | `7b16f83315c341fc54db602c615ccf8b6bbf8424` | Remove | No other reference among all 59 Cashier PHP files; indexed main search returns only declaration; no new reference in full PR patch. |
| `tests/src/Chip/Fixtures/WebhookFixtures.php` | `d077df29f6cdb6e03c0062c283acca6bc41870b1` | Remove | No caller among all 96 CHIP PHP files; main searches for trait and distinctive methods return only declaration; full PR patch adds no references. |
| `tests/src/Chip/Fixtures/webhook-purchase-paid.json` | `fb832f03aebb621927fcf70d8429fb4acca91d0e` | Remove | Only referenced by the removed unused trait; no live webhook assertions changed. |
| `tests/database/migrations/create_carts_table.php` | `8f89eab07d30fcca1657bb0c593f1ae7b43b632f` | Remove | Superseded fixture schema lacks canonical UUID owner tuple, timestamps and lifecycle indexes; root and Cart engine use canonical migrations; no identified loader. |
| `tests/database/migrations/create_documents_tables.php` | `a903321c8a860290c1f145a6d2a1cbdc907b104f` | Remove | Obsolete document_* schema differs from canonical doc_* tables and fields; no identified loader. |
| `tests/database/migrations/create_stock_transactions_table.php` | `5a51b3acdc16b26e4161e7fda88071671112a8e8` | Remove | Unused standalone fixture duplicates root TestCase stock_transactions setup; inventory base loads canonical package migrations. |
| `tests/database/migrations/create_test_products_table.php` | `9ee87e74d371ac597dd5539134b580a1def0d2b4` | Remove | Unused standalone test table migration; active test bases create their own fixture table with the required shape. |
| `tests/database/migrations/create_vouchers_tables.php` | `ae68d0a590a350287af6358b7ba87914922a49c3` | Remove | Obsolete integer IDs and decimal amounts conflict with canonical UUID and integer minor-unit schema; root and voucher engine load canonical migrations. |

Verified live references at the same head (retain): ChiplessBillableUser in `tests/src/Cashier/Unit/GatewaysTest.php`; CustomTupleRecord, OwnerKeySubscription, OwnerScopedBillableUser, PlainOwnerScopedRecord, ShadowSubscription and UnscopedRecord in `tests/src/Cashier/Unit/OwnerScopedQueryTest.php`; CustomersTestOwner in `tests/src/Customers/CustomerResolverTest.php`; FilamentAddressingPanelUser in `tests/src/FilamentAddressing/AddressCanonicalDetailsTest.php`; FilamentFeedbackTestCase in `tests/src/FilamentFeedback/Unit/WidgetsTest.php`. Retain ShadowUser as the ShadowSubscription relationship target. No test declarations or production files changed. Current support inventory expected 138 files; 16 baseline removals accounted for. Further fixture usage and shared root schema parity review remain open.

## Shared schema follow-up

At `76da312613de7777def9e5e912cdbad12ac06d71`, compared the six canonical customer base migrations against root test setup, examined root migration and provider registration, and checked six specialized test bases. Removed the duplicate InventoryTestCase migration registration (the parent already loads that exact directory), and removed the obsolete root-only customer_customer_group pivot. Indexed reference search found only its declaration; all 950 PR file patches were checked for newly added references and none were found. The canonical membership pivot is customer_group_members. Retained the distinct InventoryServiceProvider registration and inventory_test_products fixture. The PersonsTestCase overrides root migration loading, so the six customer fallback definitions are not assumed unreachable; canonical schema replacement and other copied schemas need runtime verification. No conventional test declarations changed.

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/Inventory/InventoryTestCase.php` | `6c485432cf9c78c10ecaf30e6b0ad4a375c6b6a5` | Simplify | Remove redundant migration registration already inherited from root. |
| `tests/src/TestCase.php` | `a524814091924b01098e823f3bf23dd6bdcbb066` | Simplify | Remove unused obsolete customer_customer_group pivot; retain canonical group_members and other fixtures. |

## Fixture and provider follow-up

At `f8e3ad8ad9fdfa9206cda265b6ecadd3351030e8`, scanned all 82 PHP blobs in the Events test subtree against their exact tree hashes. The only createEventOwner reference is its own declaration; the indexed repository search likewise returns only that declaration. No added code references to the function or its file appear in the 950-file PR patch; root Pest and Composer configuration do not load it. Removed this orphaned helper. The three owner subclasses inherit HasUuids from the shared SupportTestOwner; removed redundant trait imports and composition but preserved separate class identities and morph types. Removed duplicate LaravelSettingsServiceProvider registration from TaxTestCase because its parent already registers it. Retained the tax provider and all settings configuration. Verified live indexed references to the Octane shim, Cashier Tenant and FilamentInventory TestOwner; retained them. SupportValidationHook remains a candidate pending exact-source consumer verification. No production code or conventional test declarations changed.

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/FilamentOrders/Fixtures/TestOwner.php` | `ae02d766f610f18047b61e7fc09d1b4eda57aaf2` | Simplify | Inherit UUID trait from shared owner fixture; preserve morph identity. |
| `tests/src/FilamentProducts/Fixtures/TestOwner.php` | `d46bcbf0ee2d4eba58a63de412aed0a61d043e2f` | Simplify | Inherit UUID trait from shared owner fixture; preserve morph identity. |
| `tests/src/FilamentSeating/Fixtures/TestOwner.php` | `cc442ff3d9a6599fe4b643609ce081f610f7e7c0` | Simplify | Inherit UUID trait from shared owner fixture; preserve morph identity. |
| `tests/src/Tax/TaxTestCase.php` | `200b66cf2a359b4a2707bafec5c0a44c3cc6603a` | Simplify | Remove duplicate settings provider registration; preserve tax provider and repository configuration. |
| `tests/src/Events/Helpers.php` | `66a5c05e57510796ef4899f945e3a0d51b08b095` | Remove | No caller in all 82 Events PHP blobs; indexed search and PR diff show no other code reference. |

Current support inventory expected 137 files, with 17 baseline removals. Reference checks remain scoped rather than a checkout-wide grep; runtime validation pending.

## Obsolete root schemas and validation hook follow-up

At `98a137508d31568534a2a9277810d5d4c82c13f6`, exact-source scan of all 80 CommerceSupport PHP blobs found SupportValidationHook only in its own declaration. Indexed repository search likewise returns only that declaration; all 954 PR patches were checked for newly added code references. Root Pest and the active LivewireTestingServiceProvider do not register it. Removed the orphaned hook; retained the active provider and error-bag initialization.

Compared current canonical Cart and Inventory migrations/config against the copied root schemas. The old cart_events and cart_fraud_signals tables have no current canonical migrations or indexed runtime consumers. The old stock_transactions and stock_reservations schemas have been superseded by inventory_movements and inventory_reservations; indexed stock_transactions references are confined to the root fixture, previously removed standalone fixture migration and the legacy discovery test. No new references to any of these four tables in the 954-file PR patch. Removed the four root-only schemas, and corrected the discovery test to check actual inventory migration table names rather than a table fabricated by the test harness. The discovery file is outside the configured phpunit.xml tests/src suite; it is not credited as a conventional test or as verified runtime coverage. Kept the nonidentical cart/customer/order/checkout schemas for further parity checks instead of silently replacing them. No production code changed.

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/TestCase.php` | `a524814091924b01098e823f3bf23dd6bdcbb066` | Simplify | Remove four obsolete root-only tables; canonical inventory migrations already loaded. |
| `tests/Feature/Package/PackageDiscoverabilityTest.php` | `2e0b0276094eddebf5e34cb3b7519202b087df2b` | Correct | Replace obsolete stock_transactions assertion with canonical inventory movement/reservation tables; existing file outside default suite. |
| `tests/src/CommerceSupport/SupportValidationHook.php` | `7072fc240291088857fb476a28d1d939328ea7a6` | Remove | No consumer in 80 exact CommerceSupport files, indexed search or PR code additions; actual Livewire provider retained. |

Expected 136 support files and 18 baseline removals; scoped reference evidence, not complete checkout-wide grep. Runtime validation remains required.

## Inherited configuration follow-up

At `9131ba161c2697452ff9cbb2415c211c55223c69`, inspected all 42 test-base source files for provider, migration and setup inheritance and compared specialized environment configuration with the root. Removed exact duplicate provider/configuration settings from three bases; the distinct authorization team resolver, tenant flags, feedback owner policies and panel substitution remain. The seven permission/user settings in FilamentAuthz were compared directly against the parent, including complete nested arrays. Retained the copied root schemas because specialized bases (notably Persons) can replace migration registration, and nonidentical schemas need separate runtime validation. No test declarations, production files or CI configuration changed. Runtime validation remains required.

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/FilamentAddressing/FilamentAddressingTestCase.php` | `a47b5a29635b4650cedbe7dc1e4e54c704ab04c6` | Simplify | Remove repeated NotificationsServiceProvider registration; inherited registration retained and panel substitution unchanged. |
| `tests/src/Feedback/FeedbackTestCase.php` | `d14e9f7a91c5606824da5a19167788b01b93f564` | Simplify | Remove repeated feedback.owner.enabled setting inherited from root; retain explicit include_global and auto_assign_on_create policies. |
| `tests/src/FilamentAuthz/FilamentAuthzTestCase.php` | `e3d26fd58433ff903641e52db0116b1e1ee9fcd9` | Simplify | Inherit identical permission model, team mode, table, column, cache and user settings; retain distinct AuthzScopeTeamResolver and scope/tenant flags. |

## Cart fixture parity follow-up

At `879a1d7152478d3c46eb974fc8d79c19a6b6163d`, compared all five Cart, five Orders and one Checkout canonical base migrations with the root copies. Eight obsolete Cart collaboration/fraud column names (nine declarations plus two indexes) exist only in test fixture definitions, not canonical migrations. Indexed repository searches at `db26f317f1f965f6c398aa796d23448fd60a9910` and all 958 PR file patches revealed no added code references; the sole missing patch was the large manual audit document. The indexed revision differs from the PR base only in six CI/configuration files. Removed obsolete fields and the affiliate bridge's redundant snapshot schema override. Retained other nonidentical schemas: UUID ownership, timezone/index differences, payment uniqueness and order foreign-key behavior need separate runtime validation. No production code or test declarations changed.

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/TestCase.php` | `99ca8c1d037d70356393366d9c25b35957c3d8d5` | Simplify | Remove obsolete collaboration/fraud columns and indexes from the cart fixtures. |

Reference evidence is indexed source plus PR patch review, not complete checkout-wide grep. Runtime validation required.

## Shared Signals integration schema follow-up

At `93a2d8cd8eba5b4a453f3d8e7f3e49c74aa80ec8`, inspected four Signals integration test files, the isolated Signals base, the full canonical Orders/Checkout base migrations, and Cart condition model test setup. The four Signals fixtures duplicated eight table definitions, with differing subsets of canonical columns. Their tested writes use the common canonical fields; the base loads only Signals migrations. Moved the setup to an opt-in shared method invoking the real two base migrations, preserving local schema reset semantics and leaving unrelated Signals tests unaffected. The Cart condition test already inherits root RefreshDatabase and root creates the conditions table; removed the unused fallback and strengthened the custom table config assertion. All existing test declarations retained; no production files changed. Runtime validation required.

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/Signals/SignalsTestCase.php` | `c7259e0fe428033ff356ba019e68d822b0a003a2` | Simplify | Shared opt-in canonical Orders/Checkout migration fixture for four Signals integration files. |

## Shared owner and permission fixture follow-up

At `5c2cf7c9c9695462bddc191d4348f92d1f77a138`, compared the root and FilamentAuthz user and permission schemas, and seven identical UUID test_owners definitions in five order test files. Extracted opt-in shared UUID owner reset without changing the integer root fixture, and shared user/permission setup with the specialized authorization base. The authorization base still creates its dedicated authz_scopes table and does not invoke unrelated root setup; inherited teams configuration is true. Replaced thirteen equivalent inline fixed/null owner resolvers with FixedOwnerResolver. No production code or test declarations changed. Runtime validation required.

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/TestCase.php` | `4eafc70ec929757ca9dfb7950fa7a3dce0954fc5` | Simplify | Extract reusable schema resets; preserve root fixture behavior. |
| `tests/src/FilamentAuthz/FilamentAuthzTestCase.php` | `e41a1c8e94215b5b321167820b67ae3b27002488` | Simplify | Reuse identical root user/permission schemas; preserve isolated authorization fixture. |
