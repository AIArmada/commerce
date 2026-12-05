# PR #87 — Exhaustive manual test audit

## Scope and methodology

- Started at PR head `4e30730b488cd95b5ca56aab60dba23737957a71` on 2026-12-05; initial manual inventory **2421** files matching `*Test.php` under root `tests/` and `demo/tests/` (includes the additional package discovery test). Starter-template assets outside these executable test roots are excluded. A separate final pass must check nonstandard test filenames, Pest registration and test support/fixtures for unused helpers.
- A file is counted as manually reviewed only when its complete source and assertions are inspected. Prior automated identical-body scans, filename matches and earlier spot checks are **not** credited toward this ledger. Preserve independent regression, security, owner-scope, financial, concurrency, architecture and integration boundaries. Consolidate shared setups where the behavioral contract is unchanged; never delete a distinct negative case solely to improve counts.
- File ledger records the exact blob inspected at this baseline, the disposition and justification. For changed files, recheck the final changed version and CI. New/changed test blobs require reconciliation before completion. Keep all pending rows pending until actually inspected. No production changes.
- Baseline CI run [47444616039](https://github.com/AIArmada/commerce/actions/runs/47444616039): 18/18 PostgreSQL Pest shards, PHPStan, Rector, Dune architecture and affiliate-pdf succeeded; Pint failed in AffiliateConversionModelTest and CartTest. Formatting corrections made with this checkpoint; latest CI required before merge.

## Coverage

Reviewed **20/2421** files; 2401 pending. Full coverage is not claimed.

| Suite | Reviewed | Inventory | Status |
|---|---:|---:|---|
| Addressing | 0 | 337 | Pending |
| AffiliateCashPosting | 0 | 2 | Pending |
| AffiliateNetwork | 0 | 54 | Pending |
| Affiliates | 0 | 135 | Pending |
| Authz | 0 | 18 | Pending |
| Cart | 0 | 101 | Pending |
| Cashier | 0 | 47 | Pending |
| CashierChip | 0 | 62 | Pending |
| Checkout | 0 | 57 | Pending |
| Chip | 0 | 96 | Pending |
| CommerceSupport | 0 | 76 | Pending |
| CommerceSupportEngine | 1 | 1 | Reviewed |
| CommerceSupportMigration | 0 | 2 | Pending |
| Communications | 0 | 34 | Pending |
| CompositeCheckout | 0 | 1 | Pending |
| Contacting | 0 | 13 | Pending |
| Csuite | 1 | 1 | Reviewed |
| Customers | 0 | 26 | Pending |
| demo | 0 | 23 | Pending |
| Docs | 0 | 36 | Pending |
| Engagement | 0 | 21 | Pending |
| Events | 0 | 81 | Pending |
| Feedback | 0 | 15 | Pending |
| FilamentAddressing | 0 | 16 | Pending |
| FilamentAffiliateNetwork | 0 | 10 | Pending |
| FilamentAffiliates | 0 | 42 | Pending |
| FilamentAuthz | 0 | 20 | Pending |
| FilamentAuthzScoped | 0 | 1 | Pending |
| FilamentCart | 0 | 31 | Pending |
| FilamentCashier | 0 | 18 | Pending |
| FilamentCashierChip | 0 | 10 | Pending |
| FilamentChip | 0 | 9 | Pending |
| FilamentCommerceSupport | 0 | 8 | Pending |
| FilamentCommunications | 2 | 2 | Reviewed |
| FilamentContacting | 0 | 4 | Pending |
| FilamentCustomers | 0 | 21 | Pending |
| FilamentDocs | 0 | 31 | Pending |
| FilamentEngagement | 4 | 4 | Reviewed |
| FilamentEvents | 0 | 35 | Pending |
| FilamentFeedback | 5 | 5 | Reviewed |
| FilamentGrowth | 0 | 6 | Pending |
| FilamentInventory | 0 | 13 | Pending |
| FilamentJnt | 0 | 11 | Pending |
| FilamentLinks | 1 | 2 | In progress |
| FilamentMembership | 3 | 3 | Reviewed |
| FilamentOrders | 0 | 13 | Pending |
| FilamentOrganizations | 0 | 5 | Pending |
| FilamentPersons | 0 | 4 | Pending |
| FilamentPricing | 0 | 19 | Pending |
| FilamentProducts | 0 | 18 | Pending |
| FilamentPromotions | 0 | 6 | Pending |
| FilamentReferences | 0 | 3 | Pending |
| FilamentReferrals | 1 | 2 | In progress |
| FilamentRewards | 0 | 4 | Pending |
| FilamentSeating | 0 | 3 | Pending |
| FilamentShipping | 0 | 12 | Pending |
| FilamentSignals | 0 | 17 | Pending |
| FilamentTax | 0 | 14 | Pending |
| FilamentTicketing | 0 | 5 | Pending |
| FilamentVouchers | 0 | 31 | Pending |
| Growth | 0 | 36 | Pending |
| Inventory | 0 | 98 | Pending |
| Jnt | 0 | 57 | Pending |
| Links | 0 | 9 | Pending |
| Membership | 0 | 24 | Pending |
| Moderation | 0 | 9 | Pending |
| Orders | 0 | 72 | Pending |
| Organizations | 0 | 6 | Pending |
| Persons | 0 | 6 | Pending |
| Pricing | 0 | 18 | Pending |
| Products | 0 | 53 | Pending |
| Promotions | 0 | 15 | Pending |
| References | 0 | 7 | Pending |
| Referrals | 0 | 3 | Pending |
| Rewards | 0 | 36 | Pending |
| Seating | 0 | 17 | Pending |
| Shipping | 0 | 73 | Pending |
| Signals | 0 | 70 | Pending |
| Tax | 0 | 31 | Pending |
| tests/Feature | 1 | 1 | Reviewed |
| Ticketing | 0 | 26 | Pending |
| Vouchers | 0 | 56 | Pending |
| VouchersEngine | 1 | 1 | Reviewed |

## File ledger

| File | Reviewed blob | Decision | Reason |
|---|---|---|---|
| `tests/src/Csuite/BundleTest.php` | `02dc14b416c163af78c0c527b9fe18c272ccd436` | Keep | Verifies actual metapackage manifest constraints, provider boot and plugin contracts. |
| `tests/src/FilamentLinks/Arch/PackageArchTest.php` | `87cf4e1b676157375a2ab619eaad51dd0421ca33` | Keep | Package-specific dependency and architecture guard, not interchangeable with another package. |
| `tests/src/FilamentReferrals/Arch/PackageArchTest.php` | `2b8812a3c22ab74220bb335965ab37f3e7eed381` | Keep | Package-specific dependency and architecture guard. |
| `tests/src/VouchersEngine/VoucherSchemaEngineTest.php` | `0464451e038e1d3e9d64f0a7529abf8accf53149` | Keep | Real database uniqueness constraints and structured JSON query positive/negative cases. |
| `tests/src/CommerceSupportEngine/WebhookClaimRaceTest.php` | `97bd68dfbdf686af6ef8c2d172424f79003b1be2` | Keep | Real PostgreSQL concurrency, stale/failed lease replacement and owner isolation; conditional skip is intentional. |
| `tests/Feature/Package/PackageDiscoverabilityTest.php` | `15be5ae819571bdc5ea728cfedb943af15db0964` | Strengthen | Preserve publish/discovery and migration smoke tests; assert the actual Filament config file exists, not just exit status. |
| `tests/src/FilamentCommunications/ResourceTest.php` | `a558743ce8b4586af0b0435f855c0ab8be661983` | Keep | Distinct navigation, resource pages, architecture and retry/view action wiring. |
| `tests/src/FilamentCommunications/RegressionTest.php` | `38050f8df40cdb00d2180042537525583627f8c1` | Consolidate | Default widget and resource registration share an identical panel setup; keep both assertions together. Preserve retry failure variants, cache and filter regressions. |
| `tests/src/FilamentMembership/Feature/ApplicationActionsTest.php` | `79fe0c1a49002b0983c248c99f9d8f5ad94ecc77` | Keep | Approval, rejection, cancellation, foreign and stale application safeguards. |
| `tests/src/FilamentMembership/Feature/DirectMemberActionsTest.php` | `fbc62015b6a79af28a69e179a2ad44098790982e` | Keep | Actual host eligibility, malformed input, normalization and role mutation rejection. |
| `tests/src/FilamentMembership/Unit/RelationManagersTest.php` | `2d9b28d4bcfc5487102562ea5361d53225397ab1` | Keep | Morph identity, auth, role mapping and organization adapter contracts. |
| `tests/src/FilamentFeedback/Unit/FeedbackUiTest.php` | `f38c06f266d3573318310322894a21b1a8c5f2c0` | Keep | View registration, memoization query budget, privacy and projected relationship labels. |
| `tests/src/FilamentFeedback/Unit/NavigationConfigTest.php` | `451aed9478b52c5c5a584b7671acf04101b9271a` | Keep | Config propagation across multiple independent resources. |
| `tests/src/FilamentFeedback/Unit/ResourceSchemasTest.php` | `655c9d59b66847f6f08d0df1251c514b8fa9e195` | Keep | Date filter and record-dependent action placement regressions. |
| `tests/src/FilamentFeedback/Unit/WidgetsTest.php` | `44faa75962e53589cc1d39c4a044de41a79f7cb9` | Keep | Dashboard composition and shared analytics widget rendering. |
| `tests/src/FilamentFeedback/Unit/FeedbackAuditUiTest.php` | `3738bdf7a60db62b3268a62e6de8edbc6fcb8f48` | Keep | Privacy redaction, owner authorization, SQL joins, label integrity and cross-form exclusion. |
| `tests/src/FilamentEngagement/Integration/FollowersRelationManagerExtensibilityTest.php` | `bff9ccb1708c765eda9e2c8db7138e18896c5b1b` | Keep | Explicit public extension-point contract, not just class existence. |
| `tests/src/FilamentEngagement/Integration/PluginSurfaceTest.php` | `dbfe00c8047781454c742c3976617b545a07b126` | Keep | Plugin registration and owner-scoped resource query, distinct from action or cache isolation. |
| `tests/src/FilamentEngagement/Integration/ActionsSecurityTest.php` | `9bf74374c7d470363eadfa7ef86ef74c1250b373` | Keep | Foreign owner action revalidation and separate widget cache ownership. |
| `tests/src/FilamentEngagement/Integration/BulkAndGuestGuardsTest.php` | `2c20bfb595587ab02440f9d846ff52247278fd29` | Keep | Guest and actor capability, chunking, empty input and failure-before-mutation guards. |

## Resume procedure

1. Reconcile inventory against current head using a non-truncated recursive tree. Compare each reviewed blob with the ledger; if changed since review, re-read before counting current coverage.
2. Read pending files by suite, including each complete test body. Compare candidate duplicates against keeper bodies and relevant production contracts; record decision and reason per file. Batch safe changes, then update this ledger in the same commit.
3. Review nonstandard test filenames and test infrastructure; verify all remaining paths are covered, every deletion has a keeper or explicit no-value rationale, and all required CI checks are green. Do not mark audit complete based on automated duplicate scans alone.
