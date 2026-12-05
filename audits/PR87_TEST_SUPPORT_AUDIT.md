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

Remaining: 116 support/configuration files not yet source-reviewed, plus deferred usage verification for retained fixtures and full CI. Do not claim exhaustive support audit until both are resolved. Reconcile against current tree and record changed hashes before marking complete.
