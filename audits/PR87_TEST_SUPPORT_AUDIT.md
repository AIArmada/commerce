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
| `tests/src/FilamentOrders/Fixtures/TestOwner.php` | `5348b94ab00245cbd1becba6351e7d4c780d7c7d` | Retain | Suite-specific owner model identity; do not collapse polymorphic types without verifying consumers. |
| `tests/src/FilamentSeating/Fixtures/TestOwner.php` | `c955b6e24c1b76c7296b074d4941687417d6b1cb` | Retain | Suite-specific owner model identity; do not collapse polymorphic types without verifying consumers. |
| `tests/src/FilamentProducts/Fixtures/TestOwner.php` | `111302efffa39343f4098309f1af31b8470f703d` | Retain | Suite-specific owner model identity; do not collapse polymorphic types without verifying consumers. |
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
