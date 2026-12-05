# PR #87 — Exhaustive manual test audit

## Scope and methodology

- Started at PR head `4e30730b488cd95b5ca56aab60dba23737957a71` on 2026-12-05; initial manual inventory **2421** files matching `*Test.php` under root `tests/` and `demo/tests/` (includes the additional package discovery test). Starter-template assets outside these executable test roots are excluded. A separate final pass must check nonstandard test filenames, Pest registration and test support/fixtures for unused helpers.
- A file is counted as manually reviewed only when its complete source and assertions are inspected. Prior automated identical-body scans, filename matches and earlier spot checks are **not** credited toward this ledger. Preserve independent regression, security, owner-scope, financial, concurrency, architecture and integration boundaries. Consolidate shared setups where the behavioral contract is unchanged; never delete a distinct negative case solely to improve counts.
- File ledger records the exact blob inspected at this baseline, the disposition and justification. For changed files, recheck the final changed version and CI. New/changed test blobs require reconciliation before completion. Keep all pending rows pending until actually inspected. No production changes.
- Baseline CI run [47444616039](https://github.com/AIArmada/commerce/actions/runs/47444616039): 18/18 PostgreSQL Pest shards, PHPStan, Rector, Dune architecture and affiliate-pdf succeeded; Pint failed in AffiliateConversionModelTest and CartTest. Formatting corrections made with this checkpoint; latest CI required before merge.

- CI run [47490271071](https://github.com/AIArmada/commerce/actions/runs/47490271071) found five formatting failures and two failed persistence assertions in the event pricing observer test. Corrected whitespace and unused import findings and exercised the actual transactional EnsureTicketTypeAction for rejection/rollback; retained both typed exception and absent-row assertions. Direct raw writes invoke the saved observer after persistence, a separate production-hardening concern outside this test-only PR. Revalidate latest head before merge.

- Continuation at baseline `e911d1879f74d7f5177bca3fe98f99f08bee0c63`: screened 100 previously pending files (smallest blobs, then path order) for redundant setup, test declarations and weak assertions. Completed full-source manual review of 18 of these; 82 preliminary screens are not credited as manual coverage. Consolidated eight test files; no files deleted. Preserved distinct security, financial, rollback and provider contract cases. Fresh CI remains required.

- Continuation at baseline `b0952252e26a079d2ad65ebdc0d3950b4635471e`: completed full-source review of 100 previously pending test files, smallest blobs then path order, including the earlier preliminary screens. Consolidated 10 test files and removed 14 redundant test declarations without deleting entire files. Kept distinct provider, financial, authorization, rollback and query-budget cases. Generic smoke and misleading sequential concurrency tests are retained where equivalent independent coverage has not yet been established. Runtime verification remains pending.

- Continuation at baseline `e58ab7ccdae3cc01c4c3750270a5afb5f3ab5d10`: full-source review of 100 additional pending files, smallest blobs then path order. Consolidated 15 test files, removed 25 redundant declarations and 204 net lines; no files deleted. Preserved distinct failure, ownership, financial, provider, concurrency and integration cases. Runtime verification remains pending.

- Continuation at baseline `f0bb8a9d85052b9238e638824f82aadb52dfa485`: full-source review of 100 additional pending files. Updated 15 test files, consolidated 36 declarations and removed 374 net lines. Preserved distinct failure, ownership, financial, provider, concurrency and integration cases. No production changes. Runtime verification remains pending.

- Continuation at baseline `fa59256119569f35d69bfb2b9500c063647a8741`: fetched and preliminarily screened 100 additional pending test files in smallest-blob/path order. Completed full-source review of seven selected files, consolidating 35 Pest declarations and removing 331 net test lines across seven files; 93 preliminary screens are not credited toward manual coverage. Preserved distinct failure, ownership, monetary, provider and integration cases. No production changes. Runtime verification remains pending.

- Completed the remaining 93 full-source reviews of the same 100-file batch. Six additional test files consolidated, removing 9 declarations and 120 net lines. Total batch: 100 files reviewed, 13 files consolidated, 44 declarations and 451 net lines removed. Independent provider, security, transaction, owner isolation, query budget and financial cases retained. CI remains pending.

- Continuation at baseline `20b95026b5e0d8d503e47acd3057375ffd7b1e1a`: completed 100 additional full-source reviews. Consolidated 16 test files, removing 37 redundant test declarations and 392 net test lines. All distinct owner, security, transaction, provider, currency and actual race cases retained. No production changes or complete test-file deletions. Runtime verification pending.

- Continuation at baseline `2f8432e6bf3629aa5565cfc9bf47799885f7659e`: fetched and preliminarily screened 100 pending files in smallest-blob/path order for declarations, obvious duplicates and literal success assertions. Completed full-source review of seven selected files; consolidated four files, removing 52 Pest declarations and 235 net test lines, with no complete file deletions. The remaining 93 preliminary screens are not counted as manual coverage. Preserved distinct financial, provider, authorization and concurrency scenarios. Fresh CI required.

- 40 full-source reviews from the next 100 selected files; 10 test files consolidated, 22 declarations and 116 net lines removed. Remaining selected files are pending full-source review.

- 28 additional full-source reviews from the selected batch; 7 test files consolidated, 11 declarations and 132 net lines removed.

- Final 32 full-source reviews from the selected 100-file batch; four files consolidated, seven declarations and 50 net lines removed. All 100 selected files reviewed in this run.

- Continuation at baseline `cc0dc406c65552f3bd5a009d33474168ae4b571a`: fetched and preliminarily screened the next 100 pending files in smallest-blob/path order; completed full-source review and consolidation of nine selected files, removing 62 Pest declarations and 402 net test lines. The other 91 screens are not credited as manual reviews. No test files deleted or production/workflow changes. Runtime verification remains pending.

- Completed 15 additional full-source reviews of the same selected 100-file batch. Four files consolidated, seven Pest declarations and 108 net test lines removed. Total for selected batch so far: 24 full reviews, 13 files consolidated, 69 declarations and 510 net test lines removed; 76 preliminary screens remain uncredited. No production/workflow changes.

- Continuation at baseline `15ba9e238ff9255628a6850de52b8fa80fec35e7`: completed 21 full-source reviews of the next 100 pending files. Eight files consolidated, 22 Pest declarations and 253 net test lines removed. Preserved distinct failure, ownership, financial, provider, concurrency and integration cases. No production/workflow changes. Runtime verification pending.

- Follow-up: 18 full-source reviews; 6 files changed, 15 redundant declarations removed and one replay assertion strengthened.

- Follow-up: 27 full-source reviews, 8 files changed, 10 redundant declarations and 141 net test lines removed; missing-cart fixture corrected.

- Follow-up: 34 full-source reviews, eight files consolidated, 12 redundant declarations and 160 net test lines removed. Completed the 100-file batch. Runtime verification pending.

- Continuation at baseline `56f6e03410876b96fcbd9c2014abcddce80a02a1`: screened the next 100 pending files in size/path order. Completed full-source review of three (two consolidated inventory model files and one retained J&T carrier enum file), removing 15 net Pest declarations and 203 net test lines. The other 97 preliminary screens are not credited toward manual coverage. Preserved distinct scope, money, variance and carrier-code contracts. Fresh runtime verification required.

- Follow-up on the same 100-file selection: three additional full-source reviews, consolidating 11 Pest declarations and removing 124 net test lines. Replaced deliberate failing sentinels with typed exception assertions plus persisted identity checks. Preserved distinct expiry, stock and state transition boundaries. Total selected batch: six full reviews, five test files changed, 26 redundant declarations and 327 net test lines removed; 94 preliminary screens remain uncredited. CI remains pending.

- Follow-up at baseline `09b333e8505d4f21dad0501663f2b892b7647589`: seven full-source reviews of the outstanding selection, five test files consolidated, 24 net Pest declarations and 298 net test lines removed. Removed overwritten cart fixture keys and unrelated customer setup; permission denials now run under an allowed owner context. Preserved distinct financial, lifecycle and provider boundaries. Runtime verification pending.

- Follow-up at baseline `89234c781238121ee07244440a2de2e0546940fa`: ten further full-source reviews, six files consolidated, 38 net Pest declarations and 298 net test lines removed. Strengthened exact inventory metrics, record identity and allocation priority; consolidated hierarchy and carrier response fixtures, removing a truly duplicated mirrored-offer case. Distinct authorization, lifecycle, fraud, rollback and wire-contract assertions retained. Runtime verification pending.

- Follow-up at baseline `771872cdfabc08b6ae9f934fb01d674c5892e346`: eight full-source reviews, three consolidated files, seven test declarations and 127 net lines removed; five retained.

- Follow-up at baseline `acda42c9c1073c730c625199efcee35dd5cf37fb`: eight full-source reviews, four consolidated files, 16 declarations and 237 net lines removed; four retained.

- Follow-up at baseline `543cdd516af77b97b93149365f1ec0e728106a0d`: eight full-source reviews, four consolidated files, 10 declarations and 145 net lines removed; four retained.

- Follow-up at baseline `b0e6ba7249c12d973dfb60bc93b81494489dd066`: nine full-source reviews, four consolidated files, seven declarations and 113 net lines removed; five retained.

- Follow-up at baseline `fe361112a21012a20831fc470fe0b6e8fb9e9df6`: six full-source reviews, three consolidated files, 20 redundant test declarations and 202 net test lines removed.

- Follow-up at baseline `3a55c8f181a2a202bdc5e9b3cfc5d52087b0f132`: nine full-source reviews, three consolidated files, four redundant test declarations and 56 net test lines removed.

- Follow-up at baseline `0b0771e082187322f665aec4de991735829b4336`: nine full-source reviews, three consolidated files, five redundant test declarations and 143 net test lines removed. CHIP read assertions previously mislabeled as write tests are now accurately described.

- Follow-up at baseline `70b05cc4c38e6b8392458801722e64fb19ca0d0f`: six full-source reviews, three changed files, nine redundant test declarations and 41 net test lines removed.

- Follow-up at baseline `75ee87e10e912cdf4d82750249f523433841e711`: six full-source reviews, four consolidated files, 19 declarations and 107 net lines removed.

- Follow-up at baseline `3a289ca3501cf5ce5eff8128409881004667161c`: fourteen full-source reviews, six consolidated files, 14 declarations and 146 net lines removed; one earlier reviewed cart test formatting correction. Completes the 100-file batch.

- Follow-up at baseline `f6e5bcb1b3d24557c50933c667a6b8ad181608fa`: ten full-source reviews, six edited files, seven net declarations and 86 net lines removed. Fixed overwritten revenue fixture keys and a disabled fraud rule probe that previously populated the wrong key. Runtime validation pending.

- Follow-up at baseline `090cf4c93713add614d63b5f1a38a2e325e5f30d`: ten full-source reviews, seven edited files, 19 net declarations and 240 net lines removed. Added explicit geography export metadata exclusions; preserved independent owner, replay and transaction boundaries. Runtime validation pending.

- Follow-up at baseline `68b0c1df2592ee87e4f73c15ffdd2ffdc176331d`: 10 full-source reviews, five edited files, five redundant declarations and 155 net lines removed. Runtime validation pending.

- Follow-up at baseline `a9f662da895bfcd2507eeabf02c5a6b142e74c09`: 10 full-source reviews, five edited files, 10 redundant declarations and 118 net lines removed. Runtime validation pending.

- Follow-up at baseline `c2527e67b9276f45119e2b49fb2f72baf8ddaa24`: 10 full-source reviews, five edited files, 11 redundant declarations and 108 net lines removed. Strengthened permissive collection and attribute filters. Runtime validation pending.

- Follow-up at baseline `b6a660b34c719841b00b422366a4af03aef7e456`: 10 full-source reviews, five edited files, 10 redundant declarations and 185 net lines removed. Runtime validation pending.

- Follow-up at baseline `72674864e2bcb0829c147a968a9d49b2e407fc72`: 10 full-source reviews, four edited files, 8 redundant declarations and 110 net lines removed. Runtime validation pending.

- Follow-up at baseline `5c047013c09a699659a375f03d8194efe22b0fd3`: 10 full-source reviews, three edited files, 8 redundant declarations and 94 net lines removed. Runtime validation pending.

- Follow-up at baseline `41bbebdb28919fee75d7425fe254965d047e26eb`: 10 full-source reviews, four edited files, 8 redundant declarations and 87 net lines removed. Runtime validation pending.

- Follow-up at baseline `b927fd28800818fea44ba0bf7f050aa09f2ad109`: 10 full-source reviews, seven edited files, 11 redundant declarations and 178 net lines removed. Runtime validation pending.

- Follow-up at baseline `2dc657a127d70d440fb61300144ff0d4c33cae7c`: two additional full-source reviews, five redundant declarations and 110 net test lines removed. Four previously reviewed CommerceSupport files remain pending synchronization with PostgreSQL-only main; no duplicate changes made. Runtime verification pending.

- Follow-up at baseline `03da72a576510dbe1a37410c6a64adf6f715adce`: one additional full-source review (FilamentAffiliates portal), two redundant declarations and 53 net test lines removed. Preserved pre-/post-mount link behavior and state badge values. Runtime verification pending.

- Follow-up at baseline `342e7a4378aace98061f94af94b6a1be09e77284`: all 55 remaining files fetched and screened by exact source blob for repeated closure bodies, shared setup and literal-success assertions. No exact duplicate bodies were detected by the lightweight closure scan; it is not a PHP parser or full manual review. Four files fully reviewed, three edited, 18 redundant declarations and 177 net test lines removed. Strengthened funded payout eligibility negative controls. The other 51 screens are not credited toward manual coverage. CI pending.

- Follow-up at baseline `5ea65ead2b315f7eeceaa2982593a4e8a1f91c66`: six further full-source reviews, one redundant declaration and 10 net lines removed. All 409 country formatter dataset rows across four shards are distinct; retained all. Runtime validation pending.

- Follow-up at baseline `8a19d768e59aa6c0f2f3bad2f3ac3f70b98cf221`: manually inspected both remaining FilamentAffiliateNetwork files, consolidated one test, strengthened zero aggregates and immutable endpoint identity. Two net test lines removed.

- Follow-up at baseline `dab3b6214fa5536e8af40ee6f6a7a68ca58bbaf2`: consolidated 67 repeated Order state test declarations into one persisted fixture per state, retaining every original assertion; 705 net test lines removed.

- Follow-up at baseline `7505e7863ec3432c4df5f83aaae86b8cfbfb8d34`: manually inspected condition model and reward award evaluation; consolidated four tests and strengthened exact query membership and zero-write rejection. 41 net test lines removed.

- Follow-up at baseline `e3c1870dc56aea6b59c032c71a25215829a1ef18`: inspected both country geography datasets and assertion harnesses; 400 distinct canonical source IDs across 145 provider cases and 228 distinct provider label cases retained, plus independent hierarchy and state-override contract tests.

- Follow-up at baseline `8a1a95ec5b822c9c377876bc3a72ab650da33071`: two full-source reviews, two edited files, one redundant declaration and 17 net test lines removed. Current exact-blob coverage: 2,374/2,410; 36 pending. Runtime verification pending.


- Follow-up at baseline `159540bbcc1c8a790f0c0c43063c307ce1e4cdb9`: three full-source reviews, two edited files, 10 net redundant declarations consolidated and 213 net test lines removed; all parameterized scenarios retained. Current exact-blob coverage: 2,377/2,410; 33 pending. Runtime verification pending.

- Follow-up at baseline `53e333d08b1795240a307a76ea4c7082aca7a632`: one full-source review, one edited file, one redundant declaration and 16 net test lines removed. Current exact-blob coverage: 2,378/2,410; 32 pending. Runtime verification pending.

- Follow-up at baseline `710ad8db10758261cbf27deef95c608126dc0e4d`: two full-source reviews, one edited file, 6 net test lines removed. Current exact-blob coverage: 2,380/2,410; 30 pending. Runtime verification pending.

- Follow-up at baseline `48c29eeceaaae1d1e8a01fba0c755abe55fb082f`: one full-source review, one edited file, two redundant declarations and 30 net test lines removed. Current exact-blob coverage: 2,381/2,410; 29 pending. Runtime verification pending.

- Follow-up at baseline `f20b17f2e427bf6dfeb43c2db338be5df5a14249`: one full-source review, one edited file, 4 net test lines removed. Current exact-blob coverage: 2,382/2,410; 28 pending. Runtime verification pending.

- Follow-up at baseline `48dd09e162f8126ba1368347ccac41eb43f87486`: one full-source review, one edited file, three redundant declarations and 65 net test lines removed. Current exact-blob coverage: 2,383/2,410; 27 pending. Runtime verification pending.

- Follow-up at baseline `676589f508160878882fd3f089b3c899ba7b8612`: one full-source review, one edited file, one redundant declaration and 43 net test lines removed. Current exact-blob coverage: 2,384/2,410; 26 pending. Runtime verification pending.

- Follow-up at baseline `04581cbed87d8cbe967cf7f4ba592cc2e1b1879e`: one full-source review, one edited file, one redundant declaration and 47 net test lines removed. Current exact-blob coverage: 2,385/2,410; 25 pending. Runtime verification pending.

- Follow-up at baseline `056b7544829173665480f3f8d068d61b2bbbc37c`: one full-source review, one edited file, four redundant declarations and 72 net test lines removed. Current exact-blob coverage: 2,386/2,410; 24 pending. Runtime verification pending.

- Follow-up at baseline `f0c50149d85140ad9d2db1408ca67e0b45fef846`: one full-source review, one edited file, 5 net test lines removed. Current exact-blob coverage: 2,387/2,410; 23 pending. Runtime verification pending.

- Follow-up at baseline `28c695a46ad13ea387f9beef4a355f9484386f2c`: one full-source review, one edited file, one redundant declaration and 14 net test lines removed. Current exact-blob coverage: 2,388/2,410; 22 pending. Runtime verification pending.

- Follow-up at baseline `26a47211ce8c65821e32d549db74309970bda0e2`: three full-source checkout reviews, one edited file, one redundant declaration and 79 net test lines removed. Current exact-blob coverage: 2,391/2,410; 19 pending. Runtime verification pending.

- Follow-up at baseline `d3d6a37070d767f5fc496873297dc4584b1af706`: one full-source review, one edited file, one redundant declaration and 11 net test lines removed. Current exact-blob coverage: 2,392/2,410; 18 pending. Runtime verification pending.

- Follow-up at baseline `c55ca5f7fd9345970ebbf1fa70ebc73aeaf520df`: one full-source review, retained all distinct order/payment checks. All 28 files outstanding at the start of this continuation were retrieved and screened for identical test bodies and literal-success assertions; screening alone does not count as manual review. Current exact-blob coverage: 2,393/2,410; 17 pending. Runtime verification pending.

- Follow-up at baseline `24ff8b7f0142cabaa05d84669dbb03fbf2829d21`: one full-source review, one redundant declaration and 13 net test lines removed. Current exact-blob coverage: 2,394/2,410; 16 pending. Runtime verification pending.

- Targeted cleanup at baseline `988a1f21e031a0b010194b301aaee8fec74234f7`: normalized-line similarity screening of all 16 remaining files identified repeated Malaysian postal-code fixture loads. In `tests/src/Addressing/Geography/MalaysiaGeographyProviderTest.php` (`2b9b4bcffab3e57880c5c83400131d6040dbe781`), consolidated 11 equivalent primary-lookup declarations into one loop, preserving all 104 unique exact postcode-to-area expectations; removed one repeated assertion for 73400 and 135 net lines. Secondary-area checks remain unchanged. The file remains pending full-source review; no increase in audited-file count. Runtime verification pending.

- Targeted cleanup at baseline `eb468a8b0a9d6344062407fc8470edc7a3df2f2e`: in `tests/src/Checkout/PaymentFlowTest.php` (`7792e83c6eaaf45ea51b13d9dad2dd1acb80eba5`), merged cancel query aliases and redirect session/message checks into a two-case dataset, and removed a literal-renamed duplicate explicit purchasable-attribute test. Removed 3 declarations and 101 net lines; retained both aliases and all behavior checks. File still pending full-source review. Runtime verification pending.

- Follow-up at baseline `8cd0342991bdcfff0a87312eaaf8b5f394a3e1ca`: one full-source review, retained all distinct payment-attempt fencing contracts. Current exact-blob coverage: 2,395/2,410; 15 pending. Runtime verification pending.

- Follow-up at baseline `36306d53db4c3b5861f1af17408cf3424acc0cb3`: one full-source review, retained all distinct rewards authorization contracts. Current exact-blob coverage: 2,396/2,410; 14 pending. Runtime verification pending.

## Coverage

Reviewed **2372/2410** files; 38 pending. Four reviewed CommerceSupport files also require main synchronization before final verification. Full coverage is not claimed.

| Suite | Reviewed | Inventory | Status |
|---|---:|---:|---|
| Addressing | 335 | 337 | In progress |
| AffiliateCashPosting | 1 | 2 | In progress |
| AffiliateNetwork | 54 | 54 | Reviewed |
| Affiliates | 134 | 135 | In progress |
| Authz | 18 | 18 | Reviewed |
| Cart | 100 | 101 | In progress |
| Cashier | 47 | 47 | Reviewed |
| CashierChip | 62 | 62 | Reviewed |
| Checkout | 48 | 57 | In progress |
| Chip | 90 | 94 | In progress |
| CommerceSupport | 76 | 76 | Complete |
| CommerceSupportEngine | 1 | 1 | Reviewed |
| CommerceSupportMigration | 2 | 2 | Reviewed |
| Communications | 33 | 34 | In progress |
| CompositeCheckout | 1 | 1 | Reviewed |
| Contacting | 13 | 13 | Reviewed |
| Csuite | 1 | 1 | Reviewed |
| Customers | 25 | 26 | In progress |
| demo | 23 | 23 | Reviewed |
| Docs | 36 | 36 | Reviewed |
| Engagement | 21 | 21 | Reviewed |
| Events | 79 | 81 | In progress |
| Feedback | 14 | 15 | In progress |
| FilamentAddressing | 16 | 16 | Reviewed |
| FilamentAffiliateNetwork | 10 | 10 | Complete |
| FilamentAffiliates | 42 | 42 | Reviewed |
| FilamentAuthz | 19 | 20 | In progress |
| FilamentAuthzScoped | 1 | 1 | Reviewed |
| FilamentCart | 29 | 31 | In progress |
| FilamentCashier | 18 | 18 | Reviewed |
| FilamentCashierChip | 9 | 10 | In progress |
| FilamentChip | 9 | 9 | Reviewed |
| FilamentCommerceSupport | 8 | 8 | Reviewed |
| FilamentCommunications | 2 | 2 | Reviewed |
| FilamentContacting | 4 | 4 | Reviewed |
| FilamentCustomers | 21 | 21 | Reviewed |
| FilamentDocs | 31 | 31 | Reviewed |
| FilamentEngagement | 4 | 4 | Reviewed |
| FilamentEvents | 35 | 35 | Reviewed |
| FilamentFeedback | 5 | 5 | Reviewed |
| FilamentGrowth | 5 | 6 | In progress |
| FilamentInventory | 13 | 13 | Reviewed |
| FilamentJnt | 11 | 11 | Reviewed |
| FilamentLinks | 2 | 2 | Reviewed |
| FilamentMembership | 3 | 3 | Reviewed |
| FilamentOrders | 13 | 13 | Reviewed |
| FilamentOrganizations | 5 | 5 | Reviewed |
| FilamentPersons | 4 | 4 | Reviewed |
| FilamentPricing | 17 | 17 | Reviewed |
| FilamentProducts | 18 | 18 | Reviewed |
| FilamentPromotions | 6 | 6 | Reviewed |
| FilamentReferences | 3 | 3 | Reviewed |
| FilamentReferrals | 2 | 2 | Reviewed |
| FilamentRewards | 3 | 4 | In progress |
| FilamentSeating | 3 | 3 | Reviewed |
| FilamentShipping | 9 | 9 | Reviewed |
| FilamentSignals | 17 | 17 | Reviewed |
| FilamentTax | 12 | 12 | Reviewed |
| FilamentTicketing | 5 | 5 | Reviewed |
| FilamentVouchers | 31 | 31 | Reviewed |
| Growth | 34 | 36 | In progress |
| Inventory | 98 | 98 | Reviewed |
| Jnt | 57 | 57 | Reviewed |
| Links | 9 | 9 | Reviewed |
| Membership | 24 | 24 | Reviewed |
| Moderation | 9 | 9 | Reviewed |
| Orders | 72 | 72 | Complete |
| Organizations | 6 | 6 | Reviewed |
| Persons | 6 | 6 | Reviewed |
| Pricing | 18 | 18 | Reviewed |
| Products | 53 | 53 | Reviewed |
| Promotions | 14 | 14 | Reviewed |
| References | 7 | 7 | Reviewed |
| Referrals | 2 | 3 | In progress |
| Rewards | 33 | 36 | In progress |
| Seating | 17 | 17 | Reviewed |
| Shipping | 73 | 73 | Reviewed |
| Signals | 68 | 70 | In progress |
| Tax | 30 | 31 | In progress |
| tests/Feature | 1 | 1 | Reviewed |
| Ticketing | 25 | 25 | Reviewed |
| Vouchers | 56 | 56 | Reviewed |
| VouchersEngine | 1 | 1 | Reviewed |

## File ledger

| File | Reviewed blob | Decision | Reason |
|---|---|---|---|
| `tests/src/Csuite/BundleTest.php` | `02dc14b416c163af78c0c527b9fe18c272ccd436` | Keep | Verifies actual metapackage manifest constraints, provider boot and plugin contracts. |
| `tests/src/FilamentLinks/Arch/PackageArchTest.php` | `87cf4e1b676157375a2ab619eaad51dd0421ca33` | Keep | Package-specific dependency and architecture guard, not interchangeable with another package. |
| `tests/src/FilamentReferrals/Arch/PackageArchTest.php` | `2b8812a3c22ab74220bb335965ab37f3e7eed381` | Keep | Package-specific dependency and architecture guard. |
| `tests/src/VouchersEngine/VoucherSchemaEngineTest.php` | `0464451e038e1d3e9d64f0a7529abf8accf53149` | Keep | Real database uniqueness constraints and structured JSON query positive/negative cases. |
| `tests/src/CommerceSupportEngine/WebhookClaimRaceTest.php` | `97bd68dfbdf686af6ef8c2d172424f79003b1be2` | Keep | Real PostgreSQL concurrency, stale/failed lease replacement and owner isolation; conditional skip is intentional. |
| `tests/Feature/Package/PackageDiscoverabilityTest.php` | `a51242e07917b6b73e957bdf8985e124591b9f25` | Strengthen | Preserve publish/discovery and migration smoke tests; assert the actual Filament config file exists, not just exit status. |
| `tests/src/FilamentCommunications/ResourceTest.php` | `a558743ce8b4586af0b0435f855c0ab8be661983` | Keep | Distinct navigation, resource pages, architecture and retry/view action wiring. |
| `tests/src/FilamentCommunications/RegressionTest.php` | `e69562236fa251c607699104c69d6b270fd8fed9` | Consolidate | Default widget and resource registration share an identical panel setup; keep both assertions together. Preserve retry failure variants, cache and filter regressions. |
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
| `tests/src/Organizations/Arch/PackageArchTest.php` | `3432d87a090a6e1073095ea19a8cc71f53538fe8` | Keep | Package-specific architecture constraints. |
| `tests/src/Organizations/Database/MigrationIndexesTest.php` | `094ccd3264df848f30bca6acde667fa4605cf73c` | Keep | Database boundary slug and membership uniqueness, independent of service guards. |
| `tests/src/Organizations/Unit/MiddlewareAliasTest.php` | `95b9d137dd6c1c8c5420331b55ca5b1d6c52fb72` | Keep | Router registration contract, distinct from middleware behavior. |
| `tests/src/Organizations/Unit/RequestCurrentOrganizationResolverTest.php` | `10a5c273debdc6dd9322b7c5dbf7ef47ad75adea` | Keep | Header/query and membership verified resolver behavior. |
| `tests/src/Persons/Database/MigrationIndexesTest.php` | `b0db44c4020e5f8e502219e69f592df5db4de7e9` | Keep | Primary-name replacement and direct uniqueness checks, not merely application guards. |
| `tests/src/Persons/FeaturedPersonTest.php` | `59b8c2ae4a063fd342eeedb725c7aaedf3590b65` | Keep | Featured ordering, explicit positions and re-feature behavior. |
| `tests/src/Persons/IdentityTopologyTest.php` | `6aa413b7877e4844f5131ea300d0c33b2a9857c4` | Keep | Distinct customer link/create/update and missing/omitted person-key semantics. |
| `tests/src/Persons/PersonDataMapperTest.php` | `72179506d9c032d06bba710738d67874e305e957` | Keep | Immutable cross-package DTO contract and serialization. |
| `tests/src/Referrals/Arch/PackageArchTest.php` | `65291f9a7d43f62cbc09c3af322421302db11f12` | Keep | Package-specific architecture and dependency guard. |
| `tests/src/Referrals/InstallationTest.php` | `20d7bbb4c8dc183140ab961a477cc568edd43579` | Keep | Verifies actual migrations executed and configured tables created. |
| `tests/src/FilamentOrganizations/Arch/PackageArchTest.php` | `37090e798e1b8b0b2d5f24b2ba5e36bb98f6fcdc` | Keep | Package-specific architecture guard. |
| `tests/src/FilamentOrganizations/Unit/OrganizationResourceTest.php` | `68664b9025674af54a8266fcbaae8aff8219b679` | Keep | Separate auth, unpersisted actor, domain policy and visibility protections. |
| `tests/src/FilamentOrganizations/Unit/Pages/OrganizationPagesTest.php` | `e6551b045db0b42bbb57a9f870ebe6b762774748` | Consolidate | Remove unused slug fixtures and reduce cap test from 60 to 51 members; retain separate literal wildcard regression. |
| `tests/src/FilamentOrganizations/Unit/RelationManagers/InvitationActionsTest.php` | `7a82e14fe18649eabbb3efc99a4578947b1daf7f` | Keep | Concrete and abstract manager guards are distinct; invitation lifecycle and channel guards. |
| `tests/src/FilamentOrganizations/Unit/RelationManagers/MemberActionsTest.php` | `551ffeeedc30515b4e264baa297fce6c8a7e1940` | Consolidate | Single foreign-member removal is covered by the paired change/remove denial with persisted role assertion. |
| `tests/src/FilamentPersons/TitleAssignmentsRelationManagerTest.php` | `0119fa0b7442fa94afb3e81e3b8131e012449ae1` | Consolidate | One table build verifies color mapping and order column. |
| `tests/src/FilamentPersons/TitleResourceTest.php` | `62bcc89c8778ef503dc952aaf639bab3a47b79c3` | Keep | Optional country integration and configured relationship. |
| `tests/src/FilamentSeating/Architecture/FilamentSeatingArchitectureTest.php` | `bbf8aa629216738ccaeb6e894c8a3d734e72791e` | Keep | Seating-specific architecture and config/plugin contracts. |
| `tests/src/FilamentSeating/Feature/SeatMapsRelationManagerTest.php` | `72e74b0b7f5aa10dacb60752f09d3902df924414` | Keep | Extensible relationship and shared form/table schemas. |
| `tests/src/Organizations/Unit/OrganizationActionsTest.php` | `5be420c8454b544d791d80980adf8530fef7e00e` | Consolidate | Transfer and stale-owner protection share setup; fold private visibility timestamp assertion into state transition. |
| `tests/src/Organizations/Unit/OrganizationLifecycleGuardsTest.php` | `2ce879f1b691f9ed2381f4c99de7c180ffafcaf8` | Consolidate | Private timestamp check folded into OrganizationActionsTest; retain all other transaction and authorization cases. |
| `tests/src/FilamentLinks/LinkResourceTest.php` | `849b4e6d8775fb0caff6cf6933a75115b34845a8` | Keep | Distinct signed URLs, owner queries, protected edit/delete and auth UI paths. |
| `tests/src/FilamentSeating/Feature/SeatMapOwnerScopingTest.php` | `71dee62002a9ed00823da1570809ad09f87998bf` | Keep | Widget scope, page mount, ability, slug, host and global read protections. |
| `tests/src/FilamentPersons/AffiliationsSearchAndExtensibilityTest.php` | `5dfcbf238651856306ca333f7fe1303b689597fe` | Keep | Search query budget, label config, malformed UUID, escaping, cap and owner/global override regressions. |
| `tests/src/FilamentPersons/RelationManagerGuardsTest.php` | `d8df9e707f315b44e33f114d044cc144c5825579` | Keep | Assignment validation, edit self-exclusion, optional institution, cache and UI permission checks. |
| `tests/src/FilamentReferences/Arch/PackageArchTest.php` | `cbea2829fd15728450acc8067158192077328fd2` | Keep | Package-specific architecture constraints. |
| `tests/src/FilamentReferences/ReferenceResourceTest.php` | `6a007e4bd80ffc879e1bd228818aebee410e9774` | Keep | Plugin toggle, readonly capabilities, owner query, contributor allowlist and navigation. |
| `tests/src/FilamentReferences/ReferenceRuntimeTest.php` | `98a76cb1bcae91a6d5a9d4e8d4bdafba4bda862f` | Keep | Livewire CRUD, stale context, bounded media, contributor validation, read-only direct execution and loaded-query budget. |
| `tests/src/FilamentReferrals/FilamentReferralsTest.php` | `6dc20821bd8a5ca16070b002e5877d7605246dbf` | Keep | Distinct create/edit, disabled fulfillment drivers, scoped lists/stats, private token/contact and lifecycle behavior. |
| `tests/src/FilamentTicketing/Architecture/FilamentTicketingArchitectureTest.php` | `ccff10f001dbe25ae548a91381ad89695f18aa68` | Keep | Package-specific architecture and navigation schema. |
| `tests/src/FilamentTicketing/Feature/ResourceOwnerScopeTest.php` | `8264e519e6dd312bc8cef39cb2e1ef790017898b` | Keep | Resource owner queries, UI view and direct child-write boundaries. |
| `tests/src/FilamentTicketing/Feature/TicketTypeRulesTest.php` | `c71e61cc9d89cbc46fc20a11856d46bbe890ee11` | Keep | Monetary rounding, overflow, permissions and quantity limits. |
| `tests/src/FilamentTicketing/Feature/TicketTypesRelationManagerTest.php` | `a0ba2c9f5cad8c0abfc8893fa67b6922976626af` | Keep | Fixed host versus standalone selection, shared table and extensibility. |
| `tests/src/FilamentTicketing/Feature/TicketableGuardTest.php` | `5a0a2076187eb5cdfa0a72887ce80e0b7f19c5f2` | Keep | Distinct malformed, unregistered, foreign, inherited and global host cases. |
| `tests/src/FilamentPromotions/Architecture/PackageArchTest.php` | `0871c1d55c7e08787cc8fa926af94d439f0c6892` | Keep | Package-specific architecture. |
| `tests/src/FilamentPromotions/FilamentPromotionsPluginTest.php` | `489372bcc6e0cb7171181abaaf43e931e7a84887` | Strengthen | Assert resource and widget registration instead of only construction and identifier. |
| `tests/src/FilamentPromotions/PromotionAnalyticsWidgetsTest.php` | `772f9178ad7b05418a7fb7473cde6c83e0abb171` | Keep | Exact monetary aggregates, chart ordering and owner isolation. |
| `tests/src/FilamentPromotions/PromotionIssueGuardsTest.php` | `425edc4c842bae7cf0f70fd8e874773de8c9eabb` | Consolidate | Badge count keeper also verifies query cache and exclusion of inactive promotions; minimize cap fixtures. |
| `tests/src/FilamentPromotions/PromotionOwnerActionGuardTest.php` | `58f010d2b01a68a06a558c6806b04403ece4460a` | Keep | Promotion-specific owner guard integration for foreign, missing and global context. |
| `tests/src/FilamentPromotions/PromotionResourceTest.php` | `f15d25ad8fdb4ede2341a33b1510c3442f54aa71` | Consolidate | Remove duplicate positive badge count; retain null badge, CRUD and issue integration. |
| `tests/src/CommerceSupportMigration/SettingsBaseTableMigrationTest.php` | `40cb209fec822fbac8259f862f9b80d6a0ecc99a` | Relocate | Move unrelated ticket and event pricing assertions to relevant suites; preserve migration behavior. |
| `tests/src/CommerceSupportMigration/SettingsMigrationPathTest.php` | `6ed72c9c03408c4b89c2027a4a3fedfa9c2cf4db` | Keep | Separate process provider ordering and config/route cache integration. |
| `tests/src/Ticketing/Unit/PricingModeResolverTest.php` | `86ca83019054be9f7f4303c418047c8dce92ed2a` | Consolidate | Mixed-mode test now includes direct paid and free ticket assertions from unrelated migration suite. |
| `tests/src/Events/EventModeScopesTest.php` | `5e78ca9dc4da4d9a765a72c585516fefc96a958e` | Consolidate | Preserve preloaded and persisted pricing derivation; one eager-load keeper now checks the exact loaded ticket and paid mode. |
| `tests/src/Moderation/BlockEntityActionTest.php` | `b0f1cd121be3a8b6b5016caa2f6da2469a36b35f` | Consolidate | Persisted explicit action and configurable defaults replace repeated status, metadata and existence checks; actual transaction rollback retained in regression suite where applicable. |
| `tests/src/Moderation/BlockTest.php` | `94cc87a9d3e3212a6fab1f814c65434aeec11a1f` | Consolidate | UUID creation already covered by minimal model case; combine active and expired scope fixtures. |
| `tests/src/Moderation/EnumsTest.php` | `4825882a2d56d0eb0a49835574d5cba27fa659ce` | Keep | Serialized enum values and nonempty labels are public contracts. |
| `tests/src/Moderation/HasBlocksTraitTest.php` | `6889574facaf8097ccf0bc7d14b945e231358646` | Consolidate | Exact unblocked IDs replace duplicate scope query; re-query active relation to avoid false cached pass; retain lifecycle and cross-owner safeguards. |
| `tests/src/Moderation/HasModerationActionsTraitTest.php` | `7995329088fc286f4d7a2e150f56d6e71837e62c` | Keep | Global moderation action and foreign actor rejection through public trait API. |
| `tests/src/Moderation/InstallationTest.php` | `b32ae804ffdd180e91940fc579f57d80ee0bb0da` | Consolidate | Combine config/helper and singleton checks; retain provider boot, model key/table and physical schema/index contracts. |
| `tests/src/Moderation/ModerationActionTest.php` | `b3aff0f6da2bf9f3bd27f507adfadd194e80ea2e` | Consolidate | Minimal persisted action covers generated UUID and nullable actor; retain casts, morphs and custom table. |
| `tests/src/Moderation/OwnerIsolationTest.php` | `579db394a19232856fbfe919df548869c4f12e63` | Keep | Both owner contexts, guarded ownership and separate tenant/global block expiry. |
| `tests/src/Moderation/RegressionTest.php` | `69ae4f9d997cfef64e6fa95dde08e7d1c6a17b32` | Strengthen | Verify only one record after extension; preserve changed reason idempotence, expiry, actor/target guards, cancellation and payload limits. |
| `tests/src/Links/Arch/PackageArchTest.php` | `fcf17c73967f88a9fee86b9934df817ea78de05e` | Keep | Package-specific architecture and dependency boundaries. |
| `tests/src/Links/BrandedLinkTest.php` | `6d58861c005234dbc604273574a199d7324607f8` | Keep | Branded vs short route namespace, malformed handles/styles and click persistence. |
| `tests/src/Links/ConsumerSeamsTest.php` | `53124791e5fb4feccd2eadc2e943b9aa6feb22a6` | Consolidate | Expiry keeper verifies event exclusivity and zero clicks; clarify subject test; retain signed URLs and consumer parameter precedence. |
| `tests/src/Links/FallbackAndSubIdTest.php` | `d3168eb2bc4c2a676ca01b60c379a0d9148a39de` | Consolidate | Sub-ID forwarding and persisted properties share one HTTP request; deactivation gone response covered by lifecycle test; preserve fallback validation. |
| `tests/src/Links/InstallationTest.php` | `17e9152d798b9c8b07c6934068fdb7540cfd19b5` | Keep | Provider, loaded config, physical schema and declared dependency; correct misleading publish test name. |
| `tests/src/Links/LinkLifecycleTest.php` | `58de04598dcbe7364a82dd0e513a89769e2810b7` | Consolidate | Remove redundant expiry HTTP test; strengthen prune to prove exact old/recent row disposition; keep stale counters, limits and rollback. |
| `tests/src/Links/ManageLinksTest.php` | `c010c06f56bb03364fd73f1bb8db7c2076a52220` | Keep | Management action contracts, input validation, deletion hooks, subject immutability and cancelled mutations. |
| `tests/src/Links/OwnerIsolationTest.php` | `534fbf5999ecad1d99b2d5bfbc8ae33e647db45f` | Strengthen | Create a real click before testing owner visibility; assert global deletion actually removed row; preserve context and fallback isolation. |
| `tests/src/Links/RedirectTest.php` | `146d11e74e9edde493fc7edf9e25e2617c304111` | Keep | Different query-byte preservation and precedence paths, bot/privacy behavior, malformed inputs and tracking-failure races. |
| `tests/src/FilamentCommerceSupport/Arch/PackageArchTest.php` | `f3b86e5ab1151e40bb887684fb7803e7923c0934` | Keep | Package-specific architecture and public contract boundaries. |
| `tests/src/FilamentCommerceSupport/AuditsRelatedStateChangesTest.php` | `822aee4cb253c2a789acf03e6c053f2f7cce76e9` | Keep | Audit event old/new snapshots, no-change suppression, contract eligibility and locked frontend state. |
| `tests/src/FilamentCommerceSupport/FilamentCommerceSupportTest.php` | `19e248249ebb56aed28ecdceb62caa930bfa4f30` | Consolidate | Remove weaker disabled plugin registration duplicate; group merge verifies exact existing and added configuration together. |
| `tests/src/FilamentCommerceSupport/ManageCommerceNavigationTest.php` | `7131160edb65a3eaa6f1a612186fc35c2517c1db` | Keep | Settings form canonical group resolution and default hidden state. |
| `tests/src/FilamentCommerceSupport/ManageExchangeRatesTest.php` | `f32cf4de4b4009dfff6bb78c5086f63ae6c79195` | Keep | Distinct permission checks, form/action wiring, storage failures, normalization and immutable exchange history. |
| `tests/src/FilamentCommerceSupport/NavigationConfiguratorLifecycleTest.php` | `2560082fe75bf73ea55841100e83ed2b76d690c4` | Keep | Settings-saved lifecycle and long-lived worker recapture regressions. |
| `tests/src/FilamentCommerceSupport/NavigationRegressionTest.php` | `6e77c40c7f93a80efc65237cac8ab90ff89e0e12` | Consolidate | Search already exercises enum option construction; strengthen malformed sidebar expected structure, preserve registration combinations and validation guards. |
| `tests/src/FilamentCommerceSupport/ReferenceDataResourceSecurityTest.php` | `514ea72447e1f6eef592a1afe640f1bd9ec29ff4` | Keep | Read-only and writable policy, per-resource flags independent of navigation engine. |
| `demo/tests/Feature/BillingOwnerScopingTest.php` | `a67b2593710499c8409068893ccba12032a89423` | Consolidate | Both foreign single-product routes share one product and owners; tracker and absent Stripe endpoints distinct. |
| `demo/tests/Feature/CheckoutDemoModePaymentTest.php` | `3e935d4d6e150a5dc6af248bc629ca5d6c67871b` | Keep | Demo gateway selection, callback/order creation and repeated cart write regression. |
| `demo/tests/Feature/CheckoutGrowthIntegrationTest.php` | `c1fde17cbfefc86d21b0124a923703a42f76695b` | Keep | Experiment rendering without cookie and persisted attribution with cookie are distinct. |
| `demo/tests/Feature/CheckoutIntegrationTest.php` | `30e83bc940c44e04e5164ada86239229ff68faf3` | Keep | Real gateway request composition, exact totals and prepayment isolation; separate voucher payload branch. |
| `demo/tests/Feature/CheckoutSubtotalDisplayTest.php` | `ac9acf3df70dbd59ec247614f66a200959be767f` | Consolidate | Fixed voucher cart and checkout rendering share fixture, keep both view assertions and separate percentage/free shipping branches. |
| `demo/tests/Feature/ExampleTest.php` | `db2797b4e8f3613ba0d1ec0835409d15cdc5a24f` | Keep | Unseeded storefront route smoke case differs from seeded Signals and showcase scenarios. |
| `demo/tests/Feature/FilamentAdminDashboardSmokeTest.php` | `8446b0f63edd48fbe1af7533b4e47ff454bdfbc0` | Keep | Admin dashboard without explicit demo owner session differs from seeded showcase route. |
| `demo/tests/Feature/FilamentAuthzAndDocsNavigationBadgesOwnerScopingTest.php` | `9a1069e44011861465935b000a66fc58159a8599` | Keep | Docs badge counts pending and overdue in host app; single-tenant integration. |
| `demo/tests/Feature/FilamentInventoryAndCustomersNavigationBadgesOwnerScopingTest.php` | `d68f345a5026b555e0c5706321ec9cf2c062cf17` | Keep | Cross-tenant inventory/location/customer counts with asymmetric data. |
| `demo/tests/Feature/FilamentLivewireInterceptMessageShimTest.php` | `d96923796c2c02e02f07bb3afcdd5cd5938b371b` | Keep | Current demo intercept-message shim contract; removing implementation itself is separate scope. |
| `demo/tests/Feature/FilamentOrderResourceOwnerScopingTest.php` | `9630e24ae8bd15067ceccfea1da4971df30ed83c` | Consolidate | Combine badge and list fixtures; no-owner test now uses actual existing records. |
| `demo/tests/Feature/FilamentOrdersAndVouchersNavigationBadgesOwnerScopingTest.php` | `148d5a4f6848b7381e5f7c919c37a4c95a2f6434` | Consolidate | Remove duplicate OrderResource badge; retain fulfillment state count and voucher/wallet integration. |
| `demo/tests/Feature/FilamentPluginNavigationBadgesOwnerScopingTest.php` | `8ef3124756398ad51f30ab5cdc8be3ff5a030e24` | Keep | Host product/cart cross-tenant badges and independent counts. |
| `demo/tests/Feature/FilamentPricingAndAffiliatesNavigationBadgesOwnerScopingTest.php` | `a7deab5e61e003641c3992d62f24cdfc3197b314` | Keep | Promotion and affiliate fraud host badge integration. |
| `demo/tests/Feature/FilamentPromotionsAndDocsShowcaseTest.php` | `b3d54c4571fbd2423de7f8c7621850ddb2346780` | Keep | Seeded storefront admin pages and exact showcase rows. |
| `demo/tests/Feature/FilamentRoleBasedPanelAccessTest.php` | `905058eb38516e84c2fc498e6a0ab54e2727c1d9` | Keep | Roles, widget permissions and direct route denial distinct; role management. |
| `demo/tests/Feature/FilamentWidgetsOwnerScopingTest.php` | `2d634df3389ba8503ec8b5f1dce28e8db3af748e` | Keep | Host widget queries and amount formatting, revenue aggregates. |
| `demo/tests/Feature/MyOrdersOwnerScopingTest.php` | `c6d8756f0a3c06aca5a07db4dc5f663b9db5efed` | Keep | Order list visibility and direct success page foreign/own access. |
| `demo/tests/Feature/OwnerScopingTest.php` | `1d61e48223a747db0a9a903a841acaff738e40ca` | Keep | Demo configured product owner read/write isolation, not identical to package test environment. |
| `demo/tests/Feature/PaymentCallbacksOwnerScopingTest.php` | `07405e002bfad974a3572b319238623e6a3a72af` | Consolidate | Combine denied callback routes, foreign mutation attempt, persisted unchanged status, and own success access. |
| `demo/tests/Feature/PaymentSuccessWebhookSimulationTest.php` | `a2a0a7b8c470344f0d6f30da729c011c35de2eb0` | Keep | Simulated and real purchase replay, persistence and partial payment shipment guard. |
| `demo/tests/Feature/ProductsCategoriesOwnerScopingTest.php` | `0ad1bc9c7febeb60dadae85cc9244f4786908e10` | Keep | Host catalog list, category filter and direct foreign slug access. |
| `demo/tests/Feature/TrackingOwnerScopingTest.php` | `de9fa43e8f80fbfd21a72404a6aa298788a3e271` | Keep | Foreign shipment isolation, order ID search and event location rendering. |

| `tests/src/FilamentContacting/ImporterAuthorizationTest.php` | `5e05a70b752f96edfdabb0ef5d7e16263dafb19e` | Keep | Separate read-only and policy-denial paths across both importers. |
| `tests/src/FilamentContacting/ImporterOwnerIsolationTest.php` | `76b71f5c080b1ee3ebbc551e628947bc42ec93f8` | Keep | Foreign owner row rejection and persisted absence of forged contact. |
| `tests/src/FilamentContacting/RepeaterSchemasTest.php` | `e9278f3898ed5ca888d779dbb249020788919230` | Keep | Phone fill/save/comparison semantics and actual profile link behavior. |
| `tests/src/References/HasReferencePartsTest.php` | `0bb8d6db4f38206a00ac12aa3cb7993caa303ea5` | Consolidate | Single-part lifecycle retains enum/string retrieval, absence, overwrite and removal; multiple-part and label contracts separate. |
| `tests/src/References/ReferencePostgresConcurrencyTest.php` | `84c2e3e4743dadf5e08bc3459bf888dd24f31f52` | Keep | Independent connections prove hierarchy locking without blocking ordinary edits. |
| `tests/src/References/ReferenceTest.php` | `67d6962a0d4a7e19614c78225fe6188f9a9d9710` | Consolidate | Persisted attributes, UUID, strict integer/enum casts and slug lifecycle grouped; owner scope and full subtree media removal retained. |
| `tests/src/FilamentRewards/FilamentRewardsTest.php` | `31d8e1bd0befd63e1f907b4ea2fdd9548b23a8b0` | Consolidate | Remove redundant class existence before page call; combine navigation configuration while retaining scope, authorization and financial APIs. |
| `tests/src/Contacting/Arch/PackageArchTest.php` | `996a05cfe26d725680e8352116cc50d8d7b3be29` | Keep | Package-specific architecture constraints. |
| `tests/src/Contacting/OtherTest.php` | `4081a7b3149dca1a9b8822e518d5573332dfe662` | Keep | Empty link result, migration constraints and mass assignment protections are separate contracts. |
| `tests/src/Contacting/TraitTest.php` | `c82f8481c37a349088669bd431a874ef4e3c9dc3` | Keep | Explicit public trait method surface; defer removal until all method behavior keepers verified. |
| `tests/src/Contacting/NormalizerTest.php` | `0bda8eef7b7fbf3b7608b1deef05a8924953ca6d` | Keep | Different input types, invalid/null and country-aware normalization. |
| `tests/src/Contacting/DiscoverWebsiteSocialProfilesActionTest.php` | `04894c6671dd465d177014c4150ad5d620b8f560` | Keep | Direct/extracted/fetched URLs, driver substitution and credential rejection. |
| `tests/src/FilamentChip/Arch/PackageArchTest.php` | `2af5286d83ae1ce172b6164c0003aad026d04327` | Keep | Package-specific architecture constraints. |
| `tests/src/FilamentChip/Feature/ServiceProviderMacrosTest.php` | `cf8908b59e9180eec1cfb8f2e1d27fcbe9d816c0` | Consolidate | Registration and invocation checks share one provider boot; preserve all four macros. |
| `tests/src/FilamentChip/Unit/BaseChipResourceTest.php` | `ce10d56b48bedda958fd7e287b1cf2b0f8625cc7` | Keep | Scoped badge data, config and polling behavior through base resource. |
| `tests/src/FilamentChip/Unit/FilamentChipPluginTest.php` | `1e479782449ffe3bf58232fef7159ecc898a0840` | Keep | Default registration versus explicit developer-resource list are distinct. |
| `tests/src/FilamentGrowth/DuneBoundaryTest.php` | `f2826c843f092d4a85c17ccba0e7043837858f59` | Keep | Package-specific strict types, host boundary and reverse dependency guard. |
| `tests/src/Promotions/Architecture/PackageArchTest.php` | `cbc44073cd47dc514d2ba5a0c4ec4adb4678eece` | Keep | Package-specific architecture and dependency constraints. |
| `tests/src/Promotions/PromotionTypeEnumTest.php` | `04b292f4b3d13d7c647e3046f6aa78750b376567` | Consolidate | One formatting contract preserves all six exact outputs. |
| `tests/src/Promotions/PromotionModelTest.php` | `387961893609bf42f60c2db606d897d13f0fc969` | Keep | Auditing contract, creation, minimums, usage and stacking; compare remaining persistence cases in later suite pass. |
| `tests/src/Promotions/PromotionModelExtendedTest.php` | `599eaa9e6be3a2d46e734b3c6e830bcecab986e7` | Consolidate | Move both discount rounding and cap regressions from separate file into calculateDiscount group; retain all owner and validation cases. |
| `tests/src/References/ReferenceDeletionTest.php` | `58f0bc8977f61851d1ccbf79b14acc2869d4dd95` | Keep | Independent cancellation, rollback, deferred events, connection, owner context, media preservation and query-budget regressions. |

| `tests/src/Cashier/Unit/BillableTest.php` | `65e6ba0f3f46eb5697503f557839be6a96ba24a3` | Consolidate | Persisted null, active and expired trial states share one user lifecycle. |
| `tests/src/Cashier/Unit/CashierTest.php` | `fe6c8ea71440524663fc5b85b931d254e20de8a7` | Consolidate | One configuration contract and independent deactivation toggles; strengthen resolved manager identity. |
| `tests/src/Cashier/Unit/FacadeTest.php` | `f33a2cab7d10589a9c2a4cacaf123f20a56cdcb2` | Keep | Separate facade forwarding and gateway config/support contract. |
| `tests/src/Cashier/Feature/ServiceProviderTest.php` | `9b39952401ffe824659cc97403bef720a4c75e4d` | Keep | Provider bindings and real migration publish/autoload behavior. |
| `tests/src/Cashier/Unit/GatewayHealthDriverTest.php` | `070b6430a2ba2ad4a3dc0034de314ce5332f2481` | Consolidate | Unconfigured probe and credential fingerprint share driver and config; retain unrelated credential rejection. |
| `tests/src/Cashier/Unit/GatewayManagerStripeIsolationTest.php` | `ffd14aa5d5013d85192455bb78c009f9bff9da7b` | Consolidate | Detector availability and manager support share installed-package contract. |
| `tests/src/Cashier/Unit/GatewayRetrievalExceptionTest.php` | `efe6e274687a00eded50a98b1b8cceaff12f284a` | Keep | Stripe not-found vs transport failure and CHIP transport failure are distinct. |
| `tests/src/Cashier/Unit/ChipCheckoutTest.php` | `3dcfeaff734768fe96e226db0a7037f9515f3971` | Keep | Overdue and released are independent payment state mappings. |
| `tests/src/Cashier/Unit/MassAssignmentTest.php` | `aaab157d224cb1cb171b8ab346854f8db0c277ac` | Keep | Immutable unified DTO boundary, not a framework model test. |
| `tests/src/Cashier/Unit/AdditionalExceptionsTest.php` | `4d90851dba2259b849d9bc547c6024ef99b50c2f` | Consolidate | Exception message and item payload contracts grouped by exception family. |
| `tests/src/Cashier/Arch/PackageArchTest.php` | `7e28419b9f8faab8fb92215fefacde035c651961` | Keep | Package-specific architecture. |
| `tests/src/Authz/Arch/PackageArchTest.php` | `6e116e7a30e13ead310fc69dabde5df91f344696` | Keep | Package-specific architecture. |
| `tests/src/Authz/Unit/SuperAdminCommandTest.php` | `04bb29719d2f784080d48bb8ab3953aca66e0f3b` | Keep | Successful global role assignment and rejected explicit invalid panel with no grant. |
| `tests/src/Checkout/Arch/PackageArchTest.php` | `8e2a67f68e8ea86195864c3db65c83a1a7164e74` | Keep | Package-specific architecture. |
| `tests/src/Checkout/CheckoutSessionActivityCoverageTest.php` | `b74c57d67132529c25059f69c9b1d35acb03c1b5` | Keep | Explicit activity logging contract; compare runtime coverage before considering removal. |
| `tests/src/Checkout/StateTest.php` | `f9ecde7a90f96b03d1a1d183bafdbd95a0e184ac` | Consolidate | Both processing transition permissions share one state instance; stale cast sync retained. |
| `tests/src/Cashier/Unit/CustomerInvoicesQueryTest.php` | `b9d3097d6327a3cc13c0a0b978b6fe167ad12f68` | Keep | Global cross-gateway sort before merged limit. |
| `tests/src/Cashier/Unit/InvoiceCustomerScopeTest.php` | `20088686bbc3340c41956097ecd36670204503f1` | Keep | Customer identity checks and no-provider-call guard for both gateways. |
| `tests/src/Cashier/Unit/StripeInvoicePaginationTest.php` | `8dfd83547013e24216fbbf44dd3b94d15af566fe` | Keep | Bounded cursor pagination beyond 100 and exact Stripe requests. |
| `tests/src/Cashier/Unit/ChipPaymentRedirectTest.php` | `d1f6bbe6d43c1ff8034fa4ce03dd11b8483fbd06` | Keep | Missing/valid CHIP redirect and completed refund DTO contract. |
| `tests/src/Cashier/Unit/StripePaymentRedirectTest.php` | `8e9658e9eced06a59dc151d01389b4eef18e1178` | Keep | Stripe-specific next-action format and missing redirect failure. |
| `tests/src/Cashier/Unit/WebhookEventsTest.php` | `66c6641a8b5ce1cbf7a6e6dfe617ce199ff6eed0` | Consolidate | Preserve payload, gateway, request and both type key mappings plus missing type. |
| `tests/src/Cashier/AdversaryChipGatewayRetrievePaymentTest.php` | `0e1f0d2bcabc04cef974d8eb415daa7d6788e42e` | Keep | Unmocked gateway foreign payment rejection at client boundary. |
| `tests/src/Checkout/BuildCheckoutSessionViewDataTest.php` | `7365403bbb0932da48e4d65c6f1e4d9f1cb20b53` | Keep | View projection and public cart reference fallback are independent. |
| `tests/src/Checkout/CartSnapshotTest.php` | `308af98e84ec306071e4ce9781123c87f5988976` | Keep | Checkout integration captures cart metadata and snapshot structure. |
| `tests/src/Checkout/CheckoutSessionLookupTest.php` | `8f55d35a7cf90ef966c9150a789305b724e3213c` | Keep | Exact owner and order lookup, malformed identifier zero-query guard. |
| `tests/src/Checkout/ContextualCheckoutValidationTest.php` | `3680aecfc0ec5f67327a966b7d1a9d8fee18840c` | Keep | Context selection becomes unavailable after add; real checkout step fails. |
| `tests/src/Checkout/ScopedCapacityCheckoutStepOrderTest.php` | `f8b29082a1f15e3d47fd6eb4d94dc651671ab075` | Keep | Dependency ordering of reservation, payment, order and capacity commit. |
| `tests/src/Checkout/SessionDataTransformerTest.php` | `1580af985fd8879d85785fa59dc464412d8aa7c9` | Keep | Address mapping and empty input handling. |
| `tests/src/Checkout/TaggedPaymentProcessorsTest.php` | `d70a1d1e389ce52b9035f5e0fb9b3f84d086aa69` | Keep | Public optional provider registration seam. |
| `tests/src/Checkout/UnsupportedCallbackTest.php` | `a0fe474b8059ffa528d3dd7b2aae3bd19cc95b1d` | Keep | Unknown callback does not mutate status or compensate. |
| `tests/src/Checkout/ValidatePromoCodeActionTest.php` | `8dd7f4f711cbc00929399f4706b5b9477b595a28` | Keep | Free shipping zero discount, promotion eligibility and expired voucher reasons. |

| `tests/src/Contacting/ContactMethodTest.php` | `e56db39a05655ebd9009515558e74d03718e8216` | Consolidate | Group normalizer dispatch cases without dropping channel inputs; correct mislabeled constructor case. |
| `tests/src/Contacting/ContactSnapshotTest.php` | `848375a2340bdd43439b2c12fa41fbe02f6e0f66` | Strengthen | Read stored contact and social snapshots by ID; verify lineage and source owner. |
| `tests/src/Contacting/ContactingNullRateOwnershipTest.php` | `a42ec563ad82cf2c51d4e60e64501d3bc6cc590c` | Strengthen | Exact expected identities for all three integration reads replace a three-sample nonempty threshold. |
| `tests/src/Contacting/CrossTenantIsolationTest.php` | `9ae1b8d2ced7113fac54839b8510f12c047174e2` | Keep | Both tenants' exact visible IDs and separate raw-model, trait and snapshot write boundaries. |
| `tests/src/Contacting/Database/MigrationIndexesTest.php` | `07cea2d4fe8a8c0ad4a671699f1c2fcf98a955be` | Keep | Direct duplicate-write database constraint and dirty-data preflight distinct from application demotion. |
| `tests/src/Contacting/RegressionTest.php` | `e7fd23ec44474eb2c44c3d3ca6f8da2c37fcd196` | Keep | Independent field preservation, verification, owner isolation, unsafe links, cancellation, rollback and cascade regressions. |
| `tests/src/Contacting/SocialProfileConfigTest.php` | `f4acecc0ac6c3da4094a508862339b730e203f2a` | Consolidate | Each platform dataset exercises complete URL prefix/suffix, build and extraction contract once; preserve noncanonical and malformed URLs. |
| `tests/src/Contacting/SocialProfileTest.php` | `a3049d7369b7751ebc41944c8027087890e3721b` | Strengthen | Verify exact primary record identity and raw DTO URL; preserve direct model update behavior. |
| `tests/src/Promotions/Feature/PromotionsOwnerScopeConsolidationTest.php` | `3d58df08c312e092440715246ef8d10533820a05` | Keep | Read/write scope divergence and atomic mixed-owner deletion batch. |
| `tests/src/Promotions/PromotionCreationRulesTest.php` | `dafb9953338fe21218fa7001491e72f3abba7770` | Strengthen | Check stored creation and compare guarded updates against pre-update attributes, not potentially mutated input. |
| `tests/src/Promotions/PromotionDeactivationTest.php` | `70bcef592fd146a593ccfe669bb67a0d8993a157` | Consolidate | Share ended/live fixtures across public activity attribute, data_get and query scope; preserve disabled and capped behavior. |
| `tests/src/Promotions/PromotionSchemaTest.php` | `ccc8b64479cf2e2db91546f117345e3a1650b27e` | Keep | Scoped schema detection, index structure, direct uniqueness and DB cascade; database engine migration belongs to PR85. |
| `tests/src/Promotions/PromotionListenersTest.php` | `4340fa94422a235488e9973431bd30330a0790cb` | Keep | Distinct paid/free event and foreign-owner usage, plus actual listener registration. |
| `tests/src/Promotions/PromotionServiceBehaviorTest.php` | `c5ac14dbe652bda5942871f72a4a07a24bb53776` | Strengthen | Require positive eligibility before a paid order blocks the promotion; preserve clock and atomic increment regressions. |
| `tests/src/Promotions/PromotionInsightsScopingTest.php` | `511aa034b01839c22d0b0637e38b3a93b63397a0` | Keep | Asymmetric owner counts, reused cache isolation, attribution parsing and missing versus explicit global owner. |
| `tests/src/Promotions/PromotionUsageDedupTest.php` | `7ad935ac513209e683614eefaa958b2aaf70a773` | Keep | Replay idempotence, stamp rollback, global/foreign rules, malformed amounts and same-owner order identity. |
| `tests/src/Promotions/IssueVouchersFromPromotionTest.php` | `31a0034a013b049e291c16d16831f98af5da4ea0` | Keep | Distinct persisted issuance, global and single-tenant contexts, collision retry, connection guard and batch rollback. |
| `tests/src/Promotions/PromotionCustomerLimitTest.php` | `a331ef28bf62a66b9ae2de24e12d7dc4dbafc158` | Consolidate | One guest query covers capped denial and unlimited eligibility; preserve performance, invalid IDs, statuses and allocations. |

| `tests/src/FilamentContacting/RegressionTest.php` | `a2b24cb8dd092b0237aa2494c976d3206e21b258` | Consolidate | Reuse header-action helper, remove unneeded country-filter persistence fixtures and inspect each resolved importer record once; retain UI, policy, owner and URL guards. |
| `tests/src/Events/Architecture/EventsArchitectureTest.php` | `f09793f3c05e867a1b3c5419444c45ba2aa4f7ba` | Consolidate | Remove exact duplicate Pest host-namespace rule from PackageArchTest; preserve wider raw PHP scan including config, resources and institution dependencies. |
| `tests/src/Events/Architecture/PackageArchTest.php` | `3c029fa35e9915c63f877953bc543d9d183d339b` | Keep | Canonical architecture rules including contracts, feature boundaries and host dependency rejection. |
| `tests/src/Events/DefaultEventDisplayTimezoneResolverTest.php` | `84b0879b4a01dab40c2d0cf5e53dee89d88be022` | Keep | Explicit timezone preference versus configured fallback. |
| `tests/src/Events/EloquentEventSearchEngineTest.php` | `1d2036606e5ea7518a8d61610b3f9a23798d0cbd` | Keep | Unsafe sorting fallback and explicit versus default hidden visibility. |
| `tests/src/Events/EventCatalogScopeStartTest.php` | `941b960f567dfdb07d6164ff8fdf4bdf4731e41e` | Keep | Earliest occurrence and unscheduled event under strict attribute access. |
| `tests/src/Events/EventMetadataHelpersTest.php` | `cb029ecb6a0ba07ce66aa2a047cc0f4549ffcfee` | Strengthen | Assert stored title update does not alter metadata identity. |
| `tests/src/Events/EventNotificationDispatcherResolutionTest.php` | `44ee412ec7f67a4beadec867c1a13c3bc3921967` | Keep | Container binding integrates communications dispatcher contract. |
| `tests/src/Events/FulfillmentListenerRegistrationTest.php` | `d0f7d5f0e7da7f66fe7e528d6acccdd079744694` | Keep | Actual event listener registration rather than direct invocation. |
| `tests/src/Events/RecordAgentTicketSaleActionTest.php` | `8a21a6d34176a6c5450e2ec1352d05ea2d1cb4a7` | Keep | Capacity exhaustion independent of available inventory. |
| `tests/src/Events/Regression/AssignmentRequestApprovalGuardTest.php` | `715863836f47a6f69fbc0f2a128ae1c9fb02b322` | Keep | Double approval and stale deleted request are independent. |
| `tests/src/Events/Regression/FreeRegistrationIdempotencyTest.php` | `6b2e731b22a37c8aa39376b98faa2a644f500a6c` | Keep | Idempotent batch identity and single confirmation dispatch. |
| `tests/src/Events/Regression/RefundScopeGuardTest.php` | `58aa4e5fb61365dc54d157dfca9bea0da71cc52b` | Keep | Cross-event refund rejected before authorization. |
| `tests/src/Events/Regression/SelfReferencingTableAliasTest.php` | `83337395d17b6a3a5e0902731178a2a108f71f2e` | Consolidate | Keep per-model table override; duplicate eager-load assertion moved to stronger EventModeScopes keeper. |

| `tests/src/Events/EventOccurrenceCapacityTest.php` | `0e43ea1cf521a7d586bfbfb80fb741ea0c11cb2e` | Keep | Capacity computation with pending, no-show and completed participant statuses. |
| `tests/src/Events/Regression/ClassificationRaceAndUpcomingQueryTest.php` | `b0b73d194e746230025e577aca7e0966b5c5637f` | Keep | Transaction remains usable after duplicate sync and exact next occurrence ordering with exclusion. |
| `tests/src/Events/EventMediaTest.php` | `15e7cc3933a9e49b24c6ed60f987489476089d3e` | Keep | Scope-specific collections, conversion profile, configurable replacement and structured media relationship. |
| `tests/src/Events/MigrationLintTest.php` | `40e39ac56aac08eb9f892d3c3135cc7d3b0b28af` | Consolidate | Scan each migration once for UUID and prohibited schema patterns; retain dedicated index and inherited defaults assertions. |
| `tests/src/Events/OwnershipExceptionsMachineCheckTest.php` | `d2b0a7e4accca2be4b9a4a9e260289051869df9a` | Keep | Exact allowlist of intentionally unscoped event models. |
| `tests/src/Events/EventRegistrationScopeTest.php` | `ce3077e4c0bbcd62a0a2c6d090fcb07ad577b5d4` | Keep | Free/optional, open-door and required predicates plus persistence identity projection. |
| `tests/src/Events/EventChangeChainTest.php` | `0aa9487ed7a756ee47cd5ff32afa82b31cef8395` | Keep | Cancellation log/update without recipients and actual communication dispatch with recipient are distinct. |
| `tests/src/Events/EventTicketTypePricingConsistencyObserverTest.php` | `95c22057aecfc640d32a1e81a4fa63f190244144` | Strengthen | Check exact persisted prices and transactional rollback through EnsureTicketTypeAction after typed exceptions; retain event, occurrence, session and mixed-price boundaries. The saved observer alone executes after INSERT, so raw fixture creation is not an atomic write boundary. |
| `tests/src/Events/Regression/SubmissionConversionAndModerationLockTest.php` | `7718e2a8336fe615cad99c4cc8916f7784fe0e11` | Keep | Duplicate conversion/approval and missing attached event failures. |
| `tests/src/Events/EventLifecycleWorkflowTest.php` | `bf855caebbde4bd11fbd1eed4432e930aa1b5ac0` | Consolidate | Canonical publication keeper and one archive reload; retain all transition and error branches. |
| `tests/src/Events/EventSessionRelationsTest.php` | `56bd87f66c77d80958af3a73a9b824b6223d8d80` | Strengthen | Assert exact relationship IDs and persisted demotion of former primary. |
| `tests/src/Events/BatchCreateOccurrencesActionTest.php` | `f6bb24a797cfdc1348a37fbc1460305ee3f9b35c` | Consolidate | Single three-occurrence batch verifies omitted, explicit and blank ticket-code behavior. |
| `tests/src/Events/Regression/TemplateScopeAndOverrideGuardTest.php` | `47c9699f28a21dea4f8a8606ad9e297e60917c45` | Strengthen | Assert unlisted override is ignored as well as normalized title; retain guarded and foreign-owner rejection. |
| `tests/src/Events/EventCreationTest.php` | `f07b8279b0936231a592efa9dcefa8b7a41d6232` | Consolidate | Draft creation and occurrence identity in one test; duplicate publication moved to lifecycle keeper, cancellation retained. |
| `tests/src/Events/Regression/PromotionAndWaitlistOrderingTest.php` | `14372af7316a523e1733a0a8a9ede098db819700` | Keep | Individual and scope promotion, ordering, capacity and cancelled lifecycle boundaries. |

| `tests/src/Events/ModelFactoryTest.php` | `4cf9098e305053a51c0b29bfa17e20147c379666` | Strengthen | Verify explicit persisted parent identities; reduce excessive randomly generated occurrence fixtures while retaining default and overridden starts and factory/adapter seams. |
| `tests/src/Events/RecordHeadcountLogActionTest.php` | `f8462552a232171e130e36bcfef7b81b208e30d0` | Consolidate | Normal and minimum count persistence share an open-door event; retain independent wrong-mode, non-open-door and cancelled persistence guards. |
| `tests/src/Events/DefaultEventOrderItemFulfillmentResolverTest.php` | `ffbda5f99c76d8e8531668d9e084d4342daa3121` | Keep | Full fulfillment identity, exact participant contact data and order item projection in single-tenant configuration. |
| `tests/src/Events/RecordWalkInActionTest.php` | `311e9ac865e9631105bcaa9a1c4c1e331a348bc4` | Consolidate | Normal and clamped count share event/occurrence fixtures, preserving event dispatch and cancellation guards. |
| `tests/src/Events/VenueAddressAdoptionTest.php` | `5cfdccff35e34587a50ff0ee6cbf6470bf39b2eb` | Consolidate | Canonical address data and pivot owner check from VenueAddressingIntegrationTest; preserve digital absence and event location contracts. |
| `tests/src/Events/SyncEventOrderRegistrationsActionTest.php` | `fc2d7b6b4f141b1a224ba0a757a9d62afbd7ec8a` | Consolidate | Reload each stored state once; retain all repeated paid/free/cancel/refund transitions and unsupported event guards. |
| `tests/src/Events/EventRefundAndTaxonomyExtensionsTest.php` | `68e2c9d284c862bb4bcf6a855a78a550b60767cd` | Keep | Nullable notification routing, active filtered terms, same-request cache invalidation and refund binding/listener. |
| `tests/src/Events/PostgresRegistrationConcurrencyTest.php` | `914c234e6de6965af3ca257493a1dc013682daf2` | Keep | Two genuine PostgreSQL connections, last-place sibling-session lock and post-commit capacity rejection. |
| `tests/src/Events/VenueAddressingIntegrationTest.php` | `2c99dbc43c4129e7e1a04ca344616bdb04247311` | Consolidate | Canonical default address relation covered by richer adoption test; retain configurable pivot and cross-owner attachment safeguards. |
| `tests/src/Events/EventNotificationDispatchTest.php` | `5d4435862bfe60e8711883e69866e4af7c577307` | Keep | Direct dispatcher payload and chain integration with owner mode disabled; owner-enabled chain separately covered. |
| `tests/src/Events/EventPolicyTest.php` | `6300fc4fbad79e919670d90177b6ea4e272681a6` | Keep | Distinct owner, public viewer, registrant, admissions, refund and submission authorization. |
| `tests/src/Events/Regression/GovernanceAuthorizationAndConversionTest.php` | `7db6eb30482e6c14c4ae2d7adac2d6efdca3eb54` | Keep | User actor cancellation and assignment privilege, duplicate pending row and event linkage before listeners. |
| `tests/src/Events/AssignmentRequestActionsTest.php` | `d0c8339ac9f218cbb846e5e93256577812c55877` | Strengthen | Reload request and assignment to verify persisted identities, preserving Customer actor and scoped role sync. |
| `tests/src/Events/FulfillmentListenerOrderLockTest.php` | `77326137dd55a30fb8ca6fac4ebbc25cd4c724f7` | Keep | Terminal-state stale events, real fraud transition, lock transaction, owner mismatch and split connection refusal. |
| `tests/src/Events/EventTaxonomyDeletionTest.php` | `d602d7d247d24b2b7f6e0dd8c57171567ac06cdd` | Keep | Cross-owner subtree protection, unreferenced sibling deletion, hierarchy relations and policy cleanup. |

| `tests/src/Events/Regression/ChangeRecordAndParticipantScopeTest.php` | `619a84e9b9e0460bd476053ef6360209d3ac04f8` | Strengthen | Assert actual added and removed keys, reject caller-supplied participant IDs, verify persisted registration scope without timestamp ordering. |
| `tests/src/Events/Regression/RefundEligibilityAndRetryTest.php` | `0d69ad8aef6eda8a1cf53a30e7a27cee7679560e` | Consolidate | Share event fixture for genuine refund restoration and non-restoration while retaining both states and tenant/deadline regressions. |
| `tests/src/Events/EventNotificationsTest.php` | `dac344c1bd50a947654aafafc1a4db097bf18f96` | Keep | Distinct explicit notification route, welcome and ticket delivery, and queued owner context restoration. |
| `tests/src/Events/Regression/NotificationQueryBoundsTest.php` | `d17bff9c24139c1da96aa4543be9c22820f84d8d` | Keep | Distinct recipient deduplication, query budgets below and beyond batch boundary, and integer recipient identity. |

| `tests/src/Events/EventRegistrationQuestionActionsTest.php` | `87f71bb7fbd10285fad7037ee57cbb60461105ab` | Strengthen | Assert persisted updated choice options and avoid repeated reloads; lifecycle, inherited fields, validation and scoped order remain distinct. |
| `tests/src/Events/PostgresOrderFulfillmentSplitTest.php` | `9277db994f082cd27e3ebd47f92ff26a6b781ac1` | Keep | Real split database/connection and terminal-first cases verify distinct fulfillment, idempotence and transaction boundaries. |
| `tests/src/Events/Regression/SideEffectAndModeInheritanceTest.php` | `3a3a5b9d951c275b55bd3b205be49d282d539d1f` | Strengthen | Verify approval actually succeeds before deliberate rollback, preventing an unrelated exception from satisfying the regression; preserve inherited and cloned policies. |

Removed after full review: `tests/src/Promotions/PromotionDiscountRoundingTest.php` (blob `8c96efa3869dc268ce45f3088431bf70b817e255`); both distinct cases preserved in `PromotionModelExtendedTest.php`. This deleted path is not counted in the current inventory.

| `tests/src/FilamentChip/Feature/AccountTurnoverWidgetTest.php` | `a579cad36f040ee67caca5e4c64f6389db83ecd7` | Keep | Separate cold, warm, full failure, partial failure and company-data owner guards; retain remote-call counts and minor-unit mapping. |
| `tests/src/FilamentCart/Unit/Pages/PagesTest.php` | `88c3069d0919fa5d1d61329559b693b15e3f3306` | Keep | Dashboard navigation configuration is a separate public page contract. |
| `tests/src/FilamentCart/Unit/Resources/ResourcesTest.php` | `f80d601a38bdc1781cdeae008cb551d4c1be4366` | Keep | Checks all three resource registration surfaces; generic cart check overlaps partly with CartResourceConfigTest but item and condition surfaces remain independent. |
| `tests/src/FilamentCart/Feature/Filament/CartResourceConfigTest.php` | `229d8aaa8b6b5d2c46347cceaf07bc16762387ff` | Keep | Actual navigation and route configuration, create denial and interval normalization. |
| `tests/src/FilamentCart/Feature/Widgets/DashboardWidgetsTest.php` | `c8e0df84270883e201950211d8ba1b1f405e3548` | Keep | Uses snapshot subtotal rather than stale conflicting metadata; verifies formatted currency. |
| `tests/src/FilamentCart/Unit/Events/EventsTest.php` | `9e10677ac4726a76c29bbc690f39538ade33bd6a` | Keep | Tests actual scalar snapshot payload across four different event types; cross-package placement merits separate infrastructure review. |
| `tests/src/FilamentCart/Unit/Listeners/ApplyGlobalConditionsStateGuardTest.php` | `13d70c6a025400d784331801103183f5bb8049ca` | Keep | Protects against process-static request state leakage; source guard remains pending comparison with behavioral cart regressions. |
| `tests/src/Chip/Unit/Enums/AdditionalEnumsTest.php` | `da39af578a6e891c5c9abaf678b0a08ab6498d27` | Keep | Rejects undocumented billing event and recognizes purchase events. |
| `tests/src/Chip/Unit/Enums/FpxBankTest.php` | `be2ea36a8e866666030fc878bcbacb7de1726fc1` | Keep | Case normalization and unknown-code rejection. |
| `tests/src/Chip/Unit/Enums/RequestClientDetailTest.php` | `e889fa3529acd27b81bd2d902d7e8e8a9ffa2664` | Keep | Exact provider-facing field values and order. |
| `tests/src/Chip/Unit/Enums/SendInstructionStateTest.php` | `14465e65eb37733afe1557db0677b13d1097c2c0` | Keep | Deletion eligibility positive and terminal-state negative cases. |
| `tests/src/Jnt/Unit/Facades/JntExpressFacadeTest.php` | `38ca8c97f39369a0223e3a26fbdf534790a97abc` | Keep | Actual facade binding and service alias. |
| `tests/src/Jnt/Unit/Cart/ConditionProviderRegistryTest.php` | `a3154e3baa5fd2fc3ae14574f564ba9547cd4eee` | Keep | Cross-package service registration contract. |
| `tests/src/Orders/ConfigurationTest.php` | `b60acbe4db1423f92c40fc5725b6615c34939936` | Keep | Public invoice company contact settings; not a framework assertion. |
| `tests/src/CommerceSupport/Architecture/MonorepoTestLayoutTest.php` | `9329a1c218f5ac7f80143be75ab36bf764a26aeb` | Keep | Monorepo-specific directory boundary. |
| `tests/src/Chip/Unit/Gateways/ChipWebhookHandlerTest.php` | `853f70b7c442bf9cb3b09ec640f6cf5c7edcd8a3` | Keep | Direct DTO signature verification, invalid/missing input, status mappings and related-purchase refund handling; distinct from HTTP request mapper boundary. |
| `tests/src/FilamentPricing/Unit/Resources/PriceListResourceTest.php` | `113006591b4ff4f8675145494e01642620ee4748` | Keep | Actual resource table columns, pages and relation-manager registration. |
| `tests/src/Chip/Unit/FacadesAndGatewaysTest.php` | `13e6ea9cf5fbf74d2dc957a918f9b7d261525933` | Consolidate | Co-locate real facade bindings; parameterize all eight HTTP request event-type cases, including blocked status and original missing-ID cases; preserve signature forwarding, parsed payload, metadata and refund. |
| `tests/src/FilamentTax/Unit/Resources/TaxResourcesTest.php` | `0b7cdcfeac8830ece688d738a3d04955ac8d085d` | Consolidate | Parameterize class, rate and zone forms, exact column and page expectations; retain zone relation-manager contract. |
| `tests/src/FilamentPricing/Unit/Resources/PriceListResource/RelationManagers/RelationManagersTest.php` | `10b091a92253108fedff2569fb8851872b9c8097` | Consolidate | Build each real manager table once and retain form, columns and morph eager-load assertions. |

Removed after full review: `tests/src/Chip/Unit/Facades/ChipFacadeTest.php` (blob `9d8fe9623b420030695621236e1d46d8c63a59db`); assertions retained in `tests/src/Chip/Unit/FacadesAndGatewaysTest.php`.

Removed after full review: `tests/src/Chip/Unit/Facades/ChipSendFacadeTest.php` (blob `7415f2736cd9efb92728c46bdab62e2cd1a9faff`); assertions retained in `tests/src/Chip/Unit/FacadesAndGatewaysTest.php`.

Removed after full review: `tests/src/FilamentTax/Unit/Resources/TaxClassResourceTest.php` (blob `8046306ebd4e929a87fd7ca8cda2f1f0f6111641`); assertions retained in `tests/src/FilamentTax/Unit/Resources/TaxResourcesTest.php`.

Removed after full review: `tests/src/FilamentTax/Unit/Resources/TaxRateResourceTest.php` (blob `06a4b68c26c0e12b1060335611ff2228e1079731`); assertions retained in `tests/src/FilamentTax/Unit/Resources/TaxResourcesTest.php`.

Removed after full review: `tests/src/FilamentTax/Unit/Resources/TaxZoneResourceTest.php` (blob `db0f92f6fa70aefd47f09cc15a61678f69bbfe92`); assertions retained in `tests/src/FilamentTax/Unit/Resources/TaxResourcesTest.php`.

Removed after full review: `tests/src/FilamentPricing/Unit/Resources/PriceListResource/RelationManagers/PricesRelationManagerTest.php` (blob `359905d6b7b87c9fe5408d6c7f9e1b4966f17356`); assertions retained in `tests/src/FilamentPricing/Unit/Resources/PriceListResource/RelationManagers/RelationManagersTest.php`.

Removed after full review: `tests/src/FilamentPricing/Unit/Resources/PriceListResource/RelationManagers/TiersRelationManagerTest.php` (blob `12130cb32b193f687fc8bba1b2f3a06dfd4e2ac6`); assertions retained in `tests/src/FilamentPricing/Unit/Resources/PriceListResource/RelationManagers/RelationManagersTest.php`.

Removed after full review: `tests/src/FilamentPricing/Unit/Resources/PriceListResource/RelationManagers/RelationTableEagerLoadTest.php` (blob `79219e848406de99eabc6ab6d8000c50d6f7e39e`); assertions retained in `tests/src/FilamentPricing/Unit/Resources/PriceListResource/RelationManagers/RelationManagersTest.php`.

| `tests/src/FilamentTax/Arch/PackageArchTest.php` | `10b8939501f56a06c4bab61a168c43d9f09b4a79` | Keep | Package-specific architecture, strict types, forbidden debugging and host dependencies. |
| `tests/src/FilamentTax/Feature/OwnerScopingTest.php` | `9d12159308f4fdbbacf5530498539f0c1ebd19d9` | Keep | Distinct scoped resource and badge reads, certificate path/download guard and global write prohibition. |
| `tests/src/FilamentTax/Unit/FilamentTaxPluginTest.php` | `be8c80d3fbdf7f7a2d72317cf576e4eb02308f70` | Keep | Exact enabled and disabled registration payloads; not merely plugin existence. |
| `tests/src/FilamentTax/Unit/Policies/TaxExemptionPolicyStateTest.php` | `1a538a24027fa03d8c3dde050f79a49065ea8d04` | Keep | Lifecycle-dependent mutation, approval, rejection, renewal and download policy outcomes. |
| `tests/src/FilamentTax/Unit/Support/FilamentTaxAuthzTest.php` | `95f8594e9989dc99cdf9421a6b3c2af7edd9c8ac` | Keep | Guest and authenticated denial and grant at actual page and action boundaries. |
| `tests/src/FilamentTax/Unit/Support/ValidateExemptableEntityActionTest.php` | `0ec0d5c4a5c35a8778a57ab5d24ab1742fb57084` | Keep | Integer IDs, canonical aliases, missing/unregistered/foreign entities and host-approved global models. |
| `tests/src/FilamentTax/Unit/Widgets/TaxStatsWidgetTest.php` | `fb48eeeea7ce9af130e70c91fbaa228fc386b121` | Keep | Exact active counts excluding inactive/expired/unregistered entities; separate aggregate query budget. |
| `tests/src/FilamentTax/Unit/Widgets/ZoneCoverageWidgetTest.php` | `1f4a0514fcfe250854144d82cf4aadb03ef704b9` | Keep | Real zone/rate rendering, count and percentage format. |
| `tests/src/FilamentTax/Feature/RegressionTest.php` | `5a43a16f902b96d2585f5f70c99b2c489ae73453` | Consolidate | Move repeated expiring badge fixture, cache and widget eager-loading checks to the shared expiring exemption test; retain resource eager loads, authorization, validation, owner and country preset regressions. |
| `tests/src/FilamentTax/Unit/Resources/TaxExemptionResourceTest.php` | `66b0527ba36ce4b5f2bac71e1dcb2930ad37f75c` | Strengthen | Combine table and route contract with real column names; relocate overlapping badge fixture while preserving private certificate upload and forged entity guard. |
| `tests/src/FilamentTax/Unit/Widgets/ExpiringExemptionsWidgetTest.php` | `bf08ca840c51188d562fd2fa29f5fb7b07d2aa0a` | Consolidate | One fixture checks exact expiring identity, exclusion of later/pending/rejected/revoked/expired/unregistered exemptions, eager loading, badge count/color and zero-query cache hit; restore log/cache in finally. |

| `tests/src/FilamentPricing/Feature/CrossTenantIsolationTest.php` | `0dab8eeb8ba168e06341f355b058560f230b82b8` | Keep | Distinct owner/global/foreign aggregate data and promotion use counts. |
| `tests/src/FilamentPricing/Unit/FilamentPricingPluginTest.php` | `b3b8e1e63c9c5b055f064e0c2d8741511daa6b45` | Keep | Exact actual panel registration and plugin lookup binding. |
| `tests/src/FilamentPricing/Unit/FilamentPricingServiceProviderTest.php` | `8515634d420c726a7f1717a3079eb42bdd5a4319` | Keep | Real view namespace registration, not merely provider existence. |
| `tests/src/FilamentPricing/Unit/Pages/ManagePricingSettingsSaveTest.php` | `3e7cae254a4a039bb292c2f733cad6f0341af0c4` | Strengthen | Check all mounted settings and actual save action name; share missing-settings setup without losing read and write non-recreation assertions. |
| `tests/src/FilamentPricing/Unit/Pages/PriceSimulatorCalculateTest.php` | `40306dcc4f81da8b596f0a03fb9730f458148138` | Strengthen | Match actual product/variant identities and quantities at calculator boundary; retain customer context, totals and clear behavior; relocate missing product case. |
| `tests/src/FilamentPricing/Unit/Pages/PriceSimulatorCustomerSearchTest.php` | `34c510acf7d5ade6008c0e9f8e1e66a5cd56d8d7` | Consolidate | Use one fixture and schema to assert both name and company search exact matches. |
| `tests/src/FilamentPricing/Unit/Pages/PriceSimulatorInputTest.php` | `c4455a1b4ce428bb83ac0dae879890c35e38d018` | Strengthen | Quantity rejection uses an existing product so missing product cannot mask a broken validation guard; include missing actual product case and assert date fallback amount. |
| `tests/src/FilamentPricing/Unit/Pages/PriceSimulatorTest.php` | `f0a485de44e64366cac5cbe334d72a3a086e1095` | Consolidate | Remove generic nonempty infolist test subsumed by named pricing rule/breakdown visibility assertions; retain empty result, global config and optional package fallback. |
| `tests/src/FilamentPricing/Unit/Pages/PriceSimulatorVisibilityTest.php` | `33a11fa821e0a8ec1b205a8af78561215706e495` | Keep | Checks actual visible/hidden rules, breakdown and clear action state. |
| `tests/src/FilamentPricing/Unit/Pages/PricingSettingsValidationTest.php` | `7cd7190b6ac33e1f608422cdf0653be6e1d13989` | Keep | Field-specific validation and denied direct save; guest/ability checks distinct. |
| `tests/src/FilamentPricing/Unit/Policies/PricingPolicyTest.php` | `49e07f7dc0a745d089a842a8db46f801c1f4798a` | Keep | Policy registration, cross-owner, read-only global, override and different actor guards. |
| `tests/src/FilamentPricing/Unit/Resources/PriceListResource/Pages/PriceListPagesTest.php` | `4c52220f68f408160d52bc6d9a185c261b80bf6d` | Strengthen | Combine page wiring and exact action names rather than nonempty action lists. |
| `tests/src/FilamentPricing/Unit/Resources/ResourceOwnerScopingTest.php` | `d763d533e0477fe4497348016b651fb31a090244` | Keep | Actual resource query owner filtering and explicit global context requirement. |
| `tests/src/FilamentPricing/Unit/Support/CatalogReferenceTest.php` | `7e47afe46b4bfd90ac04ff5f3ed645a2a2c757eb` | Strengthen | Assert exact validated IDs alongside morph types; preserve invalid type, missing and foreign record rejection. |
| `tests/src/FilamentPricing/Unit/Widgets/PricingStatsWidgetTest.php` | `748d62cc797a7d5627521c8327a9d0de26cf82af` | Keep | Exact labels, counts, use totals, active filtering and global suppression; distinct from include-global cross-tenant case. |

| `tests/src/FilamentJnt/Feature/RenderingGuardsTest.php` | `fcc1f60b3ca991cd8f17abede060460bc513eefa` | Strengthen | Verify remapping returns a changed status after mutation; assert actual event memoized value and calls. |
| `tests/src/FilamentJnt/Feature/ResourceOwnerScopingTest.php` | `c0417d27183c2d1bd73dc4ff2286bca5a3fb9741` | Consolidate | Reuse actual linked global, owned and foreign fixtures for both include-global modes; assert exact allowed IDs under strict scope. Preserve orphan and unresolved-owner checks. |
| `tests/src/FilamentJnt/Unit/Actions/CancelOrderActionTest.php` | `c2a10371466eeefa078e659d6fec873b7dc96df6` | Consolidate | Use six invalid payload datasets with no domain mutation and exact notification; replace reflective invalid input checks; verify visibility even for authorized actor; preserve success, failure and owner authorization. |
| `tests/src/FilamentJnt/Unit/Actions/PrintAwbActionAuthorizationTest.php` | `37629f418dbf61a67bc056b9f3d74e8e81746648` | Keep | Global guard, JS escaping, invalid inline PDF, unsafe URL and mismatched carrier identity. |
| `tests/src/FilamentJnt/Unit/Actions/SyncTrackingActionPollingTest.php` | `21b86d18a039170c7a8aca41b2d5c4c921480268` | Keep | Real carrier request debounce at application boundary. |
| `tests/src/FilamentJnt/Unit/Actions/SyncTrackingActionTest.php` | `6d98c4233ea57b6f121ff39998140e9c1740b3df` | Strengthen | Verify exact persisted order ID passed to sync domain action; ensure unauthenticated action cannot call domain. |
| `tests/src/FilamentJnt/Unit/CoverageBoostTest.php` | `2d99b8e676bda67db8f4d6392dc5c846736caf48` | Keep | Actual resource rendering smoke and persisted infolist limit checks; broader resource surface is distinct from owner query guards. |
| `tests/src/FilamentJnt/Unit/FilamentJntPluginTest.php` | `240f6613d3329c248cb73cefaea1847ff90992e6` | Keep | Real panel registry, config and fluent toggle paths. |
| `tests/src/FilamentJnt/Unit/ServiceProviderTest.php` | `6904f65f880ac4bfaa83e9704f7006518fee3f02` | Keep | Exact package metadata and container singleton wiring; separate from panel registration. |
| `tests/src/FilamentJnt/Unit/Tables/NormalizedStatusFilterTest.php` | `654366f98853737d1a422d6c9bd7027e49ad7f51` | Strengthen | Add actual non-delivered event as negative control against delivered filtering; preserve invalid filter inputs. |
| `tests/src/FilamentJnt/Unit/Widgets/JntStatsWidgetTest.php` | `b9e53a7eb81c594c6c428bd9fce6a7c52b900768` | Strengthen | Replace trivial persisted model assertion with exact delivered, pending and problem aggregates while preserving all owner mode totals. |

| `tests/src/FilamentShipping/Feature/ShippingResourcesTest.php` | `e986a28a41f07cf9d1a42acf17543da1a177c6f7` | Consolidate | One file for four resource surfaces, exact table columns, route keys and shipment relation managers; preserves real form and action checks. |
| `tests/src/FilamentShipping/Unit/ActionsTest.php` | `7263f8112cd281095fc9b49dd663c04c02114c2a` | Strengthen | Remove file-existence checks subsumed by real factories; verify exact per-record action names and retain missing legacy bulk classes and denied carrier calls. |
| `tests/src/FilamentShipping/Unit/FilamentShippingPluginTest.php` | `32c21fd49cf63ab8eb27d5cde604d5acf74bbd54` | Keep | Exact registration and disabled feature contracts. |
| `tests/src/FilamentShipping/Unit/OwnerScopingTest.php` | `ac7dcd04df401a4387dad21797bedb4e38071339` | Strengthen | Exact explicit-global shipment identity, plus tenant/global and missing-owner isolation. |
| `tests/src/FilamentShipping/Unit/PagesTest.php` | `6b0c2f717f484959c1d382e93205f47ef3262b2f` | Consolidate | One manifest mount/render check; include same carrier on wrong date and assert exact selected ID. |
| `tests/src/FilamentShipping/Unit/RelationManagersTest.php` | `72a87f0987d39d07543507c5b045447aa2412609` | Consolidate | Remove tautological instantiation tests; combine relationship and record title; preserve real tables and permission grant/deny cases. |
| `tests/src/FilamentShipping/Unit/ResourcePagesTest.php` | `f0098532e25ab0759a4a238680275b3374a2411a` | Keep | Actual page-class resource binding and header action integration; not redundant with resource route keys. |
| `tests/src/FilamentShipping/Unit/ShippingUiRepairTest.php` | `4da4c1c2b3da50e14541381fed0bfb513d2d56e1` | Keep | Minor-unit precision, query budget, pickup idempotence and failure-redaction/unsafe URL guards. |
| `tests/src/FilamentShipping/Unit/WidgetsTest.php` | `a9e763ab63317f7d5a84fc1320705a50d053585b` | Consolidate | Remove four tautological construction tests and combine polling/layout checks; preserve actual chart/table rendering and owner-scoped count. |

Removed after full review: `tests/src/FilamentShipping/Feature/ReturnAuthorizationResourceTest.php` (blob `ccf5db2939a8af1ad64dfd35559621058d4da67e`); assertions retained in `tests/src/FilamentShipping/Feature/ShippingResourcesTest.php`.

Removed after full review: `tests/src/FilamentShipping/Feature/ShipmentResourceTest.php` (blob `52e8f5faa5428da8cf0eef54bf8f45f2732e05cd`); assertions retained in `tests/src/FilamentShipping/Feature/ShippingResourcesTest.php`.

Removed after full review: `tests/src/FilamentShipping/Feature/ShippingRateResourceTest.php` (blob `8a44ebcb8f8f9487f87587ac629cb1890a12f5cd`); assertions retained in `tests/src/FilamentShipping/Feature/ShippingResourcesTest.php`.

Removed after full review: `tests/src/FilamentShipping/Feature/ShippingZoneResourceTest.php` (blob `87a878d11a9349c5cc0c5663f09202a15df93766`); assertions retained in `tests/src/FilamentShipping/Feature/ShippingResourcesTest.php`.

| `tests/src/FilamentInventory/Unit/ActionsTest.php` | `62a0d0ca763df5c3ad44e3e77a70b1cd555c8461` | Strengthen | Verify actual insufficient stock and foreign stock preservation; relocate cycle counts to dedicated coverage. |
| `tests/src/FilamentInventory/Unit/CycleCountServerQuantityTest.php` | `2d76c7843e48ba249f60d03d2aa4b6a6f0a4e15e` | Consolidate | Dataset covers increase, unchanged, decrease, forged quantity, exact movement direction and balances. |
| `tests/src/FilamentInventory/Unit/FilamentInventoryPluginTest.php` | `eb33b27e5382854366523fbc03c2c6fa38c676d8` | Consolidate | Combine plugin identity and real registration assertions. |
| `tests/src/FilamentInventory/Unit/InventoryOwnerScopeTest.php` | `ad8c1fd958a83df525722c9999afb0f06439b6d9` | Strengthen | Independent owner queries and exact scoped identities prevent false negatives. |
| `tests/src/FilamentInventory/Unit/InventoryStatsAggregatorTest.php` | `58ca4ab6bb1354321c1e3bc5d15b2336ed76d956` | Consolidate | Combine overview assertions; retain owner-specific quantities and distinct SKU counts. |
| `tests/src/FilamentInventory/Unit/LocationInfolistAggregatesTest.php` | `11e267e928aa0b827ad5f1260bc66284fb7da4d5` | Strengthen | Verify reserved aggregate exists and equals zero. |
| `tests/src/FilamentInventory/Unit/LocationSelectSearchTest.php` | `a0d6e145040876e75490cc817256c7353ecd8f15` | Strengthen | Assert actual scoped search results across stock action selectors. |
| `tests/src/FilamentInventory/Unit/ResourcePolicyAccessTest.php` | `bb162b105dae6b4c7cfabd53d4c389f6a3afb66f` | Strengthen | Authenticated authorized actor isolates owner boundary checks from guest rejection. |
| `tests/src/FilamentInventory/Unit/TraceabilityLevelSelectTest.php` | `e6fb47ec80fc931896fcc88ca03ef0a702831cd4` | Strengthen | Exact traceability level identity. |
| `tests/src/FilamentInventory/Unit/WidgetsTest.php` | `b69a256001c397e9baa56a2d29b4157048f83fa2` | Strengthen | Actual widget values, low-stock identity and movement chart data instead of shape-only checks. |
| `tests/src/FilamentInventory/Unit/NavigationBadgeCacheTest.php` | `e7891f5dcfcef03b01a73a6f3ebc13b0a3c88ed0` | Keep | Distinct repeat-query cache behavior. |
| `tests/src/FilamentInventory/Unit/ResourcesTest.php` | `be62ce832c5c8877a338370a5db0c06ce058c922` | Keep | Resource rendering, route wiring, persisted serial state and tenant batch visibility. |
| `tests/src/FilamentInventory/Unit/WidgetPaginationTest.php` | `d5f2db836016a76b2098ab2517bc101b51aa853d` | Keep | Distinct pagination and unbounded query contract. |

| `tests/src/Seating/Architecture/SeatingArchitectureTest.php` | `aacf689ca4bf9ffcc3efb090c60bc91402b3aec7` | Keep | Distinct module boundaries, contracts, action entry points, immutability and dependency rules. |
| `tests/src/Seating/Feature/ConvertHoldsToAllocationsActionTest.php` | `57cc992125f80e54b3e53cc60f643d53b37cd787` | Consolidate | Merge section denormalization into persisted allocation identity and conversion; retain all capacity, conflict, veto and expiry regressions. |
| `tests/src/Seating/Feature/EnsureSeatHoldActionTest.php` | `ae19d18ae29a604490cf956a1ece806a65e16f73` | Keep | Direct action contract includes both nonassigned modes, zero, and insufficient-seat atomicity independently of allocator adapter. |
| `tests/src/Seating/Feature/EnsureSectionAllocationActionTest.php` | `6ec13bef989ce4cec00fd4067aea90695012254a` | Strengthen | Verify persisted section identity, active and released counts instead of instance type. |
| `tests/src/Seating/Feature/NullSeatAllocatorTest.php` | `2ed6aac2d730094329e1ab1fa8f996c540010e65` | Keep | Null implementation returns empty regardless of requested seats. |
| `tests/src/Seating/Feature/ReleaseAllocationsActionTest.php` | `fa70a6f4dfd7de35209f53924c033cc9c3d40806` | Consolidate | Merge single release and reason-preservation test; retain batch and inactive-state cases. |
| `tests/src/Seating/Feature/ReleaseExpiredHoldsTest.php` | `c03b9a0530b493659e08dbd839f95acb95badbac` | Strengthen | Verify exact expired deletion and live hold survival. |
| `tests/src/Seating/Feature/SeatAllocatorTest.php` | `bc8d1644cddfcf5f2385170ba3fcf2952e13d752` | Consolidate | Assert returned hold IDs equal persisted IDs; remove duplicate hold count test. |
| `tests/src/Seating/Feature/SeatHoldCreationTest.php` | `44f44a25a3a5ed44a7f66d23b756fa96f2e7426f` | Keep | Category ordering, adapter parity, competing holds, half-specified identities and explicit owner behavior. |
| `tests/src/Seating/Feature/SeatLayoutRendererTest.php` | `7d1c3c6e225ea18acc669dd612770a9732063eeb` | Keep | Standalone layout bounds and seat count on uneven grid. |
| `tests/src/Seating/Feature/SeatMaintenanceTest.php` | `ae3711cb23d9c56db9b2543ca87b799b29f4a04c` | Keep | Chunk normalization, cascading deletion and fixed query budget. |
| `tests/src/Seating/Feature/SeatMapAdministrationTest.php` | `4c78c7f56bd6b928e12d63df3d0a1682ebcd8beb` | Keep | Structured metadata persistence and validation, update preservation and action deletion. |
| `tests/src/Seating/Feature/SeatMapInteractionTest.php` | `0a4015e722cb7b6ec298133996c72807ec27ddca` | Keep | Selection cap, rate limit, section restriction, cache invalidation, real morph lookup and inactive map behavior. |
| `tests/src/Seating/Feature/SeatMapLivewireTest.php` | `44a3fc97641b61a45c816e413f9ffd54667dba7d` | Consolidate | Combine pick and deselect lifecycle; assert exact rendered view name. |
| `tests/src/Seating/Feature/SeatOwnershipTest.php` | `a80097a16b0b8ade31b8d474b522bf740a478f1e` | Keep | Independent tenant/global scope, authorization, cross-owner capacity, cache isolation, deletion and cleanup regressions. |
| `tests/src/Seating/Feature/SeatingMorphKeyRoundTripTest.php` | `e0ecdce3b35a1ff3d2248d4a021f0dcdb33814e6` | Keep | Integer-like and UUID morph persistence and host lookup. |
| `tests/src/Seating/Unit/AllocationResultTest.php` | `75df46f4576acf612d44cd59d897db6e5bbc1830` | Strengthen | Default null category is an explicit data contract. |

| `tests/src/Addressing/Geography/AfghanistanGeographyProviderTest.php` | `eb4441ae0e2e459afe63325dee3631e81b126bbd` | Consolidate | Load area source once for province codes, names, district counts and parents; preserve postcode mappings. |
| `tests/src/Addressing/Geography/AngolaGeographyProviderTest.php` | `86b539524abee2603503c00d62940ab4ad951196` | Consolidate | Share hierarchy source across province and municipality assertions; retain canonical names and retired slugs. |
| `tests/src/Addressing/Geography/ArgentinaGeographyProviderTest.php` | `38b86ea268867f6e91df87187c3ebde60c5924a9` | Consolidate | Reuse area collection for hierarchy and name corrections; retain distinct postcode remaps. |
| `tests/src/Addressing/Geography/ArmeniaGeographyProviderTest.php` | `e330e036221bcb8456e53d8290dcee2e3af83420` | Consolidate | Share area fixture for level totals, per-parent counts and identity; retain exact postal mapping. |
| `tests/src/Addressing/Geography/AustraliaGeographyProviderTest.php` | `a7c52dc126381489f0b9f1e87f55fdec4f80055b` | Consolidate | Share area fixture for hierarchy and SA corrections; retain positive and negative postcode links. |
| `tests/src/Addressing/Geography/AzerbaijanGeographyProviderTest.php` | `f6cc64d8cc3a91b287865391f243624b36179d1f` | Consolidate | Combine area, code, name, alias and role assertions into one geography contract; retain postal coverage. |
| `tests/src/Addressing/Geography/BahamasGeographyProviderTest.php` | `d12ceb119567adb8c5a4f2e7706f7dfa0c20d3b2` | Consolidate | One collection checks unique subdivision count, exact codes, canonical names and aliases. |
| `tests/src/Addressing/Geography/BelarusGeographyProviderTest.php` | `f33f443b481ac23cb8424b64bfc2faa22c6b0c97` | Consolidate | One hierarchy read and one postal read retain all exact parent, code, name, retarget and absence assertions. |
| `tests/src/Addressing/Geography/AlgeriaGeographyProviderTest.php` | `5427c2480f15af71d134b99fd6b34693ce77d382` | Consolidate | Remove derived primary count already proved by total, all-primary and distinct-code assertions. |
| `tests/src/Addressing/Geography/AddressGeographyResolverTest.php` | `56369537a28cc8b856494300067a1358cace36b9` | Keep | Canonical country/state IDs, contradiction rejection and no inferred areas from postcode. |
| `tests/src/Addressing/Geography/AlandGeographyProviderTest.php` | `55b4c5efc9d3667ffbc4fd23204f75a981ba6910` | Keep | Unique municipality hierarchy, diacritics, exact AX links and PO box exclusions. |
| `tests/src/Addressing/Geography/AlbaniaGeographyProviderTest.php` | `1582f27aac275934e9f216de8760812df0ab7761` | Keep | Exact county and municipality distribution, postal primaries and dual link. |
| `tests/src/Addressing/Geography/AmericanSamoaGeographyProviderTest.php` | `ccfb4412849e12388c4d12df7dbd52617be0823c` | Keep | Territory-specific district, atoll and county hierarchy and code-only postal case. |
| `tests/src/Addressing/Geography/AndorraGeographyProviderTest.php` | `0d4d0adf044bfc3f12a52cdd973de7eb0e135e71` | Keep | Seven parish code identities and all seven postal primary links. |
| `tests/src/Addressing/Geography/AnguillaGeographyProviderTest.php` | `442b2aa24b278a4034bbfdd601f22d8b2ef9c1c3` | Keep | All fourteen synthetic district codes and territory-wide postcode. |
| `tests/src/Addressing/Geography/AntiguaAndBarbudaGeographyProviderTest.php` | `5d7f7dff163f4e161081e7640b62e0de362854db` | Keep | Distinct parish/dependency codes. |
| `tests/src/Addressing/Geography/ArubaGeographyProviderTest.php` | `0c6174cd8e505e708080c4a6ee70db97738e7b3f` | Keep | Eight region codes plus capital addressing identity. |
| `tests/src/Addressing/Geography/AustriaGeographyProviderTest.php` | `da18e996dc0db771a64321da27e295cdbb849dc4` | Keep | Complete district and state codes, parent distribution, dual and triple postal links, exclusions and counts. |
| `tests/src/Addressing/Geography/BahrainGeographyProviderTest.php` | `cf9cd41e4ba95d4ed3b4cc1727f6ebc3cfe402b8` | Keep | Governorate codes and exact postal format, mappings and distribution. |
| `tests/src/Addressing/Geography/BangladeshGeographyProviderTest.php` | `a5524204999a0ac7919f05719c6149bc55ff0e05` | Keep | Division and district hierarchy, canonical names, postal fills and exclusions. |
| `tests/src/Addressing/Geography/BarbadosGeographyProviderTest.php` | `2d66d500cc00842b39e325dd69aebd6f3a3d832a` | Keep | Parish codes and all nine secondary postcode assignments, relationship type and distribution. |

| `tests/src/Addressing/Geography/BermudaGeographyProviderTest.php` | `288ba9159fa9377f9fd75750326f11c255ea7b1e` | Consolidate | Share parish and municipality source; retain canonical names and codes. |
| `tests/src/Addressing/Geography/BhutanGeographyProviderTest.php` | `1cd3ca518dbec0fd679aa79db504e5f678eda51e` | Consolidate | Share district and gewog hierarchy source, preserve all parent and postal assertions. |
| `tests/src/Addressing/Geography/BoliviaGeographyProviderTest.php` | `1702bbdb40a215f87eb058653e94535f2dfad10f` | Consolidate | Share province and department source for codes, names and parent counts. |
| `tests/src/Addressing/Geography/BosniaAndHerzegovinaGeographyProviderTest.php` | `7e4b2902752c792807428d2f4326b4067cc07147` | Consolidate | Share postal source for remaps, dual operator links and exclusions. |
| `tests/src/Addressing/Geography/BruneiGeographyProviderTest.php` | `abcc30e8959b78d92eeeac65d48f554d7a35ba3f` | Consolidate | Share postal source and remove repeated BK1711 mapping; preserve exclusions and aliases. |
| `tests/src/Addressing/Geography/BotswanaGeographyProviderTest.php` | `a59459f28685f044d6e8c1a8323ad9edd6305816` | Consolidate | Share area source and remove duplicate level-one count; preserve Orapa and spelling. |
| `tests/src/Addressing/Geography/BelgiumGeographyProviderTest.php` | `7a05135a880dfa2d42ed461ee65b846c909e9a7b` | Keep | Region and province codes, exact postal mappings, exclusions and distribution. |
| `tests/src/Addressing/Geography/BelizeGeographyProviderTest.php` | `d8716f956266259e9c4abc15ad2cb1fbd04303ef` | Keep | All six district codes and level/type contract. |
| `tests/src/Addressing/Geography/BeninGeographyProviderTest.php` | `0246343234afa0d33bbab2d55df39b7b924aa684` | Keep | Department and commune composition, names and parent links. |
| `tests/src/Addressing/Geography/BrazilGeographyProviderTest.php` | `ff93b8773a28b1a1024f0a395ea46cd50159d826` | Keep | Distinct UF aliases and postal renumbering and link uniqueness. |
| `tests/src/Addressing/Geography/BulgariaGeographyProviderTest.php` | `691d91ce5e10070844da49f1a956683b5568d1ac` | Keep | Distinct hierarchy and postal renumbering, duals and exclusions. |
| `tests/src/Addressing/Geography/BurundiGeographyProviderTest.php` | `73bc0eed74185a43d10a5314f73f92d46a65db7e` | Keep | Post-reform province codes and commune distribution. |
| `tests/src/Addressing/Geography/CambodiaGeographyProviderTest.php` | `db3add47a309122e93fd33039e82de09a74b25fc` | Keep | Distinct roles, disambiguated hierarchy and postal mappings. |
| `tests/src/Addressing/Geography/CameroonGeographyProviderTest.php` | `e526c2e1dd9c17339f2bd57cdb5b63901c6d9d52` | Keep | Region and department distribution, codes and parents. |
| `tests/src/Addressing/Geography/CanadaGeographyProviderTest.php` | `337b66913d68f3bb172519a2de8f99a530893871` | Keep | Distinct abbreviations, municipality name, FSA links and exclusions. |
| `tests/src/Addressing/Geography/CaribbeanNetherlandsGeographyProviderTest.php` | `01836ddcb8ea4ccb99688ba32f5a74f2395479f9` | Keep | Special municipality hierarchy, codes and canonical name. |
| `tests/src/Addressing/Geography/ChadGeographyProviderTest.php` | `ddd4ef61c291d75755958420994f89fcd7805046` | Keep | Province and department distribution, codes and parent links. |

| `tests/src/Addressing/Geography/BurkinaFasoGeographyProviderTest.php` | `7b967cf7c6d8d6dbc60c8fe22030d8ba42d7efa3` | Consolidate | Share materialized province source; preserve exact level-two count, hierarchy API, postal and raw prefix checks. |
| `tests/src/Addressing/Geography/CapeVerdeGeographyProviderTest.php` | `1273d0ce3a2656fc039ee8c1a7e0e86fec3470c0` | Consolidate | Share source for island group, municipality and parish codes and parents. |
| `tests/src/Addressing/Geography/CaymanIslandsGeographyProviderTest.php` | `3897927f6006e2a3fa3d533b22149e2ddd97dae4` | Consolidate | Share hierarchy source for island codes and district parent links. |
| `tests/src/Addressing/Geography/CentralAfricanRepublicGeographyProviderTest.php` | `e8a14c97419c3e4601e50835079967da1f24b498` | Consolidate | Share source for reform, names, retired identities and parent membership; remove duplicate count. |
| `tests/src/Addressing/Geography/ChileGeographyProviderTest.php` | `9d027a05d8c32c05a4902f583007128264a80134` | Consolidate | Share hierarchy source for province parents, region codes and Cautin spelling; retain postal coverage. |

| `tests/src/Addressing/Geography/ComorosGeographyProviderTest.php` | `1989cdb95626b5e118bb5120cd81344294f96411` | Consolidate | Share island source for parent links, codes and names. |
| `tests/src/Addressing/Geography/CongoGeographyProviderTest.php` | `9588876e1d2379c49c8f41eb9b9a5a7de8222460` | Consolidate | Share materialized area source for department and district codes, names and parents. |
| `tests/src/Addressing/Geography/CostaRicaGeographyProviderTest.php` | `f0e2b4754e557dfd4042a9c49612a5c3328c3338` | Consolidate | Share area source; duplicate postcode-group check is implied by total and unique counts. |
| `tests/src/Addressing/Geography/CubaGeographyProviderTest.php` | `72da21a8c8b389edb1b8e20e1f1cd380336a4515` | Consolidate | Share hierarchy source; preserve municipality name and retired ID checks. |
| `tests/src/Addressing/Geography/DemocraticRepublicOfCongoGeographyProviderTest.php` | `f35606ca233d133969f56d138e79b20db2b1060f` | Consolidate | Share province and territory source; retain exact counts, codes and parents. |
| `tests/src/Addressing/Geography/EcuadorGeographyProviderTest.php` | `4dc158430cb38d7fe148994eac4943ec132da298` | Consolidate | Share source for canonical names and all retired slug exclusions. |
| `tests/src/Addressing/Geography/ChinaGeographyProviderTest.php` | `8bf6d34e35fdf5b3ca39f78077d2b34ba4cfee8e` | Keep | Distinct hierarchy and postal retargets, swaps, exclusions and fills. |
| `tests/src/Addressing/Geography/ColombiaGeographyProviderTest.php` | `7487917e57982ecee472358a2c6556cdb1362b94` | Keep | Distinct hierarchy names and postal locality remaps. |
| `tests/src/Addressing/Geography/CroatiaGeographyProviderTest.php` | `af26a68e70d6c8fc0671d727e5a6d51a43b74313` | Keep | Distinct county/town/municipality counts, codes and postal mappings. |
| `tests/src/Addressing/Geography/CyprusGeographyProviderTest.php` | `a1cb29efb8cceec07f70c98dbf9ed6dcd0e8f679` | Keep | Distinct locality roles, parent and name contracts, postal duals and retargets. |
| `tests/src/Addressing/Geography/CzechRepublicGeographyProviderTest.php` | `418709cc35f91d280334998c8fa4df97fe9cc446` | Keep | Distinct region/district identities and multi-leg postal mappings and distribution. |
| `tests/src/Addressing/Geography/DominicaGeographyProviderTest.php` | `f687b5bc5bf6d182405e635969a7470cc1d16ccc` | Keep | All ten parish code identities and level/type assertions. |
| `tests/src/Addressing/Geography/EgyptGeographyProviderTest.php` | `7a1ec0abb38eb3c8f70f5264c13824b48cd6cb36` | Keep | Governorate and district distribution, exact codes and disambiguated parent identities. |

| `tests/src/Addressing/Geography/DenmarkGeographyProviderTest.php` | `e1d0a5f6ba720ae8e0c801f46eb819010d1fa95b` | Consolidate | Share region and municipality source; retain alias, codes and distribution. |
| `tests/src/Addressing/Geography/DjiboutiGeographyProviderTest.php` | `8b42e0f64b3d69576ec642b73ac0584da886106a` | Consolidate | Share sub-prefecture source; preserve spelling, state seeding and postal coverage. |
| `tests/src/Addressing/Geography/DominicanRepublicGeographyProviderTest.php` | `27100b6ee1cb75ec3a3e5cafebf1a82f2b96ecf8` | Consolidate | Share source and provider for hierarchy, roles, canonical codes and names; preserve postal duals and exclusions. |

| `tests/src/Addressing/Geography/ElSalvadorGeographyProviderTest.php` | `cfe2b8003c0add6e67cce27ff6d1e2ca2a32e4fe` | Consolidate | Share area source for counts, names, codes and municipality parents; retain exact postal mappings. |
| `tests/src/Addressing/Geography/EquatorialGuineaGeographyProviderTest.php` | `1b3129e850c84cce2d345f4fd116fa49cd09a601` | Consolidate | Share province source for ISO codes, parent counts and names. |
| `tests/src/Addressing/Geography/EritreaGeographyProviderTest.php` | `92075a20aa06ac89090eca1c59ea6122e26307cd` | Consolidate | Share region/subregion source; retain all counts, codes, names and excluded IDs. |
| `tests/src/Addressing/Geography/EswatiniGeographyProviderTest.php` | `1ef4424cab937af260a33804cbe33c47f5522e1a` | Consolidate | Share hierarchy source across four tests; preserve all renames, stable and retired IDs and postal checks. |
| `tests/src/Addressing/Geography/EthiopiaGeographyProviderTest.php` | `01912e1aa8c2e75491b1368daf193cceb71e5590` | Consolidate | Share region/zone source for distribution, canonical names and excluded IDs. |
| `tests/src/Addressing/Geography/FijiGeographyProviderTest.php` | `fb9d9cf258217e271baba8cd81f56733c8751261` | Consolidate | Share division and province source; preserve exact ISO identities, names and parent links. |
| `tests/src/Addressing/Geography/FaroeIslandsGeographyProviderTest.php` | `a6352f1eb3441b7e0a1e6af9700f7a5408825962` | Keep | Distinct hierarchy codes, postal links, duals and exclusions. |
| `tests/src/Addressing/Geography/FinlandGeographyProviderTest.php` | `a65fe9bb64153858c56eb4e0c31b767e741847aa` | Keep | Distinct municipality identity, retired IDs and post-merger postal links. |
| `tests/src/Addressing/Geography/FranceGeographyProviderTest.php` | `b0b0bc1afd69ee7d049152de537d7e8a75037927` | Keep | Distinct alias, complete postal integrity and database seeding contracts. |
| `tests/src/Addressing/Geography/FrenchGuianaGeographyProviderTest.php` | `6c7917e90ce832120cebc8a324931afc354cbdd8` | Keep | Distinct commune names and codes, postal primary mappings. |

| `tests/src/Addressing/Geography/EstoniaGeographyProviderTest.php` | `1ce12973d5876691a2ef1e609eccd26564800d62` | Consolidate | Share county and municipality source; preserve exact names, codes and postal duals. |
| `tests/src/Addressing/Geography/GeorgiaGeographyProviderTest.php` | `ef85156594e27aab5d6a80134186c8b8a1966446` | Consolidate | Combine role search tests on one seeded database and postcode checks on one collection; preserve positive and negative role assertions. |
| `tests/src/Addressing/Geography/GermanyGeographyProviderTest.php` | `15f22f4657f1d7f654f04a1e74c9615f022e672e` | Consolidate | Share hierarchy source; retain distinct rural/urban identities and names. |
| `tests/src/Addressing/Geography/GhanaGeographyProviderTest.php` | `4508929cf1958979812f1e290dbec005fa46aae3` | Consolidate | Share hierarchy source and preserve both present and absent category IDs. |
| `tests/src/Addressing/Geography/GuatemalaGeographyProviderTest.php` | `095627f85c91544b7bcca927907e9979680bf577` | Consolidate | Share hierarchy source; preserve exact county codes, names and parent identities. |
| `tests/src/Addressing/Geography/GeographyProviderContractTest.php` | `7a13a9c2cd543a2bf891ecf5e974a29cd0069fdc` | Consolidate | Validate row shape, size, markup and parent references in one provider pass; preserve all failure diagnostics. |
| `tests/src/Addressing/Geography/FrenchPolynesiaGeographyProviderTest.php` | `02c61c6402a2d941ddda5bc25b60a30ee84aa2dc` | Keep | Distinct hierarchy and multi-leg postal mapping contracts. |
| `tests/src/Addressing/Geography/FrenchSouthernTerritoriesGeographyProviderTest.php` | `c0ef10a4983ed02d9a008182ba65c2e35a7e806b` | Keep | District codes and type/level cardinality. |
| `tests/src/Addressing/Geography/GabonGeographyProviderTest.php` | `4cab1850beb53fa58528fc4700b42c6dc5283ac2` | Keep | Department distribution, exact names, codes and removed district. |
| `tests/src/Addressing/Geography/GambiaGeographyProviderTest.php` | `57358964c6af6f8ddd7d232ae35f504820577794` | Keep | Region and city hierarchy, counts and parent IDs. |
| `tests/src/Addressing/Geography/GeographyProviderSeedShard1Test.php` | `08c66adb8eb335d7e4f842317f9573a8e91ea2f4` | Keep | Distinct round-robin provider partition; retain parallel seed coverage. |
| `tests/src/Addressing/Geography/GeographyProviderSeedShard2Test.php` | `a44a11b9336c81fcaad58d191290b619fa6391ac` | Keep | Distinct round-robin provider partition; retain parallel seed coverage. |
| `tests/src/Addressing/Geography/GeographyProviderSeedShard3Test.php` | `85b148d91b1facca9710df600ecaceb89e567631` | Keep | Distinct round-robin provider partition; retain parallel seed coverage. |
| `tests/src/Addressing/Geography/GeographyProviderSeedShard4Test.php` | `ee461e945d4b249a852ac350a0468ddd249f55bf` | Keep | Distinct round-robin provider partition; retain parallel seed coverage. |
| `tests/src/Addressing/Geography/GreeceGeographyProviderTest.php` | `708c72eabb7f101d3f7be0f5d6b2f722b4f3246e` | Keep | Distinct hierarchy and postcode retargets. |
| `tests/src/Addressing/Geography/GreenlandGeographyProviderTest.php` | `9ff06a4c59b0308831aed75c6cbda477ac6662c9` | Keep | Municipality identity, postal distribution and excluded codes. |
| `tests/src/Addressing/Geography/GrenadaGeographyProviderTest.php` | `a9fd927a2cc5eac68137b3f196ae44c8b84044cb` | Keep | All parish and dependency code identities. |
| `tests/src/Addressing/Geography/GuadeloupeGeographyProviderTest.php` | `8b5e92cd91cee2d2368e6fac00a4fef5431d3dab` | Keep | Distinct commune identity and postal mappings and exclusions. |
| `tests/src/Addressing/Geography/GuamGeographyProviderTest.php` | `89040870a8ecc6666e1259a0d5fd629e48f28d6b` | Keep | Canonical village names and ZIP mappings and exclusions. |
| `tests/src/Addressing/Geography/GuernseyGeographyProviderTest.php` | `096a6dedb23ff61e6c775d5445f345b9b83cebcb` | Keep | Parish and dependency identities; distinct multi-leg postal mappings. |

| `tests/src/Addressing/Geography/GuineaBissauGeographyProviderTest.php` | `a6b7eea6268c3579350da919db4847accc1d0718` | Consolidate | Share hierarchy source; exact secondary postcode map subsumes repeated 9300 and 5000 checks. |
| `tests/src/Addressing/Geography/HondurasGeographyProviderTest.php` | `06999134852abe5942fa9511f990861561022519` | Consolidate | Share canonical-name source; successful name lookup subsumes existence assertion. |
| `tests/src/Addressing/Geography/HungaryGeographyProviderTest.php` | `a1374b5c3a1398d1c4525091212db81a78fe35da` | Consolidate | Share hierarchy source and retain alias, city code and exact postal checks. |
| `tests/src/Addressing/Geography/KiribatiGeographyProviderTest.php` | `25bbadb665a6cd1d3d3c3172fd5417ecb2a9f8fa` | Consolidate | Share council hierarchy source; retain names, codes, parents and postal exclusions. |
| `tests/src/Addressing/Geography/GuineaGeographyProviderTest.php` | `af25c088fb04c2aba603266d0946b4898f7064c0` | Keep | Distinct prefecture count, parent coverage and canonical name. |
| `tests/src/Addressing/Geography/GuyanaGeographyProviderTest.php` | `3205ca4df22fba081e8500e472731e5c258978f1` | Keep | Distinct region, council and town counts and parent IDs. |
| `tests/src/Addressing/Geography/HongKongGeographyProviderTest.php` | `8a78a7d2b7c68e5ab625fbad036e9207cbd0058e` | Keep | District counts and synthetic code identities. |
| `tests/src/Addressing/Geography/IcelandGeographyProviderTest.php` | `d8d2e8208e2358850c1c938f5614f5f5d6a96253` | Keep | Distinct region hierarchy and dual postcode relationships. |
| `tests/src/Addressing/Geography/IndiaGeographyProviderTest.php` | `b2384f2e281f927438e93ed0f4bfee04625e1932` | Keep | Distinct district hierarchy and excluded areas; postal mappings and multi-link counts. |
| `tests/src/Addressing/Geography/IsleOfManGeographyProviderTest.php` | `71f2adcaa2f2fa2395a0c72e677837706f568805` | Keep | Distinct type-key regression and postal district links. |
| `tests/src/Addressing/Geography/IvoryCoastGeographyProviderTest.php` | `b5b120f87b5e2c33509d2e9a5f8d806c8b21fb6f` | Keep | Distinct district type and regional parent counts. |
| `tests/src/Addressing/Geography/JamaicaGeographyProviderTest.php` | `b8ff2b9a0994a75e581a65bc71aadfe7ff863429` | Keep | All fourteen parish code identities. |
| `tests/src/Addressing/Geography/JapanGeographyProviderTest.php` | `2333124e8c765172529927b5aca7bcff98bd1c4e` | Keep | Distinct municipality kind and postal remap checks. |
| `tests/src/Addressing/Geography/JerseyGeographyProviderTest.php` | `c9522bbb58210d8b4e52f0a6aae270d0380c15bc` | Keep | Distinct parish hierarchy and postal leg flags. |
| `tests/src/Addressing/Geography/JordanGeographyProviderTest.php` | `b934bc3e7963a014774dde1feb9a109dd9d8cbfd` | Keep | Distinct hierarchy, postal dual and linkless localities. |
| `tests/src/Addressing/Geography/KuwaitGeographyProviderTest.php` | `7740dbc81ec2504a832ffc1d3b08f510168d06a4` | Keep | Exact governorate and area identity, nullable code and parent counts. |
| `tests/src/Addressing/Geography/ItalyGeographyProviderTest.php` | `7ddf038772b8e18ddfb96f1ebc340bc25a0ceae5` | Keep | Distinct Sardinian hierarchy, postcode split, removals and retargets. |

| `tests/src/Addressing/Geography/HaitiGeographyProviderTest.php` | `1ad46495472153e1a61ec1d0305c8feb5f57e018` | Consolidate | Share hierarchy source; exact Cap-Haitien and Port-au-Prince postcode sets subsume five repeated mappings. |
| `tests/src/Addressing/Geography/IndonesiaGeographyProviderTest.php` | `1ec22235b31d5fcc01ea414a3d786149c7606988` | Consolidate | Share enabled-village fixture and hierarchy source; preserve disabled flag, seeding and ancestor relationship boundaries. |
| `tests/src/Addressing/Geography/IranGeographyProviderTest.php` | `251d0060c9c35575b15b88b6e12db63bae7036cc` | Consolidate | Share province/county hierarchy source while preserving all codes, names, counts and postal flags. |
| `tests/src/Addressing/Geography/IrelandGeographyProviderTest.php` | `07aaaea780ee63c379eb356c7ec9349e0268e17e` | Consolidate | Share hierarchy source; two exact dual mappings plus total and unique counts subsume duplicate multi-code list. |
| `tests/src/Addressing/Geography/KazakhstanGeographyProviderTest.php` | `06fddaa12837995ece6b2b09cc2875d6b4461c2c` | Consolidate | Exact Shymkent singleton code set subsumes repeated individual mapping and count. |
| `tests/src/Addressing/Geography/IraqGeographyProviderTest.php` | `70c91c81a51e326c6d5d1a7f92394d8f04d7fc62` | Keep | Distinct governorate identities and district/postcode distribution and boundary retargets. |
| `tests/src/Addressing/Geography/KenyaGeographyProviderTest.php` | `be0fcae700572d9fc8e913d8c5d80a65a874b1ec` | Keep | Distinct county and constituency identities, postcode retargets, fills and exclusions. |

| `tests/src/Addressing/Geography/KosovoGeographyProviderTest.php` | `af74b3437f472dc4fd73b3a1303978977311487f` | Consolidate | Share hierarchy and postcode sources, eliminate repeated Gjakova code check, preserve all absent IDs and links. |
| `tests/src/Addressing/Geography/KyrgyzstanGeographyProviderTest.php` | `af157f5ad8b50a2f884d6d56ce2a4d469ed40808` | Consolidate | Share district hierarchy and canonical spellings; retain separate state mappings and postal corrections. |
| `tests/src/Addressing/Geography/LaosGeographyProviderTest.php` | `4a5da951427a8435c5ff33a0d7414cc4664267e5` | Consolidate | Share first- and second-level area source; preserve Vientiane split and district identity checks. |
| `tests/src/Addressing/Geography/LesothoGeographyProviderTest.php` | `46843d1a86e9b255cf1198b760af1eb5e6ff617e` | Consolidate | Share district and constituency hierarchy source; retain exact parent distribution and excluded duplicate ID. |
| `tests/src/Addressing/Geography/LiberiaGeographyProviderTest.php` | `096b30921f926fd5f35f94cba1be8ba76401f270` | Consolidate | Share area source across county, district and census errata checks; retain distinct name and ID safeguards. |
| `tests/src/Addressing/Geography/LuxembourgGeographyProviderTest.php` | `6b2a9481ef009f84bdf740b778e93d435a0b8010` | Consolidate | Share postal collection across fills, duals and exclusions; preserve all exact links. |
| `tests/src/Addressing/Geography/MadagascarGeographyProviderTest.php` | `f44dd6e6d36c6245659125f86636028cc8922093` | Consolidate | Share materialized hierarchy source; preserve separate district type and level predicates and postal flags. |
| `tests/src/Addressing/Geography/LatviaGeographyProviderTest.php` | `6b91a23aca8cd8a4f2c70932d1cf054cb862add9` | Keep | Distinct hierarchy merger and postal duals and remaps. |
| `tests/src/Addressing/Geography/LebanonGeographyProviderTest.php` | `b6bfdbca85e5a40fac0d2127c15c9ce5a7bdb2a4` | Keep | Distinct governorate distribution, exact dual links and excluded localities. |
| `tests/src/Addressing/Geography/LibyaGeographyProviderTest.php` | `f439b0e8ded03366988e8aa3aacc25f0222530e3` | Keep | Distinct parent distribution, codes and remapped district parents. |
| `tests/src/Addressing/Geography/LiechtensteinGeographyProviderTest.php` | `6fffde89a25abecf5455475476751c3bda10a043` | Keep | All commune code identities and exact postcode mappings and exclusion. |
| `tests/src/Addressing/Geography/LithuaniaGeographyProviderTest.php` | `e7f3c53427848e7b5ab0e788d34f594d7927b29c` | Consolidate | Single materialized hierarchy fixture covers city names, district identities, parent relationships and exact tree counts; preserve seeded role lookup and postcode checks. |
| `tests/src/Addressing/Geography/MalawiGeographyProviderTest.php` | `4bbc828cab24b0bdbf0aa13b4a7c3e334d746643` | Consolidate | Exact total, unique codes and primary count already exclude multi-link rows; retain all mappings and district distribution. |
| `tests/src/Addressing/Geography/MalaysiaAddressComponentsTest.php` | `f1cd4b8341edffe72300177ff72d25c049cf52f6` | Keep | Distinct town, rural, missing and blank subdivision inputs and assignment precedence over entered text. |
| `tests/src/Addressing/Geography/MaldivesGeographyProviderTest.php` | `5b6a86e093409e006c620736818237f4fb18ff8a` | Consolidate | Exact primary/secondary leg maps subsume the two repeated primary assertions; retain country-specific mappings and unlinked areas. |
| `tests/src/Addressing/Geography/MaliGeographyProviderTest.php` | `5bd65274e2089989d05cf0bba8f145fb7cf7ff47` | Consolidate | One hierarchy fixture checks national numbering, regional codes, cercle counts and parent links. |
| `tests/src/Addressing/Geography/MaltaGeographyProviderTest.php` | `4252d1f811eafc708efa5faa3a283c466b70cccc` | Keep | Independent local council identities, exhaustive postcode shape, exact anchors and distribution. |

| `tests/src/Addressing/Geography/MarshallIslandsGeographyProviderTest.php` | `6c57e6a7f40db0093f5d5377a606141abbf8c980` | Keep | Separate hierarchy and ZIP links. |
| `tests/src/Addressing/Geography/MartiniqueGeographyProviderTest.php` | `8defc9c583299600e6bb10f5eb5a9f1974f9b4b3` | Keep | Distinct commune codes, postal cardinalities and primary mappings. |
| `tests/src/Addressing/Geography/MauritaniaGeographyProviderTest.php` | `d1a9fb9864514818784ee67d428d21c3b63d5ada` | Keep | Region and department cardinalities and parent identity. |
| `tests/src/Addressing/Geography/MauritiusGeographyProviderTest.php` | `de964f008d5a6cf2d955b26158b79795da8560af` | Keep | Distinct hierarchy and postcode uniqueness and dependency routing. |
| `tests/src/Addressing/Geography/MayotteGeographyProviderTest.php` | `158bb062f2221625cb67425c5ed55a41cf9bd0a3` | Keep | Independent commune and postal-link cardinalities. |
| `tests/src/Addressing/Geography/MexicoGeographyProviderTest.php` | `0880035ea25e30b9c8baf00248a5ef879edce8a4` | Keep | Distinct aliases, municipality corrections and postcode exclusions. |
| `tests/src/Addressing/Geography/MicronesiaGeographyProviderTest.php` | `5dc533078a4695b4009410f302167e98d7886884` | Consolidate | Consolidate repeated hierarchy materialization; retain postal links. |
| `tests/src/Addressing/Geography/MoldovaGeographyProviderTest.php` | `09e50beaa0437f3193d37e2403b7fc6c039a7bc0` | Keep | Separate parent links and corrected postal mappings. |
| `tests/src/Addressing/Geography/MonacoGeographyProviderTest.php` | `6da153689e09c43e062465a2b70a462e42b2fc96` | Consolidate | Consolidate quarter cardinality and codes; retain unlinked postcode. |
| `tests/src/Addressing/Geography/MongoliaGeographyProviderTest.php` | `5bbc245bef42783a348bdcc154bc851483386b56` | Consolidate | Consolidate hierarchy and retired-slug assertions; retain postcode. |
| `tests/src/Addressing/Geography/MontenegroGeographyProviderTest.php` | `c8bda5776251c084808e1668fc8e53c55a8c2aee` | Consolidate | Consolidate municipality code and capital-name checks; retain raw postal exclusions. |
| `tests/src/Addressing/Geography/MontserratGeographyProviderTest.php` | `fac807c7f1c7f13bdbb555915c8430f536b74b1e` | Keep | Independent parish hierarchy and eight primary postal links. |

| `tests/src/Addressing/Geography/MoroccoGeographyProviderTest.php` | `8f81bc494b890dd0bcca239a02cfac56b7eaa6d9` | Keep | Distinct hierarchy, postal completeness, multi-link and absence contracts. |
| `tests/src/Addressing/Geography/MozambiqueGeographyProviderTest.php` | `92c3a2e3880a38ff7933c15e9481cd988d7217b1` | Keep | Distinct level/type checks and postcode mapping; retain total and level-specific parent counts. |
| `tests/src/Addressing/Geography/MyanmarGeographyProviderTest.php` | `55d3e7a3059e3d90afd0842271f348f06e44be41` | Consolidate | Consolidate hierarchy and per-parent counts; retain distinct expansion and retirement scenarios. |
| `tests/src/Addressing/Geography/NamibiaGeographyProviderTest.php` | `ea70b500a7fd256303d8231d092368030c704d76` | Consolidate | Consolidate region and constituency hierarchy; retain postcode routing. |
| `tests/src/Addressing/Geography/NauruGeographyProviderTest.php` | `a0dc356fbdbd8a00739a821927bfa3a8bdc308fb` | Keep | Distinct district and island-wide postal contracts. |
| `tests/src/Addressing/Geography/NepalGeographyProviderTest.php` | `32a4fca8271f8b70d600d5163771b7516cdb2f58` | Consolidate | Consolidate hierarchy; remove no-multis assertion implied by equal unique and total counts. |

| `tests/src/Addressing/Geography/NetherlandsGeographyProviderTest.php` | `2f656a9edecbeb5670ec074cacfc0878a2078227` | Keep | Independent hierarchy and postcode regression contracts. |
| `tests/src/Addressing/Geography/NewCaledoniaGeographyProviderTest.php` | `145b37f8ec88f780b4e3f4ac64a0b5fac0e4f816` | Keep | Separate area and primary postcode mappings. |
| `tests/src/Addressing/Geography/NewZealandGeographyProviderTest.php` | `9938967bb255d653108d00e046850961828a333b` | Consolidate | Consolidate territorial and locality source fixtures; retain roles and postcode regressions. |
| `tests/src/Addressing/Geography/NicaraguaGeographyProviderTest.php` | `a8d6589c6dc7ff81e1f9f6cd579635a52451c9c7` | Consolidate | Consolidate region and municipality hierarchy; keep postal exclusions. |
| `tests/src/Addressing/Geography/NigerGeographyProviderTest.php` | `ddd629c2d003ff0fb9e46e60d73ccf5bb6483caa` | Keep | Distinct area types, codes and parent identities. |
| `tests/src/Addressing/Geography/NigeriaGeographyProviderTest.php` | `8e5a8b2838050ae69a49c60914ce844e447feb53` | Keep | Independent area and primary postcode contracts, including unique codes. |
| `tests/src/Addressing/Geography/NiueGeographyProviderTest.php` | `ae4a00b6a28a6b56ef1797eb0f234a695c31e3c5` | Keep | Separate village hierarchy and island-wide postal contract. |
| `tests/src/Addressing/Geography/NorthKoreaGeographyProviderTest.php` | `c81b972e8bcb9f6396651dc5e5e6ee634a251c6d` | Consolidate | Consolidate repeated hierarchy materialization and two identical special-city code assertions. |

| `tests/src/Addressing/Geography/NorthMacedoniaGeographyProviderTest.php` | `06ed1f10d8b74010165f42abc1be4531b5f1647e` | Keep | Independent hierarchy and postcode mapping exclusions. |
| `tests/src/Addressing/Geography/NorwayGeographyProviderTest.php` | `0455c5540195a4c8730bd658b7c23ff2c42def99` | Keep | Independent hierarchy and postal additions and omissions. |
| `tests/src/Addressing/Geography/OmanGeographyProviderTest.php` | `080398b9d1a919a957f1627baf2ceb161fa2bfa3` | Consolidate | Consolidate hierarchy counts and identities; retain postal contracts. |
| `tests/src/Addressing/Geography/PakistanGeographyProviderTest.php` | `fb20dfb637c55fa474ed45eaef9a7c72e0afa093` | Keep | Separate area hierarchy, leading-zero postal codes and dual links. |
| `tests/src/Addressing/Geography/PalauGeographyProviderTest.php` | `128fe3bfe5fd215da28c4f2eeb56b5fbbf408f4c` | Keep | Separate state codes and two ZIP link groups. |
| `tests/src/Addressing/Geography/PalestineGeographyProviderTest.php` | `95aad1d58f3cef8a2a1425fa8208d709e4397c8e` | Keep | Independent area codes and postal routing counts. |
| `tests/src/Addressing/Geography/PanamaGeographyProviderTest.php` | `1a7298339e8852885e8fa3100a6d4b17d7144df7` | Consolidate | Consolidate comarcas and district hierarchy source fixtures. |
| `tests/src/Addressing/Geography/PapuaNewGuineaGeographyProviderTest.php` | `b78a0da140e0e8d2d4c4833890abfe02a1719cc4` | Consolidate | Consolidate repeated hierarchy and postal fixtures; retain exact single and multi-code checks. |
| `tests/src/Addressing/Geography/ParaguayGeographyProviderTest.php` | `0ee7e6aa81a40e8f20be7fc63032e377a50d624e` | Consolidate | Consolidate area source fixtures; retain department role and spelling assertions. |
| `tests/src/Addressing/Geography/PeruGeographyProviderTest.php` | `98d6b8a6e17a572ac6e621fe0de4227f3433d1f8` | Keep | Distinct province and dual postcode regression contracts. |

| `tests/src/Ticketing/Architecture/TicketingArchitectureTest.php` | `6ea668108cb804c09f20df06b8afc087ac95c925` | Keep | Independent prohibition on dependency on Events. |
| `tests/src/Chip/Arch/PackageArchTest.php` | `510d4b55eebb14b309d788090ece292c4ba56de6` | Keep | Package-specific strict types and host isolation. |
| `tests/src/CashierChip/Arch/PackageArchTest.php` | `0b60f5c48e929574a837bd47842566b5f0661512` | Keep | Package-specific strict types and host isolation. |
| `tests/src/Addressing/Support/AddressLineFilterTest.php` | `fee8316b4ab36c8d929c4fe8fd1fe4bfd2c09dd5` | Keep | Preserves zero string while removing blank and null lines. |
| `tests/src/Cart/Unit/Exceptions/UnknownModelExceptionTest.php` | `a11c68eace92b31d257cb9c3f2a55a5887110d0a` | Keep | Default message and exception hierarchy. |
| `tests/src/Engagement/EngagementReminderNotificationTest.php` | `9fee6a2d93bac338fa3a8ca5acf62c6bea14c12c` | Keep | Prevents double queue ownership in managed delivery. |
| `tests/src/Affiliates/Unit/AffiliateNotFoundExceptionTest.php` | `6664702caa4a5c5f15a3b53c04ca6adcbed52617` | Keep | Factory message includes affiliate code and inactive condition. |
| `tests/src/Ticketing/Feature/FulfillmentListenerRegistrationTest.php` | `7e5f729612e8921927b91128d13371c4fb418872` | Keep | Actual fulfillment listener registration. |
| `tests/src/CommerceSupport/BoundedResponseBodyStreamTest.php` | `c6340ecd6f3abbe28f5851c604e414b71e9c2b35` | Keep | Exact response limit and rejection of additional bytes. |
| `tests/src/FilamentAuthz/Unit/PluginTest.php` | `5961e4ceea61a8b0570862f3df2998ca4f3f3971` | Keep | Container scoped identity and lifecycle reset. |
| `tests/src/CommerceSupport/Feature/PublishMigrationsCommandTest.php` | `a55332abb82f82a32c68f1ad08bc916b8105a6d5` | Keep | Distinct list and dry-run command paths. |
| `tests/src/Feedback/QuestionTypeRegistryTest.php` | `1823dbe931c8e0033bf65695ddd99c0a2e29d22c` | Keep | Disabled type filtering and no static cache. |
| `tests/src/Inventory/Unit/ReservationDataTest.php` | `e1e1b8227e2e5d2b1a96f042981a155a47336271` | Keep | Actual immutability of request and outcome snapshots. |
| `tests/src/FilamentVouchers/Architecture/PackageArchTest.php` | `0a2197a0d969824b4f6c724602cb6418f817a665` | Keep | Package-specific strict types, forbidden helpers and host isolation. |
| `tests/src/CommerceSupport/StringSimilarityTest.php` | `7f22a70fd24152789a98cdef9e449c8952f78040` | Keep | Independent normalization and similarity scoring boundaries. |
| `tests/src/AffiliateNetwork/Unit/Support/DnsRecordResolverTest.php` | `f91f9173a41db18c693da1a1fc659daa2c2a3d34` | Keep | Invalid DNS input without leaked PHP warnings. |
| `tests/src/Signals/Feature/AlertDestinationSchemaTest.php` | `a74fe845281216317cfa2c79a9563f7d9a66b471` | Keep | Actual encrypted destination schema types. |
| `tests/src/CommerceSupport/SupportModelsUseUuidsTest.php` | `e286fe74c726d42196058cc7e6d043cb0d2d5094` | Keep | UUID model contract across distinct persisted models. |
| `tests/src/Signals/Feature/AlertDeliveryRebindingTest.php` | `7394dca700cfaab30a600cf729fe4492f529fb5e` | Keep | Mixed public and loopback DNS rejection; retain pending cross-suite guard comparison. |
| `tests/src/Docs/Unit/Models/DocPaymentTest.php` | `519c2504b2bb1d5276ad1797678d08b567e8d7a2` | Keep | Persisted payment status enum hydration. |

| `tests/src/Addressing/Geography/PhilippinesGeographyProviderTest.php` | `164a7e92d79c6d5eca2ce3e3f1d153b52e048bbf` | Consolidate | Consolidate three identical hierarchy materializations; retain all barangay, renaming and postal regressions. |
| `tests/src/Addressing/Geography/PolandGeographyProviderTest.php` | `841fe1168bc0e224148d1111a8aa92ce06b62ffe` | Keep | Keep distinct hierarchy and postcode primary/secondary regression checks. |
| `tests/src/Addressing/Geography/PortugalGeographyProviderTest.php` | `145939f20e92501cd817e18206c9bf181f5a1c50` | Consolidate | Consolidate hierarchy and Lisboa naming fixture; retain independent CP7 source. |
| `tests/src/Addressing/Geography/ReunionGeographyProviderTest.php` | `a1b5b3ef3cfbb7fc5400d62995f5c393d5ffbdb0` | Keep | Keep independent hierarchy codes and postal exclusion/primary mappings. |
| `tests/src/Addressing/Geography/RomaniaGeographyProviderTest.php` | `31b4dd92b43085e386422642b2c551f9f8afa9fc` | Consolidate | Consolidate three hierarchy materializations, preserving every name and parent assertion. |
| `tests/src/Addressing/Geography/RussiaGeographyProviderTest.php` | `d95b9763c68a7b826f652bd041e691ad2f98b6bb` | Keep | Keep exact federal roster, postal exclusions, distribution and shared prefix contracts. |
| `tests/src/Addressing/Geography/RwandaGeographyProviderTest.php` | `d67da152e287b9b3d7d007be4311c8012ab043a4` | Keep | Keep district counts and parent distribution. |
| `tests/src/Addressing/Geography/SaintBarthelemyGeographyProviderTest.php` | `0482ae2891bef44df37783b29b97adb809dd2a30` | Keep | Keep single collectivity and exact primary postal link. |
| `tests/src/Addressing/Geography/SaintHelenaGeographyProviderTest.php` | `3e8a111ea22e60663713b74ac030433d44f0b4fd` | Keep | Keep distinct district/island and three postcode primary contracts. |
| `tests/src/Addressing/Geography/SaintKittsAndNevisGeographyProviderTest.php` | `c9deca88037cf585570ee75b72a324859d888702` | Keep | Keep distinct village roles, disputed parent assignments and complete dual-leg postal checks. |
| `tests/src/Addressing/Geography/PuertoRicoGeographyProviderTest.php` | `f4955787ceb2aaab70feb586fc1b5e3a7b1113a6` | Consolidate | Consolidate municipality and barrio materializations; preserve retired mapping exclusions. |
| `tests/src/Addressing/Geography/QatarGeographyProviderTest.php` | `0831c91758101ccced0ba9721279cd6ec1b72cba` | Keep | Keep exact municipality/zone counts and parent identities. |

| `tests/src/Addressing/Geography/SaintLuciaGeographyProviderTest.php` | `41f7082c8e812bca97e7e0510e96f9675d056d64` | Consolidate | Remove primary flag assertion implied by primary-only collection; retain mapping and distribution. |
| `tests/src/Addressing/Geography/SaintMartinGeographyProviderTest.php` | `333fc6b1ced377fd294aedf856ca7bb204b3874e` | Keep | Distinct collectivity and singleton primary postal mapping. |
| `tests/src/Addressing/Geography/SaintPierreAndMiquelonGeographyProviderTest.php` | `b27863d11698884b020683d5c3ed078e7d125ea3` | Keep | Distinct collectivity and singleton primary postal mapping. |
| `tests/src/Addressing/Geography/SaintVincentAndTheGrenadinesGeographyProviderTest.php` | `f637e968cc2da3b5b14f8c23c14c0a4194927805` | Keep | Independent parish roster and postcode distribution, exclusions and mappings. |
| `tests/src/Addressing/Geography/SamoaGeographyProviderTest.php` | `32440b6da188aa83129cc2dab7555039ee690747` | Consolidate | Merge hierarchy fixture and exclave parent checks; retain postal source. |
| `tests/src/Addressing/Geography/SanMarinoGeographyProviderTest.php` | `c89a5dbb7497e02573aeb4495c567c578eecf678` | Keep | Exact municipality codes and ten primary postcode mappings. |
| `tests/src/Addressing/Geography/SaoTomeAndPrincipeGeographyProviderTest.php` | `55aa86f60e11cc87f45a05aa802b2099bdb55c03` | Keep | Distinct district and autonomous region types, codes and corrected name. |
| `tests/src/Addressing/Geography/SenegalGeographyProviderTest.php` | `b85717aaf4a5fc692560ee63f0956c86cc412d55` | Consolidate | Merge repeated hierarchy fixture; retain raw CSV validation independently. |
| `tests/src/Addressing/Geography/SeychellesGeographyProviderTest.php` | `504d104079d1a6f95d15c3c5aaa87c060ea239c5` | Consolidate | Merge repeated district materialization; keep local name forms and roster. |
| `tests/src/Addressing/Geography/SierraLeoneGeographyProviderTest.php` | `37ef181c9a687ae80cff374782d05e9d4c95a812` | Consolidate | Merge hierarchy and naming checks; retain independent database seeding. |

| `tests/src/Addressing/Geography/SloveniaGeographyProviderTest.php` | `a9fec9bbf69b11f1695ec4b1260278bc587362ee` | Consolidate | Merge municipality fixtures; preserve selector and postal contracts. |
| `tests/src/Addressing/Geography/SolomonIslandsGeographyProviderTest.php` | `07be5a43b1bded1e63efb0ad36a99b6d0b116d15` | Consolidate | Merge first-level and ward fixture; preserve counts, codes and parent links. |
| `tests/src/Addressing/Geography/SomaliaGeographyProviderTest.php` | `a07c187b5d078e278955be69fea8936ab9b39ba0` | Keep | Distinct region and district counts, codes and parent links. |
| `tests/src/Addressing/Geography/SouthKoreaGeographyProviderTest.php` | `669724b90cfa6bf28b49e2df958798ce6eb01450` | Consolidate | Merge hierarchy fixtures; retain both positive and negative slug checks. |
| `tests/src/Addressing/Geography/SouthSudanGeographyProviderTest.php` | `42e7339312588a08e6804ba7730a4e8f3aaca725` | Consolidate | Merge four hierarchy fixtures; preserve corrected names, retired slugs and exact parent counts. |
| `tests/src/Addressing/Geography/SurinameGeographyProviderTest.php` | `1c51fae64949cb26f553efc71de6c4dc75912932` | Keep | Distinct district and resort counts and identity checks. |
| `tests/src/Addressing/Geography/SwedenGeographyProviderTest.php` | `7256a0262664f1e21845fcd6724d8bc49793893a` | Keep | Independent naming and postcode remapping checks. |
| `tests/src/Addressing/Geography/SwitzerlandGeographyProviderTest.php` | `50147e49347bae4341ebdaeced8587231b3f9065` | Consolidate | Merge repeated postal CSV fixture; preserve all primary and secondary mappings. |
| `tests/src/Addressing/Geography/SyriaGeographyProviderTest.php` | `a5a3dff409376aca25592dfbff17e80689bc2aa7` | Keep | Distinct province and district counts and links. |
| `tests/src/Addressing/Geography/TaiwanGeographyProviderTest.php` | `07ebc182579f3f9987074e560a4a67c451cba569` | Consolidate | Merge hierarchy fixtures; preserve county prefixes and postal primaries. |
| `tests/src/Addressing/Geography/TajikistanGeographyProviderTest.php` | `88535d9d646192d1de7d9e518087684b95ed486e` | Consolidate | Merge region and district fixtures; retain independent absent postal-file contract. |
| `tests/src/Addressing/Geography/TanzaniaGeographyProviderTest.php` | `d1616edc5e20971933a8b957b389890060b61876` | Keep | Distinct hierarchy and postcode corrections and exclusions. |
| `tests/src/Addressing/Geography/ThailandGeographyProviderTest.php` | `2357e04ce2dfd3e7a9f272d10df8e0ed6aedcb5c` | Consolidate | Merge hierarchy fixtures; preserve independent alias and postal contracts. |
| `tests/src/Addressing/Geography/TimorLesteGeographyProviderTest.php` | `9e4a5d78d43cb10d45f60012d7816e76e6b032fd` | Consolidate | Merge administrative-post fixture and per-parent counts. |
| `tests/src/Addressing/Geography/TogoGeographyProviderTest.php` | `a9c4ee147df5cd8d188a3563e1466507b5982d99` | Keep | Distinct prefecture identities and per-region counts. |
| `tests/src/Addressing/Geography/TongaGeographyProviderTest.php` | `44f1887b17da5ec2514e61e1b2f42444a9150240` | Consolidate | Merge district and division fixtures; preserve exact names and counts. |
| `tests/src/Addressing/Geography/TrinidadAndTobagoGeographyProviderTest.php` | `e6a647ac8f4398f3f0dfd4e211e15f291e87436e` | Consolidate | Merge corporation fixture; retain exact codes and retired slugs. |
| `tests/src/Addressing/Geography/TunisiaGeographyProviderTest.php` | `eec0fe65a21878cd03f17be4526173a2fa3cf9d3` | Keep | Keep hierarchy and postal distribution contracts distinct. |
| `tests/src/Addressing/Geography/TurkmenistanGeographyProviderTest.php` | `1cbe23c451c1ea77edb55a3df3b6fe67359416cf` | Keep | Independent hierarchy and postal multi-link contracts. |
| `tests/src/Addressing/Geography/TurksAndCaicosGeographyProviderTest.php` | `45464db839e3d8522c07f4926b814c308a01ccce` | Keep | Distinct district roster and code-only postal contract. |
| `tests/src/Addressing/Geography/TuvaluGeographyProviderTest.php` | `ba4c5f15d1bfbbfb1060bf158531854bd46c6004` | Consolidate | Remove repeated Niutao code assertion; preserve exact roster, name and selector. |
| `tests/src/Addressing/Geography/USMinorOutlyingIslandsGeographyProviderTest.php` | `e1edf70fad4258abbd19093a08291e983f26686c` | Keep | Exact island roster, types and codes. |
| `tests/src/Addressing/Geography/USVirginIslandsGeographyProviderTest.php` | `f68f0518f65785801411c2ab7f4b3986f5238bf7` | Keep | Independent hierarchy and leading-zero postal mappings. |
| `tests/src/Addressing/Geography/UgandaGeographyProviderTest.php` | `0ccbd6c0ca8633ee86bf4270097c85765619bd28` | Keep | Distinct city and district counts, identities and names. |
| `tests/src/Addressing/Geography/UkraineGeographyProviderTest.php` | `2a0e42ab2dde3b634a9876fd8b9c936cc2c69275` | Consolidate | Merge hierarchy fixture; preserve level and type cardinalities and postal links. |
| `tests/src/Addressing/Geography/UnitedArabEmiratesGeographyProviderTest.php` | `da6ad0c3689602532d05419742ad015eb249b0ef` | Keep | Keep independent provider and persisted seeding contracts. |
| `tests/src/Addressing/Geography/UnitedKingdomGeographyProviderTest.php` | `c6dfbe33ba9c86e51095b9170f34132dc865558d` | Consolidate | Remove exact repeated E22 primary assertion; retain all other postal mappings. |
| `tests/src/Addressing/Geography/UnitedStatesGeographyProviderTest.php` | `2947bbefd69c1db07fcd72633240400029aece33` | Keep | Independent county hierarchy, abbreviation and ZIP contracts. |
| `tests/src/Addressing/Geography/VanuatuGeographyProviderTest.php` | `0bfcf6b440c9327e2c47b83732e1cfdf3c4ed5c6` | Consolidate | Merge hierarchy fixture and per-province counts; retain retired slug exclusions. |
| `tests/src/Addressing/Geography/VenezuelaGeographyProviderTest.php` | `d94e90b2522f55f7f20e9618aff53cf888684a6c` | Consolidate | Merge hierarchy and rename fixture; preserve postal links. |
| `tests/src/Addressing/Geography/VietnamGeographyProviderTest.php` | `0fef866f310da3daf7497f1c3c34042ec05bdf6e` | Consolidate | Merge repeated hierarchy fixtures; preserve separate postal and cross-source regression checks. |
| `tests/src/Addressing/Geography/WallisAndFutunaGeographyProviderTest.php` | `3277778e690e287b66e4b0c8f3cd6fb0a1180e43` | Keep | Independent kingdom hierarchy and three postal primary mappings. |
| `tests/src/Addressing/Geography/YemenGeographyProviderTest.php` | `485859db77b83fafabcf35341415bff67250f1d2` | Keep | Distinct governorate and district identity and parent checks. |
| `tests/src/Addressing/Geography/ZambiaGeographyProviderTest.php` | `918cdc59280d0817ee82e062c988a8a3450ca5ac` | Consolidate | Merge repeated hierarchy fixture; retain exact codes and parent distribution. |
| `tests/src/Addressing/Geography/ZimbabweGeographyProviderTest.php` | `6ce454e6ee2e30234d34a0f3e97948464e002175` | Consolidate | Merge hierarchy fixture; retain exact district distribution and exclusions. |

| `tests/src/Addressing/Arch/PackageArchTest.php` | `c417a4236d1aaa4098cd3ce5bd6eb940aa709c41` | Keep | Package-specific public boundary and host isolation. |
| `tests/src/Addressing/Casts/AddressDataCastTest.php` | `08a850ded8635b8333fe0e082faf2a7236d15439` | Consolidate | Strengthen serialized array assertion to check payload, not just JSON syntax. |
| `tests/src/Addressing/Data/AddressDataGeoProviderAliasesTest.php` | `17b9a2ac1a218f70af56824de5facc5b3086811b` | Keep | Independent canonical and alternate keys, ignored inputs and trimmed persisted identifiers. |
| `tests/src/Addressing/Data/AddressDataNavigationLinksTest.php` | `8cd207873210fe1a5899a6da4704ec394bf08ec8` | Keep | Distinct URL aliases, roundtrip and unsafe URL rejection. |
| `tests/src/Addressing/Data/AddressDataTest.php` | `e6a549cd9c12a425d135ab685fbc98aa90a98725` | Keep | Distinct input aliases, null and coordinate normalization, canonical assignments and roundtrip. |
| `tests/src/Addressing/Models/AddressComponentsFormattingTest.php` | `218e67e486263db4e59e44f723e4fc20653a49ee` | Keep | Persisted formatting regeneration on component update. |
| `tests/src/Addressing/Rules/ValidPostalCodeTest.php` | `262675a9d8daeb4ec72407889d6f7da54519922b` | Keep | Country-specific validation dataset plus actual Laravel rule success/error message. |
| `tests/src/Addressing/Support/AddressAreaHierarchyTest.php` | `c8f28b0a9499d7521bb4cbcebb6cf3eef81290ae` | Keep | Retain persisted hierarchy, explicit descendant and current node exclusion. |
| `tests/src/Addressing/Support/AddressCountryResolverTest.php` | `2618f912bc99a2a1735cc1d6361c471059c109c3` | Consolidate | Consolidate identical seeded country lookups, retaining model, UUID, ISO, names, timezone and null paths. |
| `tests/src/Addressing/Support/CompositeAddressAreaSourceTest.php` | `b4ec98ba44a39389fd37f63a2221106625fe48ed` | Keep | Ordered streaming and empty source rejection. |
| `tests/src/Addressing/Support/CountryAddressFormatterResolverTest.php` | `a6d5718030c83a095da7066b6ac1f3d1e68e9020` | Keep | Distinct instance lifecycle, invalid lookup and lazy constructor failure. |
| `tests/src/Addressing/Support/CsvPostalCodeSourceTest.php` | `b25fd43b3ab5396e50a7c7c27859d8e3dce0a741` | Keep | Independent linked/unlinked rows and blank-row/default relationship path. |
| `tests/src/Addressing/Support/GeoDistanceTest.php` | `996cffbac032f3ef829e6b752c7154a68b269a81` | Keep | Distinct polar, high-latitude and SQL execution contracts; SQLite policy change belongs to PR85 integration. |
| `tests/src/Addressing/Support/NormalizeNavigationUrlTest.php` | `c2068d63e262784e0f0fe5c426b68dd293c46782` | Keep | Independent URL normalization, scheme and credentials security cases. |
| `tests/src/Addressing/Support/RequestCacheTest.php` | `8cd205c293b2a441a0aca5529d0cf2078b1b674c` | Keep | Separate lookup and schema cache connection isolation. |
| `tests/src/Addressing/Actions/DiffCldrSubdivisionsActionTest.php` | `80844b1b7928e56a1cc1bd71bfca00ea8a1a8b74` | Consolidate | Fold matching pinned version into full drift contract; retain version mismatch and invalid input paths. |
| `tests/src/Addressing/Actions/DiffCldrSubdivisionsCommandTest.php` | `af7813142d61ab200f12cecfc5cd8452819cd26e` | Keep | Actual command exit statuses, clean/drift output and required options. |
| `tests/src/Addressing/Actions/DiffGoogleAddressReferenceActionTest.php` | `b88a4dfd7a6c36a30f993c7c33bd01c2f2621548` | Keep | Distinct drift types, upstream failure and malformed-input no-fetch guarantee. |
| `tests/src/Addressing/Actions/DiffGoogleAddressReferenceCommandTest.php` | `3f3ed298b7eb56e9c4752d2420860bf30ab8c691` | Keep | Command-level success, failure and required arguments. |
| `tests/src/Addressing/Actions/ImportAddressAreasCommandTest.php` | `4bd6a727116648fa526e3b7d3a098decc525615d` | Keep | Separate CSV key defaults, dry-run, registry and invalid input paths. |
| `tests/src/Addressing/Actions/ManualAliasReseedTest.php` | `4ce676269fa9a38e4c17894796de781af4aaa1a3` | Keep | Manual alias survives provider reseeding with provider-owned alias preserved. |
| `tests/src/Addressing/Actions/NormalizeAddressDataActionTest.php` | `2176fa4e687df1430a16b37fe6271f12f102963d` | Consolidate | Strengthen free-text resolution from non-null IDs to exact persisted country/state IDs; retain query cap and mismatch rejection. |
| `tests/src/Addressing/Actions/SeedAddressCitiesActionTest.php` | `4d67e6e32ff8bb43ecfbc1a44e51fa8ad5f5978e` | Consolidate | Exact state identities for same-name cities subsume separate simple state-link test; strengthen first-run idempotence. |
| `tests/src/Addressing/Actions/SeedAddressStatesActionTest.php` | `0ad8a5294f513041e9a86126ea4dfe97158ed3fe` | Consolidate | Combine initial codeless/coded seed checks into their reseeding lifecycles with exact persisted identities. |
| `tests/src/Addressing/Actions/SeedPostalCodesCommandTest.php` | `54bead446b830b28be28113096b17e4cff167e55` | Keep | Distinct command success and no matching dataset failure; verify preseed behavior in final integration pass. |
| `tests/src/Addressing/Geography/Postal/PostalCodePatternAgreementTest.php` | `0d92f27caeecc3239c592e78f06a8a1d06dd0f8e` | Keep | Cross-country pattern validation and file pairing, independent of per-country anchors. |
| `tests/src/Addressing/Geography/PostalCodeCsvImportShard1Test.php` | `0f6fde8fa58217aa45f8d64a81417818e4d3cafc` | Keep | Intentional partition 0 of 4, separate structural and database checks. |
| `tests/src/Addressing/Geography/PostalCodeCsvImportShard2Test.php` | `9dd8b7b35deb9540552af0d6937ed57cadc0ce52` | Keep | Intentional partition 1 of 4, separate structural and database checks. |
| `tests/src/Addressing/Geography/PostalCodeCsvImportShard3Test.php` | `763c3cb0f87798814b94831ff8a2bdca6b00f4cf` | Keep | Intentional partition 2 of 4, separate structural and database checks. |
| `tests/src/Addressing/Geography/PostalCodeCsvImportShard4Test.php` | `f53500089652df9e5cc6d256ee6b642dd2d6f6b7` | Keep | Intentional partition 3 of 4, separate structural and database checks. |

| `tests/src/Addressing/GeographyData/AddressFormatComponentsContractTest.php` | `15c6373d0382b02a54725c285e5147a39f0604c9` | Keep | Cross-country validation of every referenced component against provider contract. |
| `tests/src/Addressing/GeographyData/AddressFormatSummaryContractTest.php` | `d90151a4f7f20dfcacbc69c824a016ed3e45d83d` | Keep | Exhaustive combinations and summary privacy leak regression; keep. |
| `tests/src/Addressing/GeographyData/AddressValidationProfileTest.php` | `2ae4e0cb02eba45c9856d947a66543b9d37c89ee` | Keep | Distinct required fields, compilability, cache invalidation and pinned postal patterns. |
| `tests/src/Addressing/GeographyData/CountryFormatterPurityTest.php` | `3d9c43261db234e8a6af5f19ddc564bace5b2230` | Keep | Full, country-only and sparse output cases are distinct. |
| `tests/src/Addressing/GeographyData/ProviderStateMappingTest.php` | `b98a36d1680b96bd12b0008d129a4169a69d2f0d` | Consolidate | Combine reciprocal mapping checks into one provider traversal; preserve abbreviation coverage. |
| `tests/src/Addressing/GooglePlaces/GoogleMapsTrustedHostsTest.php` | `f6b4c68b4d5b4eed270fee9e041af528540f9c6c` | Keep | Security boundaries for host validation, redirect/consent, identity extraction and no outbound request. |
| `tests/src/Addressing/Support/AddressHierarchyFormatterCacheTest.php` | `3898ec2d6f4f4bde0f7cba44bdcb10d681689cd1` | Keep | Independent query budget and constrained-preload correctness. |
| `tests/src/Addressing/Support/MalaysiaGroupingMatrixTest.php` | `fe7866eba4abd64abdd31e3c1844c1197353a0fa` | Keep | All state-specific parent gates, grouping and labels. |
| `tests/src/Addressing/Support/OneMapPostalCodeSourceTest.php` | `783cbee541e18631fd9ae63d1ea8e86800db7af8` | Keep | Exact-match selection among multiple results and missing result behavior. |
| `tests/src/Addressing/Actions/CreateAddressSnapshotNavigationLinksTest.php` | `845cba007e997291dc270e2be69d4ffca3fd9c85` | Consolidate | Consolidate same-source snapshots; retain all navigation and Google identifiers with distinct model and DTO paths. |
| `tests/src/Addressing/Actions/SearchAddressAreasGapLoggingTest.php` | `c7fcc9ccae73d3fbd163ad3bd6f47de560275f31` | Keep | Distinct telemetry positive, repeated hit, short/invalid input and filtered miss contracts. |
| `tests/src/Addressing/Actions/SeedPostalCodesActionTest.php` | `5fac7edc96bb150b4787781925db74aed75048ac` | Consolidate | Merge initial seed and re-run lifecycle, preserving counters, links and primary flag. |
| `tests/src/Addressing/Actions/ResolveSingaporePostalCodesActionTest.php` | `80f2962ff493f9032850744403d2d7257ab461ba` | Keep | Separate cached, remote import, malformed, unknown and unseeded scenarios. |
| `tests/src/Addressing/Models/AddressAreaAncestorsTest.php` | `019d54233da5b59c01880b8891fe4e789cdf24ff` | Consolidate | Combine direct and existence relation queries per direction; preserve all pivot and instance override contracts. |
| `tests/src/Addressing/Models/AddressSnapshotImmutabilityTest.php` | `9fd5c80441ac194e29b3fc7ca7485cddbac792ea` | Keep | Distinct update rejection, deletion and formatting across input types. |
| `tests/src/Addressing/Support/AddressingTableResolverTest.php` | `796283f188cacf3379a4ce115f0ad4c22d75bf8a` | Keep | Canonical migration/runtime table names and fail-closed missing config; retain independent test pending PostgreSQL reconciliation. |
| `tests/src/Addressing/Support/CitySeedRowReaderTest.php` | `d921996e7823ed2bf3abe484b8ab1ceec40b85df` | Keep | Independent streaming, selection, gzip, bounded UTF-8 chunks and malformed JSON rejection. |
| `tests/src/Addressing/Support/LocationSlugSegmentsTest.php` | `9a281a24223809cb167b8666b88318de924e696a` | Keep | Distinct literal/reference precedence, area fallback, invalid IDs and query avoidance. |
| `tests/src/Addressing/Actions/ReportResolutionGapsCommandTest.php` | `b6704f913fce1eaf543821fd6d46e6cdd27e596d` | Keep | CLI recency, filters, invalid input and promotion backlog. |
| `tests/src/Addressing/Actions/ImportPostalCodesActionTest.php` | `95dc604314137a4450a0e06d82082598d1991df0` | Consolidate | Initial import assertions retained inside source-owned relocation lifecycle; negative and cross-country tests retained. |
| `tests/src/Addressing/Actions/CreateAddressSnapshotActionTest.php` | `d4bdd5b309f299a2ac829e56fd2199fbfe63bd89` | Consolidate | Fold coordinate copying into complete model snapshot and freeze checks; preserve invalid reason and DTO paths. |
| `tests/src/Addressing/Models/AddressLifecycleTest.php` | `75b76521d6c4d6ac524f2b6c14954b56a06b945d` | Keep | Distinct formatting, normalization skip, deletion event and veto rollback coverage. |
| `tests/src/Addressing/Support/OneMapClientTest.php` | `2ebb69c6211cacb90e15d9aae2797d9518e9da5f` | Keep | Independent auth cache, retry, bounded delay and no-request failure paths. |
| `tests/src/Addressing/AddressOwnerGuardTest.php` | `57bbe0490949057285ace447edebeebeacc3af14` | Keep | Owner-isolation, matching owner, explicit global access and indistinguishable failure messages. |

| `tests/src/Addressing/Actions/SeedAddressCountriesActionTest.php` | `9f17275c099f9da235ff5aaa569f9f82a472ba6d` | Consolidate | Combine full initial seed, idempotence and Malaysia identity into query-budget reseed scenario; preserve observers, unique constraints and reference links. |
| `tests/src/Addressing/Actions/SeedAddressingActionTest.php` | `bfb424caf4c2d4187a015de58877a1f08067ab75` | Consolidate | Combine full tier seed and ordered progress assertions on a single expensive run; preserve disabled toggle and console coverage. |
| `tests/src/Addressing/Actions/SeedProgressTest.php` | `30d9d0fe132ef550e7ccc0aa902af6917cdb7809` | Keep | Independent progress callback contracts per importer and renderer, including zero totals and no-op reseed. |
| `tests/src/Addressing/Support/CountryAddressProfileResolverTest.php` | `d2c74b516317cb622b5365f2c96959799628049a` | Keep | Keep distinct role, state pseudo-role, UUID resolution, unknown inputs and all-provider checks. |
| `tests/src/Addressing/Support/SpatialLocationTest.php` | `d355618032624261f1b8a47bf11dc32672b9392a` | Keep | Keep opt-in indexed spatial features, owner scope and boundary lifecycle; migration policy reconciliation separate. |
| `tests/src/Addressing/Models/AddressIntegrityFixesTest.php` | `a5cbe7eda14e1995688a878593a83006cb3bc6f6` | Keep | Keep integrity and factory contracts; SQLite-only index assertion requires reconciliation against PostgreSQL migration policy. |
| `tests/src/Addressing/Actions/ValidateAddressActionTest.php` | `23474a0942e62a8c95c176f280008f761e2e4c4e` | Keep | Distinct validation entry point, required fields, optional postcode, seeded/unseeded country and format cases. |
| `tests/src/Addressing/Actions/SaveAddressAreaAliasActionTest.php` | `180b4f8575ee6e83cb3b7732d7b6c98349622411` | Keep | Preserve provider ownership, persisted identity, optional fields and observer veto regression paths. |
| `tests/src/Addressing/Support/AddressAreaHierarchyResolverTest.php` | `7147f5af6f6721b0d06e31a1bd00cab3d435b06b` | Keep | Preserve active versus inactive candidate, ambiguity, role and ancestor traversal regressions. |
| `tests/src/Addressing/Geography/SingaporeGeographyProviderTest.php` | `9c66ef9f163a0972a86b4cb2306f85599253f14e` | Consolidate | Full URA table subsumes seven spot checks; retain cardinality, missing sector, maximum sector and independent planning and CDC contracts. |
| `tests/src/Addressing/Actions/AddressNavigationLinksTest.php` | `1b6c1c35cb7dd8fad180a7216318a738fb1d0172` | Consolidate | Consolidate equivalent coordinate, manual and nested-link inputs across both providers; preserve formatted address, place ID, model and invalid input scenarios. |
| `tests/src/Addressing/Actions/LogAddressResolutionGapActionTest.php` | `2bb8939b271569d0dcf0e6e25ed0faf36634885c` | Consolidate | Merge repeated identifier and dedupe tests; preserve case and whitespace normalization, context, hit count and creation timestamp. |
| `tests/src/Addressing/GooglePlaces/PhaseB1AddressingAndGooglePlacesTest.php` | `23a5fa8422d976e893381466355b904be5d28585` | Keep | Keep direct deletion guard, role validation, form state and integrated Google selection paths. |
| `tests/src/Addressing/Models/AddressAreaAssignmentIntegrityTest.php` | `683e95bdc72a9e472a890bf48d64094b3dbb5da0` | Keep | Preserve unrelated field change, state validity, country change and numeric zero role regressions. |
| `tests/src/Addressing/GeographyData/AddressFormatLineCoverageTest.php` | `23d7426f2d41e3f406d90a8ecb3db09c589e1fa0` | Keep | Keep exhaustive line activation and whitespace purity across country and field variants. |

| `tests/src/Addressing/Geography/SaudiArabiaGeographyProviderTest.php` | `768559b9548a6cc41d00d9d13f78039ff55ac197` | Keep | Distinct exact region/governorate hierarchy, Wasel links and suffix lookup keys. |
| `tests/src/Addressing/Geography/SerbiaGeographyProviderTest.php` | `82a2fd9dabed669dbb14bd27536cc0b08d7e45cf` | Consolidate | Merge duplicate CSV source setup; preserve every operator-confirmed postcode, primary and secondary attribution. |
| `tests/src/Addressing/Geography/SlovakiaGeographyProviderTest.php` | `536c9276c42c8c18087d47a8aa0f66e0a24249e4` | Consolidate | Remove duplicate Kosice primary cardinality assertion already enforced by grouped primary counts; retain all regional and district checks. |
| `tests/src/Addressing/Geography/SpainGeographyProviderTest.php` | `15a32ee0eef07b8b0b1751ca5dae74d885a0b8b6` | Keep | Distinct hierarchy and postcode overlay, exact dual mappings, retired codes and distribution. |
| `tests/src/Addressing/Geography/SriLankaGeographyProviderTest.php` | `d97102311ef1d080acb57d2d04741ff716dcf396` | Consolidate | Merge hierarchy fixture, remove repeated district count and preserve Ampara parent regression. |
| `tests/src/Addressing/Geography/SudanGeographyProviderTest.php` | `f0a418e25f6d4cf2e944c7affcf6927e3589dfb0` | Keep | Distinct complete state codes, districts, exact dual postal links and distribution. |
| `tests/src/Addressing/Geography/TurkiyeGeographyProviderTest.php` | `54b2bfc6fd9f49fec4061eef8f7dfb07858a85d9` | Keep | Distinct full province/district census and primary/secondary postcode links. |
| `tests/src/Addressing/Geography/UzbekistanGeographyProviderTest.php` | `9b797908a06d8ffbfbccb38bd40348039c920249` | Consolidate | Merge repeated hierarchy fixture, preserving corrected spelling and rejected slug. |

| `tests/src/Addressing/Actions/UpdateAddressAttachmentActionTest.php` | `e98a363aac3d68158e9eac5c572ebf853c9e9c72` | Keep | Retain distinct identity and metadata preservation, explicit null, duplicate rejection, selected detach and three observer veto paths. |
| `tests/src/Addressing/Support/AddressLocationScopeTest.php` | `f741cf062c9dc83bd830cc77878c15574c7ba4e9` | Keep | Retain canonical criteria normalization, per-column filtering, typed assignments, combined and empty criteria, custom relation. |
| `tests/src/Addressing/Support/CountryAddressProfileStateOptionsTest.php` | `c22af2069c771d6d5eed9f5e93bc85d2c6dc4b0a` | Keep | Retain separate GB and LT full seeds, provider-less fallback, custom model scope and numeric key regression. |
| `tests/src/Addressing/Models/AddressAreaAssignmentOwnerTest.php` | `e267bcf3d1a58371fdf4828fa02a0678b753a79b` | Keep | Retain independent read/create/update/delete authorization, reassignment, global visibility and configured-model restrictions. |
| `tests/src/Addressing/Traits/HasAddressesTest.php` | `61404c7e39881c297d8b946fab7dacb0c8719a8d` | Consolidate | Combine identical loaded-primary switching and validity-window fixtures; strengthen exact persisted primary identity and retain all query paths. |
| `tests/src/Addressing/OwnerScopingTest.php` | `1f338e924cf3b129dec0b09771bcb5cc52f0bc23` | Keep | Retain separate cross-owner read/write restrictions, global mutation protections and snapshot authorization. |
| `tests/src/Addressing/Support/CountryAddressCascadeTest.php` | `6218636d0321987e1bc6fb104a6e6796f1443652` | Keep | Retain independent hierarchy role ordering, parent narrowing, fallback, successor and grouping gates. |
| `tests/src/Addressing/Traits/HasAddressesPrimaryAddressTest.php` | `61df1ce16b08abb6d32e8bf3486d68310393d631` | Keep | Retain all cache visibility, partial preload, mutated attributes, pivot ownership and override regressions. |
| `tests/src/Addressing/Actions/FormatAddressActionTest.php` | `064ba0f7b3fc7acba8d45b51f131898b837e1b25` | Keep | Retain country-specific facade output, generic fallback, sparse and zero values, case normalization and seeded name coverage. |

| `tests/src/Affiliates/Feature/HeldMinorMigrationTest.php` | `372720b51d0704e4c207f06913eb05efc3497472` | Strengthen | Verify the default on the exact inserted conversion instead of an arbitrary row. |
| `tests/src/Affiliates/Feature/IdentityImmutabilityTest.php` | `7f8b4391d83abf452b610252dbdcf0edffa8b167` | Keep | Independent persisted seal immutability and unclaimed null-seal contracts. |
| `tests/src/Affiliates/Feature/MigrationsPublishingTest.php` | `64efeb7f226c50f51bf205b38022990c5e2f0650` | Keep | Migration registration, absence of unsupported credentials and console command discovery. |
| `tests/src/Affiliates/Unit/AffiliateDataTest.php` | `11503c9dd84be3d6cb0f13ecd193a20ae7eaa30b` | Consolidate | Include status in the existing serialization mapping assertion. |
| `tests/src/Affiliates/Unit/BonusMonthTest.php` | `7c65ac2623e8bb08e55d4a303cc8761aebbc348d` | Keep | Distinct month boundaries, blank default and invalid input variants. |
| `tests/src/Affiliates/Unit/CommissionCalculatorTest.php` | `fcb38882ae930c23c8324f6db9004cf009f6bfa5` | Keep | Exact percentage basis points and fixed minor units through configured pricing and model casts. |
| `tests/src/Affiliates/Unit/FraudRuleTest.php` | `8a741ebf7c765527ce81244919f5b5a62f724897` | Keep | Distinct temporal, same-IP and positive risk controls. |
| `tests/src/Cart/Feature/Events/CartClearedEventTest.php` | `f023e05d5b15aacdf97d724d06f111d074b612f5` | Strengthen | Reset event fake after setup clear; consolidate populated-cart dispatch and payload; keep independent empty-cart dispatch. |
| `tests/src/Cart/Feature/PaymentIntent/PaymentIntentTest.php` | `c871ce313474887a4f6489c5ee661b7be6b293e9` | Keep | Distinct payment metadata round trip, normalized amount, total and missing-key behavior. |
| `tests/src/Cart/Unit/Conditions/ConditionPresetsOctaneTest.php` | `4c6649cc8f85ebbcaaa81af6139e22da8c2b4112` | Keep | Mutation and restoration of static rules factory using a real negative control. |
| `tests/src/Cart/Unit/Helpers/CartHelpersTest.php` | `ad5ea968dba87213210c5cfe76bc0f424d80a2e4` | Keep | Default versus named facade instance behavior and item retrieval. |
| `tests/src/Cart/Unit/Models/CartModelAuditingAndActivityCoverageTest.php` | `6cc642c10667901a3c3c04af4d7729eb62884d26` | Consolidate | One contract checks both models for audit and activity integration. |
| `tests/src/Cart/Unit/RulePresetsOctaneTest.php` | `a834d40218031be41e517ae8de09a7ec393d0606` | Keep | Separate request and queue-worker event restoration boundaries. |
| `tests/src/Cart/Unit/Storage/StorageVersionAndIdTest.php` | `9cfe6496c1e73bca1c5b9d299110b1dd8a428fd4` | Keep | Database facade ID and version contract; update version behavior retained. |
| `tests/src/Cart/Unit/Support/CartLimitsTest.php` | `1d47de94ca7f304446ae96a68725abf19550ae87` | Keep | Valid config mapping and negative or zero clamping. |
| `tests/src/Cart/Unit/SyncJobUniquenessTest.php` | `c1dad4f707da7e3eaab8b06b719a0e5d08697973` | Keep | Queue uniqueness across duplicate, different cart and global owner identity. |
| `tests/src/CashierChip/Feature/ChargeRateLimitTest.php` | `44b7940b5d7a8ccb21d27d31ecda83bf15c7baed` | Keep | Distinct billable morph namespaces and shared provider client quota. |
| `tests/src/CashierChip/Feature/DuneFeatureCatalogTest.php` | `a96cbe844f6d9333ab2a801f5291bbefc084cf06` | Keep | Package-specific feature ownership and declared write contract. |
| `tests/src/CashierChip/Feature/ManagesCustomerTest.php` | `34ef9011faa6092e6f062db666eae016957fd047` | Consolidate | Combine default creation, lookup and update; preserve separate explicit creation options. |
| `tests/src/CashierChip/Unit/CashierTest.php` | `0637db3a4df70e0ea5df1efe51aa6068dbfcc836` | Keep | Null lookup, persisted billable lookup and facade fake reset contracts. |
| `tests/src/CashierChip/Unit/ExceptionsTest.php` | `5b28ba7f1383c7bc8565b84fe02e22a491d89f5d` | Keep | Coupon minimum error formatting and exception hierarchy contract. |
| `tests/src/CashierChip/Unit/HandlesPaymentFailuresTest.php` | `92f66c1110f81ddfb3dfb99e5036d7f822dc998b` | Keep | Incomplete payment propagation and one-shot ignore behavior. |
| `tests/src/CashierChip/Unit/InteractsWithChipTest.php` | `7a5c362d9f9f180383c0bba8de7cc0cd59f87603` | Consolidate | Assert resolved fake type and repeated service identity in one fixture. |
| `tests/src/CashierChip/Unit/ProratesTest.php` | `8e2be73b23b37cc6289c9c22daed35945bc8ed79` | Consolidate | One subscription exercises default and all explicit proration transitions. |

| `tests/src/CashierChip/Feature/ManagesInvoicesTest.php` | `21f9d7ab99b04d48f5aa23a15d777db13a407571` | Keep | Distinct one-off lookup, subscription exclusion, and same versus different idempotency keys. |
| `tests/src/CashierChip/Unit/ManagesInvoicesTest.php` | `69b404f0ea96f54760a5c1c43723c70c62414e3b` | Consolidate | Share billable setup for missing and upcoming invoice lookup; keep missing identity, tabs and no-items rejection. |
| `tests/src/CashierChip/Unit/CashierChipTest.php` | `17a2061b8fdf848db1720b7803d4de1df54cc0af` | Keep | Explicit mutation and reset of all static configuration and fake service. |
| `tests/src/CashierChip/Unit/InteractsWithPaymentBehaviorTest.php` | `64daf564b1f1a6ac27a472538a49cb6f5e6e9393` | Consolidate | Single subscription exercises default and each explicit payment behavior transition. |
| `tests/src/CashierChip/Unit/InvoiceLineItemTest.php` | `b39a84f63d20edf5e63f288a00e73139a4160d91` | Keep | Separate nondefault and default index, minor-unit totals and serialization. |
| `tests/src/CashierChip/Feature/CancelChipSubscriptionTest.php` | `87573e9e4d3783ccd33fe7ee23543f003b5043df` | Keep | Independent cancellation and past-due persistence and event contracts. |
| `tests/src/CashierChip/AdversaryFindBillableOwnerBlindTest.php` | `5df93118d40263fb9d00e67dd19a9d2d7e2369ec` | Keep | Ownerless cross-tenant lookup regression against actual directory. |
| `tests/src/Chip/Feature/CollectOperationBindingsTest.php` | `426d2b8ebead2e4cb0d881782510723a5d4bd8e0` | Keep | Distinct feature-specific operation container bindings. |
| `tests/src/Chip/Feature/DuneFeatureCatalogTest.php` | `2b1cd146d577e922bb80b45dc909f93f50f670e8` | Consolidate | One feature scan preserves payout write, collect table and cache ownership checks. |
| `tests/src/Chip/Unit/ChipPaymentStatusMapperTest.php` | `4fafc0d7c26b0f09a8e483204b381501cf547859` | Keep | Unknown statuses, recognized webhook precedence and fallback. |
| `tests/src/Chip/Unit/Data/CompanyStatementDataObjectTest.php` | `262510083911f0e84eb87884356abe31079cc4bb` | Keep | Exact external payload fields, timestamp conversion, readiness and serialization. |
| `tests/src/Chip/Unit/Data/CurrencyConversionDataObjectTest.php` | `a8b274a99fb219236240f656d43fb33cad1266c3` | Keep | Distinct major-unit conversion and direct constructor serialization. |
| `tests/src/Chip/Unit/Data/IssuerDetailsDataObjectTest.php` | `d2fe293cbe010b387632c84f894ad8db31913b59` | Keep | Full and absent issuer metadata round-trip. |
| `tests/src/Chip/Unit/Data/SendLimitDataObjectTest.php` | `f415890ae0dc03c5261c54b7bb4e7e5ce81b7002` | Keep | Numeric string normalization, approval counts and dates. |
| `tests/src/Chip/Unit/Data/SendWebhookDataObjectTest.php` | `9f386ab71cc78ac92467cad2854b35c909329b84` | Keep | Documented callback key, event allowlist and mixed timestamp formats. |
| `tests/src/Chip/Unit/Data/TransactionDataObjectTest.php` | `c7006d315222e2faf2df2bf55b43e2ddff4a9556` | Keep | Successful and failed attempt ordering, empty input and serialization. |
| `tests/src/Chip/Unit/Enums/EWalletTest.php` | `90b5bc77767b551b54116612ebe68b494fd30c25` | Consolidate | Combine wallet URL parameter contracts while preserving explicit no-bank-code case. |
| `tests/src/Chip/Unit/Enums/PurchaseStatusTest.php` | `141e54a65c8ac287187cf879f54cb834e47ce34d` | Keep | Distinct cancel, capture, release, refund predicates and unsupported vocabulary. |
| `tests/src/Chip/Unit/Listeners/ListenersTest.php` | `01403d5ac6c240df9e53cf3fdaadf1b11e023a7f` | Keep | Disabled mirror and unrelated webhook negative controls. |
| `tests/src/Chip/Unit/Models/ChipBaseLoggingCoverageTest.php` | `f5ddc26f2f1f4625f2efc57dcc9bfbaf5d69e2d9` | Keep | Different audit contract for integer versus regular base models. |
| `tests/src/Chip/Unit/Support/TaxPercentTest.php` | `0c9c76780f10a6b89b8cc707dd87c24db176d9a2` | Keep | Precision and range boundaries, scientific notation and long zero payload. |
| `tests/src/Chip/Unit/Webhooks/HandlersTest.php` | `c1a1fe02f10280c40c9e3e873b554d487b0195d5` | Keep | All four missing-local-purchase branches with empty and partial payload. |
| `tests/src/Chip/Unit/Webhooks/ProcessChipWebhookTest.php` | `d0593c34edff6cd15ea153e6433a56894a2451ed` | Keep | Malformed nonscalar event identity regression and unknown event rejection. |
| `tests/src/AffiliateNetwork/Arch/PackageArchTest.php` | `7af9cc8eb05b25577ac7da0eb270243f5860eb2f` | Keep | Package-specific dependency, strict type and driver boundaries. |
| `tests/src/AffiliateNetwork/SiteContentFetcherRebindingTest.php` | `ead9ba3f55785bcc275da97c6c384e5ccbf458f0` | Keep | Mixed DNS rejection, HTTPS fallback, response size cap. |
| `tests/src/AffiliateNetwork/Unit/Models/AffiliateSiteTokenTest.php` | `e7369365ce205e0698cdfd12cba2e30986f7ba8b` | Keep | Issuance encryption, rotation and invalid/null/corrupt token rejection. |
| `tests/src/AffiliateNetwork/Unit/Models/ModelsAuditingAndActivityCoverageTest.php` | `4653b284c7aedd633302ccda5bb30ae0ade5e44f` | Keep | Consolidated model-specific audit and activity contracts. |
| `tests/src/Affiliates/Feature/IdentityProofApiTest.php` | `d88d5efc78fcb400f4bd3833f1ac8e2b7251e65a` | Keep | Immutable credentials, sealing and foreign credential rejection. |
| `tests/src/Affiliates/Unit/AffiliateStatusTest.php` | `fdae0035ad50bbda06a6a83fdc6100717a5d4899` | Keep | Exact labels, descriptions and distinct state predicates. |
| `tests/src/Affiliates/Unit/AffiliateTouchpointTest.php` | `3cc28915049847d48afd0618119ab9cc7678d19d` | Consolidate | Combine attribution relation and absent cross-feature ORM relation on one model. |
| `tests/src/Affiliates/Unit/AttributionModelTest.php` | `8a5ad97ae631da287ae5e830920ddfed0e2eb2ba` | Keep | Distinct first, last, linear and no-touch financial attribution. |
| `tests/src/Affiliates/Unit/EnsureApiAuthorizedMiddlewareTest.php` | `ac43e4f936e3fc30c592353f6a4ed1c4fbfdb90d` | Keep | Missing configuration, correct token, incorrect and absent token authorization. |
| `tests/src/CommerceSupport/AbsoluteHttpUrlTest.php` | `4f40a3fbdcce3ff8b768bde64311d290935330a6` | Keep | HTTP scheme, host and credential rejection boundaries. |
| `tests/src/CommerceSupport/Arch/PackageArchTest.php` | `9ab36903dbb0ddfaf76837081bab5c35c5ae87d5` | Keep | Package-specific architecture and public contract decoupling. |
| `tests/src/CommerceSupport/ExactMoneyNormalizationTest.php` | `784129450d2f7524821da21f86a7dcbe5b166e26` | Keep | Rounding, precision beyond floating-point exactness, signed integer boundary. |
| `tests/src/CommerceSupport/Feature/CommerceInstallCommandTest.php` | `6df3b7a82d4700e17919b17ebd2fd8af5fdd7a35` | Keep | Distinct list and dry-run option combinations; exit-code smoke contract. |
| `tests/src/CommerceSupport/HelpersAndMigrationStubsTest.php` | `54cc4deec0e35ae18772a50cb9c4707bda266c9b` | Keep | Actual nullable morph column type checks for three configuration variants; helper usage needs final infrastructure audit. |
| `tests/src/CommerceSupport/JsonDisplayTest.php` | `b90400cdd39c131119490ef44250a17c48e5522d` | Consolidate | Equivalent array and string formatting in one test; separate XSS escape case. |
| `tests/src/CommerceSupport/MoneyNormalizerTest.php` | `262305da578e96c4c24aa7e1c37b4517514b4a0c` | Keep | Distinct minor units, invalid input, conversion and minimum integer formatting. |
| `tests/src/CommerceSupport/OwnerScopeConfigurationGuardrailTest.php` | `f0643118707b5e0e3caba516d2123d24a1d116ff` | Keep | Repository-wide centralized owner configuration enforcement. |
| `tests/src/CommerceSupport/PublicHandleTest.php` | `638b007c4636aea8bd3f9376983510dcb0b28774` | Keep | Normalization, rejected handles, generated validity and deterministic identities. |
| `tests/src/CommerceSupport/ReferenceDataTest.php` | `d6c832afd3d7cff4711d532e2788f1ceea4d6839` | Consolidate | One seed lifecycle verifies catalogue contents and idempotent reseeding. |
| `tests/src/CommerceSupport/SetExplicitGlobalOwnerContextMiddlewareTest.php` | `08e0f864f9d9f58d5d71a1ff25cfa77b53b10fd5` | Keep | Actual middleware callback and explicit global context behavior. |
| `tests/src/CommerceSupport/SetupWizardEnvKeysTest.php` | `a1e856e01cf78177eb93fb0f978429d3e5447be5` | Keep | Cross-package setup and configuration drift guard. |
| `tests/src/CommerceSupport/StableModelOrderTest.php` | `d812214f557525ecdbaa6ed31cafe924d3d63884` | Keep | Stable sort, change reporting, no-change and sequence lookup. |
| `tests/src/CommerceSupport/TagTablesTest.php` | `34c697ac147c506476c158a0ca77f43414547d1c` | Keep | Real schema morph type variants and configurable table names. |
| `tests/src/CommerceSupport/UserPreferencesPersistenceTest.php` | `7b197dc4fe0237f6e5313f2ea9c988fbb2ef0d90` | Keep | Three unpersisted-user mutation rejection contracts. |
| `tests/src/CommerceSupport/ValidatesConfigurationTest.php` | `e50da318bc66dbccc310d894e2551b7738bb5525` | Keep | Disabled console validation and enabled missing configuration rejection. |
| `tests/src/CommerceSupport/WebhookRequestDataTest.php` | `dcf6125feda613e21681b50980fc123672d69785` | Keep | DTO rejection and request mapper filtering of malformed headers. |

| `tests/src/Communications/AuditableCommunicationTest.php` | `c1e5d542c62f048366d346f75859a847503f49c6` | Consolidate | One model fixture verifies metadata casts and configured-model auditing toggle. |
| `tests/src/Communications/DestinationEncryptionTest.php` | `95d845b24e4d540da7a1d1d96b17052182afa2ee` | Keep | Actual ciphertext at rest, decryption and serialization secrecy. |
| `tests/src/Communications/MigrationConfigTest.php` | `676ea2ab476964ab717808434a8c511473c3933d` | Keep | All communication migration config keys and legacy prefix rejection. |
| `tests/src/Customers/CustomerAuditingAndActivityCoverageTest.php` | `e0212b8a73cdd4400b17f7478483044c56f44b1c` | Consolidate | One model contract loop preserves customer, group, segment audit and note logging checks. |
| `tests/src/Docs/Arch/PackageArchTest.php` | `63614c4541ccf541c64a4296089aaecc6c66236a` | Keep | Package architecture boundaries. |
| `tests/src/Docs/Feature/DocBodyUpdateTest.php` | `df63a44eda3cab01e48e3b8d8ca43b003d9d0828` | Keep | Separate rich array, HTML normalization and blank clearing persistence scenarios. |
| `tests/src/Docs/Feature/DocsInvoiceRendererTest.php` | `a030ef537485f63cbd4235e63ff4c1b0bbd5196e` | Keep | Repeated render verifies transient document and no database duplicates. |
| `tests/src/Docs/Feature/DocumentEmailTemplatesTest.php` | `befd27f41dd2cb4df04c4bd9651c4fc6dfbe29e0` | Keep | Template owner-field rejection, duplication uniqueness, bounds, invalid trigger and removal. |
| `tests/src/Docs/ModelsAuditingAndActivityCoverageTest.php` | `f3045a954dd6224dd59f3e0caf6ad465a55b567c` | Keep | Already consolidated auditing contract across distinct models. |
| `tests/src/Docs/Unit/Enums/ResetFrequencyTest.php` | `d9b634df1b0b006ef557584b695722add0f017ff` | Consolidate | Freeze clock once for three period keys and always restore it. |
| `tests/src/Docs/Unit/Models/DocShareLinkSerializationTest.php` | `fde0872613ba4a86a3ac350326e56954b8546c50` | Keep | Token hash and all serialization leak boundaries. |
| `tests/src/Docs/Unit/Numbering/DocumentNumberRegistryTest.php` | `8cf8ef0334958c4ec876ecc72183445265681b15` | Keep | Lazy config strategy resolution. |
| `tests/src/Docs/Unit/States/DocStatusContractTest.php` | `2c9227d14b02004270a1ff977d6f78e22b4d7ba7` | Keep | Exact persisted status vocabulary and state round-trip. |
| `tests/src/Engagement/BookmarkServiceTest.php` | `69537de271534b7380073cac12d3548c214810d9` | Consolidate | Creation and removal verify the same persisted bookmark; retain archive restore regression. |
| `tests/src/Engagement/FollowServiceTest.php` | `236ace11f6bcdd0b659f505e3d5b7f5d8ca81b98` | Strengthen | Merge creation with idempotency; verify same record, exact persisted unfollow and no duplicate removal event after mute. |
| `tests/src/Engagement/MigrationLintTest.php` | `1007944a538e3ed69593db8940d332303eb9e349` | Consolidate | Single source traversal preserves all schema convention checks. |
| `tests/src/Feedback/FeedbackTransactionTest.php` | `0872115616f465cde7535097473120fd72cdc422` | Keep | Invalid nested template must roll back persisted form. |
| `tests/src/FilamentAddressing/AddressResourceDisabledByDefaultTest.php` | `e28061af8b44dad257304c57aeb52f3727ec5685` | Keep | Actual export action toggle in both configurations. |
| `tests/src/FilamentAddressing/Arch/PackageArchTest.php` | `05e06914f9c59c227ff6ef2cab46696cd70d9dd2` | Keep | Package-specific architecture guard. |
| `tests/src/FilamentAddressing/PostalCodeResourceTest.php` | `fb34dbb7ef501b8a92ef9204cebc18a958eab5ed` | Keep | Default resource registration and read-only route exclusion. |
| `tests/src/FilamentAddressing/TableColumnOrderTest.php` | `79e39f67d67c51984243686ab55f0ce93a215308` | Keep | Actual identity column order across distinct tables. |
| `tests/src/FilamentAffiliateNetwork/Feature/AffiliateOfferResourceTest.php` | `5041d8dcd3660302676d64770c507785f8c5a1bc` | Keep | Already consolidated resource route and relation contracts. |
| `tests/src/FilamentAffiliateNetwork/Feature/FilamentAffiliateNetworkServiceProviderTest.php` | `f22d7f94a84bfa894ac1b831d7db8521035bdf65` | Keep | Provider discovery and navigation config smoke checks. |
| `tests/src/FilamentAffiliates/Unit/AffiliatePayoutCreateTest.php` | `7e9b4a0817f4a24a14e1b97a42b2df625b08c8b3` | Keep | Permission gating and distinct payout route registration. |
| `tests/src/FilamentAffiliates/Unit/CommissionRateInputTest.php` | `f9733f1a654af438a922c663675a15af48d65f45` | Keep | Exact fixed and percentage unit conversion, currency precision and invalid inputs. |
| `tests/src/FilamentAffiliates/Unit/FilamentAffiliatesServiceProviderTest.php` | `5d78d00c3acfe85ea582d5a2565afa6ec0f8e512` | Strengthen | Replace class auto-resolution checks with actual model-to-policy Gate lookup; preserve singleton contracts. |

| `tests/src/FilamentAddressing/AddressCountryResourceTest.php` | `e1b521747f50d92f459a1f4d18b55c49fa023d68` | Keep | Separate country editing opt-in and state/city route read-only gates. |
| `tests/src/FilamentAddressing/OwnerScopingTest.php` | `5542b153078e91908d7b24d9b431753d4cb21979` | Keep | Two-owner exact resource and snapshot identities. |
| `tests/src/FilamentAffiliateNetwork/Feature/NetworkAdminAccessTest.php` | `a68756daa6be052eaaef9f2fbd054118c6ab88b9` | Keep | Guest denial, admin access, non-admin and direct action guard. |
| `tests/src/FilamentAffiliates/Unit/Integrations/VoucherBridgeOwnerScopingTest.php` | `1a38ea1581f5621d737a93a972990650e66568d8` | Strengthen | Preserve actual cross-tenant voucher denial; remove stray whitespace. |
| `tests/src/FilamentAuthz/Arch/PackageArchTest.php` | `6fef3e056f80ca59a86e513dcde4d4422fcd69fd` | Keep | Package-specific architecture and dependency boundaries. |
| `tests/src/FilamentAuthz/Unit/AuthzHelpersTest.php` | `c3f4f1f34fd2ce5b3c7c124870d74f9762f36c92` | Strengthen | Preserve canonical helper signature contract; remove stray whitespace. |
| `tests/src/FilamentAuthz/Unit/AuthzScopeContextTest.php` | `937200d6d2098cd1ddba6d513bf0027dcc290f9a` | Consolidate | One scope lifecycle verifies set, resolve, override and clear; separate scoped restoration. |
| `tests/src/FilamentAuthz/Unit/ConfigTest.php` | `2a45350df5c3f2f6562e601f9bdf29ee1fcec964` | Consolidate | One default configuration contract with separate model/table mapping and custom table prefix. |
| `tests/src/FilamentAuthz/Unit/LeaveImpersonationActionTest.php` | `9bd09980269bb88a00908f0b48bfc1ff5e043848` | Keep | External and protocol-relative URL rejection with safe relative controls. |
| `tests/src/FilamentAuthz/Unit/OwnerContextTeamResolverTest.php` | `533b35ec3b5acc4c161457b95c759b19fc0a5da4` | Keep | Distinct owner identity and scalar configuration resolution. |
| `tests/src/FilamentAuthz/Unit/PermissionResourceTest.php` | `cf014c5755e0d4012ba0d2a69a5ab205111965c3` | Keep | Actual global scope retained on permission resource query. |
| `tests/src/FilamentAuthz/Unit/TraitsTest.php` | `00d793579278368753e56f96a90b3ac3dbbbedb2` | Keep | Trait access method presence and actual page/widget permission overrides; retain security surface contract. |
| `tests/src/FilamentAuthz/Unit/UserResourceExtensibilityTest.php` | `282e83990488002064d509c4d5f809ae79566a13` | Keep | Roles eager-load, relation-manager filtering and configured fields. |
| `tests/src/FilamentAuthz/Unit/WildcardPermissionResolverTest.php` | `33dee9202f4d890f8aaa3a52cb296b40cee69b90` | Keep | Distinct exact, universal, prefix and suffix matching with negative controls. |
| `tests/src/FilamentCart/Arch/PackageArchTest.php` | `a55e07b32dbfac4684d5a8b48cff06e339c133c0` | Keep | Package-specific architectural boundaries. |
| `tests/src/FilamentCart/Feature/Cart/ScopesTest.php` | `b4170800bee58d146bec504df213262af40128bf` | Keep | Separate nonempty, recent, savings, abandoned and in-checkout query predicates. |
| `tests/src/FilamentCart/Feature/Services/CartDownloadServiceTest.php` | `aa5fdffd57d73e1016204e3f8ec835830bf7feb1` | Keep | Stream payload and filename sanitization, owner-scope omission. |
| `tests/src/FilamentCashier/Arch/PackageArchTest.php` | `c68cd06f35e0c2970fee6a84fd7b1e4ef78be48d` | Keep | Package-specific architecture boundaries. |
| `tests/src/FilamentCashierChip/Arch/PackageArchTest.php` | `767058ddf836f83901706e62dd5f68e120fc137c` | Keep | Package-specific architecture boundaries. |
| `tests/src/FilamentCashierChip/Unit/CustomerResourceTest.php` | `485efa6f30f84535743820d979e02b61151248ac` | Keep | Subscription relation variants and missing generic trial column regression. |
| `tests/src/FilamentCashierChip/Unit/InvoiceResourceTest.php` | `011d0353537c8dfc02b396887e4c314b574738ce` | Keep | Panel-independent billing dashboard route guard. |
| `tests/src/FilamentCustomers/Feature/PluginServiceProviderTest.php` | `764c22f6dbf8ba69c07f87b90f149ea99ff83179` | Keep | Distinct plugin registration and actual published view paths. |
| `tests/src/FilamentCustomers/Feature/SegmentRebuildAuthorizationTest.php` | `77d16b8ac13c98a006e59f6c749605fa07d73cfa` | Keep | Actual rebuild action honors Gate interceptors. |
| `tests/src/FilamentCustomers/Feature/SegmentStatusConditionTest.php` | `8424dea88a70b4014075b4756d0ab440d662f408` | Keep | Adapter value_status shape and competing boolean input regression. |
| `tests/src/FilamentDocs/Arch/PackageArchTest.php` | `676f7580e265a407849dd1d8453276f3cd96d6bd` | Keep | Package-specific architecture boundaries. |
| `tests/src/FilamentDocs/Unit/BulkMarkAsSentTest.php` | `ce17e71322712756eeb8f14e09d8c2c46af4840e` | Keep | Eligible versus skipped documents, persisted status and notification. |
| `tests/src/FilamentDocs/Unit/CreateDocPageTest.php` | `676925c58fcaa781cfcd8d2aac4a35dcdedf57ff` | Keep | Separate invoice and receipt creation paths; retain disabled PDF assertion. |
| `tests/src/FilamentDocs/Unit/DocStatusVisibilityGuardsTest.php` | `b2bea148bdcda19c60eb0483c273db7789396925` | Keep | Distinct view and table visibility, mark-sent and cancel controls. |
| `tests/src/FilamentDocs/Unit/RecordPaymentActionBehaviorTest.php` | `da04df1fea370b3a6d30964dd0f239f8730fa8ec` | Keep | Partial and full payment transitions and persisted row counts. |
| `tests/src/FilamentDocs/Unit/RecordPaymentOutstandingTest.php` | `3a7c03db364abdc49924921a3fb3c7b11c1b7456` | Keep | Paid-only same-currency totals and actual form max/default. |
| `tests/src/FilamentDocs/Unit/ServiceProviderTest.php` | `89736ec40f2759abbd703a60080673dacb03a05d` | Keep | Package declaration and plugin singleton registration contracts. |
| `tests/src/FilamentDocs/Unit/ViewDocPageTest.php` | `e76ad716299a864068a65259e27443b9bcd426b8` | Consolidate | One route-selector fixture verifies PDF-only and online access. |
| `tests/src/FilamentEvents/ArchitectureTest.php` | `d05c002e4a6f230376b2e9a19eb85dcf4795af38` | Keep | Package-specific architecture boundaries. |
| `tests/src/FilamentEvents/Integration/ClassificationWriteTest.php` | `c295875d1b97df5dec49ea328990a567e40b9a6f` | Keep | Actor authorization, taxonomy mismatch, persisted classification and deletion. |
| `tests/src/FilamentEvents/Integration/EventImportScopeValidatorTest.php` | `57b3cefd2205a7292fbaacf9795249a349664098` | Keep | Foreign event, wrong occurrence, unauthorized actor and invalid occurrence. |
| `tests/src/FilamentEvents/Integration/EventSessionImporterValidationTest.php` | `7b8b77ca15f907556c3ebaa69cf6cf1cbe97cebe` | Keep | Independent validation variants, absent row and timezone normalization. |
| `tests/src/FilamentEvents/Integration/PluginSurfaceTest.php` | `7540eb6067c538ba7390ce4251f44ee5ce146848` | Keep | Distinct registered UI surfaces and configurable navigation group. |
| `tests/src/FilamentEvents/Integration/RegistrationApprovalWorkflowTest.php` | `e147fddf1300704999c78b5c0467c72535bd247b` | Keep | Exact event registration resource isolation for two owners. |
| `tests/src/FilamentEvents/Integration/ScheduleArchiveTest.php` | `0fb39dd127a6fc904ad49d1c0931e2223f311437` | Keep | Unauthorized archive, repeat operation, persisted children and log evidence. |
| `tests/src/FilamentEvents/Unit/ConfiguredFormExtensionsTest.php` | `fce114bf5a0af1fcbb7fb99752509d71bccd1691` | Keep | Deduplicated configured extensions, invalid class filtering and fresh components. |
| `tests/src/FilamentEvents/Unit/EventResourceExtensibilityTest.php` | `5f2e045e7d9e8fd54f52eb483c2b8ce70bc42aa8` | Consolidate | Successful subclass declaration proves non-final class; keep extension hook and relation contract. |
| `tests/src/FilamentEvents/Unit/EventsRelationManagerTest.php` | `8780566a21cba82b72f6cb1fb3b022e2af323704` | Keep | Relationship name, title, related resource and adapter type contract. |

| `tests/src/FilamentOrders/Arch/PackageArchTest.php` | `3738aaebb78773cf3464e9527e6ece6dcd23614a` | Keep | Package-specific architectural boundaries. |
| `tests/src/FilamentOrders/Feature/UnpaidOrdersFilterTest.php` | `68b07bf9a2c4e4e64e38e12e0f5d04005666187e` | Consolidate | Exact selected fixture IDs replace three overlapping inclusion/exclusion checks. |
| `tests/src/FilamentOrders/Integration/TimelineGuardsTest.php` | `a8f6daeb9441b9be1769f16000cb7219074896bf` | Keep | Pagination guard and server-side note validation for valid and invalid input. |
| `tests/src/FilamentProducts/Integration/CategorySelectQueryTest.php` | `f590e4c058839f22272480e82a8ed075f3c58d3e` | Strengthen | Retain SQL projection assertions; reliably disable query logging in finally. |
| `tests/src/FilamentProducts/Integration/CoverageBoostTest.php` | `a07ebcbedca3f377ad0127228e32ef3c6b3ab6b2` | Keep | Distinct resource build smoke tests and plugin registration; compare against other plugin surfaces in final pass. |
| `tests/src/FilamentProducts/Unit/CatalogImportFileTest.php` | `4f6e4f9c1198aadc390f967e9932acc092248bd3` | Keep | Ambiguous path rejection, actual file preservation and successful deletion. |
| `tests/src/FilamentProducts/Unit/OwnerDisabledDashboardTest.php` | `a57ebd196c2612fdfcf33076bb6894e5e4194db3` | Keep | No-owner catalog and independent widget wrapper checks. |
| `tests/src/FilamentSignals/Unit/FilamentSignalsServiceProviderTest.php` | `b4bcdc2c8f2b25ec8590f0853a92d63ea2bc8325` | Keep | Package config declaration and actual singleton registration. |
| `tests/src/FilamentSignals/Unit/InteractionRuleScannerSecurityTest.php` | `2a75b92f0dfb6166bc0aaf61564afc4c3753ba1d` | Keep | Private host, redirect and response byte-cap transport guards. |
| `tests/src/FilamentSignals/Unit/ResourceNavigationConfigTest.php` | `9f2fc48984885b90eef66bf58a3863c9083de46d` | Keep | Distinct configurable resource navigation groups and ordering. |
| `tests/src/FilamentSignals/Unit/SavedSignalReportResourceTest.php` | `9052ed1bf2151dcf5a4ec4edbc99173a9ec7e5c9` | Strengthen | One exact ID query per owner; retain policy registration and both ownership directions. |
| `tests/src/FilamentSignals/Unit/SignalGoalResourceTest.php` | `8bfec54cc1b7dc429f8d81c139031ac927140d13` | Strengthen | Exact ID selection for both owners instead of count and first-row query. |
| `tests/src/FilamentSignals/Unit/SignalSegmentResourceTest.php` | `8fc8c56642766d21bce1a408f16ac677cc1e2896` | Strengthen | Verify each owner's exact ID with one query per owner. |
| `tests/src/FilamentSignals/Unit/TrackedPropertyResourceTest.php` | `9059db15cf9b950786ab239e796958706896396a` | Strengthen | Verify exact IDs after each owner switch. |
| `tests/src/FilamentVouchers/Integration/ConfigurationPagesTest.php` | `a62d178c5bf4db446e7b3f8c25826b06a5d3d94f` | Keep | Read-only configuration and both actual mounted values. |
| `tests/src/FilamentVouchers/Unit/BulkGenerateActionTest.php` | `a7a8af239a077c1e67f44aad34994b40a856dad9` | Consolidate | Move excessive count to existing invalid input dataset; preserve no-row assertions and all cases. |
| `tests/src/FilamentVouchers/Unit/ConditionTargetDisplayTest.php` | `4659003ee45dcf2bcb064ec214c421f7784e06ff` | Keep | Invalid fallback and valid definition round trip. |
| `tests/src/FilamentVouchers/Unit/EditVoucherPageTest.php` | `91ee58acfd89a4ec67df5a347e36cb6b1e32d6e3` | Keep | Hydration, validation failure, target and metadata preservation. |
| `tests/src/FilamentVouchers/Unit/FilamentVouchersPluginTest.php` | `e7ab74fd273649c3023ef9093b5ead345fb2c0c1` | Keep | Actual resource, page and widget registration. |
| `tests/src/FilamentVouchers/Unit/GlobalCreationGuardTest.php` | `c60d51afd13b0bb9277fc58c84217d6f5622cf3c` | Consolidate | Single creation fixture proves no-context rejection and explicit global permission; preserve bulk guard. |
| `tests/src/FilamentVouchers/Unit/ModelVoucherTest.php` | `0756bb4ea07ba8971e473d2d2156e5a1b8c9183a` | Keep | Global null owner label and assigned-owner display. |
| `tests/src/FilamentVouchers/Unit/MoneyParsingStrictnessTest.php` | `889c7d44760c94e6a48e0501284c9379bec1eefa` | Keep | Exact minor-unit and basis-point parsing plus invalid and empty inputs. |
| `tests/src/FilamentVouchers/Unit/NavigationBadgeCacheTest.php` | `59cb05c767455ce4a506f645c45b028f9e00d565` | Keep | Cache regression across an actual new voucher. |
| `tests/src/FilamentVouchers/Unit/RedemptionChartFilterTest.php` | `4a78de35606204151481f26bbb8ef240a4d743e6` | Keep | Forged range clamping versus valid range point counts. |
| `tests/src/FilamentVouchers/Unit/VoucherFormRulesTest.php` | `70930cc8c409a86c83620c8e0ee9a34649b285fa` | Keep | Percentage cap and exact fractional upline normalization. |
| `tests/src/FilamentVouchers/Unit/VoucherOwnershipSectionTest.php` | `ddc257d5e872b86d42cdf1618bad41e2765a8666` | Consolidate | Exercise disabled and enabled schema visibility in one toggle lifecycle. |
| `tests/src/FilamentVouchers/Unit/VoucherWalletStatsWidgetTest.php` | `986a5f5fdd14b9320ca87177692af6792968c346` | Keep | Real wallet fixture and two-query budget. |

| `tests/src/Cart/Feature/Conditions/ConditionProviderRegistryTest.php` | `1f533c8d908ab12c6ff8f5351055d51db02acdc3` | Keep | Actual registry sync and provider provenance on resolved condition. |
| `tests/src/Communications/RecipientRoutingActionsTest.php` | `ee6aaf95de2ea24cbb6bd55dfddecad2d603b2cb` | Keep | Verified destination priority, forged recipient rejection and preference authorization. |
| `tests/src/Customers/SaveCustomerDetailsTest.php` | `53a62fe8fd63613312887c20961f6cbe5603bfec` | Keep | Distinct status/consent persistence, timestamp idempotence and invalid input rejection. |
| `tests/src/Growth/ExperimentMiddlewareDenialTest.php` | `27bd58198af7a1a5aa16403da6cd266153125fe3` | Keep | Actual fail-closed owner denial with warning evidence. |
| `tests/src/Growth/GrowthServiceProviderDirectiveCollisionTest.php` | `4dd4fcc39af694b062ad65125472625b44328f10` | Keep | Independent mismatched owner modes and directive collision errors. |
| `tests/src/Growth/ModelsAuditingAndActivityCoverageTest.php` | `89e9c20a95994804e5b0e726d10051c53d111d88` | Keep | Consolidated audit model contracts. |
| `tests/src/Inventory/Unit/BatchCreatedTest.php` | `1a790a147bae5211a6da470edf8f38388122bba6` | Consolidate | One in-memory event fixture retains identity, batch number and received quantity. |
| `tests/src/Inventory/Unit/BatchExpiredTest.php` | `8b28ed362de579def667879791af4d3bcd0c0503` | Consolidate | One in-memory event fixture retains identity, batch number and remaining quantity. |
| `tests/src/Inventory/Unit/BatchRecalledTest.php` | `962e5f361a2df3c18d373c6c1f3f540b3093d75d` | Strengthen | One in-memory event fixture with two batches checks actual summation and complete batch numbers. |
| `tests/src/Inventory/Unit/CostArithmeticTest.php` | `a155468649f72135c06de5f3c2724df6d09b1cc6` | Keep | Exact integer arithmetic, overflow and database aggregate precision guards. |
| `tests/src/Inventory/Unit/CostingMethodTest.php` | `e7d365bfabe86c700c03f6b39d453382e5a8d9df` | Keep | Named costing adapter and valuation resolution smoke; compare binding coverage in final pass. |
| `tests/src/Inventory/Unit/InsufficientInventoryExceptionTest.php` | `b6e52471bd949cedf3acacac2de0d970bbee2154` | Consolidate | Check exception hierarchy on existing string-ID instance; retain integer-ID variant. |
| `tests/src/Inventory/Unit/InventoryFacadeDiscoveryTest.php` | `25aaf0ef7484482a54ccd760b7da560a2b217bcd` | Keep | Actual manifest aliases and service identity. |
| `tests/src/Inventory/Unit/InventoryReceivedTest.php` | `d469405841694052421dda07303e0e8b8e5d9e4a` | Consolidate | Pure receipt payload contract needs no inserted records or factory graph. |
| `tests/src/Inventory/Unit/InventoryReleasedTest.php` | `1e9b7bf08e9459bf7396f05aed1c40c34dcd668d` | Strengthen | Keep event identity and add public event type, quantity and cart accessor assertions. |
| `tests/src/Inventory/Unit/InventoryShippedTest.php` | `d38e0e2c5d46f07ff7101d3a29dd32fc779a11b5` | Consolidate | Pure shipment payload contract needs no inserted records or factory graph. |
| `tests/src/Inventory/Unit/Models/InventoryAuditingAndActivityCoverageTest.php` | `628f6892ce1f140ecbc3cd05d24a98487960980c` | Keep | Consolidated distinct inventory model audit contracts. |
| `tests/src/Inventory/Unit/OutOfInventoryTest.php` | `51bf668c880f5303e850abc6d853c1e61404f177` | Consolidate | One in-memory event fixture verifies payload and exact location identifier. |
| `tests/src/Inventory/Unit/ReorderUrgencyTest.php` | `ec375f0a8a6995ec6f8c6095bc4dd7b08acf3e73` | Keep | Null and stockout threshold boundaries. |
| `tests/src/Inventory/Unit/TemperatureZoneTest.php` | `7320c6a9f423da8c5b516d6d4778315e5ce5fcf7` | Keep | Distinct compatible and incompatible temperature pairs. |

| `tests/src/Jnt/Feature/Commands/OrderCreateCommandTest.php` | `0f39e4e065c62035704651795d77d1c3c61ab0a7` | Keep | Independent success and API rejection through actual command invocation. |
| `tests/src/Jnt/Feature/Events/OrderCreatedEventTest.php` | `091978b760a7ed4722f2bdc4bbbcdc90a5222864` | Consolidate | Combine identical event payload and serialization fixture; retain null tracking and exact dispatch payload. |
| `tests/src/Jnt/Feature/WebhookScopeTest.php` | `85992cf57244b91a94df1ee823aceab9f32aaa49` | Strengthen | Single exact webhook ID query plus proof other provider row exists. |
| `tests/src/Jnt/Unit/Models/ModelsAuditingAndActivityCoverageTest.php` | `9941e5853e455ad81828008ada427e8d55626a3e` | Keep | Distinct auditable versus activity-only model categories. |
| `tests/src/Jnt/Unit/Services/JntClientLoggingTest.php` | `ed2c7540fb08d5261ad6d0c18e1a1cd35134c27e` | Keep | Actual nested sensitive field redaction in emitted log. |
| `tests/src/Jnt/Unit/SignatureTest.php` | `1b023e558911bf56206d18181ccfeedd4edc9e73` | Strengthen | Replace credential-like fixtures and duplicated digest formula with synthetic fixed expected digest. |
| `tests/src/Membership/Unit/InstallationTest.php` | `ca1cf2a8c8e23b5a3f4086a6321b850af2cbf5b4` | Consolidate | One schema fixture covers both tables, owner columns and unique index. |
| `tests/src/Membership/Unit/MembershipInvitationMigrationTest.php` | `6a4184f5ff6c000f2576f5509265cc915f960b8f` | Keep | Owning migration invocation, exact invitation schema, removed email field and persisted SMS recipient. |
| `tests/src/Membership/Unit/MembershipSubjectGuardTest.php` | `66a5887829bf036c698f7915060abbfab0547b5c` | Consolidate | Direct non-throw assertion replaces manual exception capture. |
| `tests/src/Membership/Unit/MembershipUniqueViolationTest.php` | `55399a2dff9f565d7b5a3d373f1b31206b2779df` | Strengthen | Add PostgreSQL SQLSTATE controls while preserving original SQLite-shaped exception cases; database engine policy belongs to PR #85. |
| `tests/src/Orders/Arch/PackageArchTest.php` | `4ff9b660952123c65e122cdc077fdd25a6ea6e78` | Keep | Package-specific architectural and dependency boundaries. |
| `tests/src/Orders/CheckoutDerivedKeyWarningTest.php` | `48f6f0a72e8ecdd8dea97464674387bd214c93f0` | Keep | Exact idempotency fallback warning and unchanged payload; relocation to Checkout is a separate final organization pass. |
| `tests/src/Orders/CompleteOrderTest.php` | `4e1a75cd319bc04065b9d29b12eb2c7a35a943fb` | Consolidate | Single completion verifies exact persisted state, existing metadata, timestamp and new metadata. |
| `tests/src/Orders/ContextualCartSnapshotTest.php` | `0a65859138f233288afb846b24449c273004a71b` | Keep | Different purchase contexts change content fingerprints and are retained in metadata. |
| `tests/src/Orders/ItemDiscountFoldedTest.php` | `be2becf793517bf86297ec8e8f4a7833094430fe` | Keep | Distinct excessive discount rejection and valid folded amount. |
| `tests/src/Orders/OrderConnectionTest.php` | `35805c3d0c6e2ff69bd732b76c645deba3feac77` | Keep | Separate configured package, explicit model and default connection precedence. |
| `tests/src/Orders/OrderDefaultStateTest.php` | `2e3e128c185bd50c14ffd0af4b0097846738722c` | Consolidate | Verify initial Created state before payment transition in one persisted order. |
| `tests/src/Orders/OwnerContextAfterCommitTest.php` | `d8e460cd2c2a389c52c99e833c8ed28e4d458d17` | Keep | Actual post-commit timing and original owner restoration. |
| `tests/src/Orders/PaymentIdentityConflictTest.php` | `174cdbf60a4a63110e77a8ad18226eb0b8d7a60a` | Keep | Raced uniqueness mapped to domain exception; unrelated integrity error preserved. |
| `tests/src/Orders/PaymentIdentityMigrationTest.php` | `d38ac8d015f0ac9bd03ccc4d36bf9e4f31c6bfa0` | Consolidate | Direct owning create migration and actual index checks subsume source text assertions; clean up table/config in finally. |

| `tests/src/Products/AttributeGroupOwnerScopingContractTest.php` | `c793007bc80a32da32edd96053048eabbdae800f` | Consolidate | Share read fixture across owner assignment, global visibility, explicit and contextual scopes, and foreign-owner rejection; keep three mutation guards separate. |
| `tests/src/Products/AttributeOwnerScopingContractTest.php` | `0c49c12ffa4f36986de6de291857f3b043f6ac42` | Consolidate | Share read fixture across owner assignment, global visibility, explicit and contextual scopes, and foreign-owner rejection; keep three mutation guards separate. |
| `tests/src/Products/AttributeSetOwnerScopingContractTest.php` | `be0ecd5f4e5429af8fc718608f4d03dbe8aa4454` | Consolidate | Share read fixture across owner assignment, global visibility, explicit and contextual scopes, and foreign-owner rejection; keep three mutation guards separate. |
| `tests/src/Products/AttributeValueOwnerScopingContractTest.php` | `12eb0d3582253f76307796b887035893cf8f05bb` | Consolidate | Share read fixture across owner assignment, global visibility, explicit and contextual scopes, and foreign-owner rejection; keep three mutation guards separate. |
| `tests/src/Products/CategoryOwnerScopingContractTest.php` | `49e1a297403387500f666fb9dd838b67a0cd3184` | Consolidate | Share read fixture across owner assignment, global visibility, explicit and contextual scopes, and foreign-owner rejection; keep three mutation guards separate. |
| `tests/src/Products/CollectionOwnerScopingContractTest.php` | `8690ea0dfab3eafe5966c57548d50bc0bcc67055` | Consolidate | Share read fixture across owner assignment, global visibility, explicit and contextual scopes, and foreign-owner rejection; keep three mutation guards separate. |
| `tests/src/Products/OptionOwnerScopingContractTest.php` | `8e60902232a0724e7a4877d279bacd5a19f29832` | Consolidate | Share read fixture across owner assignment, global visibility, explicit and contextual scopes, and foreign-owner rejection; keep three mutation guards separate. |
| `tests/src/Products/OptionValueOwnerScopingContractTest.php` | `8112ddd87bab77d2957b74728b453ffafd54f99d` | Consolidate | Share read fixture across owner assignment, global visibility, explicit and contextual scopes, and foreign-owner rejection; keep three mutation guards separate. |
| `tests/src/Products/ProductOwnerScopingContractTest.php` | `d829c55f3ae09c9a0196630fa77167bd9735e335` | Consolidate | Share read fixture across owner assignment, global visibility, explicit and contextual scopes, and foreign-owner rejection; keep three mutation guards separate. |
| `tests/src/Products/VariantOwnerScopingContractTest.php` | `ae186639a411b3a684249631fdce8df089159c33` | Consolidate | Share read fixture across owner assignment, global visibility, explicit and contextual scopes, and foreign-owner rejection; keep three mutation guards separate. |
| `tests/src/Products/OwnerScopingContractsTest.php` | `e26c3c6d51ce70bc4c090cd8271d679455253728` | Consolidate | Replace repeated owner-read setup with two owners and a global record; retain independent mutation guards and verify unsaved owner assignment before removal. |
| `tests/src/Products/CustomAttributeValuesBatchTest.php` | `d9c8d9c2f66fc1bc03f0d3a962aae2d9a34a8697` | Keep | Distinct query-budget regression and resulting batch count. |
| `tests/src/Products/Enums/ProductTypeTest.php` | `959587a03b6fabdc7ccee375c85c9b984af54d94` | Keep | Already consolidated type metadata and predicates. |
| `tests/src/Products/MassAssignmentGuardTest.php` | `5b6d9b016ecdada205f95c55a7a44eb8c2056125` | Keep | Dataset covers forged ID protection across ten models. |
| `tests/src/Products/ModelsAuditingAndActivityCoverageTest.php` | `04f42b8523d5ec9b1b85895594df9c697e752341` | Keep | Already consolidated audit and activity contracts. |
| `tests/src/Products/PolicyOwnerScopingTest.php` | `b0653664cfb8b27c020523dbcd323858a7c3d6c4` | Keep | Distinct disabled, current-owner and foreign-owner authorization branches. |
| `tests/src/Products/ProductDeleteCascadeTest.php` | `2743ac3ebb0ea76ef0cc29ad69019f540b1c5209` | Keep | Distinct product and option cascade boundaries. |
| `tests/src/Products/ProductEventDispatchTest.php` | `6f9138db1c1a460421bcb9f753517b73d41667aa` | Keep | Independent create and update event dispatch guarantees. |

| `tests/src/Inventory/Unit/InventoryAdjustedTest.php` | `da0d719772df79a7f63af44e9c30e50a3e8ebb79` | Consolidate | Same positive adjustment fixture preserves payload and difference; negative remains separate. |
| `tests/src/Inventory/Unit/InventoryTransferredTest.php` | `0ec215f0d4eb6593154a22b9a06b27b75217f048` | Keep | Distinct source and destination level payload identity. |
| `tests/src/Inventory/Unit/LowInventoryDetectedTest.php` | `a0da5881406f1c92f277933a8036c941550f235b` | Consolidate | One event fixture verifies payload, available balance and reorder point; null default retained. |
| `tests/src/Inventory/Unit/MaxStockExceededTest.php` | `d915c40203475df481d4a96af1ff098df2a45610` | Consolidate | One event fixture verifies payload and overage; null stock limit retained. |
| `tests/src/Inventory/Unit/ReceiveInventoryTest.php` | `9fc6603a3d8710c053bfb6b79fd1b50ec1241266` | Consolidate | One receipt lifecycle verifies creation, same level update and uniqueness; movement event retained. |
| `tests/src/Inventory/Unit/SerialStatusTest.php` | `43f3d05d5fa85fec016f13f322ea186916ea743c` | Keep | Persisted state vocabulary and allowed or forbidden transitions. |
| `tests/src/Inventory/Unit/Services/DeleteTraceabilityRecordTest.php` | `996182852d8f5662d78c129cfcf8a51a2538ab4f` | Keep | Stale balance, serial history, sold record and unused deletion cases. |
| `tests/src/Shipping/Feature/Actions/OperateShipmentBatchTest.php` | `e3000e160072caba765a59ed18657d3eabbeaa7a` | Keep | Authorization and duplicate batch identifier execution. |
| `tests/src/Shipping/Feature/Actions/ShipmentCreationEventTest.php` | `b3836deb4aca16e08eeeb30c2358ef937e844a08` | Keep | Distinct commit and rollback dispatch boundaries. |
| `tests/src/Shipping/Feature/Actions/WriteManualShipmentTest.php` | `3286f69cd86872f042b114107e4c2ade897cc601` | Keep | Lifecycle injection, invalid weight, deletion and explicit nullable service code. |
| `tests/src/Shipping/Feature/Actions/WriteReturnAuthorizationTest.php` | `166d7ab48c067fb54e4c70511d861810a503bbe8` | Keep | Lifecycle injection and cross-return item authorization and quantity validation. |
| `tests/src/Shipping/Feature/Models/RateConditionsAndRoundingTest.php` | `03167a812a9dc6795ce2e2ac9b478cf807ee4043` | Keep | Half-up percentage financial rounding regression. |
| `tests/src/Shipping/Feature/Models/ShippingAuditingAndActivityCoverageTest.php` | `fb6c24ed82f0a40a0905a726ddfbf6f304d7836e` | Keep | Audited core models and distinct event logging-only contract. |
| `tests/src/Shipping/Feature/Models/ZonePostcodeRangeTest.php` | `82c9bacede391d53ca4ac3c33baad594ab04f6d8` | Keep | Numeric variable-length and alphanumeric range comparison. |
| `tests/src/Shipping/Feature/ShippingOwnerScopeConsolidationTest.php` | `aec99d26e78f117ed9739675e932950523a08336` | Keep | Real owner-scoped visibility and exclusion of global records. |
| `tests/src/Shipping/GlobalZoneUniquenessTest.php` | `8e3c627b02e96e82b5a59379344ca6e8971afbcb` | Keep | Database uniqueness of global zone and canonical scope key. |
| `tests/src/Shipping/Unit/Models/ShipmentOwnerFillableTest.php` | `980ffb488bf86659b0a4729084f2313149d3f86e` | Keep | Direct model mass-assignment owner spoofing boundary. |
| `tests/src/Shipping/Unit/Services/FreeShippingResultTest.php` | `e0f282e6b82e21bc7a8280094aec60bd83349253` | Keep | Explicit and default fields, formatting and null remaining amount. |
| `tests/src/Shipping/Unit/Services/GeoZoneCandidateTest.php` | `dc3246943fe389dd6ac2054d95bc6d53dfa2e397` | Keep | Exact state match and fallback without partial state matches. |
| `tests/src/Shipping/Unit/Contracts/AddressValidationResultTest.php` | `1b8c523a6063c784371047795ae8962f873fc2ba` | Consolidate | Corrected address and warning predicates share one valid result; empty and error states retained. |
| `tests/src/Shipping/Unit/Data/LabelDataTest.php` | `c531105c352458c8668b25bc0e1b7c025b99facc` | Keep | URL/content combinations, null defaults and decoding. |
| `tests/src/Shipping/Unit/Data/ShipmentItemDataTest.php` | `4c303d6e78db819d51da342a3760c28e306e85f8` | Keep | Distinct full and default shipment item contract. |
| `tests/src/Shipping/Unit/Data/ShipmentResultDataTest.php` | `1881a4ed17b6c343c58781449768f571a541ae07` | Keep | Successful and failed results and successful no-tracking case. |
| `tests/src/Shipping/Feature/Actions/GenerateLabelTest.php` | `e9ad964d009cbe4be7daba5fd88891520e4bdff2` | Keep | Carrier label integration and missing tracking rejection. |
| `tests/src/Shipping/Feature/Actions/ReturnAuthorizationStateTransitionTest.php` | `9b2ab0ac5e8102b1e4e61f9338cb97a4d6803b98` | Keep | Approve and reject audit transitions and nonpending rejection. |
| `tests/src/Shipping/Feature/Actions/ShipmentWeightRecalculationTest.php` | `8676ee1b1893c7bcf94cb6e0c021980f1fa218c5` | Keep | Aggregate query budget and stale instance persisted metadata. |
| `tests/src/Shipping/Feature/Drivers/TrackingReferenceEntropyTest.php` | `1e5c9d96adad6a80e4e204b812b42045b61d9e90` | Keep | Distinct driver tracking reference format and uniqueness. |
| `tests/src/Orders/CancelOrderTest.php` | `c1099105db2b757615da6e33e1ba6a8d759ba5f1` | Keep | Success, already-canceled and stale concurrent cancellation controls. |
| `tests/src/Orders/ChildInheritanceTest.php` | `c9b919970a3b96c6923aaa18ea34ae13c21ebf28` | Keep | Parent owner inheritance, unknown parent and required ID. |
| `tests/src/Orders/InvoiceNumberTest.php` | `b958f541c90fb659624e04a623b42ea0eb7d2413` | Keep | Download reuse, distinct numbers and stale caller assignment. |
| `tests/src/Orders/OrderAuditingAndActivityCoverageTest.php` | `660a059d51e5d93d18e0db0431db6931817c2953` | Consolidate | Shared model audit loop preserves note logging and separate address contract. |
| `tests/src/Orders/OrderIntegrationListenerTest.php` | `89fffdf9d7a3355a8333f60b06f04c5c7c56f0e7` | Keep | After-commit queue and stale fulfillment suppression versus release. |
| `tests/src/Orders/OrderTransitionMatrixTest.php` | `0978c507834fd78d737061880c1bef0d7b187739` | Keep | Explicit configured state transition matrix. |
| `tests/src/Orders/PendingLedgerExerciseTest.php` | `a83e54d2e161d21873ba6cf70559b96fafa9f8c1` | Keep | Crash-reconciliation financial idempotency contract; suite ownership relocation candidate. |

| `tests/src/Pricing/CartBuyablePriceResolverTest.php` | `e94c69cfc5407d9f7f6237ba9ed763268eebc636` | Keep | Calculator adapter forwards exact buyable, quantity and context and maps discount and currency fields. |
| `tests/src/Pricing/PriceResultDTOTest.php` | `8d2f1259228bc66101787dc2d75585fc374ab243` | Consolidate | Discount predicates, savings formatting and populated/default DTO contracts share fixtures; retain final/original formatting, invalid currency and immutability. |
| `tests/src/Pricing/TierResolverTest.php` | `964b67a0894fc534c532990b37d970973a2bcfac` | Keep | Active tier selection matrix, inactive list and segment eligibility boundaries. |
| `tests/src/Pricing/OwnerScopedPricingReferenceTest.php` | `f065c4de78715395f935d049541ba3d0324d0469` | Keep | Invalid classes, abstract models, unresolved morph aliases and default owner-column authorization failures. |
| `tests/src/Pricing/PricingSettingsTest.php` | `d97fbce0c806d5560f2a5dbc946dc5986cf029a3` | Consolidate | Remove reflection-only property existence checks that restate typed declarations; verify settings group names and public symbol/format methods, retaining each precision and amount case. |
| `tests/src/Pricing/LifecycleHygieneTest.php` | `362796256bcbddeca0dbe18e0e1d3a7d3437b5b6` | Keep | Deactivation at model and calculator boundaries, application and database default uniqueness, effective-time parsing. |
| `tests/src/Pricing/PriceListOwnerValidationTest.php` | `8e84a4bbe129f71b0796dbb3c448f374e919450b` | Keep | Distinct customer and segment cross-tenant guards, disabled owner scope enforcement, and independent stored owner defaults. |
| `tests/src/Pricing/CurrencyResolutionTest.php` | `e2582336dfa55de21f8ad1e0ce261ce2ea984546` | Consolidate | Matching and mismatching default-list currencies use one fixture; retain separate mismatched price, customer, segment, tier, explicit list and per-currency default cases. |

| `tests/src/Pricing/OwnerScopingTest.php` | `fc1bb1ba69ab3d4559e571e620ff92408c79e91c` | Keep | Separate explicit global scope guards for price lists and promotions, malformed owner rows, and include-global control. |
| `tests/src/Pricing/OwnerSlugUniquenessTest.php` | `abb20f6467cb36e14ba8b228f4931ade1ec4a5ef` | Keep | Independent schema-level global and tenant slug uniqueness, idempotency and exact-owner ensure behavior. |
| `tests/src/Pricing/PromotionTargetingAndValidationTest.php` | `ba9c6d5cc76ba42c8623c52f616d8982cc49101c` | Keep | Canonical and aliased morph resolution, integer range, unresolved id rules, independent validation errors and lifecycle transitions. |
| `tests/src/Pricing/PriceTierModelExtendedTest.php` | `37e0fba649dfd05b8c5df6adcbc64e8412302439` | Consolidate | Share one deliberately unordered persisted tier matrix for ordered and quantity scopes; preserve exact amounts, bounds and relationship/cast assertions. |
| `tests/src/Pricing/PriceModelExtendedTest.php` | `868467e17dd745f090915dccf7dc1301bb50e18f` | Consolidate | Share price-list fixtures for date predicates and SQL active scope, and compare-price positive, null and equal cases; retain exact persisted amount and relationship checks. |
| `tests/src/Pricing/Feature/PricingOwnerScopeConsolidationTest.php` | `60694fd1fd939badc32e4f0b024acdf715836e5b` | Keep | Read isolation, write exclusion, explicit ownership, cancellation/deletion rollback and stale-copy rejection. |

| `tests/src/Pricing/CalculateManyTest.php` | `1d77ff920fec05d3485cd78678e91217c0d753b7` | Keep | Distinct default/explicit lookup budgets, empty and twenty-line batches, per-context parity, detailed query costs and owner-scoped parity. |
| `tests/src/Pricing/CrossTenantIsolationTest.php` | `8b6f77ae2434981dbae7e81877f8ea99ff337a0b` | Keep | Independent cross-tenant, unresolved-owner, auto-assignment, malformed tuple, morph alias and global/tenant reference guards. |
| `tests/src/Pricing/PriceListModelExtendedTest.php` | `29c8389b17a85eafa4e9a28aa05e7aa246911eaa` | Consolidate | One persisted schedule matrix verifies all active predicates and exact SQL scope results; retain default, ownership, cascade and rollback boundaries. |
| `tests/src/Pricing/PriceCalculatorTest.php` | `d213a996e244ff8d836c2ff085aa9211635cbc5b` | Consolidate | Fold base breakdown into base calculation and remove DTO property reflection contract already asserted by PriceResultDTOTest; assert actual fallback values for unmatched context. |

| `tests/src/FilamentOrders/Integration/CoverageBoostTest.php` | `6ff4902a4b6b691ea2713c70e812b4a39e131c49` | Strengthen | Plugin registration asserts actual resource and widget registrations; retain independent schema smoke boundaries. |
| `tests/src/FilamentOrders/Integration/OrderTimelineOwnerContextTest.php` | `41a8c6f128004649deb6ba79d566bdca6978c5dc` | Consolidate | Mount and stable hydration share a visible order fixture; retain cross-owner mount, owner switch and locked properties. |
| `tests/src/FilamentOrders/Integration/OrderTimelineWidgetTest.php` | `965e2609bcc912ba639a2869f7dbbc4074f955f2` | Keep | Payment, note, shipment and creation event composition under a scoped order. |
| `tests/src/FilamentOrders/Integration/ViewOrderActionHandlersTest.php` | `68850686ae778d6505f177c46cc398793fbb1eeb` | Keep | Mocked payment and shipping failure handlers each execute against their own order state. |
| `tests/src/FilamentOrders/Integration/ViewOrderHeaderActionsTest.php` | `6b2be92ad5e1abd80e5f21d293d227b8d103ea86` | Consolidate | Processing shipping and invoice feature visibility share the same authorized processing order fixture; retain pending confirmation. |
| `tests/src/FilamentOrders/Unit/OwnerScopingTest.php` | `ad9a644f4baf019f7084b311eabd247abf1dd0ef` | Keep | Resource-level owner plus global selection excludes another owner's order. |
| `tests/src/FilamentOrders/Unit/Persistence/FilamentOrdersCacheTest.php` | `14ca2bb80e78a5862c42bee9d5df8ceb556d3084` | Keep | Owner/global cache tags, malformed owner, terminal revenue exclusion and cached query budget. |
| `tests/src/FilamentOrders/Unit/Widgets/OrderStatsWidgetTest.php` | `6baae792e0a14fcd05fe0d120249fcecec65b9c9` | Keep | Scoped revenue and order count with currency, date and foreign-owner negative controls. |
| `tests/src/FilamentOrders/Unit/Widgets/OrderStatusDistributionWidgetTest.php` | `2133008c43271bc0e9d602c41ace38d0fde5dd5f` | Keep | Exact chart values and labels for owner plus global records excluding foreign rows. |
| `tests/src/FilamentOrders/Feature/InvoiceDownloadRouteTest.php` | `95b67383d0c47802a16f06f56a93b9a071b92d6d` | Keep | Distinct HTTP cross-tenant, permission, missing owner, explicit global, malformed ID and success paths. |

| `tests/src/FilamentSignals/InteractionRuleScannerRebindingTest.php` | `fa5a9b72b33743ac559d8c2c52116236eef1a8ba` | Keep | Mixed DNS rejection before transport, ASCII byte cap and multibyte byte limit exercise distinct security cases. |
| `tests/src/FilamentSignals/Unit/FilamentSignalsPluginTest.php` | `876c33c638c81db345bbc0865a0e806c46800b31` | Keep | Exact registered resource and report page lists via mock panel. |
| `tests/src/FilamentSignals/Unit/InteractionRulePageGuardsTest.php` | `381636b5b8b764fcebb7ff840d0df51026befb58` | Keep | Guest permissions, page hook wiring, unique owner slug and scan allocation/query budget, preview operator isolation. |
| `tests/src/FilamentSignals/Unit/ReportDateSanitizationTest.php` | `f3216debf8eeb320eac233398c9b91c028123533` | Consolidate | Valid, reversed, malformed and excessive ranges share one sanitizer contract; exact default and clamp boundaries; retain render query cache test. |
| `tests/src/FilamentSignals/Unit/ReportPageSearchColumnsTest.php` | `d73424398c5f9464d5b3c93ee052b65ecd1ca4a0` | Consolidate | One configuration fixture verifies custom labels and search behavior across acquisition, content and live activity; keep journey and URL security independently. |
| `tests/src/FilamentSignals/Unit/ScannerBoundsTest.php` | `33a6e57e26fa54731665bbfad161465728a47e45` | Keep | Local scan file count, root dedupe, byte limit and back-office route exclusion. |
| `tests/src/FilamentSignals/Unit/SignalAlertLogResourceTest.php` | `0206793b1da77fc2375365f08642373a27d9c228` | Keep | Policy registration, widget permission, resource-level owner scope and alert deletion/cascade boundaries. |
| `tests/src/FilamentSignals/Unit/SignalAlertRuleResourceTest.php` | `4e8ddea96354cb7f9128a09a06b450a789f927d5` | Keep | Rule owner query and projected property-name contract. |
| `tests/src/FilamentSignals/Unit/SignalsStateAndMutationGuardsTest.php` | `be9c62e5352f11a61bc0ba3051b8973f45cf1de8` | Strengthen | Independently exercise inaccessible property and segment validation; prior combined payload threw before checking segment. Retain goal and state sanitization guards. |
| `tests/src/FilamentSignals/Unit/Widgets/SignalsStatsWidgetTest.php` | `b1d88fe6c7ef5f7b8b6fb28006272c19198df8c9` | Keep | Owner-scoped stats and chart labels/values, dashboard registrations and missing-owner failure. |

| `tests/src/Signals/Unit/NominatimGeocoderTest.php` | `315a13bcc493fc46460e3228c4bc73d46c10ea73` | Keep | Invalid coordinate transport rejection and successful response without an address. |
| `tests/src/Tax/Arch/PackageArchTest.php` | `8b3633d01a7c8e38cae3bfeae397309bd71d052a` | Keep | Package-specific architectural constraints, including public contracts and data dependency boundaries. |
| `tests/src/Signals/Feature/SignalEventIdempotencyIndexTest.php` | `c0b56b29daad1ca2586e1e0465bbf220b39fe873` | Consolidate | Assert the actual named unique schema index and indexed columns rather than lengths of literal or hypothetical strings. |
| `tests/src/Tax/TaxModelsTest.php` | `9ce1e324144362d44c1219fecf5ccb34b667469d` | Keep | Canonical addressing references and persisted district association. |
| `tests/src/Vouchers/Unit/VoucherSchemaDefaultsTest.php` | `a7b306d352485b2dffd5ad3ba8e070f70930ea3e` | Keep | Raw database status default and actual global unique constraint. |
| `tests/src/Tax/Unit/Models/TaxAuditingCoverageTest.php` | `ba40a7563fa1bb4e8a0aa4892e8a8073ef437b45` | Consolidate | One audit model contract checks all four model traits and interfaces. |
| `tests/src/Ticketing/Feature/TransferExpiryTest.php` | `ec3724e7b2ba40d501599069a2d4cf434d6bb252` | Keep | Exact deadline rejection through service/action and independent null deadline eligibility. |
| `tests/src/Ticketing/Feature/SeatingModeCastTest.php` | `bacbc43a1411b2bfcc2abccfa0a16efd673cd0b7` | Consolidate | Assigned mode is already covered by the complete enum case loop; assert hydrated persisted values including null. |
| `tests/src/Vouchers/Unit/StackingPoliciesTest.php` | `28db3964b4449a9ef82f81ce4fdffe8ea2580eb0` | Consolidate | Reuse denied decision for serialization while keeping allowed/denied predicates and nullable fields. |
| `tests/src/Tax/Unit/Services/ExactRateApplierTest.php` | `5b09ef21536b92d09e40fa75019e75d6565a3045` | Keep | Positive/negative rounding ties and overflow rejection for both integer extremes. |
| `tests/src/Ticketing/Unit/PassDataTest.php` | `2d9badd1eaba1104c57d3a379ec478ed069c3c52` | Keep | Default, populated named fields and immutable issuance timestamp contracts. |
| `tests/src/Vouchers/Unit/Models/VoucherAuditingAndActivityTest.php` | `e101895aa493178f11b64ca514e187a6a4e7a348` | Consolidate | One model matrix checks auditing and activity traits for all three models. |
| `tests/src/Shipping/Unit/Support/DestinationAddressValidatorTest.php` | `d43215b72be2b22f0ccdfbb0b0d682818198e740` | Keep | Complete destination, missing field, malformed postcode and unavailable optional integration. |
| `tests/src/Ticketing/Feature/TransferPassTest.php` | `c6e72b44530da69683d994b3580dde5980a679ca` | Consolidate | Successful transfer also checks persisted pass number, QR and barcode; retain used-pass rejection and disabled owner mode. |

Removed after full review: `tests/src/Ticketing/Feature/TransferPassPreservesCodesTest.php` (blob `2e3aeb91c7798dfbac4501e67962ce7a70f2f7c8`); all three identity assertions retained in `tests/src/Ticketing/Feature/TransferPassTest.php`.

| `tests/src/Signals/Feature/TrackedPropertyGrowthCascadeTest.php` | `509a2c92812418c9c7c214796b0b7813cc38409c` | Keep | Optional growth schema removed after priming and property deletion succeeds without stale table detection. |
| `tests/src/Signals/Feature/BrowserPagePropertyContributorTest.php` | `be71ddc41d51861addef51f49ad215354fa3b5ab` | Strengthen | Verify replacement of a distinct contributor of the same class and exact invocation count; prior identical-object assertion passed even for duplicate calls. |
| `tests/src/Signals/Unit/Support/DuplicateKeyViolationTest.php` | `a93965bdfe2a793e2240325fcfb40497abe948ec` | Keep | Distinct unique and nonunique driver error classifications; database policy changes are outside this test-only pass. |
| `tests/src/Shipping/Unit/Services/LimiterOwnerSegmentTest.php` | `ea9100d631fb4832b9dd2fced349f6bc026a2450` | Keep | Owner A exhausted budget and owner B independently successful. |
| `tests/src/Tax/Unit/Queries/TaxReferenceLockTest.php` | `8aeec35ddd8bdab417fcac3bf94c9d7e248a75a1` | Keep | Separate sorted query budgets and reserved/missing class validation. |
| `tests/src/Engagement/ModelFactoryTest.php` | `7c65abbb829127d8e4ce210c136e36a7d1f82c00` | Keep | All six distinct public factories persist required polymorphic models; revisit overlap with model integration tests in later pass. |
| `tests/src/Signals/Feature/GlobalUniquenessTest.php` | `f3dc85246c9114b92422bdd7945fbbcfd212e00b` | Keep | Database global slug uniqueness and owner scope key generation for identical tenant slugs. |
| `tests/src/Vouchers/Unit/VoucherEnumsTest.php` | `7ea55d694e0a6a07d86392fbb1572ef524fa4542` | Consolidate | Status label, description and usability matrix uses one state instance; move voucher type descriptions into owning enum suite. |
| `tests/src/Shipping/Unit/States/ShipmentStatusTest.php` | `437dafc1c338bab8876e89276cf445e195596af4` | Consolidate | One shipment fixture checks pending, delivered, in-transit normalization and cancelled terminal behavior. |
| `tests/src/Cart/Unit/Support/CartMoneyTest.php` | `610b29f539e89760f4b659566fb8c094b50f17c2` | Keep | Currency normalization, independent rounding modes, JPY precision, invalid mode and snapshot default. |
| `tests/src/Membership/Unit/MembershipInvitationOwnerScopingContractTest.php` | `6c477d554148ecb748fa0e1c4f9cb255011ede26` | Keep | Shared owner contract applied to distinct invitation model; do not remove tenant isolation cases. |
| `tests/src/Membership/Unit/MembershipApplicationOwnerScopingContractTest.php` | `7df0c6c25c0079ce22a828c4b9d97ff1b3f81ba7` | Keep | Shared owner contract applied to distinct application model; do not remove tenant isolation cases. |
| `tests/src/Cart/Unit/Listeners/HandleUserLoginAttemptTest.php` | `3efdda18b71e263bc1143f41bc122c88bf978661` | Consolidate | Guest login and shared-cache leak assertion share the same credential fixture; retain missing credential shape and authenticated path. |
| `tests/src/Communications/CommunicationsManagerTest.php` | `81913d984ea1cf89e4adc02a67a460e949cd533d` | Keep | Real notification manager creates a persisted record; custom table mapping contract. |
| `tests/src/Ticketing/PassTransferOwnerScopeTest.php` | `b9cd779bde94368a3d813fbd0b8850bea47ffb58` | Keep | Model-disabled scope and custom owner-column authorization guard with positive and negative controls. |
| `tests/src/Vouchers/Unit/VoucherTypeEnumTest.php` | `0f5f97c505f469fcdefa0dbbae5397291af91280` | Consolidate | Canonical type matrix now includes exact descriptions for all seven values, retaining partition and execution semantics. |

| `tests/src/Affiliates/Unit/PayoutMinimumsSettingsTest.php` | `d164b529c1d4c4e31827383aeef53791f500f97a` | Consolidate | Settings group and migration defaults use the same loaded settings contract; preserve config fallback and saved precedence. |
| `tests/src/Docs/Unit/Models/DocEmailTemplateTest.php` | `5db941359ef8f8b0847e5b3a4a984e80e80f8a62` | Keep | Real owner-scoped slug uniqueness and one-pass malformed placeholder rendering. |
| `tests/src/Cart/Feature/Conditions/ConditionResolverTest.php` | `769b4fb4f68b8cd0e913fc5f2aaaf0e552984ac3` | Keep | Interface conversion, registered callback and unsupported input exception. |
| `tests/src/Docs/Unit/Models/DocVersionTest.php` | `f12810a921a0c629f3323cc0cdd2a34eca8b2732` | Consolidate | Diff only reads snapshots, so avoid two persisted document/version factories; preserve restore and foreign-owner guard. |
| `tests/src/Jnt/Unit/OrderBuilderTest.php` | `ef27afa7b8cb788a94e4de9a308ac896b788016a` | Keep | Actual external payload mapping including integer monetary conversion, insurance and COD. |
| `tests/src/Signals/Unit/Models/SignalsAuditingAndActivityCoverageTest.php` | `087fa1e77f0446ef2557e7ac1775584b4bd9391c` | Keep | Already consolidated control-plane and deliberately unaudited high-volume telemetry model contracts. |
| `tests/src/Vouchers/Unit/VoucherDataMoneyTest.php` | `32b971027e8084c1a2b54a68f911711b6c62c088` | Keep | All float-rejection fields, noncanonical alias rejection, immutable snapshot round trip. |
| `tests/src/Membership/Unit/MembershipCommandsTest.php` | `4770edf50ee00d17f5bfd3e408583998f3a399fd` | Consolidate | Canonical command and absence of host pivot generator share command registry lookup; preserve sync and pruning behavior. |
| `tests/src/Vouchers/Unit/VoucherExceptionsTest.php` | `cdda104f0c51361d8662fefd86a4565b39b9d1e8` | Consolidate | One exception matrix preserves each concrete type and exact distinct public error message. |
| `tests/src/Cart/Feature/OwnerFillableTest.php` | `85ead6c52045baf75cf226ee3952b91af0ccd43d` | Keep | Mass assignment cannot spoof owner for cart or condition; verifies actual assigned owner. |
| `tests/src/Vouchers/Unit/Compound/CompoundEnumsTest.php` | `3e05551015bf60974b6c581159288ae73c83b665` | Keep | Complete distinct enum metadata and composite predicates already consolidated. |
| `tests/src/Ticketing/Feature/PassLifecycleEventsTest.php` | `5688215710bb79355f5ec6892985ce5291e461bc` | Consolidate | Eliminate unused shared pass creation for void and expiry; preserve each distinct lifecycle event. |
| `tests/src/Engagement/ResponseServiceTest.php` | `b6cc8238d885f5d54bb3ed176004bddf9c5494f3` | Consolidate | Response creation and update use a single persisted identity with exact active row; preserve cancelled restoration and privacy cases. |
| `tests/src/CashierChip/Unit/ListenersTest.php` | `696231ca9cbea58163069995cea74b00662a7815` | Keep | Paid event without token and separate payment method token update. |
| `tests/src/Docs/Feature/DocumentApprovalRequestsTest.php` | `da26a25d4e5f03aae554ad55d0546dc7d0eab33c` | Keep | Request/remove behavior, expired input, settled evidence rollback and other document rejection. |

| `tests/src/Chip/Unit/Testing/SimulatesWebhooksTest.php` | `0b1f0640b87c7e4ee02220502f8f4a7fbcfd85ad` | Consolidate | Remove uncalled wrapper methods from the local test fixture; retain paid simulator payload and signature verification mutation. |
| `tests/src/Growth/TrackedPropertyCleanupTest.php` | `dac1ea366b1880093be0c31bf96d2ac5fdc78025` | Keep | Deletion cascades to experiment, variant and assignment, verified without owner filtering. |
| `tests/src/Docs/GlobalTemplateUniquenessTest.php` | `4ee2e1394deb6b49be11ca68bd177bdcd2de3d1a` | Keep | Distinct global duplicate and cross-owner same-slug database constraints. |
| `tests/src/CashierChip/Feature/PerformsChargesTest.php` | `d40eb0ca656e14209f356267bc64f67c4244bc6b` | Consolidate | Reuse successful charge for payment retrieval; retain bounds, pay, explicit currency and refund cases. |
| `tests/src/Customers/GlobalSegmentUniquenessTest.php` | `849e616e7c074fc018236a4add0b6be9cb570394` | Strengthen | Verify exact persisted segment IDs for both owners instead of existence alone. |
| `tests/src/Growth/ExperimentContextSupportTest.php` | `450ad2dac74e797aaa5358d6637b8fc6664d2621` | Keep | Absent context and actual assignment propagation to helper, facade, Livewire and browser. |
| `tests/src/Chip/Unit/Commands/CommandExecutionTest.php` | `f4dcf076f21fc28a52d5ff6f0ec28e5d1abf979c` | Consolidate | One command instance per distinct command checks all public options and exact defaults. |
| `tests/src/Growth/DuneBoundaryTest.php` | `524a81197c66aedf99e3b674f819bcffa7dea1f8` | Keep | Package-specific architecture and actual booted router, registry, commands and tables. |
| `tests/src/Docs/DocNumberUniquenessTest.php` | `788199f334d447d473b3a021cf3b33c72d99eea0` | Keep | Application-level and database-level uniqueness with separate owner reuse. |
| `tests/src/CashierChip/Unit/ManagesCustomerTest.php` | `3b3e8e908165a825ce310e408575c7a626b54c84` | Keep | Mapped contact details, financial defaults and separate existing/missing customer exceptions. |
| `tests/src/Cart/Unit/Conditions/TargetTest.php` | `9dc4573589d093ae4d018ffb6bb2ce94fc5d0747` | Consolidate | One matrix checks default builders, with independent chained target overrides retained. |
| `tests/src/Jnt/Unit/Shipping/JntPricingParityTest.php` | `6377845d12cfbf07f099a455abeca985e1ecbd70` | Keep | Distinct public driver and cart integration quote parity for a regional destination. |
| `tests/src/Tax/Unit/CurrencyHandlingTest.php` | `e74e836f6acf429b4cb2a181188bad4f2f046275` | Keep | Calculator context normalization and DTO currency fallback, including invalid configured default. |
| `tests/src/Jnt/Unit/Health/JntHealthCheckTest.php` | `38259c1b4aa384df1673c2ff68933b0024866fc7` | Consolidate | Remove constructor type assertion and share name/fluent timeout with a real warning check; retain configured success. |
| `tests/src/CommerceSupport/SettingsExchangeRateProviderTest.php` | `2e59a3249ef63f4b25086a0513319aaaaddf451f` | Keep | Migrated settings, config fallback, saved precedence and dated rate history. |

| `tests/src/Cart/Unit/Conditions/ConditionSelectorMatcherTest.php` | `4ad53551a407d531b3da18b62bebef365d6f739c` | Keep | Strict operators, conjunctive filters, missing attributes and numeric identifier DSL matching. |
| `tests/src/Vouchers/Unit/VoucherServiceRecordUsageLimitsTest.php` | `c6848e74ec9c1d4433eafcea81832f59762da3c4` | Keep | Distinct global versus per-user enforcement and actual recorded event. |
| `tests/src/FilamentCustomers/Unit/RelationManagersTest.php` | `a5c91028b2e1206a53463add50d93be40b7459fc` | Keep | Both real schema and table components for distinct relation managers. |
| `tests/src/Chip/Unit/ResolveWebhookPurchaseIdTest.php` | `ed96682b1b866f10a1c93d206196dc8de7ad7c5d` | Consolidate | Shared payment payload verifies both resolver APIs; negative matrix retains missing type, unrelated type and empty related ID. |
| `tests/src/Products/MeasurementNormalizerTest.php` | `d9f9c5c07c5d68490e7bb0135534cbcfd4d43d71` | Keep | Numeric conversions, missing and invalid measurements, aggregate weights and integer overflow. |
| `tests/src/Vouchers/Architecture/PackageArchTest.php` | `9de96dbf48361ffa4dfc7b2eca85b9196dd50107` | Keep | Package-specific API, platform, feature and host application dependency boundaries. |
| `tests/src/Communications/PublishTemplateActionTest.php` | `ba337acad8f15e338ae3a9851ac3a64966dca2ae` | Consolidate | Remove direct event constructor assertions subsumed by real dispatch assertions on all four payload fields. |
| `tests/src/CashierChip/Unit/EventsTest.php` | `6fb10a12c445e64d4205394f1ce27d7a7576077f` | Consolidate | Shared billable and subscription references across distinct concrete event payload contracts; retain failure reason and renewed purchase ID. |
| `tests/src/Vouchers/Unit/VoucherCascadeTest.php` | `ea45f2ec7c3f610dfbf7c577b3b6c151b59d4d12` | Keep | Both raw-model and service deletion cascade to usage and wallet. Main already converts this fixture to PostgreSQL via merged PR 85; recheck after sync. |
| `tests/src/CommerceSupport/ResolveOwnedModelOrFailActionTest.php` | `ea1a7039be87769feb9a1397622bdb496e7d1f3e` | Consolidate | Matching and foreign owner resolution share persisted record and schema; exact returned record ID and authorization failure retained. |
| `tests/src/Chip/Feature/OwnerResolutionTest.php` | `516514d4b847cec70d0ede7bc71d5c58f7028197` | Keep | Missing/unknown brand, empty/malformed mapping, missing type and nested owner identity. |
| `tests/src/Chip/Feature/Console/SyncChipRecordsFromApiCommandTest.php` | `0571811e30747ea6451aedb437d7aeb3bdb5ab03` | Keep | Multiple purchases, normalized status filter and empty command input output. |
| `tests/src/Affiliates/Unit/PayoutResultAndFacadeTest.php` | `3b4713f99303a8c4f6f7302ada3e16e00b4bc1d2` | Keep | Distinct success, failure, pending, explicit constructor and optional failure code contracts. |
| `tests/src/Affiliates/Unit/CommissionCalculationResultTest.php` | `e8d45c0920636a7d24b59f426af48cf35c9a5a9a` | Consolidate | One populated DTO verifies exact serialization, totals, metadata and both bonus predicates; retain volume-only and zero bonus cases. |
| `tests/src/Engagement/TraitDelegateParityTest.php` | `d7bba8a89c5eb6ed0dd8837118b825f46ccf6bbb` | Keep | Actual trait/manager parity and exact persisted follow identity and count. |

| `tests/src/CashierChip/Feature/ChipGatewayTest.php` | `fdae35644e81366c8fff4cd8dbf8b8b55a5814d5` | Consolidate | Share URL and custom-panel route fixtures while preserving external redirect rejection and allow-list behavior. |
| `tests/src/FilamentVouchers/Unit/UsageTimelineWidgetTest.php` | `33ad572e4a5d7a92bb3978ff0c96a65ca5ce1067` | Keep | Aggregation accuracy and bounded timeline are independent contracts. |
| `tests/src/CommerceSupport/CurrencyConverterTest.php` | `aee70e746fbfc4d60fa68f989e47e667be91cfe7` | Consolidate | Reuse configured exchange rates for bidirectional conversions, missing rates, target currency totals and unconvertible legs. |
| `tests/src/Ticketing/Feature/BulkTransferPassesTest.php` | `4952c0f738b6333307531d512cf10d023c455cdb` | Simplify | Size validation occurs before querying passes; remove unnecessary persisted pass fixtures while retaining scope and successful transfer coverage. |
| `tests/src/Communications/PolicyTest.php` | `36ecf72829e341b788fe599996207fc6aa3ec3ca` | Keep | Same-owner, cross-owner, and global read-only authorization cases are distinct. |
| `tests/src/FilamentAffiliateNetwork/Feature/MerchantDashboardPageTest.php` | `e34e1e26fb630e2b0dff9aef74ef8fd65493241c` | Keep | Owner scoping, pending companion exclusion and network widget absence are distinct contracts. |
| `tests/src/Tax/Unit/Actions/BulkExemptionLockingTest.php` | `60f8c4f11504a16bcf10901b2403f74e5ecba228` | Keep | Approval/rejection locking, rollback and private method visibility exercise separate guarantees. |

| `tests/src/AffiliateNetwork/Unit/Models/AffiliateOfferCategoryModelTest.php` | `ef5f87afcf748b474feab27ef80595b41c84c846` | Consolidate | One category deletion verifies child reparenting and offer foreign-key nullification; preserve owner scoping and uniqueness. |
| `tests/src/AffiliateNetwork/Unit/Models/AffiliateOfferCreativeModelTest.php` | `0fe88ba7ae613e8c00b5501466c818da80db7bb6` | Keep | Distinct creative type dimensions and HTML payloads, persisted metadata, removed URL column and SVG media restriction. |
| `tests/src/AffiliateNetwork/Unit/MorphMapTest.php` | `e7cd0c9d332440038b64c43208651cc93cc1d5ef` | Keep | Thirteen persisted morph aliases and inverse mapping. |
| `tests/src/AffiliateNetwork/Unit/Services/CreatorBalancesTest.php` | `4237e6b0b7390a5ab4cb14a5f3025fcedad1489d` | Keep | Distinct currency aggregation and posted versus pending or excluded financial states. |
| `tests/src/AffiliateNetwork/Unit/Support/UserKeyAffiliateIdentityResolverTest.php` | `78655f2e0ca44c972933d97f9a5bfbc1232b43c5` | Consolidate | Share user and driver across same-owner, global and foreign-owner scope checks; preserve all outcomes. |
| `tests/src/Affiliates/Unit/AffiliateProgramTierModelTest.php` | `c858ba0680cca147f79a0447c2f1f3f32358128c` | Consolidate | Reuse persisted tier for commission percentage while retaining exact basis-point casts, benefits and relationships. |
| `tests/src/Affiliates/Unit/AffiliateSupportMessageModelTest.php` | `bb7abb66fa5c91d06e86a4684dea4058ec9f8c06` | Keep | Separate anonymous, affiliate and staff identities; no ORM identity boundary and nullable staff or affiliate IDs. |
| `tests/src/Affiliates/Unit/AffiliateSupportTicketTest.php` | `3cea74d034f05999e7286c836eb4983d46e23776` | Strengthen | Read category values after persistence; keep unauthorized reply and transactional failure regressions. |
| `tests/src/AffiliateNetwork/Unit/Actions/CreateOfferTest.php` | `2aa126282200e1e9cdd0b1ec22ecba18ba430783` | Consolidate | Default draft checked in required-data creation; retain explicit status, custom slug, currency normalization and validation. |
| `tests/src/AffiliateNetwork/Unit/Actions/OfferLifecycleActionsTest.php` | `65a5ae9e1b28673f5bd10b2c91cb82c3b39553ea` | Keep | Separate form writes, dedicated publish/archive actions, timestamp preservation and verification/owner rejection. |
| `tests/src/AffiliateNetwork/Unit/Actions/RecordNetworkConversionTest.php` | `d7232fd287b5a6b9fd1db7203d1d16091177f86d` | Keep | Real counter changes, zero-value conversion and separately faked event dispatch. |
| `tests/src/AffiliateNetwork/Unit/Console/ReconcileNetworkLedgerCommandTest.php` | `259d9510cea65a156dd60c839a1be1e6e95cc6b0` | Consolidate | Reuse dirty ledger for default reporting and strict failure flags; retain clean and single-offer cases. |
| `tests/src/Affiliates/Unit/ProgramCatalogControllerTest.php` | `6ad687d353db9ed49c387a0fee437df593cb5875` | Keep | Separate list and detail endpoint payloads, unavailable program and disabled feature paths. |
| `tests/src/Affiliates/Unit/ProgramCommissionAdministrationTest.php` | `4e91f30a002259639459daaf8e5b2beded11ca1a` | Keep | Program pinning, invalid rates, protected consumed promotion usage and cross-program deletion denial. |
| `tests/src/Affiliates/Unit/ProgramMembershipControllerTest.php` | `07e430a9c307b93b963a9f991e5b4c1b2128ba35` | Keep | Independent join idempotence, approval/eligibility and membership-state endpoint contracts. |
| `tests/src/Affiliates/Feature/WebhookRebindingTest.php` | `aafb16fdd69c46b89e077b792c82a4dde2bfc3fd` | Keep | SSRF mixed-DNS rejection with no transport, terminal queue state and concrete pin construction. |

| `tests/src/Affiliates/Unit/EnumsTest.php` | `fa074765709c8e36c148433d5e88c263f7031780` | Keep | Distinct stored enum values, state labels, enum conversion and invalid state rejection. |
| `tests/src/Affiliates/Unit/BonusConfigTest.php` | `804f09d5199ee7586b16f0a92d1f15dd51702b49` | Consolidate | Settings group assertion belongs with real migrated defaults; retain rule exclusions, unavailable settings and persisted precedence. |
| `tests/src/Affiliates/Unit/GenerateAffiliateCodeTest.php` | `f18c1f007e02b93567260185e169d789d92b76a8` | Strengthen | Combine absent and empty normalized names, replace probabilistic noncollision check with deterministic case-insensitive collision and retry; reset random generator. |
| `tests/src/Affiliates/Unit/AffiliateCommissionPromotionTest.php` | `ceb8f4a013ee95a7a27932760f6e9c2ab34e4f50` | Consolidate | Remove unused program and unnecessary affiliate fixtures; combine persisted JSON conditions and immutable date casts; keep negative financial predicates. |
| `tests/src/Affiliates/Unit/HistoricalRatesTest.php` | `4bdac97c951dd32b3950628cac98c426d248aed5` | Keep | Separate historical stamping, stored rate preference and reporting aggregation; retain all financial cases. |
| `tests/src/Affiliates/Unit/MultiCurrencyAccountingTest.php` | `4fd8749425da936fa748bef65ee3ef1a1fe0797c` | Consolidate | Duplicate currency query subsumed by real balance routing with exact currency set and amounts; retain same-currency and approved accounting. |
| `tests/src/Affiliates/Unit/Models/ModelsAuditingAndActivityCoverageTest.php` | `21c45957dd7fe08ea59c0afc58443ff71aaef34f` | Keep | Explicit audit/activity requirements for financial models and exclusion of analytics and free text. |

| `tests/src/Cart/Unit/Conditions/ConditionTargetTest.php` | `e69eb388151b69dbf4d854ca6fe3410cebe660bf` | Consolidate | Move three standard builder DSL assertions to the corresponding preset tests; retain parser, invalid DSL, grouping and serialization. |
| `tests/src/Cart/Unit/Conditions/Pipeline/ConditionPhaseResultTest.php` | `55832d71923f76d438fdf93375077761d82e5789` | Consolidate | Seven distinct phase and amount fixtures now share one data-driven assertion contract; all seven runtime cases retained. |
| `tests/src/Cart/Unit/Conditions/TargetPresetsTest.php` | `ded5efc2e7696ee57174a1dda26530e11c20cb1a` | Consolidate | Retain all nine preset contracts and absorb three exact builder DSL checks from ConditionTargetTest. |
| `tests/src/Cart/Unit/Models/CartCheckoutLineItemTest.php` | `0e77c8045ca0197edcb5976a75cece6e13edbf0b` | Consolidate | One plain attribute-tax line also verifies price, quantity, name and category passthrough; retain double-tax and allocation regressions. |
| `tests/src/Cart/Unit/Models/CartModelTest.php` | `6bba23ac6f7ea59c320f16b875ef5c503882c1e4` | Keep | Distinct missing, explicit global, matching and mismatched owner write guarantees. |
| `tests/src/Cart/Unit/Services/ServiceProviderTest.php` | `e93f2cd0d90b09e41edb77f4d40cb3a9bf93c75f` | Keep | Owner-mode resolution, global storage, canonical alias and decorated manager lifecycle are separate integration contracts. |
| `tests/src/Cart/Unit/Storage/InMemoryHarnessSwapTest.php` | `7378c60cc00e331f8e73b0107ed237b76783a7d8` | Keep | Harness parity for occupied, same, missing and free identifiers; preserve storage state on rejected swaps. |
| `tests/src/Cart/Unit/Services/ExampleRulesFactoryTest.php` | `cc2f2c5eb5d08f596ec2370c0af635108187493f` | Consolidate | Remove repeated callable-only assertions for alternate metadata; verify all ten advertised keys create default rules, configured cases and unknown-key rejection. |
| `tests/src/Cart/Unit/Services/MigrationServiceResultTest.php` | `4e7f049ec1c2fbd05aa8d76e0f5f24829101cdcb` | Keep | Success and empty migration DTOs, invalid user identity across three entry points and explicit strategy selection. |
| `tests/src/Cart/Unit/Exceptions/CartConflictExceptionTest.php` | `6013e51c8c40dea8fe47fad848c801d2ae93f736` | Consolidate | One cart-bearing exception verifies cart identity and comparison suggestion; preserve independent data-only, version and serialization paths. |
| `tests/src/Cart/Feature/Events/CartDestroyedEventTest.php` | `6e1253104a317b757c5c08933ebb237928c6e2c2` | Consolidate | Combine dispatched event identity and serialized payload on populated destroy; retain empty and explicit-instance paths. |
| `tests/src/Cart/Feature/Events/MetadataEventsTest.php` | `9fe4172045e7c85e00a4487447e70ef85d26b66b` | Consolidate | Combine dispatched event identity and serialized payload for addition and removal; retain multiplicity, missing-key and update paths. |

| `tests/src/Cart/Feature/Core/CartGetByIdTest.php` | `63bc43bc8fb1a490d1e5c042afb4bd4f073fa106` | Consolidate | Reuse persisted cart for facade retrieval and manager identity; preserve deleted UUID, external swap and owner isolation cases. |
| `tests/src/Cart/Feature/Core/CartPersistenceTest.php` | `73146bd405715b232c8a844802cd2587227f11e1` | Simplify | Remove three driver tests that set unused cart.storage config; LiveCart FeatureModule binds DatabaseStorage directly. Retain item, metadata, condition, export and monetary persistence scenarios. |
| `tests/src/Cart/Feature/Core/InputValidationRegressionTest.php` | `0ef770b26dda63f152d75d55da85e1281d14f2c1` | Keep | Atomic invalid batch, quantity parsing, unit conversions, one-time conversion and owner-scoped write regression coverage. |
| `tests/src/Cart/Feature/Conditions/ApplyCustomValidationTest.php` | `bc40ab004a96d9a394524a3419f4c890b8d7e229` | Consolidate | Dataset retains both nonnumeric and fractional order rejection, distinct from malformed target, nonscalar values and reserved identity fields. |
| `tests/src/Cart/Feature/Money/MoneyIntegrationTest.php` | `8424aacb48b9c37a77df4c4570dc8b02c75d2520` | Simplify | Remove duplicate subtotal assertion and unused float demonstration; strengthen actual combined total while retaining rounding and currency cases. |

| `tests/src/CommerceSupport/CanonicalSlugTest.php` | `18ae4a4d728245d30b2b00ebff7d3f5ded3d1ee8` | Consolidate | Changed slug and timestamp preservation share one persisted fixture; retain unchanged, dirty, new and recorder-failure paths. |
| `tests/src/CommerceSupport/UniqueSlugTest.php` | `337f4df691dad8bbe4f8b4c28f35eec858b01f26` | Consolidate | Single lifecycle verifies base, first collision and second collision before suffixing; preserve truncation, key exclusion and scoped behavior. |
| `tests/src/CommerceSupport/MoneyFormatterTest.php` | `941457ee244c6c17d730fef68dd41e76474d08c0` | Keep | Distinct currency precision, symbols, signed amounts, strict major/minor input types and large integer rounding contracts. |
| `tests/src/CommerceSupport/ExchangeRateResolverTest.php` | `d49b8ba68a4e7a947ced18457aeeb051691927eb` | Keep | Pure financial resolution with nonfinite and unrepresentable cross-rate rejection, identity and historical snapshots. |
| `tests/src/CommerceSupport/ConfigExchangeRateProviderTest.php` | `48c7d89932d0126ac68bd76b372cd2fb9b46e971` | Consolidate | Unlisted base inverse rate already asserted by cross-rate case; keep distinct configuration, invalid rates and dated partial overlays. |
| `tests/src/CommerceSupport/PayloadDiffTest.php` | `920653fe1cd98f9f53c33b9cfc62094731bd4e2f` | Keep | Distinct semantic comparison of dates, enums, arrays, mappings, IDs and objects. |
| `tests/src/CommerceSupport/SignatureValidatorTest.php` | `6d5f01b70a819b3d6b53408be29ed127ddb59f9a` | Keep | Actual HMAC validation, scheme normalization, malformed signatures and timestamp rejection. |
| `tests/src/CommerceSupport/CommerceHealthCheckTest.php` | `8abe82c65bcf8cf24280b67f37989f04c76b0476` | Keep | Separate concrete success, exception translation and helper result metadata contracts. |
| `tests/src/CommerceSupport/CommerceHealthWidgetTest.php` | `0b57b1dabb5c61d7e2f86f563774cbec39743136` | Keep | Explicit permission, alternate Filament auth guard and once-per-instance stored results retrieval. |
| `tests/src/CommerceSupport/Concerns/LogsCommerceActivityTest.php` | `deca0a248eb9cc97fa266cccd56c82dbc7618b5b` | Keep | Event description customization and sensitive default attribute exclusion; options construction checked separately. |
| `tests/src/CommerceSupport/CustomAuditDifferencesTest.php` | `09f1034ece04124c11278325eab7b1be9942f807` | Consolidate | Assert captured old/new payload and normal state restoration on one dispatch; keep listener failure and no-change cases. |
| `tests/src/CommerceSupport/HasPaymentStatusTest.php` | `4760aa7fe86afbe252eda8d2012adfc8a7eb75e6` | Keep | Financial state transitions, refund, dispute, invalid-transition exception and status predicates. |
| `tests/src/CommerceSupport/OwnerTupleParserTest.php` | `515c2323fb380082a0e81cd7257e4e285a931e80` | Consolidate | Assert explicit model column precedence with conflicting package and global settings; retain malformed and global/owner tuple parsing. |

| `tests/src/CommerceSupport/RequestFingerprintTest.php` | `d52c76bb863d9ce065c5ef78ad65eed06b36df7b` | Consolidate | Reuse one authenticator fixture for scalar and Stringable IDs; combine exact guest digest, stability and absent-server fallback. |
| `tests/src/CommerceSupport/TargetingContextTest.php` | `b4e2fce7499cca69994a1e7f16c30cef4aa382a5` | Consolidate | Share trusted request fixture for header extraction and authoritative server metadata; retain default spoof rejection and evaluation limits. |
| `tests/src/CommerceSupport/TargetingEngineTest.php` | `67a5c208ecac3802f4d4149e019c23512ff08d10` | Keep | Fail-closed unknown, malformed, date and empty expression paths, real cart metadata and valid evaluation. |
| `tests/src/CommerceSupport/OwnerRouteBindingTest.php` | `06bcdd7c172e4262e49042226b5299697d3bee5c` | Strengthen | Verify exact retrieved primary key in owner and explicitly allowed global branches; preserve both unauthorized paths. |
| `tests/src/CommerceSupport/NeedsOwnerMiddlewareTest.php` | `05a4911c18324bb3dd96d9413d15aa21c2697191` | Consolidate | Keep exception hierarchy alongside real missing-context rejection and event dispatch; retain successful middleware path. |
| `tests/src/CommerceSupport/SeedReferenceDataTest.php` | `3f652bd3d698fe7cce1c919058d0e973a1ae5d7f` | Keep | Three bulk seeding query budgets, repeat idempotence and selective persisted repair. |
| `tests/src/CommerceSupport/FilamentPermissionTest.php` | `132f1b2a0ec64eee952750ef7dc2d2cd355b896c` | Keep | Subprocess enforces actual standalone authorization contract; separate panel guard privilege regression. |
| `tests/src/CommerceSupport/UpsertEnvVariablesTest.php` | `9f062001b4ccdaafadfe4a3a70e2ce7703f9f3fe` | Keep | Real temporary file writes, no-force behavior, exact key matching and missing file exception. |
| `tests/src/CommerceSupport/OwnerContextJobTest.php` | `1660e65dd359e57485acc7a92833cb5d06fa0f19` | Keep | Scoped job execution, exception restoration, missing owner, unspecified vs explicit global scope and invalid identity pairs. |
| `tests/src/CommerceSupport/JsonColumnTypeConfigTest.php` | `64caa44f76343e7213e7d53e4613693b41a5b07a` | Keep pending sync | Obsolete JSON override compatibility checks include vacuous fallback assertions; main no longer contains this file after PostgreSQL-only consolidation. Resolve by adopting main deletion during synchronization, not duplicating PR 85 changes. |
| `tests/src/CommerceSupport/Architecture/CommerceSupportArchitectureTest.php` | `19cbfd720db218802c79cab73aee2fcadf5ca453` | Keep | Separate source namespace and Composer dependency boundaries for support and addressing packages; verify against architecture lints at final pass. |

| `tests/src/CommerceSupport/CommerceNavigationTest.php` | `70d721d6420e99ff049ce2ec5844d993b0c6ff24` | Consolidate | Builder installation already asserted by per-panel idempotence; retain group ordering, visibility, plugin registration and request-local caching. |
| `tests/src/CommerceSupport/Concerns/HasCommerceAuditTest.php` | `002e6d2069167cfcffe81b64b3d5084ea6e4a237` | Consolidate | Explicit include and default exclusion checks share their respective fixtures; retain redaction, sensitive fields, threshold and tags. |
| `tests/src/CommerceSupport/CrossConnectionTransactionTest.php` | `737f99247cdf7aa769334b87b729e4b8fa222b6b` | Keep pending sync | Distinct commit and rollback callback ordering, outer transaction rejection and legitimate null return. Main already uses isolated PostgreSQL connections; adopt its version during synchronization. |
| `tests/src/CommerceSupport/LikeSearchTest.php` | `f7e51c5beca1a260d93da1456c590b76b26b8a5b` | Keep pending sync | Preserve literal wildcard matching, prefix/suffix, bindings and nested identifier expression checks. Main removes obsolete MySQL and SQLite coverage; reconcile after synchronization. |
| `tests/src/CommerceSupport/PinnedHttpClientTest.php` | `417a49602a564519bd126fe9a68b4ce56a728ca2` | Keep | Separate pinning bypass vectors, redirect policies and POST-to-GET body removal; security-sensitive transport contracts retained. |
| `tests/src/CommerceSupport/PublicHttpUrlGuardTest.php` | `18bb4b5e3d8e4ce23301110e47340cbc84c181b9` | Keep | Distinct SSRF address ranges, resolver failure, mixed DNS results, IPv6 pin formatting and test opt-in lifecycle. |
| `tests/src/CommerceSupport/SupportServiceProviderTest.php` | `8eb721899de0b956a73b4efd869510b304c1bc47` | Keep | Optional dependency and owner resolver configuration boundaries, runtime migration registration and webhook migration gating. |
| `tests/src/CommerceSupport/OwnerWriteGuardTest.php` | `843dd7db285a24af8ff59946e26e1986b585927f` | Strengthen | Assert exact owned and explicitly allowed global record identities; retain cross-owner denial, disabled and unscoped models, pinned scope and malformed UUID rejection. |

| `tests/src/CommerceSupport/OwnerIdentificationMiddlewareTest.php` | `aa07f54b47ba05a9fb030f17a79c1ada331ea310` | Simplify | Remove illustrative fake-subclass domain and auth algorithms which test the fixture rather than package code; retain resolved owner, global and successive-request replacement. |
| `tests/src/CommerceSupport/OwnerScopedIdsTest.php` | `f3eba6d9cf943f26d454a2cd96a8c14ca064b45b` | Consolidate | Reuse foreign record and owner fixture for ensureAllowed rejection; retain global, missing context, pinned and override cases. |
| `tests/src/CommerceSupport/OwnerUniqueRuleTest.php` | `d4a029b889f4f0cb8f7d904a52f7b9de71657efd` | Strengthen | Add actual foreign-owner collision to existing scoped uniqueness test; retain missing, global, override, pinned and disabled contexts. |
| `tests/src/CommerceSupport/ReportWorkflowTest.php` | `5813ddba6e207a74c7ba394922f00cef6bd37c16` | Keep | Mass-assignment security for three models, authorized transitions, unauthorized denial and terminal idempotence. |
| `tests/src/CommerceSupport/OwnerScopeConfigFactoryTest.php` | `69dff2d5b3f46f79bf82f434ab5f25c0ab97db63` | Keep | Distinct defaults, five-field inheritance, explicit overrides, null/blank and boolean normalization, live static config caching. |
| `tests/src/CommerceSupport/OctaneLifecycleTest.php` | `87516420bc41ff8f7dbe766cf79e45dd99989df3` | Keep | Direct state flush, registry flush, provider independence, joint-provider idempotence and task/tick/queue event behavior. |

| `tests/src/CommerceSupport/OwnerFilesystemTest.php` | `ce78f949b6a729435dc54f4fdd20b6c4576897aa` | Consolidate | Share typed owner fixture and file lifecycle put/get/exists/default/delete; preserve all traversal, cross-owner, copy, move and global isolation cases. |
| `tests/src/CommerceSupport/OwnerUiScopeTest.php` | `9ec80303eed692850600d502f6754f3be24aaec8` | Consolidate | Reuse same owner/global records for query and access override checks; retain pinned, deleted owner, mutation and malformed lookup paths. |
| `tests/src/CommerceSupport/UrlSanitizerCacheTimeAndHttpTest.php` | `6f662eff724e3b79d0ebf1ca3c4512a2fa15ef81` | Keep | Independent URL obfuscation, cache versions, timezone precedence, relative URLs, mapped IPs, redirect and bounded response cases. |
| `tests/src/CommerceSupport/OwnerContextTest.php` | `ce9c2cac80edfd8969f4e1b791d8afa9ae1db071` | Consolidate | Reuse persisted owner for optional and strict tuple resolution; preserve malformed, orphaned, HTTP and non-HTTP state isolation and restoration. |
| `tests/src/CommerceSupport/OwnerCacheTest.php` | `2ee07f08dd8d18f9e672b900ba420e482930084b` | Keep pending sync | Distinct lock failures, cached null, transaction bypass, version invalidation and cache isolation; reconcile SQLite fixture with PostgreSQL main before further editing. |

| `tests/src/CommerceSupport/OwnerLifecycleEventsTest.php` | `b9236d1ae551066bd9e7c39cb222f1ab6446dda4` | Consolidate | Reuse parameterized owner fixture; exact-once request event assertions subsume simple dispatch; retain nested events, sequence and both listener exception restorations. |
| `tests/src/CommerceSupport/OwnerSignedDownloadTest.php` | `1dd000eed35f37b7584ecf2119e345bad7312fcc` | Consolidate | Authorize matching metadata in issuance test; preserve owner/user mismatch, malformed metadata, global context, invalid prefix and entropy checks. |
| `tests/src/CommerceSupport/OwnerBatchRunnerTest.php` | `1363d4d22f60b580c33cfd4090916226bc0e92b1` | Consolidate | Check exact callback results and distinct owner discovery in shared fixture; retain aggregation, global sweep, malformed/orphan rejection and multi-model config behavior. |
| `tests/src/CommerceSupport/OwnerScopeTest.php` | `a98a1d810a23f60123202ef0fad54810acda7ed4` | Consolidate | Verify custom column relation on existing persisted model; preserve scope queries, dynamic config, write guards, joined queries and scope-key cases. |

| `tests/src/CommerceSupport/VerifiesRelationManagerOwnerContextTest.php` | `7a58a276fa7aa10abda7c96a4b7dc7ba59b0a892` | Keep | Direct guard and real Livewire mount/hydrate paths are separate; retain deleted-row 404 vs 403, locked stamp, pinned and disabled scoping. |
| `tests/src/CommerceSupport/VerifiesRecordOwnerContextTest.php` | `75e1889bba3f3a2b6689f0ed5eeb2f31d16ca4f2` | Consolidate | Combine deterministic stamp generation with normal hydration; retain all forged and swapped record, lazy mount, visibility, deleted row and pinned context regressions. |
| `tests/src/CommerceSupport/WebhooksTest.php` | `3fb052d15786673ba9a093ed45318e569364f735` | Consolidate | Sequential duplicate provider-event case already tests the claimed concurrent case; retain processed status assertion and all distinct signature, identity and failure checks. Driver classifier must be reconciled with PostgreSQL-only main. |
| `tests/src/CommerceSupport/WebhookOwnerDedupTest.php` | `9d96dc5d10c507a4c76b80b7ea3453498f1b84b1` | Keep | Actual overlapping delivery, ownership isolation, stale holder supersession, same-row fencing, retry, settled status and preclaim failure contracts are distinct. |

| `tests/src/Shipping/Unit/Data/PackageDataTest.php` | `3ed8732c49119ce05b8be48a33a6093ad81596bb` | Keep | Weight and volumetric arithmetic retain representative values, divisor override and missing-dimension branches. |
| `tests/src/Shipping/Unit/Data/ShippingMethodDataTest.php` | `c65753256bbc09d53bda904d2b7e1ceef86c6332` | Consolidate | Fully configured fixture also checks range estimate; retain default, singular and equal plural days. |
| `tests/src/Shipping/Unit/Data/TrackingEventDataTest.php` | `2ad035b62ec86d451f59bb097ae6dea15eb26de8` | Consolidate | Fully configured fixture also checks formatted city/state/country; retain empty and partial locations. |
| `tests/src/Shipping/Unit/Events/ShippingEventsTest.php` | `805c02f40c7309aa03463c58fc53cc8427aafb76` | Consolidate | Reuse shipment mock across three simple lifecycle payloads; keep cancellation, transitions and tracking payloads. |
| `tests/src/Shipping/Unit/Exceptions/ShippingExceptionsTest.php` | `5e8352af9e46f8353d6bec599db940954607f8b1` | Keep | Distinct transition states, references, reasons and diagnostic messages. |
| `tests/src/Shipping/Feature/Models/ShipmentOperationStartTest.php` | `99a30d9677ec8e0ae3354034da8b166ae9567eaa` | Keep | Pending deduplication, retry after definite failure, success/unknown fencing and unpersisted rejection. |
| `tests/src/Inventory/Unit/SafetyStockBreachedTest.php` | `d8333710015574475b310064559ae7d6ace604e8` | Consolidate | Share one persisted fixture for event payload, quantity, safety stock and deficit; retain absent threshold. |
| `tests/src/Inventory/Unit/StockRestoredTest.php` | `6b05d7a1951e579047b2764b7c540cf942e512dd` | Consolidate | Share restored-stock fixture for payload and threshold checks; retain equal-threshold rejection. |
| `tests/src/Orders/OrderAddressSnapshotTest.php` | `acaae1b833ded1fe50f5f231081a567a84df9665` | Keep | Disabled snapshot path and enabled per-address immutable snapshot behavior. |
| `tests/src/Orders/OrderNoteTest.php` | `7dfeae88f87fc89cf39280b10d4f5d975a4ba174` | Consolidate | Persist and reload both notes, assert order identity and exact visibility-scoped results with one order fixture. |
| `tests/src/Orders/OrderNotificationRoutingTest.php` | `b56fa4f59de5fffa0af95b522f5908a6810b3680` | Keep | Billing and shipping fallback are distinct notification routing cases. |
| `tests/src/Orders/OrderProcessingCheckTest.php` | `67c66bfb9ecdb4530a679f33db35bb3e0e23c366` | Strengthen | Replace trivial method existence and result type assertions with real pending-order threshold changes and health result metadata. |
| `tests/src/Orders/OrderTaxAggregateTest.php` | `2587e0ff15b7598643faf472bf41a54a8f92a161` | Keep | Financial total reconciliation and invoice/receipt integration exercise separate contracts. |
| `tests/src/Orders/PaymentValidationTest.php` | `68591175fa15c143aa70a222e86b40c66e26be11` | Consolidate | Share payable order for nonpositive and excessive amount rejection; retain earlier-payment balance, replay and blank identity. |

| `tests/src/Engagement/CounterReconciliationTest.php` | `dd92028dc1db93192945cba44f7761a1fda12db7` | Keep | Exact keyed and total counter reconciliation and rollback on canceled write are distinct. |
| `tests/src/Engagement/PolicyEnforcementTest.php` | `c3cf96a3490d9f245708022fb3312955c65c760e` | Keep | Seven distinct authorization entry points with a common denying policy. |
| `tests/src/Engagement/SubscriptionReminderServiceTest.php` | `8dffb3a98837e3e2bf9f2059029fe2715e3ba9f1` | Consolidate | Check active creation and persisted unsubscribe in one lifecycle; keep mute, renewal, and reminder cases. |
| `tests/src/Customers/MassAssignmentGuardTest.php` | `4978db243b90892e5bdf9926a496f6b01871478e` | Consolidate | Exercise all forbidden and allowed customer fields together; retain identity guards on four related models. |
| `tests/src/Docs/Unit/Models/DocApprovalTest.php` | `f9b973a404c725c564c3ac2867901d9fadf91d53` | Keep | Approval and rejection transitions, expiry boundaries, unauthorized and settled-decision rejection. |
| `tests/src/Products/CollectionRulesTest.php` | `f8288200aadb2006fe35f402f88b712b252318f8` | Keep | Guarded field rejection, operator/value validation, allowed filters, rebuild and stale rules. |
| `tests/src/Products/GlobalUniquenessTest.php` | `33bfe83e8a62d1c0fa673a4712b8815885976ef5` | Clarify | Global duplicate case actually checks slug uniqueness, not SKU; correct name without removing cross-owner SKU coverage. |
| `tests/src/Products/IdentityIndexTest.php` | `8b0367741f8baeba9bbbe17d9d74363872bc9677` | Keep | Category hierarchy and null locale unique indexes plus final schema contract. |

| `tests/src/FilamentAuthz/Unit/GateHooksTest.php` | `9b47858d055698fabff8f68b99047d7b9ef766d9` | Consolidate | Verify both allowed and forbidden abilities with same prefix permission; retain super-admin, universal and suffix behavior. |
| `tests/src/FilamentAuthz/Unit/PluginMultiPanelTest.php` | `97ccd8699d7ba19fe74ca4e3e73f3b8f229502a4` | Consolidate | Exercise tenant-scope toggles and both closure results on one plugin; retain panel and resource configuration. |
| `tests/src/FilamentAuthz/Unit/SyncCommandTest.php` | `7f00f66c91aa94a4e644cc6db9924fca4381a071` | Consolidate | Assert created permission records and role grants in one command execution; retain idempotent sync and flush-cache paths. |
| `tests/src/FilamentCart/Unit/Services/OwnerActionGuardTest.php` | `a10995ff97aca295fc0ba02e441974d9b7f6fc13` | Consolidate | Reuse owner fixtures for condition and cart write guard; remove duplicate config assignments. |
| `tests/src/FilamentCustomers/Feature/PageAccessGuardsTest.php` | `f836b89a191d0f08294f7be06451a4a547930ac4` | Keep | Cross-owner merge label lookup and segment rebuild are distinct page entry points. |
| `tests/src/FilamentCustomers/Feature/PageClassesTest.php` | `f4e9cf9112efb617ca60eec6abaee992631b61c4` | Keep | Separate action sets for each page; retain UI contract pending cross-file action review. |
| `tests/src/FilamentCustomers/Feature/RelationManagerCustomActionsAuthTest.php` | `2a806cbaeda4bcabc49d6b075213ae5e1022dda5` | Keep | Real billing and note-pin callbacks reject unauthenticated calls. |
| `tests/src/FilamentCustomers/Feature/SegmentResourceManualCustomersTest.php` | `c0e13e50f4fca469a8319d2f8fad8786628ff2b0` | Keep | Distinct foreign-segment and automatic-membership mutation denials with retained pivot. |

| `tests/src/FilamentDocs/Unit/DocEmailTemplateResourceTest.php` | `01137b7c7d96bc7b62e71e3f061eb8a9720008ca` | Keep | Actual form trigger option and label; verifies due-date reminder configuration. |
| `tests/src/FilamentDocs/Unit/DocResourceTest.php` | `fbc4cf3445d2cb70f93e3bbf42d1cb7ceaafe84f` | Keep | Resource integration registration and database-backed pending/overdue badge contract are distinct. |
| `tests/src/FilamentEvents/Integration/ConfiguredExporterModelsTest.php` | `616aa280f8f780b654e7d64eea13a63c7fab12c1` | Keep | Five exporter bindings resolve live model configuration; incompatible model classes fail closed. |
| `tests/src/FilamentEvents/Integration/EventAdministrationStatsTest.php` | `1cc4970b7eb09742275ec1c76d5e93dbd9fa026f` | Keep | Owner-specific aggregates and orphan exclusion without owner scoping. |
| `tests/src/FilamentEvents/Integration/PublishedTemplateSelectionTest.php` | `964b27361ed02d3130663f6ed1f0de98bb0094bc` | Keep | Published/type/owner selection and transaction-local reauthorization. |
| `tests/src/FilamentEvents/Integration/VenueExporterContactTest.php` | `a6f018954a5a37b2513f9e77fd4f6cf820055a34` | Keep | Real eager-loaded contacts match model accessors with zero extra queries. |
| `tests/src/FilamentProducts/Unit/ProductFormCustomerSearchTest.php` | `f83339d50c4aa3cc2047386565ceb2838fe6c42f` | Keep | Actual schema search callback matches customer name and excludes unrelated customer. |
| `tests/src/FilamentVouchers/Unit/VoucherCodeAlphabetTest.php` | `a04393fd32085a09d59ce78a09d146804bd13467` | Keep | Distinct single voucher code and bulk prefix validation entry points. |
| `tests/src/Growth/BladeVariantDirectiveTest.php` | `a22238a51fecde8758f0f65d7ab021c44fb702e0` | Keep | Enabled matching, disabled fallback and nested Blade control-flow compilation. |
| `tests/src/Growth/ExperimentTransitionTest.php` | `9f3d9279ffd2f3f2a7a716af0d37e74991835345` | Keep | Full persisted transition lifecycle with original timestamps and repeated archive stability. |
| `tests/src/Rewards/OutcomeRegistryTest.php` | `11fa78e66c95c09766e624e9ad1e7f154d19b39f` | Keep | Rule validation, recipient rejection, empty allowlists, enum wire vocabulary and package isolation. |
| `tests/src/Rewards/Ledgers/RewardAdminRecipientLabelPostgresTest.php` | `ccd6e33d9e0018547b00ecaae3a763d276a6ddd8` | Keep | Real PostgreSQL varchar-to-UUID recipient lookup and one-query preload budget. |
| `tests/src/Tax/Unit/Facades/TaxFacadeTest.php` | `70d19cf173c6d5707dfce56a9b279b3cbf7da8fe` | Keep | Standard tax, shipping tax, disabled config and context-based zone calculation are distinct. |
| `tests/src/Vouchers/Unit/IncrementVoucherAppliedCountTest.php` | `1afd9d35776cdf9827fad3f4d99a8139fa1c6a7c` | Keep | Dataset guards exact voucher identity and malformed persisted or event owner tuples. |

| `tests/src/Chip/Unit/ChipOwnerTupleTest.php` | `d15282466da3e8a1cafc281a7193f9992a64dab9` | Consolidate | Consolidate owner embedding with preserved existing payload; retain every extraction and malformed tuple case. |
| `tests/src/Jnt/Unit/Actions/TrackParcelPollingDebounceTest.php` | `c984498f85e2fe0c75ee3820326014d3966589d6` | Consolidate | Consolidate debounce and expiry into one clock-controlled lifecycle; verify exact tracking number and request counts before and after expiry. |
| `tests/src/Jnt/Feature/Events/OrderCancelledEventTest.php` | `04125f36a0571cd791d112fa984ff013ddbfd6ac` | Consolidate | Consolidate successful response and missing-message assertions into existing event fixtures; retain failure and dispatch contracts. |

| `tests/src/Checkout/CalculatePricingStepOwnerIsolationTest.php` | `59b29a2c7a2d79f75b5584bb5f87d88e449374a3` | Keep | Cross-tenant product cannot reach price calculator; exact persisted fallback pricing. |
| `tests/src/CashierChip/Feature/CheckoutBuilderCouponTest.php` | `71fff263fcefa50f4ca262d1369b7298e9415832` | Strengthen | Repeated builder creation preserves coupon allocation and exact monetary totals. |
| `tests/src/CashierChip/AdversaryFindInvoiceCrossTenantTest.php` | `f6f43be5c8c0b7e8491dd5e758ae420b7dba2986` | Keep | Foreign gateway purchase must not resolve to billable invoice. |
| `tests/src/CashierChip/Unit/PaymentMethodTest.php` | `db7f567f7e0418f36b5101a39329f5ade1e5631b` | Keep | Default-token identity, serialization and exact deletion delegation are separate contracts. |
| `tests/src/Checkout/ApplyDiscountsStepIsolationTest.php` | `7aa799ed0acf8b2c13fde5ab558aebe3006989ed` | Keep | Compensation token isolation and disabled provider execution are separate boundaries. |
| `tests/src/CashierChip/Feature/PaymentMethodOwnerResolutionTest.php` | `3c0338e048cda141515ab1403c6f559cad7f6655` | Keep | Payment method and subscription write guards plus remote deletion denial. |
| `tests/src/Chip/Unit/Data/ClientDataObjectTest.php` | `22252b9c4ab7855cf76062c8a7065b5e4475b296` | Strengthen | Full and minimal provider payloads and company timeline serialization are distinct. |
| `tests/src/Jnt/Feature/TrackingReliabilityTest.php` | `b7f3b2b175130aace765bdfff8fd03d73bc52811` | Keep | Timestamp ordering, normalized storage and offset-independent hashes are separate contracts. |

| `tests/src/Jnt/Unit/JntOwnerColumnsUseUuidMorphsTest.php` | `eefddd671eebff2c6f724e82adc2d6856e4970d3` | Keep | Keep migration ownership and live webhook schema checks; reconcile with main PostgreSQL migration changes. |
| `tests/src/Chip/Unit/Data/ClientDetailsDataObjectTest.php` | `1b53834746e9c2ec883400e12d9b8d0c9c23dfe6` | Keep | Full serialized provider fields and absent optional values are separate cases. |
| `tests/src/Vouchers/Unit/VoucherTest.php` | `68b687419e3677ab0d2ca22443ceb11f110b36a3` | Consolidate | Reuse limited voucher fixture for relationship and usage behavior; retain wallet query budget. |
| `tests/src/Chip/AdversaryRecurringChargeIdempotencyTest.php` | `7233ed13be9570274927af8836d9304e3a29ea17` | Keep | Recurring token retry must issue one charge; distinct money-moving endpoint. |
| `tests/src/Authz/Unit/RegressionTest.php` | `b34d304fa387fd2a7ba552e88443607e4c563ea2` | Keep | Distinct duplicate role/permission, enum conversion, Blade, route auth and explicit team identity regressions. |
| `tests/src/Chip/SubscriptionMonthlyRetryTest.php` | `5741335b54c21aed860b63a7ec0e7e64284a1596` | Keep | Two keyed subscription purchases must reuse exact identities and derived keys. |
| `tests/src/CashierChip/Unit/FakeChipIdempotencyTest.php` | `b58498e5049463f2d59c25b609e4ca5e6a603403` | Keep | Fake supports distinct staged/explicit key entry points, conflict rejection, canonical order and reset. |
| `tests/src/Chip/AdversaryCrashRecoveryDoublePostTest.php` | `afdd81a0480315dc0065cf59ff32bc9b9e54efb1` | Keep | Cache-loss retry differs from ordinary recurring charge retry. |
| `tests/src/Chip/Unit/Data/PaymentDataObjectMoneyTest.php` | `6af0a021fa57567c50469681ebda7a4239a0c677` | Consolidate | Reuse monetary fixture for typed amounts and exact minor-unit accessors; preserve currency, refund and paid-state cases. |
| `tests/src/Chip/Unit/DataAndModelsTest.php` | `8d9c40030d58f7ffe2520c92d97ccf34d169ebcd` | Consolidate | Keep provider account listing, email validation, owner guard and decimal rounding; combine client model checks. |
| `tests/src/Chip/Unit/Data/PurchaseDetailsDataObjectTest.php` | `526c7c52f797aa6a37e3937a8adbf27c399cc7d9` | Keep | Nested provider purchase calculation and serialization preserve distinct inputs. |
| `tests/src/Orders/GenerateInvoiceTest.php` | `31a1f9c9003c2fc84fe0881fa3748b5e4f87aef3` | Keep | Actual renderer delegation, path save and unavailable browser HTML fallback remain distinct. |
| `tests/src/Ticketing/Feature/CreateTicketTypeTest.php` | `0d0c4074dd4824e4a8056c81877d485fb2599922` | Consolidate | Assert omitted status alongside existing public ticket without explicit status; preserve scope and creation behavior. |
| `tests/src/FilamentEvents/Integration/TaxonomyWriteTest.php` | `0e0ac3408fdc22cad6a8afe9b153decc4e297548` | Keep | Shared catalog actor, hierarchy, cycles, identity and duplicate validation are distinct. |
| `tests/src/Chip/Unit/Services/Collect/WebhooksApiTest.php` | `ea6db9e37affd39c2f85fb122be51d026beec7bc` | Strengthen | Correct update payload replacement so PUT expectation actually changes event type; preserve all methods and error logging. |
| `tests/src/Engagement/OwnerWriteBoundaryTest.php` | `a9efe31e6d3a30c731168fb10eae02cc57b6929a` | Keep | Foreign reminder and subscription mutation denials plus unchanged persisted state. |
| `tests/src/Checkout/PaymentAttemptsTest.php` | `584d04bca6cbb82ff6cbe5f708ce85d54c729a9c` | Keep | Retry budget race and invalid outcome reconciliation cover independent payment safeguards. |
| `tests/src/FilamentEvents/Integration/VenueSpaceWriteTest.php` | `c50f22cd51417e82bb3778597d75eff9b4a9e312` | Keep | Single write validation and atomic bulk delete with dependent event locations. |
| `tests/src/Chip/AdversaryKeylessCheckoutPurchaseTest.php` | `52d6236ebc726b5fffd850b95b618efc98c08875` | Keep | Keyless checkout fallback derives stable key and must not double post. |
| `tests/src/Shipping/Unit/Services/BatchRateLimiterTest.php` | `3b3dd6a07a3bc80660a389c7a3c29ff9ff2329a8` | Consolidate | Combine keyed batch output and callback iteration order; retain error, limit and empty cases. |
| `tests/src/CashierChip/Unit/ManagesPaymentMethodsTest.php` | `c3586fb6221a92e04f4799e930335056d823da84` | Keep | Missing customer/default, deletion, persisted default and preference over other remote tokens are distinct. |
| `tests/src/Products/OwnerUniqueIdentityTest.php` | `631965cc047936fd1c42cd6bc7c30b33934bb548` | Keep | Separate global reuse and same-tenant denial for product and variant identities. |
| `tests/src/FilamentEvents/Integration/ParticipantContactResolutionTest.php` | `717fe829f135ff73587720180702a51e09a68955` | Keep | Valid contact preference and deterministic participant selection are distinct; retain eager load check. |
| `tests/src/CashierChip/Feature/CreateChipSubscriptionTest.php` | `4cd9f290b5ee1502d9949be8649cc8e6f3398167` | Keep | Draft validation, overflow, actual persistence and rejection before provider request are distinct. |
| `tests/src/CashierChip/Unit/MassAssignmentTest.php` | `c85be54232948794cdf42b64c97b5931746b48ee` | Strengthen | Correct misleading subscription test title; exercise actual token mass assignment rejection. |
| `tests/src/FilamentCustomers/Feature/AddressValidationPageTest.php` | `f452b27ef7f461f96cd486f4560850374857b141` | Keep | Real owner-scoped invalid addresses and Blade registration are distinct integration boundaries. |
| `tests/src/Chip/Unit/Data/BankAccountDataObjectTest.php` | `b2653a71f98ebddd3f00a321b5d206e24fa0ac52` | Keep | Verified, pending and deleted accounts retain distinct status and capability contracts. |
| `tests/src/Membership/Unit/MemberRoleEnumTest.php` | `69d64f0d099ed94c0b22a769500bfd0e677088f1` | Keep | Default, custom, partial, ambiguous and malformed mappings are distinct. |
| `tests/src/FilamentAffiliates/Unit/PortalPagesTest.php` | `2820d1f056a8bc3cd85cde9d61267fc62fa74a40` | Consolidate | Consolidate link mount and link view data fixture; retain each page view contract. |
| `tests/src/FilamentEvents/Unit/CreateEventPagesTest.php` | `2e23001fb6b6df2c1cd410d2afb5b3d29a39547d` | Keep | Independent occurrence and session page entry points verify inherited fields, slug and ordering. |

| `tests/src/Customers/VerifierCustomerEmailUniquenessTest.php` | `3b3bc28ee8e385db92c95b8482ce0618be63f767` | Keep | Real partial unique indexes and owner/global/customer-only normalization; reconcile migration with main. |
| `tests/src/Shipping/Unit/Services/FreeShippingEvaluatorTest.php` | `30467fc9e9130f715436a3ccc7a3749cee59fa3a` | Keep | Disabled, absent threshold, above/exact/below threshold and configured/default currency cases retained. |
| `tests/src/Jnt/Feature/Events/WaybillPrintedEventTest.php` | `b30a2bf87865419482f90d6713b960897dff3d94` | Consolidate | Combine base64/file-size and payload fixture; retain URL, missing tracking and dispatch. |
| `tests/src/FilamentDocs/Unit/FilamentDocsPluginTest.php` | `465d11bbe151a1cc95a588885a4166548b757e90` | Keep | Default, disabled and customized resource registration exercise different plugin configurations. |
| `tests/src/Communications/CommunicationTemplateTest.php` | `a71d7492dcc5a41ca24b3120bbd6f3821c13026d` | Consolidate | Combine version association and content persistence fixture; retain draft and cascade deletion. |
| `tests/src/Shipping/Unit/Cart/ShippingConditionTest.php` | `b026449db8760c57109e58c80a74360f7c0ad63f` | Consolidate | Consolidate attribute conversion, paid formatting and free formatting into two complete fixtures. |
| `tests/src/Growth/UnionNullCastTest.php` | `fc5ee38ecaadf0003a3f82e92deede083ecbf7b2` | Keep | SQLite-specific private helper/SQL assertions require reconciliation with PostgreSQL-only main; do not remove real batch behavior. |
| `tests/src/Affiliates/Unit/WebhookDispatcherTest.php` | `e3ee6360449455b3e8e4f8622b9a586f24a8fc86` | Keep | Signed immutable delivery, destination deduplication, disabled path and unsafe endpoint queued behavior are distinct. |
| `tests/src/CashierChip/Feature/RefundChipPaymentTest.php` | `d10b0c0e3422359e9a11513b7600abdc826bab65` | Keep | Full/partial refund plus foreign billable and scoped purchase denial; retain monetary and authorization boundaries. |
| `tests/src/Checkout/CheckoutOwnerScopingTest.php` | `8c7e328e24fa678924e9b1f29577c91c76a4f741` | Keep | Owner assignment, disabled assignment, foreign resume and model mutation denial are distinct. |
| `tests/src/Signals/Unit/OwnerScopedJobsTest.php` | `a85b8b0b4cd28904f28b419b112b90405a8f3986` | Keep | Separate alert and geocoding job owner mismatch guards. |
| `tests/src/Customers/EventsTest.php` | `ebcaab74ad572743b0d6c701efa59ef71f1622c6` | Consolidate | Consolidate event identity checks with unsaved models; constructors only store supplied models/action and no persistence required. |
| `tests/src/Vouchers/Unit/AfterCommitEventsTest.php` | `702b9dbc1e0934a5615c1a27c4dbd75b4f83a0c8` | Strengthen | Assert event not dispatched inside transaction as well as after commit; retain three distinct rollback paths. |
| `tests/src/FilamentEvents/ApprovalQueueTest.php` | `573c2aae9e2b5d2547a89f77e7297bccd7c4d5f0` | Keep | Distinct scoped queue filtering and row-level authorization query budget. |
| `tests/src/FilamentVouchers/Unit/VoucherStatsAggregatorTest.php` | `7ed462d1475f2b6f67f0f838c783dc0267988018` | Consolidate | Combine real metric assertions and two-query budget on same invocation; keep per-voucher delegation. |
| `tests/src/Shipping/Feature/Actions/ReconcileShipmentOperationTest.php` | `f7524b13a4723f36723312ec58ec876503d1d332` | Keep | Separate tracking state reconciliation cases and identity mismatch denial. |
| `tests/src/Affiliates/Unit/AwardPerformanceBonusesCommandTest.php` | `b3af27f228c931d6753fe3ec86eddf67940434b7` | Keep | Dry run, repeat idempotency, type filtering and malformed CLI input are distinct. |
| `tests/src/Vouchers/Unit/HasVoucherOwnershipTraitTest.php` | `7d78f6533b98c5005be5cfef60195564de82ca93` | Keep | Owner tuple filtering and usage relation; direct queries do not exercise ownership trait, revisit after owner/schema sync. |
| `tests/src/Chip/Unit/ExceptionsAndHealthTest.php` | `bacb22100c4898c973511c1902c05477bca067cc` | Keep | Missing credentials, account and brand paths, failed response and exception are distinct provider health contracts. |
| `tests/src/Communications/CommunicationBatchTest.php` | `a5189a8cb3c90aabc98120d12f37cfc71eed2aa6` | Consolidate | Consolidate persisted defaults/types/timestamps and communication relationship/cascade; retain metadata round trip. |
| `tests/src/FilamentEvents/Integration/ParticipantNavigationBadgeTest.php` | `1b4fd383cf6b831e14e9835754b766050f895bdd` | Keep | Badge visibility, denial and configured model owner isolation remain distinct. |
| `tests/src/Tax/Unit/Models/TaxZoneAreaMatchingTest.php` | `1456ed939731f4630d2be12296f14ab64a4574a5` | Keep | Area coverage cardinality, jurisdiction rejection, atomic country change and cache invalidation. |
| `tests/src/Engagement/ContractBoundaryTest.php` | `5179f4c74454cf889ffaa9eb344e604939eee2ac` | Keep | Typed boundary rejection, detached data and absent identity checks are distinct. |
| `tests/src/FilamentCustomers/Unit/ResourceSchemasTest.php` | `fb872f83186d65b7e4ff3a5548baa706845e8964` | Keep | Separate resource forms/tables and Contacting search contract; retain segment filter behavior. |
| `tests/src/Products/PercentageCompositePricingTest.php` | `2c712832481a9c611dbd375a3f2328f492f8db92` | Keep | Exact integer arithmetic, nested rounding, fingerprint invalidation and out-of-range validation. |
| `tests/src/FilamentAffiliates/Unit/Integrations/CartBridgeOwnerScopingTest.php` | `4cbf380ce63352664f6a232076be23d48d189032` | Keep | Cart URL cross-owner leak guard with persisted conversion and cart. |
| `tests/src/Growth/FactoryOwnershipTest.php` | `d2c5d376af00444069ae83cae0d64b27378061c3` | Keep | Factory owned/global graph, immutable start time and mass-assignment protection. |
| `tests/src/Chip/Unit/Data/PaymentDataObjectTest.php` | `a4b017c8c157b5995776270c933c1ffc7f66e077` | Consolidate | Remove identical fixture and repeated fee/net assertions; retain provider payload and timestamps. |
| `tests/src/FilamentCart/Unit/Widgets/WidgetsTest.php` | `915546866eff5c37b587d0dbc593a291d37b3411` | Keep | PostgreSQL and non-PostgreSQL search SQL paths; reconcile latter with main database policy. |
| `tests/src/Communications/CommunicationEventTest.php` | `3135aa97c0a2a471515096018f91edfbb0c8c6a7` | Keep | Distinct system event, associated delivery and provider payload contract. |

| `tests/src/Customers/CustomerExtendedTest.php` | `40866d36bab241c0bca832e5b70deaa8ed4ef3b4` | Keep | Reusable address attachment, empty primary address, relationship contracts and segment tagging remain distinct. |
| `tests/src/Shipping/Feature/Services/TrackingEventBatchDedupTest.php` | `d7c67db1fb1f0a5f2c6ce6ad66ac5ebd44717947` | Keep | One deduplication SELECT and three persisted events from existing and repeated incoming events. |
| `tests/src/Affiliates/Feature/LifecycleTimestampParityTest.php` | `dbdc6dca0053561b45bb51651a589ccff269217d` | Keep | Separate public lifecycle, admin transitions and fraud timestamps verify mutually exclusive states. |
| `tests/src/Orders/RegisterOrderPaymentTest.php` | `582cbd4e42a3047f13c19f804111cd6d977f48ec` | Consolidate | Consolidate payment metadata into real registration and transition; retain retry idempotency and mismatched amount rejection. |
| `tests/src/Membership/Unit/CancelMembershipApplicationActionTest.php` | `fcf20178fe03c67afa45e62a111d0a84d96c7184` | Consolidate | Combine cancellation event and successful persisted transition; retain rollback, invalid status and veto. |
| `tests/src/Cashier/Unit/GatewayManagerTest.php` | `3e8a1e45da6ce63733cd7212f292ba0bc9e4273e` | Consolidate | Combine default and explicit Stripe lookup with driver identity; retain CHIP, extension and cache reset. |
| `tests/src/FilamentDocs/Unit/OwnerScopedUniqueTest.php` | `48306bb7b2a97ed415353da90e3464417e683f4e` | Keep | Owner-local, unscoped and explicit global uniqueness each enforce distinct behavior. |
| `tests/src/FilamentCashier/Unit/GatewayDetectorTest.php` | `f75d8c60e0f026fbd7039d41162b8c5dad723ce4` | Consolidate | Remove constructor-only check and consolidate Stripe, CHIP and unknown presentation metadata. |
| `tests/src/AffiliateNetwork/Feature/RelatedRootOwnerScopeTest.php` | `13b1232a14f2a0d3bab8325461ad44aad30125ee` | Keep | Configured related root scope disablement and custom owner columns are separate model override contracts. |
| `tests/src/FilamentVouchers/Unit/ManualRedeemActionTest.php` | `8ddeabba2dec89ad328d4657742295d725f2a069` | Keep | Manual redemption eligibility, decimal parsing, exact persisted usage and malformed payloads are distinct. |
| `tests/src/FilamentDocs/Unit/DocsOwnerScopeMutationGuardTest.php` | `9e4f5f5518985b9f5a30fae0e0e7377c403b6a7f` | Keep | Global read versus mutation denial, same-owner mutation and explicit resource owner predicates. |
| `tests/src/Jnt/Unit/Exceptions/JntNetworkExceptionTest.php` | `d60912e243a39b382b1ca6243081ed5b3ba53e74` | Keep | Distinct transport error factories preserve endpoint, status, previous exception and message contracts. |
| `tests/src/Chip/Unit/Data/ProductCollectionTest.php` | `a75fb16f76321df650adcd01829a07615e4df5ef` | Keep | Collection totals, discounts, empty input and explicit DTO boundaries; revisit overlapping money DTO suites. |
| `tests/src/Docs/Feature/DocMailTest.php` | `9ddcb69ffdba4749d4b61e5d89561ba4bb7bd320` | Keep | Attachment storage resolution, required missing file failure, disabled generation and safe filenames. |
| `tests/src/Affiliates/Unit/AllocateUplineCommissionsTest.php` | `205ec1c5f6c2bfdddca1bb6c86df0f8bdc3cf408` | Keep | Voucher override allocation and foreign-parent denial are separate commission contracts. |
| `tests/src/Orders/OrderPolicyOwnerTest.php` | `71632f3377c4ed15a5cfb47a7b826e67a0cc194b` | Keep | Same-owner and cross-owner permissions, plus completed-order refund guard. |
| `tests/src/FilamentAffiliates/Unit/ConversionAttributionSurfaceTest.php` | `05a48074a8548944e3a13321b820736fd75bfc50` | Keep | Actual attribution table surface and reversal helper persisted negative leg. |
| `tests/src/Membership/Unit/OwnerIsolationTest.php` | `14c382504b320017cc37e66ce33af7fbf0c9f1bd` | Keep | Membership owner isolation, foreign invitation mutation denial and owner mass assignment. |
| `tests/src/FilamentCashier/Unit/GatewayManagementTest.php` | `1b847b5074b9a08c381d106a50d9013640255714` | Keep | Gateway management page and configured CHIP health provider interaction are distinct. |
| `tests/src/FilamentVouchers/Unit/OwnerWriteEnforcementTest.php` | `f61f998c6a2de5170d76ccab372a531ebba99c08` | Keep | Forced ownership on creation, global ownership immutability and tenant reassignment denial. |
| `tests/src/Signals/Unit/Services/SignalConditionLikeEscapeTest.php` | `ae6e3800b1452cad8cd5c5990f3cb53e430ebf47` | Keep | Literal wildcard matching across direct field operators and bound JSON properties. |
| `tests/src/FilamentDocs/Unit/SendEmailTemplateTriggerTest.php` | `88af06c23c43bb2d3fe6cc15fe0ad7c631a07534` | Keep | Actual send action schema only offers send-trigger templates. |
| `tests/src/Chip/Unit/Services/Collect/AccountApiTest.php` | `8d0aa764fde0a77d4d349614dcbd394645a90229` | Keep | Distinct CHIP account balance, turnover and statement endpoints, filters and error propagation. |
| `tests/src/Cart/Unit/Contracts/ContractsTest.php` | `f3d8b13fb5b6a0ddbef1c50db7b7f76ff07beb30` | Keep | Exception constructor and distinct factory reasons/quantity boundaries. |
| `tests/src/Checkout/CanonicalVariantCheckoutHandoffTest.php` | `2dac0185b7f0c42de48621e7a8ba57302a74a13e` | Keep | Canonical variant checkout snapshot and direct order handoff are independent integration paths. |
| `tests/src/FilamentCustomers/Feature/OwnerScopingTest.php` | `04d5a64f8124122d4f3970d57dbdbd89ff1a941c` | Keep | Customer and segment resource queries enforce owner resolver scope separately. |
| `tests/src/Shipping/Unit/Data/AddressDataTest.php` | `59cddd91fb6249cb7d3f0c845df5491fdbd38da9` | Consolidate | Reuse required and complete address fixtures for formatting; retain full address and residential override. |
| `tests/src/FilamentAffiliates/Unit/WidgetsTest.php` | `4c610791cda9bf160ea52bf4461a04086ffc58a5` | Keep | Widget heading, selection, missing affiliate and root/network data contracts; retain for later cross-suite widget review. |
| `tests/src/FilamentEvents/Integration/ApprovalWorkflowTest.php` | `a70b89cbb04cc3a5db83878f6dd83ed146c118c5` | Keep | Approval authorization, stale decision rejection, rollback and invalid subject guard. |
| `tests/src/Customers/CustomerDecompositionTest.php` | `e094a322d8dbcfcd41202bdbccbe985de9859fe5` | Keep | Exact resolver output and persisted billing/shipping address decomposition. |
| `tests/src/Shipping/Unit/Data/TrackingDataTest.php` | `8bff31872ac9b900b618e59ce01205b6d7650b66` | Keep | Tracking DTO, terminal status matrix, chronological latest event and empty input. |
| `tests/src/Rewards/Ledgers/RewardPayoutStatusGraphTest.php` | `2f0d4c4f68472f93a7849f4e2001928bb4e0cc9b` | Keep | Payout graph, invalid persisted transition and durable cancellation phases. |
| `tests/src/Affiliates/Unit/ReverseAffiliateConversionTest.php` | `1d6484d2a121a463b8e1b4a57bcc9d2893aef7e5` | Keep | Reversal amount, idempotency, owner preservation and zero commission remain distinct. |
| `tests/src/Jnt/Unit/Webhooks/JntWebhookProfileTest.php` | `5fc328eb0e30b078a5b5809c6fb472d7655cb5bf` | Keep | Malformed webhook identifiers, payload structure, byte limits and valid processing boundary. |
| `tests/src/Cashier/Unit/GatewayBillableScopeTest.php` | `f68ebcb6329f86ca963fedf9d935b575951f5fa0` | Keep | Both gateways reject foreign billables across direct and delayed builder operations. |
| `tests/src/Authz/Unit/AuthzRuntimeBehaviorTest.php` | `cad30253ecd5bd860ea6d7bcd602a437e7118504` | Keep | Cache API, global/team role isolation, fresh wildcard reads and configured email column. |
| `tests/src/FilamentCustomers/Feature/TableSortingAndBadgesTest.php` | `15d0675b356804b146cace7cab230e4f3cf2031c` | Keep | Actual name sort and navigation badge query budget are distinct. |
| `tests/src/Signals/Unit/Services/LiveActivityReportServiceTest.php` | `3e14180bf78e87746288ba095a973fbd3d62eaf3` | Keep | Owner-safe live activity totals, revenue, latest event and property options. |
| `tests/src/Ticketing/Feature/RequiredBundleProductCartTest.php` | `ff314e70152545f66f55d00eabbbe7fd5914bd2f` | Keep | Required merchandise canonical variant identity, repeat ticket additions and distinct bundle rows. |
| `tests/src/CashierChip/Unit/CheckoutBuilderTest.php` | `4bc9e0c57ab6e231dbe7699af89e6e837704dd04` | Keep | Fluent setters and exact purchase cents; further consolidation needs comparison with actual builder feature tests. |
| `tests/src/Affiliates/Unit/MatureConversionTest.php` | `2f87c377d9687d4649e1ebaee494d6bd191a7ddd` | Keep | Nonqualified/future conversion rejection and dry-run/real batch maturity. |
| `tests/src/CashierChip/Unit/CheckoutTest.php` | `10b62ef2c434dc3157f018cb26fee469435a2d3d` | Keep | Guest/customer builder entry points, ownership, serialization, paid conversion and checkout URL; candidate for later fixture consolidation. |
| `tests/src/Cart/Unit/Services/MigrationServiceEventsTest.php` | `198978e805dd78ac5d4053c6f527f4dd4cd3a484` | Keep | Cart merge event payload for empty and overlapping target, configured strategy and missing guest identifier. |
| `tests/src/Cart/Feature/Migration/MigrationAtomicityTest.php` | `ee8cc143fd1106c96e3e67c1a6ddc879856f3b74` | Keep | Atomicity after later write failure, quantity clamp and corrupt guest row rollback. |
| `tests/src/Orders/Engine/OrderCurrencyEditRaceTest.php` | `e7ef9d26da7a414eb8262a4771db2bb04d34c49d` | Keep | Real multi-process order currency/payment race and settled receipt invariants. |
| `tests/src/AffiliateNetwork/Unit/Actions/UpdateOfferTest.php` | `b821a2f8a2b9b04a968ef31812d8b16a4e6d460d` | Consolidate | Consolidate persisted updates, unknown field rejection and dispatch; retain site access and currency normalization. |
| `tests/src/CashierChip/Unit/PromotionCodeTest.php` | `b1fb50bf2ffdf7945f82a368b1a1f8e40b968704` | Consolidate | Reuse voucher fixture for direct/magic access and JSON serialization; preserve exact coupon identity. |
| `tests/src/FilamentEvents/Integration/CheckInConsoleSearchTest.php` | `3b1e337c882c5752a6864019c2d98cb53783009d` | Keep | Literal LIKE wildcard search and eligible authorized walk-in choices. |
| `tests/src/FilamentDocs/Unit/DocDownloadControllerTest.php` | `d6437f087b58823825cab7dd54d3ffcda78f73d8` | Keep | Missing PDF path, missing disk file and safe download filename are independent. |
| `tests/src/Chip/Unit/Data/ProductDataObjectMoneyTest.php` | `a9a9ef276144dce041fa50d99626fa8fde37c6dd` | Consolidate | Combine identical Money fixture for typed minor units and calculated total; retain overrides, currencies and serialization. |

| `tests/src/Shipping/GenericCompositeShipmentTest.php` | `95475113b824761380e08eb81c1b334f9c5285e4` | Keep | Mixed package shippable leaf selection and nested quantity mismatch are distinct. |
| `tests/src/Ticketing/Feature/PassDetacherTest.php` | `d6b89c69e91880762833b3227229a888a1d73284` | Keep | Retain same-owner, foreign ambient owner, corrupted foreign row and global detach. |
| `tests/src/Cashier/Unit/RefundOwnerScopeTest.php` | `3b5d8d54b14431a757edf11a295a252547131a87` | Keep | Stripe GET-only denial and CHIP foreign billable refund guard are distinct. |
| `tests/src/Engagement/CounterAfterWriteTest.php` | `d56e474c9b716ef0fa863143eafd70f457580132` | Keep | Counter state changes and vetoed writes test independent rollback invariants. |
| `tests/src/FilamentAddressing/ExportEagerLoadingTest.php` | `3ac389378dd537f7e13ec3a22190506bb464ece4` | Keep | Area ancestors and country currencies have distinct export query budgets. |
| `tests/src/FilamentProducts/Integration/ResourcePagesMutatorsTest.php` | `5df0a4fe10fdf9f654af1bbe703878c30d3121a6` | Keep | Create/edit entry points and category parent ownership; pass-through reflection checks are low-value candidates. |
| `tests/src/FilamentAffiliates/Unit/FraudAlertWidgetActionsTest.php` | `2e9be3dc894c27f5db53f69874733554ae4863b2` | Keep | Authorized and denied widget dismissal with persisted review state. |
| `tests/src/Ticketing/Feature/PassRegistrationMorphRoundTripTest.php` | `2d0874093ef5b686788447e0d31be3a1b4bd29d4` | Keep | Registration UUID issuance, custom morph and revocation cover separate paths. |
| `tests/src/Affiliates/Unit/CartBridgeTest.php` | `80ad79693b30a6f22d4701fbe32be4e75da8a3e2` | Keep | Cookie hydration, forged/inactive denial and fresh directory snapshots. |
| `tests/src/FilamentCashierChip/Unit/FormatsSubscriptionStatusTest.php` | `68ef2913f19d08c68596f13a473854ab9a3f768f` | Keep | Status colors, interval and amount formatting; string-only assertions are future strengthening candidates. |
| `tests/src/Communications/NotificationIntegrationTest.php` | `75a7105cce6440eebe5f7ef27982399a5d548d14` | Keep | Context trait, base notification, persisted failure and absent context paths. |
| `tests/src/Orders/FulfillmentEmissionTest.php` | `04c37968f4a9dc5db572aa4c8e7a3aa9711e105c` | Keep | First payment dispatch, duplicate suppression, integration toggle and listener registration. |
| `tests/src/Jnt/Unit/Exceptions/JntConfigurationExceptionTest.php` | `3d093021dcaa863443286971afda24838e3e9efe` | Keep | Distinct exception factories and configuration keys; eligible for dataset refactor. |
| `tests/src/FilamentEvents/Unit/DefaultEventMediaExtensionTest.php` | `518e7a9997f6c127507ef41fbe246c6b480d6f79` | Keep | Extension registration, invalid model rejection and exact upload collections. |
| `tests/src/Growth/AnonymousSubjectKeyTest.php` | `824be2e4bef377fb1831f2c9533b22f67d803895` | Keep | Canonical short/long/blank identities and persisted hashed assignment lookup. |
| `tests/src/Growth/ExperimentResolverReadableTest.php` | `2ada9f9a2cebeacbc176e116a8af91638b09455d` | Keep | Accessible/readable strategies with active/draft and unscoped denial are distinct. |
| `tests/src/FilamentAffiliates/Unit/PagesTest.php` | `87ede5f08206b28c9873d5cedc944419f918b242` | Consolidate | Consolidate three navigation group fixtures; keep independent page permission checks. |
| `tests/src/Docs/Unit/Models/DocTemplateTest.php` | `fb001eb0c82f6a172cde9ba6a09bd343d0d4da0e` | Consolidate | Combine actual document association and deletion nullification; preserve default switching and scope. |
| `tests/src/FilamentAuthz/Unit/PluginConfigurationTest.php` | `3038d47e46c808e31f705100ba0a78f246a7bed7` | Keep | Tab toggles, permission formatting, lazy exclusions and scope option closure. |
| `tests/src/Chip/Unit/Data/SendInstructionDataObjectTest.php` | `d8945c0f7963f283896490e6f516928939381855` | Keep | Completed/rejected/pending states, serialization and exact decimal precision. |
| `tests/src/Cart/Feature/Migration/LoginMigrationSecurityTest.php` | `c9e9d3de31c7b71946c2e975c86171e5da9cc318` | Keep | Session stash migration, forged cache rejection and exact UUID destination. |
| `tests/src/Vouchers/Unit/VoucherUsageModelTest.php` | `5bc133be7ad29e32fb04f5d064cde5d3a251e6c3` | Keep | Persisted usage fields, notes, morph identity and aggregate usage amounts. |
| `tests/src/Inventory/Unit/Services/RegisterTraceabilityTest.php` | `f0b658bbdce388ac028dcb57be299aa31f36c930` | Keep | Traceability normalization, mismatched location and global stock mutation denial. |
| `tests/src/Ticketing/Feature/CartAttributesTest.php` | `6edc5a066764783e9a6a1f1690d8670ba3d80acc` | Keep | Reserved attributes, participant validation, repricing, stale visibility and morph aliases. |
| `tests/src/Cashier/Unit/ChipGatewayOwnerScopeTest.php` | `f8ae1ca2a8804ba14d11d2b340b0675e89cebcff` | Keep | Foreign CHIP subscription lookup and billable versus tenant owner resolution. |
| `tests/src/Signals/Feature/SignalsBrowserBootstrapTest.php` | `83832186f759680c86ea7539512afd7c95382868` | Keep | Cookie issuance, middleware registration, request isolation and control byte validation. |
| `tests/src/Chip/Feature/SendCreationActionsTest.php` | `a3163a616957ce6154351f322b0f20de6549e0bf` | Keep | Exact payout persistence, inactive account denial and malformed amount rejection before provider call. |
| `tests/src/Cashier/Unit/SubscriptionWrapperOwnerTest.php` | `28c82041192c8733360936c65e3726f1f062b93b` | Keep | Stripe/CHIP mutation authorization, charge bounds and rate limiting. |
| `tests/src/CashierChip/Unit/ManagesSubscriptionsTest.php` | `9336af6b48d880889e31398dd94da3db8cb3d28b` | Consolidate | Reuse expired trial and no-subscription customer fixtures; preserve all accessors and past-due branch. |
| `tests/src/Growth/ArchiveWritableScopeTest.php` | `77c529cf56b347c30d04270dc7471f39ac7d21c7` | Keep | Archive eligibility despite drifted property owner and dry-run semantics. |
| `tests/src/FilamentEvents/Integration/EventAdministrationWriteTest.php` | `442f54c6c0dddeb0dcbcf06bf1dbfee93e81569f` | Keep | Event creation/edit protection, template lifecycle and initial-state policy. |
| `tests/src/Cart/Feature/Migration/MigrationTombstoneTest.php` | `e8b2457845f3c0ed70b91756ce9c2822037b5f51` | Keep | Tombstones for empty and existing carts, source cleanup and repeated merge denial. |
| `tests/src/CashierChip/AdversaryChargeDropsIdempotencyKeyTest.php` | `e9a1f78f84324b07258da6eb62818e8d565d33b8` | Keep | Explicit idempotency key survives action retries and prevents duplicate POST. |
| `tests/src/AffiliateNetwork/Feature/SyncSiteOffersCommandTest.php` | `7ffb0e0c70fa0a58bf2c0aa71365fc40cc367e6a` | Keep | Domain and owner-scoped CLI synchronization plus unknown site failure. |
| `tests/src/Chip/Unit/Data/PurchaseDataObjectTest.php` | `fe2955cebcb802d9267ae94104d750011adc8aef` | Keep | Provider purchase hydration, nullable fields, amount and refund/status serialization. |
| `tests/src/Authz/Unit/OwnerContextScopeResolutionTest.php` | `1d3ca08fdb7261bf88909285e6233ccd8a8051f4` | Keep | Invalid scope rejection, owner-specific permissions, global mode and callback restoration. |
| `tests/src/Inventory/Unit/CrossFeatureRelationshipsTest.php` | `869a2f80cd6d581f9b3b9018ec645a80d9e21254` | Keep | Cross-feature relation type, related model and foreign key contracts already dataset-driven. |
| `tests/src/FilamentEvents/Integration/AdministrativeCheckInTest.php` | `32ccee3d1891626ce7d471bbcdcde96c0364b4c6` | Keep | Administrative authorization, session preservation and walk-in lifecycle eligibility. |
| `tests/src/FilamentCart/Unit/ConditionRulesTest.php` | `668314d0990930ea5cdb125954176b6a1690c45c` | Keep | Rule input normalization and actual dynamic condition factory behavior. |
| `tests/src/FilamentDocs/Unit/PerformanceRegressionTest.php` | `70c3186b4063d4c2168d68971681326cded695e5` | Keep | Distinct aging, aggregate, status and badge query budgets. |
| `tests/src/FilamentDocs/Unit/DocFormImmutableFieldsTest.php` | `8dd59c17cc0e82a98867e69ed1634617af944c12` | Keep | Immutable field restrictions on edit and create forms. |
| `tests/src/CashierChip/Feature/ChargeChipCustomerTest.php` | `12f2bf195f6ea7c789c0d3009ceb6abb3aae611c` | Keep | Real action charge currency/minor amount and bounds. |
| `tests/src/CashierChip/Unit/DiscountTest.php` | `6ea4d0c59bf266cf1aa70e7fa75b67ede4086ae9` | Keep | Discount access, absent fields and timestamp forms; repeated fixtures are future consolidation candidates. |
| `tests/src/Inventory/Unit/ScopedCapacityReservationTest.php` | `206b6a2d36fb46267a4e683536bc7e8232d7d6b9` | Keep | Atomic reservations, idempotency, compensation, expiry and committed capacity protection. |
| `tests/src/Engagement/SubscriptionMatchingTest.php` | `beb28cf5961460087d2c746c2455cc1eb7151e8f` | Keep | Publication separation, subject mismatch, owner-scoped CLI and global matching. |
| `tests/src/FilamentCashierChip/Unit/PaymentMethodsPageTest.php` | `99a54980f98acaec1f6f344f33490b0cee1528c0` | Keep | Loaded team billable, missing mutators, setup key reuse and locked unsafe redirect. |
| `tests/src/Orders/GenerateReceiptTest.php` | `79ec2838cd4742cc781d93b0105173bda48b3f2a` | Keep | Receipt fallback, renderer payload and multiple cross-owner generation boundaries. |
| `tests/src/FilamentDocs/Unit/RecordPaymentFailureTest.php` | `41af482b02b6b876b35e49bdb4d368623db61588` | Keep | Overpayment validation, unexpected failure notification, foreign owner and malformed minor units. |
| `tests/src/Cashier/Unit/PaymentOperationLimiterTest.php` | `8c03e1734db3226d73c49a7d3d23eb937a844ec6` | Keep | Typed limiter error and separate charge/refund/subscription gateway entry points. |
| `tests/src/Signals/Unit/CommerceSignalRecordingFailedTest.php` | `4b2371b5b5d8da1a45dcc8b4058178c35197d2ca` | Keep | Exception redaction, integration mapping, alert context and reporter failure. |
| `tests/src/CashierChip/Unit/PerformsChargesTest.php` | `3311b68c678c5a371fc14f7db241ee38eba40828` | Keep | Distinct payment and checkout entry points, exact charge quantity and bounds; type-only assertions need later comparison. |
| `tests/src/Affiliates/Unit/CommissionRuleEngineTest.php` | `24cc807eea5f0d6649f7c47134fe1c472c0f6f0e` | Keep | Base commission, neutral revenue tier and fresh applicable rule reads. |
| `tests/src/Products/CatalogAttributeTest.php` | `90b08a23c56068e04a224d251b32261cd621aa46` | Keep | Attribute serialization, missing code, vanished product, variant and noncatalog rejection. |
| `tests/src/Jnt/Feature/CrossTenantWriteProtectionTest.php` | `aafb46bee36561541c63b1db9302a546492825c1` | Keep | Cross-owner child writes and valid owner inheritance for four J&T models. |
| `tests/src/Signals/Feature/SessionMonotonicEndTest.php` | `b1d92f1d8cba9e985f644126d8246545478189ae` | Keep | Out-of-order session end, historical event storage, retry and bounce behavior. |
| `tests/src/Communications/MassAssignmentTest.php` | `7311a5e9071bdf73643bac8eff129c0150aa89bb` | Keep | Owner, morph and workflow mass-assignment guards across model matrix. |
| `tests/src/FilamentCustomers/Unit/PrimaryEmailResolverTest.php` | `b479835a32e37d049bd352ee7e57f39c3b173163` | Keep | Primary email priority, validity and zero-query loaded relation. |
| `tests/src/Engagement/BookmarkCollectionCascadeTest.php` | `dc2ef3d882d5ef08a6dadcf8ed270b084e29904d` | Keep | Cascade scope and veto rollback for collection and item deletions. |
| `tests/src/Products/ProductWriteValidationTest.php` | `733234c06817f434a1fd039272f47b6fca741907` | Keep | Currency, domain and database uniqueness, lifecycle timestamp, unsafe swatch and factory cache. |
| `tests/src/Affiliates/Feature/PayoutReconciliationLeaseTest.php` | `33467e941340057976d8e8494fd1e23292b71add` | Keep | Active versus expired payout leases and reconciliation queue eligibility. |
| `tests/src/Shipping/Unit/ShippingManagerTest.php` | `5b2347a82978712ad506710f61b6c5d500639912` | Keep | Driver resolution, identity cache, extension, default isolation and mapper registry. |
| `tests/src/CashierChip/Feature/RenewalAttemptOwnerIsolationTest.php` | `9bb59b0dc32a77f94511537eb2485e87b8c1c7a6` | Keep | Renewal attempt owner assignment and foreign creation/processing denial. |
| `tests/src/Chip/Unit/Events/LowCoverageEventsTest.php` | `9b83894599e1e81efac9a0acac157d4ba5547f18` | Keep | Distinct webhook event types and error payload extraction. |
| `tests/src/Cart/Unit/Traits/CartTraitsTest.php` | `56ab27764a48b700cc17d38791cb218580478198` | Keep | Lazy pipeline toggles, exact totals, conditions and cache invalidation. |
| `tests/src/FilamentDocs/Unit/DocExporterTest.php` | `19394229dff46a909d65c8d26985f6544a0104aa` | Consolidate | Combine aggregate hydration and actual formatted export; preserve zero/currency/status and notification cases. |
| `tests/src/Chip/Unit/Services/Collect/ClientsApiTest.php` | `4ad2a62e91f2a23e338df6737cec0ac4a6bbe3cb` | Keep | Provider client endpoint mapping and unsafe identifiers rejected before GET. |
| `tests/src/FilamentAffiliates/Unit/SettlementExportTest.php` | `6222f84a5d76ef83fdd1a13b39a409b9668c439e` | Keep | Per-currency settlement CSV and owner-scoped payee label isolation. |
| `tests/src/Feedback/FeedbackVisibilityTest.php` | `0676dc5771bfd0b4e9baa8b324471409af4647da` | Keep | Visibility rules, literal answer keys and malformed choices. |
| `tests/src/Checkout/ScopedCapacityCheckoutStepsTest.php` | `01c2d57fec7d808e4f523b4239cc05149ebbd41c` | Keep | Capacity reservation, compensation, order commit and session persistence failure. |
| `tests/src/FilamentCart/Unit/Services/CartInstanceManagerTest.php` | `46267615638e2e23473972cbcaa266c3e81739b3` | Keep | Cart resolution/preparation and writable snapshot owner boundaries. |
| `tests/src/Communications/TrackingTest.php` | `bf64d5d09187945aa5e1a4d01ff6789f398c1dc9` | Keep | Tracking interaction persistence, absent token and transactional cancellation. |
| `tests/src/FilamentEvents/Integration/RegistrationContactQueryTest.php` | `7e0db5eaab32481d3af150ebdf638ba5a8aa6fcc` | Keep | Actual batched registration contacts, priority, participant fallback and query count. |
| `tests/src/Orders/OrderHoldFraudReturnTest.php` | `c98c0561635f75d65e8e3488bab4edecf1fbe7ec` | Keep | Independent order hold/release/fraud/return transitions and rejection states. |
| `tests/src/Orders/OwnerScopingChildRecordsTest.php` | `0731fcf2d7ccb54a000bbe0d1017fad653e3dee3` | Keep | Child write authorization and inherited owner tuples for item and note. |
| `tests/src/Jnt/Feature/Notifications/OrderShippedNotificationTest.php` | `80bb23a4a04f27e3f23968d003dea83c1bda3afd` | Keep | Mail/array notification payload, optional fields and queue contract; repeated fixtures are consolidation candidates. |
| `tests/src/Shipping/Feature/ShipmentCreationTest.php` | `bbc71065a2326d8fe9addff8a897231727d9bd04` | Keep | Shipment item weights, empty shipment and default currency. |
| `tests/src/FilamentCart/Unit/Jobs/SyncNormalizedCartJobTest.php` | `09cd4c96a5723c2e56d773452377082bcf3576bd` | Keep | Job identity, configured/default queue, sync delegation and error reporting. |
| `tests/src/Cart/Feature/Migration/MigrationSourceConsumptionTest.php` | `6c0696e47d01485129a2ae0b4e44094625ccf1d5` | Keep | One-time source consumption, owner boundary, same-row no-op and empty identifier. |
| `tests/src/Shipping/Feature/Integrations/FulfillmentLocationOwnerTest.php` | `10efa0bc5dadcbf5106d07a2bffef35d369b05ee` | Keep | Forced fulfillment location ownership, missing owner and global denial. |
| `tests/src/FilamentEvents/Integration/VenueImporterValidationTest.php` | `f4cf49ae6fc8affb4858c613c5b2556c84b8c887` | Keep | Import validation, shared address authorization and global contact update idempotency. |
| `tests/src/Shipping/Unit/Drivers/NullShippingDriverTest.php` | `11b43f0f3c3803b6ed2ec8511bcf31c816e48b07` | Keep | Null carrier distinct rate, shipment, cancellation, label, tracking and address operations. |
| `tests/src/Signals/Unit/Services/SignalSegmentReportFilterTest.php` | `2ec450fbe35f36b2d67862e210e704f42ed1f9cc` | Keep | Segment matching across events/sessions/identities and missing segment rejection. |
| `tests/src/Inventory/Unit/Actions/ShipInventoryTest.php` | `479cabad3b0f1e230c9b7180df03f9147ad0b3b1` | Consolidate | Combine movement, stock decrement and event identity; retain all insufficiency paths. |
| `tests/src/FilamentDocs/Unit/GlobalFindingsTest.php` | `47cd2025ed074a17ee88d5e49832434e84025c25` | Keep | Actual eager-load contracts and bounded server-side template search. |
| `tests/src/Signals/Feature/Engine/SignalsEngineSchemaTest.php` | `eb113c892341b9352f63871b6970597d0a0ae450` | Keep | Real PostgreSQL schema, UTC and index columns/identifier bounds. |
| `tests/src/Membership/Unit/RevokeInvitationActionTest.php` | `4faa353f6b4adec12b48638494cf2e9ed44cce49` | Keep | Pending/expired revocation, replay, terminal-state denial and veto rollback. |
| `tests/src/AffiliateNetwork/Feature/ArchiveExpiredOffersCommandTest.php` | `63bede1d1b34ad8d52ca69f977b544048a372c59` | Keep | Archive cutoff, negative option clamp, owner traversal and dry run. |
| `tests/src/FilamentCustomers/Feature/WidgetsTest.php` | `413f2359e2fe05086041ca63f394e2ef9adf217f` | Keep | Distinct owner-scoped stats and recent customer widget queries. |
| `tests/src/Ticketing/Feature/FulfillmentListenerOrderLockTest.php` | `e8d7fb310558fb256f37609d6945ce2b800d77b3` | Keep | Terminal transition ordering, replay, transactional read and persisted owner mismatch. |
| `tests/src/Inventory/Unit/Actions/AdjustInventoryTest.php` | `26ba85757a89eebdb9a83fd6fbfbc18389ebd9be` | Consolidate | Combine adjustment movement, persisted stock and event payload; retain negative and reserved-stock cases. |
| `tests/src/Signals/Unit/Services/TrackedPropertyResolverTest.php` | `7616eb79fd430b67f6de3db9fd01a6df0e916023` | Keep | Unique property resolution, ambiguity, owner exclusion and integration creation/inactive safeguards. |
| `tests/src/FilamentProducts/Unit/OwnerScopingTest.php` | `e970e4421643c795d1c0582bafd638631e37b595` | Keep | Product and category resource owner/global inclusion across two queries. |
| `tests/src/Inventory/Unit/Exports/BatchExportTest.php` | `d8f1ba38df8b80cc46fdbb1c5717653ac3898532` | Keep | Batch export filters, computed columns and filename variations. |
| `tests/src/Rewards/Ledgers/RewardBenefitCouponTest.php` | `af1223efd6811d000c28936421bdeddaa8c36add` | Keep | Coupon contract binding, canonical usage requirement and revocation lifecycle. |
| `tests/src/Ticketing/Feature/IssuePassesDedupTest.php` | `91c21266650597b43eebd34579ba71dd78e645f4` | Keep | Pass redelivery, partial remainder, restored owner context and incomplete tuple rejection. |
| `tests/src/Tax/Feature/TaxOwnerScopeConsolidationTest.php` | `d892e76c055ec8f1107bb69c0cf1c59b53616c04` | Keep | Tax global scope cache, disabled shipping tax context, custom columns and malformed IDs. |
| `tests/src/FilamentCart/Unit/Services/CartSyncManagerTest.php` | `a39bb23d5099ec5f76d242ff1785bae5245eaa7f` | Keep | Sync/queue/force/identity modes and explicit owner deletion tuple. |
| `tests/src/FilamentCart/Feature/BadgeAuthorizationTest.php` | `3639b17dfff43318e7ee3273a1b4850b3c6040f0` | Keep | Missing owner rejection and isolated cached badge/dashboard/widget counts. |
| `tests/src/Orders/MassAssignmentTest.php` | `3703e23012cd38ffa6aab4d756ddc99c36e0ec1c` | Keep | Order/payment/refund/item forged fields and legitimate lifecycle transitions. |
| `tests/src/Cashier/Unit/ManagesGatewayTest.php` | `d65c26bc68bf51a6d2ce8f9abe470ab8384c54ff` | Keep | Gateway selection, preferred gateway persistence, provider identity and method contract; repeated fixtures eligible for consolidation. |

| `tests/src/Communications/CommunicationSuppressionPreferenceTest.php` | `00edac4172d47c4c3faaa4ae1536aa57dfd76923` | Consolidate | Combine suppression create/metadata/lift and preference metadata using persisted records; retain scope and resolver restrictions. |
| `tests/src/FilamentAffiliates/Unit/AffiliateConversionPolicyTest.php` | `07b9ed34cb76293082806f79644c2f19b4340200` | Keep | Independent update and approval permissions plus explicit denial. |
| `tests/src/CashierChip/Unit/FakeChipRefundTest.php` | `b2b4dc8b816710d526b927e327f12e9712a096ac` | Consolidate | One pending-to-completed refund sequence preserves union type, one-shot behavior and amount validation. |
| `tests/src/CashierChip/AdversaryRecurringTokenDoubleChargeTest.php` | `1a3523df34711b444f628f1146c7ca512ad0a38b` | Keep | Real service and cache demonstrate recurring-token charge idempotency at the transport boundary. |
| `tests/src/Orders/CreateOrderReceiptDocTest.php` | `06a80228d22df21c58905f63feb4a3b9d63fcd0f` | Consolidate | Verify paid receipt metadata and replay identity on one order; retain unsettled and injected-contract guards. |
| `tests/src/Orders/OrderOutboxSweepTest.php` | `bfdb87e1e2ebca9e730cfb6f3821f570e2f28151` | Keep | Independent claim timeout, retention, dead-letter and artisan execution boundaries. |
| `tests/src/Products/EnsureProductBySlugPostgresConcurrencyTest.php` | `3a95e278c6eba37f558cde3b104115380406d2ab` | Keep | Actual PostgreSQL concurrent writes verify single persisted product identity. |
| `tests/src/Docs/Unit/Actions/RecordDocPaymentPaidAtTest.php` | `7e0dc907ff265fde7d87488661014920a1ce6b53` | Keep | Explicit/default timestamp, malformed inputs, transaction replay validation and no financial evidence on rejection. |
| `tests/src/Inventory/Unit/Listeners/ReleaseInventoryOnCartClearTest.php` | `e607edc7790c1691b2761fc99475c34290d11193` | Keep | Distinct event identifier shapes and missing-identifier, destroy and composite identifier paths. |
| `tests/src/Jnt/Unit/Exceptions/JntApiExceptionTest.php` | `d8caa51ec13c562cff04d23a77d01e0af8cee9cf` | Keep | Preserve per-operation provider error mappings and structured/null response contracts. |
| `tests/src/Customers/RebuildSegmentsCommandTest.php` | `5f9c1f3d4d50273757f9b0ddc0acda7906627843` | Consolidate | One command metadata contract and shared registration; retain each execution option and exit status. |
| `tests/src/Shipping/Feature/Actions/CreateShipmentTest.php` | `5dfac6fb26059d102c8b95c4ade4396316e42bc6` | Consolidate | Remove duplicate draft and misleading empty-reference case that actually submitted a nonempty reference; keep minimal/full creation and owner denial. |
| `tests/src/CashierChip/Unit/SubscriptionItemTest.php` | `39d2a9b6a5daaf08f488771331da5b948791b983` | Consolidate | Verify persisted item and parent quantity/price together; retain independent boundary, invalid and trial/grace cases. |
| `tests/src/Cashier/Unit/AbstractGatewayTest.php` | `f3279182db3565994f7211c1866c71fe075f5e54` | Keep | Gateway configuration, formatting and extension-surface contract; weak format checks warrant separate strengthening. |
| `tests/src/Chip/Unit/Gateways/ChipPaymentIntentTest.php` | `6085d93bd0b4bc688f46b9c76d733f27e5b50a44` | Consolidate | One public adapter projection and distinct exact timestamps; retain refundable Money case without changing provider contract. |
| `tests/src/Tax/Unit/Data/TaxResultDataTest.php` | `17db1a874ce1796587d90b813af7499bbb5c67c3` | Keep | Distinct amount/rate formatting, exempt versus zero rate and compound tax combinations. |
| `tests/src/Inventory/Unit/InventoryAllocatedTest.php` | `c188f3631ef27057a2524093bdff226bc2a65f71` | Consolidate | One multi-allocation fixture for payload, quantity sum and unique locations; keep actual rollback and after-commit interface. |
| `tests/src/Cart/Unit/Conditions/Pipeline/ConditionPipelineResultTest.php` | `cb9c687731f45e6a918e84984c867518b17a041a` | Keep | Enum/string lookups, missing phase, subtotal/total selection and fallback arithmetic and serialization. |

| `tests/src/Authz/Unit/WildcardAuthorizationFreshnessTest.php` | `be1c0942b81fec18b799e83c40bfcbae7d7502ae` | Keep | Direct grant/revoke cache, role sync/removal, global administrator and team isolation. |
| `tests/src/FilamentVouchers/Unit/CreateVoucherPageTest.php` | `5b9530a129af67a95aff0dcf9a032c4af0cf8acb` | Keep | Preset versus custom DSL, metadata cleanup, invalid presets and foreign program rejection. |
| `tests/src/Cashier/Unit/BillingAnalyticsStatusTest.php` | `a5c58d8d3ba2ca0b769ac93788abfeb2fc119630` | Keep | Actual billing status counts, exclusion of item queries and provider status normalization. |
| `tests/src/Chip/Unit/Data/WebhookDataObjectTest.php` | `79e2ac37d146b70343318457d55923fdf34ed205` | Keep | Webhook envelope, purchase extraction, non-purchase events and configuration mapping. |
| `tests/src/Growth/AssignmentTimestampTouchTest.php` | `de56e4b4b55bb70ca0d6fcb4600d58b7d1c8cf2c` | Keep | Timestamp-only query budget, linkage validation and immutable experiment. |
| `tests/src/Jnt/Feature/Commands/HealthCheckCommandTest.php` | `b07c10c510ede4282806cdbd0acb90225ca72236` | Keep | Distinct invalid configuration, exit status, verbose and production command paths. |
| `tests/src/FilamentCustomers/Feature/CustomersOwnerScopeTest.php` | `48eb6902a374d6a7b757902293fc861729e0258f` | Keep | Missing resolver denial and owner/global query behavior without model scope. |
| `tests/src/Chip/Feature/WebhookCoreProcessingTest.php` | `fd0fe1606d6556e7942c764419c5b2576e0d75a7` | Consolidate | Combine paid job dispatch and persisted webhook status; retain created/refunded jobs and simulator/router boundaries. |
| `tests/src/Vouchers/Unit/VoucherRulesFactoryTest.php` | `bb03f350f4db812f489703709556d6ff13b0254a` | Consolidate | Combine factory creation, supported keys and null fallback; preserve invalid inputs, identity, snapshot and fallback delegation. |
| `tests/src/Membership/Unit/RejectMembershipApplicationActionTest.php` | `3c3f90f900a35eff5ee2723cfdd96c4c5434f464` | Consolidate | Combine no-note rejection, reviewer identity and dispatch; preserve explicit notes, rollback, actor and veto guards. |
| `tests/src/Vouchers/Unit/CartManagerVouchersTest.php` | `7376ebf1c88f8636679f585403868e42a70c44a2` | Keep | Facade, stacking, identity and terms revalidation paths. |
| `tests/src/Vouchers/Unit/StackingExceptionsTest.php` | `4cc527975b053544f4cb6b31960ecaa4b9edf429` | Keep | Separate factory and conflict exception contracts. |
| `tests/src/Affiliates/Unit/PayoutStatusGateTest.php` | `f40191352273be7b7c5e818af577acffa051a8c9` | Keep | Pending and disabled payout override rules and completion authorization. |
| `tests/src/FilamentVouchers/Integration/CoverageBoostTest.php` | `bf3c14cd76e49518d39da8dd46020f770c1c30ae` | Keep | Retain relocated action wiring and resource boot; defer generic smoke deletion until cross-file keeper comparison. |
| `tests/src/Growth/CrossTenantIsolationTest.php` | `e9c6f1614a97e08e236baff2d8596bfb6a49101a` | Keep | Owner reads, sibling writes and global read-only behavior. |
| `tests/src/Cart/Feature/Database/StorageHardeningTest.php` | `cb068135c2e9976cf72000e6ec9c06c5a7c4cf60` | Keep | Storage swap/flush, model retrieval and nesting depth. |
| `tests/src/Chip/Unit/Data/PurchaseDetailsDataObjectMoneyTest.php` | `a6ed12f8367dc82fd2402aeb9934aec2700d203c` | Consolidate | Combine Money conversion and exact subtotal arithmetic on identical product fixtures; retain overrides, serialization and currency propagation. |
| `tests/src/FilamentAffiliates/Unit/AffiliatePayoutPolicyTest.php` | `360a053d9ecddfcb7387e967f9730a5fe64fb492` | Keep | Distinct payout permission decisions. |
| `tests/src/Vouchers/Unit/VoucherDiscountCalculatorTest.php` | `e89ca25a4bc5e9d5ef7f082d79296e8f2b0fb1c8` | Keep | Basis points, caps, BOGO, shipping targeting and pipeline double-count protection. |
| `tests/src/Signals/Feature/SignalEventScaleIndexTest.php` | `a899e8d7d61709d079e99fa72b7dac17aa73dbae` | Keep | Schema indexes and scale query plan; preserve database-specific regressions. |
| `tests/src/Products/CategoryHierarchyTest.php` | `3e002b64df9558e0745a212e2aaf4e326d418b62` | Keep | Cycle prevention, hierarchy ownership, query budget and deduplication. |
| `tests/src/Cart/Feature/SnapshotLifecycleActionTest.php` | `c506d4df16fd4fbbb56bb656e73da294c1856b52` | Keep | Lifecycle idempotency, veto and rollback. |
| `tests/src/Customers/CustomerPolicyIsolationTest.php` | `12f2d6f5c0f1602a5c907d155c99d2968ab952e1` | Keep | Positive and negative policy decisions for view/update/delete. |
| `tests/src/FilamentProducts/Unit/OwnerScopedUniquenessTest.php` | `fe36c3dd2970655ab3156f2683b0082c9ff4cc3d` | Keep | Scoped uniqueness modes and foreign price-list rejection. |
| `tests/src/Jnt/Unit/Events/EventsCoverageTest.php` | `41a461e21010522e0bc89b431815ed93d9c314eb` | Consolidate | Combine event payload and public identifier getters; retain status predicates, previous code and tampered owner rejection. |
| `tests/src/Cart/Feature/Database/LockingTest.php` | `8b1639ec162d12ad848b5f5999396fc9c67c26ff` | Keep | Sequential locking smoke is not a genuine race test; retain until verified cross-file concurrency coverage permits removal. |
| `tests/src/Membership/Unit/ApproveMembershipApplicationActionTest.php` | `595a9d299e72b6c3d8678224b1aa9ac8d170a7a8` | Consolidate | Combine admin approval, member creation and timestamp; retain editor event, viewer note, terminal and rollback cases. |
| `tests/src/FilamentDocs/Unit/DocStatusFormGuardTest.php` | `d177f7c84a7f99318186c19837ad00fbf4be0d09` | Keep | Status transition options and form validation. |
| `tests/src/FilamentAddressing/AddressCanonicalDetailsTest.php` | `d66fb0604172da86cf940f6909eaa2ebf391edec` | Keep | Livewire geography display and owner suppression. |
| `tests/src/Cart/Unit/Listeners/HandleUserLoginTest.php` | `483a1b723e6f0d8cc30f56ec10bd5cbefeb3a834` | Keep | Absent session, default/multiple carts and deferred storage resolution. |
| `tests/src/FilamentVouchers/Unit/SuggestionWidgetTest.php` | `b8506d07b1879fe82a206c82dd86c5bb5da789ea` | Consolidate | Combine candidate count, exact cart resolution and single-query budget; retain safe action lookup. |
| `tests/src/FilamentAffiliates/Unit/AdminPagesCoverageTest.php` | `c1f378a943170a374af4722ebda8ebe7e3edb7df` | Keep | Fraud and payout aggregates and reporting shape; defer overlapping smoke removal until keeper comparison. |
| `tests/src/Shipping/Unit/Data/RateQuoteDataTest.php` | `ec9605a4d63d44517dde92414716d776ddb6e0ee` | Keep | Required rate fields, formatting, delivery and copy behavior. |
| `tests/src/FilamentCart/Feature/Models/CartItemTest.php` | `687b3e81c9b66202e9d1868b145dfa5d72a433b9` | Keep | Creation, subtotal, formatted amounts and scoped item queries. |
| `tests/src/AffiliateNetwork/Unit/Actions/ApproveApplicationTest.php` | `c4f0ebf17cd51d60808a7d22ece237988874d33e` | Keep | Reviewer nullability, ownership, replay and enclosing transaction commit/rollback. |
| `tests/src/AffiliateNetwork/Unit/Actions/SiteLifecycleActionsTest.php` | `156b8fa6ad6f618aacf130422eb86e31d935f881` | Keep | Domain uniqueness, state transitions and owner guard. |
| `tests/src/FilamentAffiliates/Unit/AffiliatePanelProviderTest.php` | `9afb527c3b0d520f5dc4af01fc6abcc9359dc355` | Keep | Panel identity, feature-dependent pages and stylesheet. |
| `tests/src/Checkout/CashierChipProcessorTest.php` | `b9df2b3a1677e23fc32b3ce8c48152a22b3dfb53` | Keep | JSON-safe request, guest idempotency and refund union. |
| `tests/src/FilamentVouchers/Unit/VoucherPromotionSourceTest.php` | `d2d626d5cd3c0ab399af3aab8d4ddccc04494431` | Keep | Relation versus spoofed metadata and actual UI fields. |
| `tests/src/Jnt/Unit/Webhooks/JntSignatureValidatorTest.php` | `44188a404df87070251ea0ffc62667f20ed50092` | Keep | Valid, incorrect, missing-secret and missing-header signatures. |
| `tests/src/Inventory/Unit/Services/UpdateTraceabilityDetailsTest.php` | `ca45d61b0757f80a83b86563903b3bca46290940` | Consolidate | Remove negative-cost case already exercised for both record types in stronger validation test; preserve stored-state checks. |
| `tests/src/Signals/Unit/TransactionFailureClassifierTest.php` | `cabaa3638b0382f51751b284e122690abd389b13` | Keep | Concurrency failures, lost connections and nested retry cause identity. |
| `tests/src/Jnt/Feature/Notifications/OrderDeliveredNotificationTest.php` | `1d6024fdbe4b92d691c6d28af2fa142edbeb40ed` | Keep | Mail and array delivery details, optional fields and queue contract. |
| `tests/src/Shipping/Unit/Services/TrackingAggregatorTest.php` | `1896fb247d58a94c2a8ad4c61e1b3943ced807e9` | Keep | Mapper, early returns, batch success/failure and status mapping. |
| `tests/src/FilamentAffiliates/Unit/ReportsPageCoverageTest.php` | `24e528f71c91d57bec9988878837044e71993c21` | Keep | Predefined periods and parsed/default dates; period-specific assertion strength warrants later improvement. |
| `tests/src/Chip/Feature/ChipCustomerDirectoryTest.php` | `4f3972a69593d04121f641756f333d84f7563a8e` | Keep | Owner identity, relink persistence and missing-owner rejection. |
| `tests/src/Feedback/FeedbackScoringTest.php` | `150edd8083d93cd748247184cc3deddd7ae3fc11` | Keep | Supported scoring types and foreign score exclusion. |
| `tests/src/Authz/Unit/WildcardSegmentMatchingTest.php` | `05fe630f7b14496c0d44f99d7f4f8777d064e8b0` | Keep | Positional wildcard matching, regex literals, separators and gate controls. |
| `tests/src/Inventory/Feature/ReleaseOwnerContextTest.php` | `b0278c500f7ebf9ea21fd48252bc19b62fe036ed` | Keep | Owner context restoration, replay, malformed and tampered owner handling for release. |
| `tests/src/Authz/Unit/AuthorizationBehaviorTest.php` | `6fb816a7548b221136e6c592569d3715b60fc5bd` | Keep | Global administrator and wildcard gates, impersonation and boot validation. |
| `tests/src/Inventory/Feature/DeductionOwnerContextTest.php` | `455dd5f79d2e0db9327e9fddc00eb17269206bb1` | Keep | Owner context restoration, replay, malformed and tampered owner handling for deduction. |
| `tests/src/AffiliateNetwork/Unit/Actions/CreativeActionsTest.php` | `2c33deb8f4ca32385c4c86321e8dc14320738297` | Keep | Imported/manual provenance, immutability, deletion and owner checks. |
| `tests/src/Growth/MetricsExcludedCurrencyTest.php` | `1c4789e2a08afb9ccfb93434cd71123dc03e119a` | Keep | Excluded-currency financial aggregation. |
| `tests/src/FilamentEvents/Integration/PageSurfaceTest.php` | `69d2eea8be2990fb60211c5a479ecb418542d7f1` | Keep | Owner-scoped query, missing record, headers and policies. |
| `tests/src/Docs/Unit/Models/DocEInvoiceSubmissionTest.php` | `0479cba4a604873c5a6972e7407461b103a97288` | Keep | Status, validation, encoded URL and tenant idempotency. |
| `tests/src/Jnt/Feature/Http/AwbControllerTest.php` | `8a9f7753bfd7d21a163476391356804ca3f186a8` | Keep | AWB route token, user/owner mismatch and PDF validation. |
| `tests/src/Shipping/Feature/Http/LabelControllerTest.php` | `9f7fd06f1b105d8b517dc8fdd4382ae9ec156f0b` | Keep | Independent shipping label route token, user/owner mismatch and PDF validation. |
| `tests/src/FilamentDocs/Unit/CoverageBoostTest.php` | `59f4d84be435e3530023544ef99011560de26b85` | Keep | Template routes and resource smoke; defer generic boot deletion until keeper comparison. |
| `tests/src/FilamentVouchers/Unit/VoucherCartConditionQueryTest.php` | `18a0bc97da7e0d51e4ce5032f309d83a23742d9b` | Keep | Literal/wildcard matching, JSON shapes and owner isolation. |
| `tests/src/Membership/Unit/MembershipApplicationTest.php` | `ac5a6ae331e145d051c13c7aaefbe8e8d0531572` | Keep | Application persistence, relationships, metadata and terminal-state behavior. |
| `tests/src/Cart/Feature/Events/ConditionEventsTest.php` | `0df8ecde642dc230962d330b47b50ea4ec18a76c` | Keep | Tax/item removal and addition, lost savings, suppressed events and event configuration. |
| `tests/src/Affiliates/Unit/AffiliateSupportTicketModelTest.php` | `b5c6838dd63f9b03a755bcc9a885e2f962fcbc14` | Keep | Creation, no-ORM contract, chronology, priority and status. |
| `tests/src/Affiliates/Unit/AffiliateVolumeTierModelTest.php` | `ebe65c86260352bba83d8ff39839f13409174910` | Keep | Casts, program, bounded/unbounded tiers, rate, period and owning actions. |
| `tests/src/Affiliates/Unit/AffiliatePayoutTest.php` | `f110c812e86fa03420f4afa952b40533c0ffa4c4` | Keep | Conversion integrity, event relations and separate timestamp casts. |
| `tests/src/FilamentCashier/Unit/CustomerPortalInvoicesTest.php` | `651c137bef09526283bfb39dfd9565ed7fc6b13a` | Keep | Portal invoice/read limits, payment authorization and exception handling. |
| `tests/src/Affiliates/Unit/TaxAndCohortTest.php` | `9c92755abd52e6e8214c7ec4271bbcfa5fb8470f` | Keep | Zero/below threshold, scoped documents, sent state and USD-only calculations. |
| `tests/src/Tax/Feature/OwnerScopingTest.php` | `09639048b2acb70ff4ef3e720a19e3acbd633126` | Keep | Zone/class owner tuples and atomic bulk deletion. |
| `tests/src/Feedback/FeedbackSecurityTest.php` | `4145d07ea37ec7b960fe8c954c46f512dc8a5307` | Keep | Mass assignment, foreign children/form, polymorphic refs and disabled owner mode. |
| `tests/src/FilamentCart/Feature/Cart/CartSynchronizationTest.php` | `4adca5ac24adfd132a8927cad60c1d31c3085046` | Keep | Creation/update totals, cleanup modes, clear/destroy and persisted synchronization. |
| `tests/src/FilamentCart/Feature/Models/CartConditionTest.php` | `86632c6cac090885a17b80473e8216aaced94e33` | Keep | Condition creation, type, formatting and scoped queries. |
| `tests/src/Tax/Unit/Queries/ReviewCountryTaxRatesTest.php` | `52c481201b1fb365305769a6a2af084dc174c2a6` | Keep | Read-only review, absent baseline, ownership, scheduling and geography. |
| `tests/src/Cashier/Unit/CashierStaticMethodsTest.php` | `3769d3cd1fc1816c60443433664b8691be22c469` | Keep | Flags, defaults, formatting and restoration. |
| `tests/src/Jnt/Unit/Exceptions/JntValidationExceptionTest.php` | `4dc4562f9d31359712cba974ddb954a14b95da6d` | Consolidate | Remove second multiple-error mapping assertion already covered by exact error array and message checks. |
| `tests/src/Cart/Feature/LiveCart/AbandonedCartCleanupTest.php` | `2c7f97b507f50079ff81ed9fc26c5355c28c924b` | Keep | Global/tuple authorization, keyset race and cleanup modes. |
| `tests/src/AffiliateNetwork/Unit/NotificationsTest.php` | `94ec7f79697e2b1e087cb7d7ae373e557f7fccec` | Keep | Submission, approval, conversion, suppressed notifications and payload. |
| `tests/src/FilamentVouchers/Unit/AddToMyWalletActionTest.php` | `838a45a1feed48c89cc485510716f79a062601e0` | Keep | Replay note persistence, tenant denial and global collision. |
| `tests/src/Checkout/AdversaryCashierCallbackAmountTest.php` | `f1804f938009e1cc8cd5c95417ff1c8981f30a6f` | Keep | Real service boundary amount/currency mismatch protection. |
| `tests/src/Orders/OrderAdministrationTest.php` | `9b78cc540c8ec466ae05261021a1d99866d43d34` | Keep | Draft notes, delete constraints and financial rollback. |
| `tests/src/Membership/Unit/OwnerScopingContractsTest.php` | `4e37800c8e475be27425cf7ab2df67ecd5fe1cc2` | Keep | Reusable owner contract trait; not an empty standalone test. |
| `tests/src/Communications/DispatchInboxNotificationActionTest.php` | `22e20038f2d4a1e9ddff1874762f2220b42af31c` | Keep | Inbox creation/linkage, transaction and persisted notification attributes. |
| `tests/src/AffiliateNetwork/Unit/Services/AffiliatesCatalogReaderTest.php` | `7d66ed53ff4a746299a6947aa97d6c57bd2a1132` | Keep | Owner list, ambient context, foreign snapshot denial and disabled mode. |
| `tests/src/Customers/CustomerModelTest.php` | `28f7eb15113e5559f1ec55f29d006c11b45b4e9e` | Keep | Consolidated creation, status, marketing and segment behavior. |
| `tests/src/Jnt/Feature/Events/TrackingUpdatedEventTest.php` | `d44802248d6d167dfa18930d69f09a7265aeea79` | Keep | Delivered/transit/problem/collected tracking predicates and dispatch contract. |
| `tests/src/Chip/Feature/SendWebhookControllerTest.php` | `455a9d93e99486e86729131b0699fac1ed646835` | Keep | Signed payload, malformed/no signature/no key/forged/wrong algorithm cases. |
| `tests/src/Orders/OrderStateMachineTest.php` | `d51f241652ab719d30f880f7a66ad8427128d92f` | Keep | Full lifecycle, cancel, holds, failure and partial/full refund. |
| `tests/src/Affiliates/Unit/PayoutHomogeneityTest.php` | `80ecb544ffdc54f942ec926efd39f053cb0cb1f6` | Keep | Attachment, currency mutation, reconciliation and scope-hidden corruption. |
| `tests/src/Growth/RepairAssignmentQueriesTest.php` | `bb23c3824dcefce438d7bc8da3957f58a783337d` | Keep | Single-query budget, owner denial and positive assignment. |
| `tests/src/AffiliateNetwork/Unit/Models/AffiliateSiteModelTest.php` | `143aee7d2faf680ad3fea321d202528313db3b8e` | Keep | Cascade behavior, owner and relation model contracts. |
| `tests/src/Affiliates/Feature/VoidAffiliateConversionTest.php` | `ff58e39e2d6a1f9e0c3acb60a66f8edb036260e3` | Keep | Held/approved/paid reversal and terminal replay. |
| `tests/src/Jnt/Feature/Notifications/OrderProblemNotificationTest.php` | `7cf3d72887d61f87412f973a83565c1562e9ea85` | Keep | Problem mail and array, optional fields and support contact. |
| `tests/src/Docs/Unit/Services/DocServiceUnitTest.php` | `1c73983255ddc1ed023411f2429c46a5d3e32b31` | Keep | PDF storage, path abuse, download and sent-state transitions. |
| `tests/src/Rewards/Core/RewardPresetTest.php` | `4e01826638106866b19cfad4d93e48e1563d6d65` | Keep | Every preset mode, financial blockers, activation and publishing. |
| `tests/src/FilamentCart/Unit/Services/CartConditionValidatorTest.php` | `7df83a3bbd75e1c8f2231c2e2716fc60f9d29319` | Keep | Global-condition validation, removal, active and missing-owner guards. |
| `tests/src/Affiliates/Unit/AffiliateVoucherListenerTest.php` | `f359f9a33c3e031b5c41cc09ee34876873064759` | Keep | Native link, fallback, override and disabled attribution ambiguity. |
| `tests/src/Cart/Feature/Conditions/DynamicConditionGuardTest.php` | `975f040ef0037fa6b8657dcdbd9c14d170123919` | Consolidate | Remove misleading VoucherCondition example that only repeats generic static/dynamic CartCondition paths; retain mixed-array and withoutRules contracts. |
| `tests/src/Cart/Feature/Conditions/StoredConditionApplicationTest.php` | `c435a83a4b6d598f1b10c340fb7f6910e68298a3` | Keep | Durable metadata, closure rejection, removal and reserved inputs. |
| `tests/src/FilamentCart/Feature/Widgets/CartStatsWidgetTest.php` | `42666fd7bf56212ae86942eef56579ed30566131` | Keep | Scoped widget totals, global inclusion and bounded aggregate queries. |
| `tests/src/Orders/OrderLifecycleIntegrationTest.php` | `c85b6a01f1d1dce149520a6dd04afee10ad7f6c5` | Keep | Full creation through completion with persisted payment/shipment evidence, return and cancellation refunds. |
| `tests/src/Affiliates/Feature/ScheduledPayoutConcurrencyTest.php` | `bddd4566fe0f0c044b35a65765df533b4cb76dab` | Keep | Repeated claim idempotency, holds, pending payouts, funding and dry-run behavior; not a simultaneous worker race. |
| `tests/src/FilamentAffiliates/Unit/PayoutQueueWidgetActionsTest.php` | `aab3d5101aed9b6456358b6323bc068751227f48` | Keep | Authorized payout processing and unauthorized state preservation. |

| `tests/src/Signals/Unit/Services/ReportBoundsTest.php` | `fba221eb67eaf5cf4ec3229261766a6165660004` | Keep | Default windows, maximum scan bounds and report-specific query controls. |
| `tests/src/Shipping/Unit/Services/RateCarrierCircuitTest.php` | `a4c35bec9b1b090b0140fa14f5be37bc8daef287` | Keep | Carrier error isolation, failure thresholds, fallback behavior and fanout timeout. |
| `tests/src/Cart/Feature/Database/StorageTest.php` | `725a3ad4a7d122cc82ba476798d71f45563b2852` | Keep | Database storage items, conditions, metadata and instances; retain sequential concurrency-labeled cases pending keeper comparison. |
| `tests/src/Orders/OrderPaidSettlementTest.php` | `f8d7f5ecfaca65fa0dd6fd7260b16d672c69bc0e` | Keep | Partial settlement notification suppression, completed settlement and retry behavior. |
| `tests/src/Growth/ProjectionDecompositionTest.php` | `5aaaeb901c45725e0e41f07197d5a33d96cfcd86` | Consolidate | Combine assignment projection and context merging on one shared fixture. |
| `tests/src/Shipping/Feature/RecordTrackingEventTest.php` | `3955284ae3f51c5bcf4ff914e76c06ac9184f423` | Keep | Tracking persistence, status transitions, duplicates, late and terminal updates, and veto rollback. |
| `tests/src/Chip/Feature/StoreChipWebhookPayloadTest.php` | `a6f210951b06b13b004034a9562a1bf9fcf213a3` | Keep | Terminal refund payloads, missing identity, payment fallback and hidden webhook data. |
| `tests/src/Shipping/Feature/Models/ReturnAuthorizationItemTest.php` | `d2e262e5497158386c98fa1d1597a0c0ca4f59cb` | Consolidate | Combine default return item creation and parent relationship checks; retain quantity boundaries. |
| `tests/src/Affiliates/Unit/PayoutProviderIdempotencyTest.php` | `3477f4f53de3e4a57016913b45f5a9840c862590` | Keep | Provider idempotency, ambiguous outcomes and reversal boundaries. |
| `tests/src/Ticketing/Feature/IssuePassesActionTest.php` | `075a21b020679b9b21542ff7dc4b715f2aaca945` | Keep | Issuance atomicity, uniqueness and batch events; successful stub case has limited independent evidence. |
| `tests/src/Signals/Feature/PublicSignalIngestionTest.php` | `1a777c9cadd591e446dabdd11c260186f386052d` | Keep | Public ingestion receipts, replay, malformed/foreign/inactive input and browser policy. |
| `tests/src/Affiliates/Unit/AdditionalEventsTest.php` | `7470741f01c834700a1563ac2da2bf9264106dc6` | Consolidate | Combine activation event trait checks; retain rank and tier event behavior. |
| `tests/src/Chip/Feature/Console/ChipHealthCheckCommandTest.php` | `47a56dfce23cb01e4333d49f9e9962fd8d7485a0` | Consolidate | Combine default successful command invocation and operational summary; preserve selection, credentials, connectivity and verbosity. |
| `tests/src/Communications/EventReferenceTest.php` | `8a9ac37c243f7bf1940cfeea2b667a96d180aa0b` | Keep | Event reference normalization, idempotency and different manager entry shapes. |
| `tests/src/Inventory/Unit/FefoStrategyTest.php` | `fa22d41b3c5424e7a15b10bbf8c151fe9abfd56d` | Consolidate | Combine empty allocation, fulfillment and recommendation; assert complete FEFO ordering and preserve eligibility/location constraints. |
| `tests/src/FilamentCustomers/Feature/OwnerScopeUniquenessTest.php` | `ac80d1a7df8e3513f0407433e880a6359a538d7a` | Keep | Custom owner-scoped uniqueness across independent resource forms and disabled mode. |
| `tests/src/Docs/Feature/DocumentSharePdfTest.php` | `1d408cc4f7db3a1ae4e7f538d34ec9b57e6059ac` | Keep | PDF artifact reuse, stale/missing artifact behavior, failure, owner scope and transaction boundaries. |
| `tests/src/Communications/SupportServicesTest.php` | `d564d7d3069610b70fdab7a4666786eb9e8c6144` | Keep | Consent, destination protection, hashing, hints, locks and redaction. |
| `tests/src/Chip/Feature/WebhookMonitorTest.php` | `2692bd2e44dad5b253980a9c2370ec09bf391465` | Keep | Webhook health metrics, status and hourly query behavior. |
| `tests/src/FilamentDocs/Unit/MiscRegressionTest.php` | `ab653ea7226145701cf84e370da2cb6076dc8940` | Keep | Slug collision, approval and permission expiry regressions. |
| `tests/src/Inventory/Feature/OwnerSavingGuardTest.php` | `93277d760a6ab86e7020fdbd0b7bc3ad7038e290` | Keep | Owner persistence guards, global/location ownership and auto-assignment policy. |
| `tests/src/Ticketing/Feature/TicketTypeIntegrityTest.php` | `ede154a43906f22f2d43f90c868b8d3630b43602` | Keep | Ticket type integrity, uniqueness, idempotency, status and cascade behavior. |
| `tests/src/Chip/Feature/PackageBootstrapTest.php` | `e613359b2891430f8f6e21c6c85f8c590ae2d6ba` | Keep | Package boot, credential configuration and webhook registration. |
| `tests/src/Customers/CustomerEmailUniquenessTest.php` | `df0ad18b90510fc35ffbb6e05666bfa8e8a2eae5` | Keep | Normalized email uniqueness across owner/global scope and foreign records. |
| `tests/src/FilamentCart/Feature/Actions/ApplyConditionActionOwnerScopingTest.php` | `0427e8c0e953ae715456076606d18c0fc703f3a4` | Consolidate | Remove repeated identical configuration writes; keep owner lookup and dynamic item exclusions. |
| `tests/src/AffiliateNetwork/Unit/NetworkJoinTest.php` | `833e75b1b8d59d5760a514101f95907fc4e7a6f4` | Keep | Network enrollment identity, affiliation and ledger linkage. |
| `tests/src/Products/ScopedCompositeCapacityTest.php` | `8def6380ec8cd30d3a5fe6b491cd92b87db3f4bc` | Keep | Shared component capacity and independent owner scope. |
| `tests/src/AffiliateNetwork/Unit/Services/RemoteCatalogClientTest.php` | `8d79ad3cdae494f929cfa489b5f0c990a0160422` | Keep | Remote catalog HTTP status, size limits, token, encoding and malformed schema. |
| `tests/src/Inventory/Unit/Cart/CartManagerWithInventoryTest.php` | `a08e2394eabff2d4aec7af42dec18ac3449987f8` | Keep | Inventory reservation and rollback with explicit cart integration. |
| `tests/src/FilamentCashier/Unit/CustomerPortalStripeBranchesTest.php` | `4914cb9e06fc33439dfa51870c2ec0cbb9566100` | Keep | Stripe customer portal billability, invoice branches and date ordering. |
| `tests/src/Feedback/FeedbackFormStructureTest.php` | `46349406a795fe091e1f24d1cf4e9e99c2ebb3da` | Keep | Form structure, template copying and partial updates. |
| `tests/src/Shipping/Feature/Policies/ZonePolicyOwnerBoundaryTest.php` | `df65eb3f099396b4f4b89ea501369b90aae42269` | Keep | Shipping zone policy and source/destination rate ownership. |
| `tests/src/CashierChip/Unit/InvoicePaymentTest.php` | `07d3cd370cfac43ce4d5c0b18e06127715d42063` | Consolidate | Combine identical purchase getters and amount/currency fixtures; remove repeated error status assertion, retain other states and serialization. |
| `tests/src/Shipping/Unit/Services/RateCacheInvalidationTest.php` | `ebdf35b0e50566d4de42a1ea91e393b7dd876d7c` | Keep | Non-taggable cache and partitioned invalidation behavior. |
| `tests/src/Signals/Unit/Actions/EvaluateAlertRulesTest.php` | `1f109a3dfa359ad1cea073d7ae278a01634abc9b` | Keep | Alert evaluation, cooldown, dry run and global rule behavior. |
| `tests/src/CashierChip/Unit/GatewayChargeIdempotencyTest.php` | `cadc74e2e75f268e86a6fd2a5679e927fa1fcd65` | Keep | Idempotent payment versus distinct attempts and attribution. |
| `tests/src/Tax/Unit/Actions/TaxMutationCancellationTest.php` | `16645eb1e56303dcc610250c784f0eae4ba99df4` | Keep | Bulk mutation rollback, lifecycle cancellation and UUID validation. |
| `tests/src/Cashier/Unit/CartConfigurationTest.php` | `2d919121dafc163b8e6bb04e704d9acaf6345e19` | Keep | Canonical inventory config, explicit cart and persistence requirements. |
| `tests/src/Checkout/EnsureCheckoutOfferProductTest.php` | `c181bae9c5428ccd8a8777b4136441b004c4b2cb` | Keep | Offer product creation, pricing, stock without restocking, replay and global scope. |
| `tests/src/Cart/Feature/Conditions/StoredConditionActionsOwnerScopingTest.php` | `e0a946a3f9de74907e0ff138aef235816b4d4fa3` | Keep | Cross-owner stored-condition actions and type-specific removal. |
| `tests/src/FilamentProducts/Integration/RelationManagersTest.php` | `fb5228298e5da32b1a9690309d49deec3ce486f8` | Keep | Relation manager mutations, visibility and sorting boundary. |
| `tests/src/Signals/Unit/Services/ReportingVisibilityTest.php` | `0de5311b173dd8b5c0d7905b779b54cd5413f8e3` | Keep | Tenant-only reporting filters and inclusive global aggregates. |
| `tests/src/FilamentCart/Feature/SnapshotOwnerScopingContractTest.php` | `916941128a2d40c51715fd26f323e72875b95597` | Keep | Model-specific cart snapshot ownership contract. |
| `tests/src/Affiliates/Feature/ConversionReversalClawsBackBalancesTest.php` | `35615a57e465ccd0c8ca9dc0b29130ac436233dc` | Keep | Conversion reversal state, balance claws-back and replay. |
| `tests/src/Affiliates/Unit/DerivedTablesOwnerScopingTest.php` | `9e448dda016765d76d4c9211b60fed45d5c4905c` | Keep | Derived affiliate table owner boundaries. |
| `tests/src/Inventory/Unit/Models/InventoryMovementTest.php` | `f3f709341f6e00c6a72b51e99c3ff6ee85040676` | Consolidate | Combine receipt enum and predicate checks; retain relationships and query scopes. |
| `tests/src/Cart/Feature/ConditionOwnerScopingContractTest.php` | `f7ccbb87ad9378b3e8b4c344015ffb4ddc8b985f` | Keep | Model-specific condition ownership contract. |
| `tests/src/Affiliates/Unit/AffiliateIdOwnerScopingTest.php` | `803598df5224f9815b953a9bb5170a6114bc5d14` | Keep | Affiliate links, support tickets, tax documents and memberships owner scope. |
| `tests/src/Growth/IdentityFallbackUserTypeTest.php` | `caedae5b76ab623f9383e9a1c5da9704905b1285` | Keep | Authenticated identity stamp mismatches and correct attribution. |
| `tests/src/Communications/CommunicationsFakeTest.php` | `c628e382f162bc493cbc276bf50d3ba92dbdd2c6` | Consolidate | Remove redundant exact-count case already asserted before fake reset; keep negative assertion paths. |
| `tests/src/AffiliateNetwork/Unit/Models/ScopesByBelongsToOwnerTest.php` | `7f21465fb4070eed29924c17c6bd7a95ee2ed17e` | Keep | Direct, inherited and dotted owner paths, and forbidden reparenting. |
| `tests/src/Products/PolymorphicCompositeBuyableTest.php` | `65be5634bbdf2cbb33163a6667b39e2d86a403b4` | Keep | Registered polymorphic buyable and foreign/global identity rejection. |
| `tests/src/FilamentAuthz/Unit/ImpersonationScopeGuardTest.php` | `7aa39ff4dbaedbb6a6b86c515aec9e07b2d6bb99` | Keep | Role/direct permission scope, query visibility and global administrator behavior. |
| `tests/src/Signals/Feature/AlertDestinationSecurityTest.php` | `fddea90c243d295a40e15daef677782d0c653d1f` | Keep | Tenant alert destinations, secret storage and dispatch restrictions. |
| `tests/src/Docs/Feature/SequenceManagerTest.php` | `4eecbd2785e5c2dd3734e12fbc79e6b7b2a0b369` | Consolidate | Combine default creation/lookup and generated-number format checks; retain enum, reservation, preview and settings constraints. |
| `tests/src/FilamentVouchers/Integration/CartOwnerScopingTest.php` | `098c62840f99215c350f461e224653f6a49bfbb4` | Keep | Cart bridge tenant and global owner enforcement independent of voucher settings. |
| `tests/src/Orders/OrdersServiceProviderTest.php` | `da48cbd632417ec549441ee77c61f24e2e9dbb83` | Keep | Listener registration flags and actual notification routing. |
| `tests/src/Cart/Feature/Engine/CartEmptyCleanupRaceTest.php` | `33560a495fdd21b24040a0d62a872df00dd4b847` | Keep | Actual multiprocess PostgreSQL empty-cart cleanup race across both modes. |
| `tests/src/Vouchers/Unit/VoucherConditionTest.php` | `ed429efb9841a0d6c2b313046bef33d80bf049cb` | Keep | Voucher target, cap, round trip and changed terms. |
| `tests/src/Jnt/Feature/CancellationReliabilityTest.php` | `b1d2190ac00e7d34de0bfca3240737ebffcf7608` | Keep | Cancellation races, timestamps, unknown outcome, retry and veto. |
| `tests/src/FilamentCustomers/Feature/CustomerResourceManualSegmentsTest.php` | `ddde9140dbbac9c22d1174eea4b856e1216ce60a` | Keep | Manual segments and distinct foreign-customer/foreign-segment boundaries. |
| `tests/src/Feedback/FeedbackTestimonialTest.php` | `a961323bf224db1c5ea348fa01e0155bfdfc9d19` | Keep | Testimonial permissions, ownership, replay and lifecycle veto. |
| `tests/src/Cart/Unit/Conditions/ScopeResolversTest.php` | `fe8eb2e729c58964bdf35c3dedec4a6e8fe28ceb` | Consolidate | Combine resolver type and scope checks; keep percentage, fixed, fee and ordering calculations. |
| `tests/src/Inventory/Unit/Reports/InventoryReconciliationReportTest.php` | `5c62e9cbb1b320a920ff7b3d866939d860c1a1e4` | Keep | Bookkeeping drift, query bounds and owner-specific movement matching. |
| `tests/src/Inventory/Unit/Console/CreateValuationSnapshotCommandTest.php` | `81adebeda351902dd018b85ceec6969af051568c` | Consolidate | Combine identical default and weighted-average command invocations; preserve explicit methods, invalid options and date/location cases. |
| `tests/src/FilamentEvents/Integration/EditRecordConsistencyTest.php` | `bf29dc6b98535109e737ba65f36ca139486d07cf` | Keep | All domain-delegating edit entry points and metadata extension. |
| `tests/src/Tax/Unit/ExemptionAndResolverTest.php` | `83ca5dcb36f29e3aa1d6b520f393b59bfae5d9dc` | Keep | Privileged exemption fields, cache invalidation and validity constraints. |
| `tests/src/Affiliates/Unit/PayoutReversalLeaseTest.php` | `f208a4fe493af3f721fb02afae98918dfe78c381` | Keep | Reversal lease, ambiguity and provider transport transaction boundary. |
| `tests/src/Orders/ChildParentIntegrityUnscopedTest.php` | `262d00cbcd65244afd28786d43ab0811eb0704c7` | Consolidate | Combine persisted payment transition and child update case; preserve parent integrity, missing rows and refund guards. |
| `tests/src/FilamentCustomers/Feature/SegmentRebuildPageTest.php` | `80e7919e5b41397274d24200e73df186c34b9a00` | Keep | Queued rebuild command, authorization and bounded queries. |
| `tests/src/Jnt/Feature/OwnerScopingTest.php` | `d2befd643521f63dc8a535cfd7e52e72b206ebad` | Keep | Orphaned/missing owner, explicit global and malformed tuple boundaries. |
| `tests/src/CashierChip/Unit/MoreListenersTest.php` | `03e3d7347f56351f507d54b0b60a2f8c5bbd289f` | Keep | Payment failure dispatch, past-due transition and preauthorization guards. |
| `tests/src/Signals/Feature/Engine/SignalsEngineListenerRetryTest.php` | `a780fcb38293d5813c4fa0331f1888c769ef122b` | Keep | Real PostgreSQL retry and exhausted reporting behavior. |
| `tests/src/Chip/Unit/Webhooks/WebhookUtilitiesTest.php` | `b50be6f29dc137e42ba990cb5ca2e0d296a28d8c` | Keep | Webhook event filtering and cryptographic signature paths. |
| `tests/src/Inventory/Unit/Console/CleanupExpiredAllocationsCommandTest.php` | `b7854e643cb83d3dff8667234b8299efa6bac2ee` | Keep | Expired allocations, dry run and reservation-only owners. |
| `tests/src/Affiliates/Unit/ProgramCatalogQueryTest.php` | `bb22278812c1edd1a286c2f8b78b7975ff873058` | Keep | Catalog commission defaults, rules, promotions and private visibility. |
| `tests/src/Signals/Feature/IdentityObservationBoundsTest.php` | `6b88f8e5ed348305dd49bb81c442aee11789a47a` | Keep | Chronological identity bounds through public/trusted ingestion and reports. |
| `tests/src/Growth/ExperimentPresetInitializationTest.php` | `cdf279c8f975488bb7e979085d83989a461f0662` | Keep | Module presets, defaults, custom types and stale settings. |
| `tests/src/FilamentProducts/Integration/RelationshipSelectOwnerBoundaryTest.php` | `aeb8ab990a8b9c02e4abe2ed7f728da9ed30431d` | Keep | Actual relationship sync with tenant boundary validation. |
| `tests/src/Tax/Unit/Models/TaxClassReplacementTest.php` | `e0a2085a7b777b53358aee8299597c7b704b5ec8` | Keep | Tax class replacement, reserved defaults, rejection and deterministic locking. |
| `tests/src/FilamentAffiliates/Unit/AffiliateStatsAggregatorTest.php` | `4b509e3695494129ec13138ea32187f4ded54897` | Keep | Multi-currency aggregation, FX conversion and adjustment counts. |
| `tests/src/Customers/AddressAndGroupsTest.php` | `7930580cc151bc2134723cd24172b64840b03434` | Keep | Primary and typed addresses, groups and segments; active-group count assertion is weak. |
| `tests/src/FilamentCustomers/Feature/SegmentFilterQueryTest.php` | `15fe3aa17ed713001a7f6cac23ceed67cfa1c0d3` | Keep | Owner-scoped filter search, label resolution and multi-select. |
| `tests/src/Feedback/FeedbackOwnerIsolationTest.php` | `8ce3123e79255b2215aa1aec814a84618f205b2a` | Keep | Every feedback model's owner scope and independent global template policy. |
| `tests/src/Checkout/StepExecutorTest.php` | `d769c90e59768ff20232020aaf7f114edcff6561` | Keep | Step execution, dependency and failure origin; order/skip assertions are limited. |
| `tests/src/Growth/CascadeOwnershipTest.php` | `83df8c4dce55c93779d6bfdb13c6ace117fd9bfb` | Keep | Owner-specific cascade cleanup and preservation of drifted rows. |
| `tests/src/Cart/Feature/Migration/MigrationBackendAtomicityTest.php` | `a1c7c27f6660a3e78f62e72470080bb369d47316` | Keep | Backend merge revision, metadata and source-consumption races on both doubles. |
| `tests/src/Cashier/Unit/ChipOwnerResolutionTest.php` | `a4b6bba29f767d8751621b4256f8a4aab63f76f6` | Keep | CHIP owner/global lookup and refund guards before provider access. |
| `tests/src/FilamentAffiliates/Unit/AffiliatePayoutsTableTest.php` | `1053f9a6c6a32e1bce520509ab372b1f3c8b6c65` | Keep | Payout gate failure notification, successful completion and state-specific row actions. |
| `tests/src/Communications/DTOsTest.php` | `f90e4d4f52e92d2726d134a50fa288d6dafd3727` | Keep | DTO defaults, overrides, provider timestamp and immutable framework-independent contracts. |
| `tests/src/Cart/Unit/Events/HasCartEventDataTest.php` | `2e3a1a295315cc36dcb8e3a907b2f7e70d5987c9` | Consolidate | Combine metadata event cart getters and initialization; retain trait uniqueness and serialization. |
| `tests/src/FilamentProducts/Integration/CatalogAuthorizationAndCountsTest.php` | `2451dcc5045978f51dfe552995e57a1266709abe` | Keep | Catalog resource authorization, eager counts and canonical schema. |
| `tests/src/Cashier/Unit/ExceptionsTest.php` | `d95df0ddb257ef9398cde948fa771f999ff6c8ee` | Keep | Distinct exception factory and diagnostic contracts. |
| `tests/src/Affiliates/Unit/MultiCurrencyPayoutTest.php` | `f17478978a87e2eb2689f1147a9948f6325f1284` | Consolidate | Combine scheduled currency claims, pending-payout isolation and untouched foreign-currency conversion assertions. |
| `tests/src/Orders/PartialPaymentSettlementTest.php` | `840831db191966b291d4217200b087ace94b7bdc` | Keep | Partial payment, exact settlement, overpayment, replay and nonpayable state rejection. |
| `tests/src/AffiliateNetwork/Unit/Services/SiteVerificationServiceTest.php` | `8b188e12aa0260004c97a229f9573b43dfecc3b7` | Keep | Token rotation, verification strategies, SSRF denial and instructions. |
| `tests/src/Cart/Unit/Services/MigrationServiceTest.php` | `c0655a0a612a6c7a00af6d16d42db486af5df6f1` | Keep | Cart migration and scalar identifier contracts, authenticated/guest isolation. |
| `tests/src/Chip/Unit/Exceptions/ExceptionsTest.php` | `abc84c1a694487429695cb45602b2aab92ec8d1e` | Keep | Distinct CHIP error envelopes, malformed/scalar bodies and validator mapping. |
| `tests/src/Rewards/InstallationTest.php` | `83fe20b830614f5dad61435d8359581f031f9949` | Keep | Installation, schema, fail-closed bindings, command and feature ownership contracts. |
| `tests/src/Signals/Unit/Services/SignalEventConditionQueryServiceTest.php` | `a2f96c1263cd254ef770879caa4db64ec2888cb4` | Keep | SQL and in-memory typed property matching, including fail-closed numeric and boolean behavior. |

| `tests/src/Inventory/Unit/Exports/MovementExportTest.php` | `18c0d27ff7d579980e9bc986417ad485b304f8bb` | Keep | Movement export date range, filters, default filename and nullable locations. |
| `tests/src/Signals/Feature/SignalsTrackerInjectionTest.php` | `0816acba37756847786f716a65d8307e1a2546c9` | Keep | Tracker injection HTML placement, escaping, authorization and duplicate suppression. |
| `tests/src/Products/Events/ProductEventsTest.php` | `ab754ab5339b4f2ec61d71b18efdcd4af734d660` | Keep | Product event payloads and automatic lifecycle dispatch. |
| `tests/src/Affiliates/Unit/AffiliateAttributionDataTest.php` | `bff4a05ed2132eb7407332b7860ae66b479ee152` | Keep | Attribution projection, immutable dates, serialization and nullable expiry. |
| `tests/src/FilamentAffiliateNetwork/Feature/CatalogOperationsTest.php` | `d1cf6f7caf303cd822827353bd8aab9d0f61a967` | Keep | Catalog token encryption, synchronization and UI actions; retain smoke pending keeper comparison. |
| `tests/src/Affiliates/Unit/ConsoleCommandsTest.php` | `9ca0087cfeb6845c4008bfe67b0fa9506d98f5c0` | Keep | CLI date validation, attribution repair and export failure paths. |
| `tests/src/FilamentAffiliates/Unit/PortalIdentityPolicyTest.php` | `f2b7ef5ea859983e3e469c0e2c5d24401b2d9f8f` | Keep | Portal identity claim, foreign writes and URL validation rollback. |
| `tests/src/Affiliates/Feature/AffiliateLifecycleEventTimingTest.php` | `51de555f83c900daaa6cc69a7523da6605fa1dcc` | Keep | Affiliate creation and activation event timing, rollback and owner context. |
| `tests/src/Affiliates/Unit/SettlementSummaryTest.php` | `e81840eba02310209d3e67464367ec4c46430cae` | Keep | Settlement exchange-rate provenance and deterministic ranking ties. |
| `tests/src/Growth/ExperimentOwnerScopingContractTest.php` | `ddc12ae1a7b0e10dcf1b8b04e40bcc5794f2ce24` | Keep | Experiment model ownership assignment, global visibility and immutability. |
| `tests/src/Cart/Feature/Console/ClearAbandonedCartsCommandTest.php` | `7bf1eaf14a299e3334b1db9719e97dd77d2ea866` | Keep | Abandoned cart cleanup scope, dry run, malformed owner tuple and actual removal. |
| `tests/src/Shipping/Feature/Models/ShipmentItemTest.php` | `0ff1c8640fc7d6f6f125ab1b7d53ad244aec8d9e` | Keep | Shipment item defaults, optional attributes, relationships, cascade, totals and polymorphic keys. |
| `tests/src/Checkout/PaymentGatewayResolverTest.php` | `f596ec54be68d8feb4e9008aa56ba702ab244515` | Keep | Gateway registration, resolution priority, availability and error paths. |
| `tests/src/Signals/Feature/LinksIntegrationTest.php` | `0ce4e25167ee96b43849bc5ae75e3e72869d4a70` | Keep | Signals link event projection, replay, property selection and ambiguity. |
| `tests/src/FilamentAffiliateNetwork/Feature/OfferCreativesTest.php` | `f8f77d01a8532f4a29b9e437b05a202a16c24cfd` | Keep | Offer creative provenance, upload, permissions and parent constraints. |
| `tests/src/Inventory/Unit/Listeners/CommitInventoryOnPaymentTest.php` | `9d010d028801c2c64aea7a0af7ef40ea5da78319` | Keep | Inventory commitment context, fallback and missing-context guard. |
| `tests/src/FilamentCashier/Unit/UnifiedInvoiceTest.php` | `bbc1a88554bb62f855a1f89143d0e49eeeb401ca` | Consolidated | Combine currency fixtures with gateway configuration and open invoice metadata; preserve nullable PDF and missing Stripe timestamp. |
| `tests/src/Shipping/Feature/Actions/CalculateShippingRateTest.php` | `c6012a9b8a8bb6317bcd95dddc484171e5c6f3f9` | Keep | Carrier selection, package projection and fallback; retain weak option smoke pending stronger keeper. |
| `tests/src/Jnt/Unit/Listeners/SendShipmentNotificationsTest.php` | `a8fb0c3c05f5b57954a776978ba44b816a6c2d2e` | Consolidated | Remove constructor-only assertion; retain queue, notification gating, email and tracking failure contracts. |
| `tests/src/CashierChip/Feature/SetupPurchaseTest.php` | `10c9a3f64c89ddbcd00181c9319e9719a5a85db7` | Keep | CHIP setup idempotency, customer creation, recurring flags and distinct attempt keys. |
| `tests/src/Vouchers/Unit/Services/VoucherValidatorTest.php` | `8a2fab5a68e1241066d71756eb15d3a8eeb222e1` | Keep | Voucher owner and user resolution, eligibility and actor identity. |
| `tests/src/Membership/Unit/InviteMemberActionTest.php` | `1c7b0d1b549774a7c81fd401751c340433f3ee3d` | Keep | Invitation digest, normalized recipient, event, expiry and replay guards. |
| `tests/src/Inventory/Unit/Health/LowStockCheckTest.php` | `dc76f32b056172ecb216e9e4e6055480c3b13487` | Keep | Low stock available versus reserved quantities, thresholds and inactive locations. |
| `tests/src/Affiliates/Unit/AffiliatePayoutHoldModelTest.php` | `18c3c8a924a3f9968d7b08795307c2cd7bc33d5e` | Keep | Payout hold state, release/replay, dates and foreign affiliate guard. |
| `tests/src/Authz/Unit/AuthzScopeBehaviorTest.php` | `3a7f79d97e69a2646dd700b735ac581624e856ab` | Keep | Scope deletion and assignment revocation behavior. |
| `tests/src/AffiliateNetwork/Feature/TrackNetworkLinkCookieTest.php` | `d6ffd4047e138e1ee20d55c2ab9455a59f507341` | Consolidated | Correct existing-cookie test title to match actual snapshot restoration; preserve signed-cookie tampering checks. |
| `tests/src/Shipping/Unit/Actions/BuildOrderShipmentDataTest.php` | `d98320caee6bef097cfccc184accdb873a518f7a` | Consolidated | Combine order projection with destination and item assertions; retain reference fallback, declared value calculation and COD. |
| `tests/src/Cashier/Unit/NativeHookIsolationTest.php` | `857c53b317754e3e25e7e793bc1909d9a8704f34` | Keep | Native driver hook isolation and cross-provider write denial. |
| `tests/src/Orders/CompositeOrderFromCartTest.php` | `c60db106ae0b5e7fcbafcf4dd507c7edf8390eb8` | Keep | Composite order frozen snapshot, mixed lines, stale price and refund arithmetic. |
| `tests/src/FilamentDocs/Unit/SendEmailActionTest.php` | `5d5785dfc470cde3f06abd658e7abfd2ac810c72` | Keep | Email recipient selection, templates, overrides and failure notifications. |
| `tests/src/Feedback/FeedbackQueuedAnalyticsTest.php` | `e783e680d958ff632a28a166b59e68ad817e21fc` | Keep | Queued analytics owner context, rollback and after-commit behavior. |
| `tests/src/FilamentVouchers/Unit/SupportTest.php` | `d52831d4175110decfa6510d89123b4e100feb78` | Keep | Voucher support money helpers, owner labels, target presets and optional bridge behavior. |
| `tests/src/FilamentDocs/Unit/PaymentsRelationManagerTest.php` | `bcd77f56f012b0cc6be81dd297688534666d5c8b` | Keep | Document payment relation manager overpayment, immutability and tenant writes. |
| `tests/src/Customers/CrossTenantIsolationTest.php` | `5898b92c6c60eae198e742bad6011a34e606838b` | Keep | Customer segment and address ownership boundaries. |
| `tests/src/Cart/Feature/Concurrency/CartLostUpdateTest.php` | `eb6cfc45a9117891d1dc02a52d458033af317825` | Keep | Deterministic cart lost updates, recreation and exactly-once event dispatch. |
| `tests/src/Membership/Unit/AcceptInvitationActionTest.php` | `c3254acbbcfccbb1f0db7d504d21fb0ef4123c5e` | Consolidated | Combine acceptance timestamp, actor, member count, event and replay rejection; keep expiry, identity, rollback and unscoped paths. |
| `tests/src/Signals/Feature/IngestionSourceBoundaryTest.php` | `6b0dc2d97b03573e0bea377f89884e7ee1771430` | Keep | Source namespace, ingestion boundaries and signed replay. |
| `tests/src/CashierChip/Unit/SubscriptionBuilderTest.php` | `e8c6f262a6342c939f9ad03636e1ee9d22408a49` | Keep | Subscription builder fluent API, unknown prices and ownership guard. |
| `tests/src/Communications/DeliveryFencingAndHardeningTest.php` | `a2f9f0f26c75c0a909893f2677174d1d1e04aac9` | Keep | Communication redaction, delivery cancellation and fencing. |
| `tests/src/Signals/Feature/CartVoucherIntegrationTest.php` | `29f35c2b5c771e073882afa1511389440df89c8d` | Keep | Cart and voucher event projection and repeated interactions. |
| `tests/src/Orders/OrderItemTotalsTest.php` | `3024d214195f1f0e7b37de1c01b1bdcfe442288f` | Keep | Order line arithmetic overflow, discounts, invoice and fulfillment marker restoration. |
| `tests/src/Vouchers/Unit/StackingEnumsTest.php` | `e0dbd65d635303571bbf687c9d6bd821beddd644` | Keep | Stacking enumeration labels and rule mapping. |
| `tests/src/Vouchers/Unit/Events/VoucherEventsTest.php` | `856c6c04a4dad71827d3314ee1d42141584039b1` | Consolidated | Consolidate repeated voucher event constructor, interface and getter fixtures; retain actual discount usage and shared-data behavior. |
| `tests/src/Checkout/AdversaryFailureThenPaidDroppedTest.php` | `12685d69fa8071513f632914c75449f653efb191` | Keep | Late paid notification following a failure remains a separate adversarial payment case. |
| `tests/src/Shipping/Feature/Actions/CancelShipmentTest.php` | `04d3ea3d35ba859d6608ba05f72aeea0a8d9a3da` | Keep | Carrier cancellation failure versus unknown outcome and unresolved create. |
| `tests/src/FilamentEvents/Integration/OwnerAwareAsyncActionsTest.php` | `23978ea26ee282059e64f72ad971076bd623f2b2` | Keep | Async import owner restoration, malformed capture and job wiring. |
| `tests/src/Inventory/Unit/Services/WeightedAverageCostServiceTest.php` | `86c98a851d884dd80d9a3b337c6272c581f9dce2` | Consolidated | Combine weighted-average recalculation, lookup and persisted layer update; retain consumption, overflow, valuation and currency isolation. |
| `tests/src/FilamentDocs/Unit/DownloadRouteOwnerScopingTest.php` | `82028162599ed2dc92ed31ae58e13ea05628f3d1` | Keep | Document download and view authorization, global render, missing owner and malformed ID. |
| `tests/src/Shipping/Unit/Drivers/FlatRateShippingDriverTest.php` | `f130555c270fb691f8e6ab6eedccebdc6d7f9072` | Consolidated | Combine driver capability assertions and empty configuration results; retain distinct rates, labels and tracking. |
| `tests/src/Checkout/CompositeCartRevalidatorTest.php` | `cf1d22f3031104ed78b3f0cb30380832db86b66b` | Keep | Composite cart revalidation of contents, price, composition, status and discounts. |
| `tests/src/Shipping/Feature/Models/ShipmentLabelTest.php` | `130241486bd50ce1ac18fce0333e4c5da37c3c71` | Consolidated | Combine shipment label creation and relationship, URL/content and absent decoded content; retain cascade and base64 decoding. |
| `tests/src/FilamentCashierChip/Feature/CoverageBoostTest.php` | `ff8faf3d0d921048888dea940526ce5cfd5a8fb9` | Keep | Plugin registration and resource construction; retain smoke until equivalent keeper coverage established. |
| `tests/src/FilamentCustomers/Feature/RelationManagerScopingTest.php` | `bca1d086657eeda85912f68a724dc3e69946c5a2` | Keep | Customer relation manager picker authorization, bounded queries and eager loading. |
| `tests/src/Checkout/Engine/CheckoutPaymentRaceTest.php` | `1ba197fe4b14b9e0f3eacfda1cdd1dd2be566ebe` | Keep | Actual PostgreSQL checkout payment claim race. |
| `tests/src/Cart/Feature/Metadata/MetadataTest.php` | `e402a86f03289d6adc05afa4f1d8ed37a80f64b8` | Consolidated | Combine metadata presence and fluent return checks with actual storage operations; preserve clearing, types and isolation. |
| `tests/src/Products/VariantIntegrityTest.php` | `ce5a3889c34b1025d0e635adc865dec9e4a3205b` | Keep | Variant ownership, lineage, inventory outage and option query budget. |
| `tests/src/Docs/Feature/DocTrackingControllerSecurityTest.php` | `a0361d22c63753aab9082a85c35cf191584dcf0d` | Keep | Document redirect schemes, relative paths, owner tuple validation and tracking pixel caching. |
| `tests/src/CashierChip/Unit/CouponTest.php` | `7698c7bf41c10f58cbc9fb1ffc3aefe507ffbea1` | Keep | Coupon validity, type, monetary amount and thresholds. |
| `tests/src/Cart/Unit/ContextualBuyablesTest.php` | `aafa1016066978d33e40c5b96be3616e8a3713c1` | Keep | Contextual buyable fingerprints, identity and capacity. |
| `tests/src/Affiliates/Engine/AffiliateIdentityRaceTest.php` | `31d66270be541158cf01d3b333ebccbb0f45883a` | Keep | Real affiliate identity races and PostgreSQL serialization retry. |
| `tests/src/Tax/Unit/Actions/InstallCountryTaxActionTest.php` | `884a60e2d2b3f9e3a3788906160eb7fa3d61ad6a` | Keep | Tax country installation, CLI ownership, default selection and geography query cost. |
| `tests/src/FilamentCashier/Unit/UnifiedSubscriptionTest.php` | `2950da92e668fa3e62b5e37a0bf6b3fbc382dc69` | Consolidated | Combine USD format with gateway metadata and active attention predicate; preserve billing cycles, currencies and loaded provider items. |
| `tests/src/FilamentProducts/Integration/CompositeProductAdminTest.php` | `8fec7d6b4ef6295cbe41f45eae51fcc40d2c3cdd` | Keep | Composite product form and domain create/update, integer payload normalization. |
| `tests/src/FilamentDocs/Unit/WidgetsTest.php` | `5438465837987d25ee3acadf340b2cb6cfc9d9ed` | Keep | Document widget owner boundaries, currency, amounts and chart configuration. |
| `tests/src/Ticketing/PostgresOrderPassSplitTest.php` | `2ba890d3a435ba186319e32a6b3daef6c3e8acf1` | Keep | Real PostgreSQL split pass fulfillment, cancellation and rollback. |
| `tests/src/FilamentAffiliates/Unit/WidgetsCoverageTest.php` | `308506bcbff8fcaf3ef398696ecc225d19376417` | Keep | Affiliate widget month comparisons, adjustments and currencies; source-string assertion retained pending keeper comparison. |
| `tests/src/Affiliates/Unit/AffiliateConversionDataTest.php` | `c0cc3a341e9cea40f5d87a459f766a3d611c0aad` | Keep | Conversion snapshot, model projection, readonly contract and nullable timestamps. |
| `tests/src/AffiliateNetwork/Feature/CrossTenantApplicationEventTest.php` | `88a6730599f7c2f7879ebd2ceee5af61a30e4ce7` | Keep | Cross-tenant offer application, notification and DTO events. |
| `tests/src/Cart/Feature/CheckoutableTest.php` | `10287f9d62f482540d992bc487d2ad6f89677bd2` | Consolidated | Remove redundant zero-adjustment reconciliation already established by exact totals and nonzero tax/discount tests. |
| `tests/src/FilamentCashierChip/Feature/CrossTenantIsolationTest.php` | `04f06e980f8f360aa47a2d6c834deeda6de47f3f` | Keep | Filament CHIP tenant isolation, missing owner and disabled CHIP owner setting. |
| `tests/src/Affiliates/Unit/ProgramDerivedOwnerScopingTest.php` | `783f5721c1f4a9f4b1802ccbb28b1bd79c011aa7` | Keep | Program-derived ownership and global read versus write boundaries. |
| `tests/src/Chip/Unit/Data/ProductDataObjectTest.php` | `ab29e827d09bdde85acfbc00ef0d61a3ba9580c3` | Consolidated | Combine default product payload and request round-trip; preserve exact wire data, null/zero handling, monetary precision and overflow. |
| `tests/src/Ticketing/Feature/PassLifecycleTest.php` | `e77b79f17f5f4fb49da95cec2b223576fcba0466` | Keep | Pass lifecycle, invalid transitions, refunded registration and veto. |
| `tests/src/Inventory/Unit/Actions/TransferInventoryTest.php` | `a80371a92a390f90e67e8f70fe9e0e3cbac8ec5b` | Keep | Inventory transfer accounting, source/destination, ledger, events and reserved stock. |
| `tests/src/Authz/Unit/ScopedPolicyExceptionPropagationTest.php` | `6bd2c1779638d4a01cb6f2198bc583234cadb658` | Keep | Scope errors fail closed versus propagated policy exceptions and context restoration. |
| `tests/src/Orders/OrderEventsTest.php` | `090dd233821ef68328cf1b8f5230fe65ad57611a` | Keep | Order lifecycle event payload and owner tuple. |
| `tests/src/Signals/Feature/RecordingConfigTest.php` | `b30592a2eca01a82613f4c30bf298a0251395d8d` | Keep | Literal event recording configuration and suppression before source reads. |
| `tests/src/FilamentDocs/Unit/BulkPdfJobTest.php` | `30b93a2b31280c5c915179ba9dc38ca958498286` | Keep | PDF job chunking, caps, tenant isolation, UUID deduplication and query budget. |
| `tests/src/Cart/Feature/Engine/CartWriteBudgetTest.php` | `a293e7bc446ccc66b1136ac73d0e0fbfd30800cf` | Keep | PostgreSQL write budget and atomic condition projection. |
| `tests/src/Signals/Unit/RecordingTransactionTest.php` | `125de3537971ee654690609364603d4b24618929` | Keep | Transaction failure classification and propagation. |
| `tests/src/Cart/Feature/Engine/CartEngineRaceTest.php` | `5b1e9f5a14e047b5704fdb6e12a8bd2041aada2c` | Keep | Actual multiprocess PostgreSQL cart insert, same-item increment and concurrent migration race. |
| `tests/src/Growth/RepairQuarantineTest.php` | `dc790529d82d353ebc8b7cde51a11d7b309f5b26` | Keep | Assignment repair quarantine, dry run and cross-owner batches. |
| `tests/src/Authz/Unit/AuthzScopeResolutionFailureTest.php` | `ab7ef8efcec269f6759abc7c1bb10baf413dbd2c` | Keep | Unresolvable scope denial, explicit global authorization, nested context restoration and vetoed creation. |
| `tests/src/FilamentEvents/Integration/EventRegistrationImporterTest.php` | `cf02ba68541db857302ff3e50759917469342e12` | Keep | Registration importer lifecycle, configured model, unmapped columns and actor validation. |
| `tests/src/FilamentAuthz/Unit/AuthzServiceTest.php` | `1bf549475d52d7330390436809425436a27ec474` | Consolidated | Combine scoped container identity with cache reset lifecycle; keep custom key and Octane event cache paths. |
| `tests/src/Affiliates/Unit/MerchantSdkTest.php` | `3034492a78d2bfd0e6c1ec0d61f3f1438f4120a2` | Keep | Merchant referral session and postback request contracts, zero revenue, refund and HTTPS guard. |
| `tests/src/Jnt/Unit/Services/JntStatusMapperTest.php` | `fb169ec2b0a8357e0952abc225fd1fc69b842587` | Keep | J&T scan and descriptive status mappings, fallback priority and unknown codes. |
| `tests/src/Products/AttributeSetModelTest.php` | `3007d963a15a9a2f3157920c75b8f00f8b9209a9` | Keep | Owner-specific and global default attribute sets, cancelled updates and database uniqueness. |
| `tests/src/CashierChip/Unit/PaymentTest.php` | `d5b2f4544a592e8edf2b502a0c2167179f92f922` | Keep | CHIP payment state predicates, wire representation, validation and exact money. |
| `tests/src/Tax/Unit/Services/AddressZoneResolverTest.php` | `4367aff42f621756d9fa656e53bd8c92c2f968f6` | Keep | Tax address resolution cache invalidation, owner isolation, bounded size and priority. |
| `tests/src/Inventory/Unit/Traits/HasInventoryTest.php` | `06c6d351403530de91cf382f2b38b33c0d267f2c` | Consolidated | Combine inventory quantity predicates and history limit with unlimited history; retain relationships and inactive-location checks. |
| `tests/src/FilamentAffiliates/Unit/AffiliatePolicyAlignmentTest.php` | `df102fb2e328851d69d595af72710b061c1cfad9` | Keep | Affiliate resource-specific permission alignment and denied users. |
| `tests/src/Signals/Feature/OwnerIsolationAcrossModelsTest.php` | `dfa805bcef4984a5c95d43f6bd9ab127713ec1fa` | Keep | Owner isolation across twelve telemetry model types. |
| `tests/src/FilamentEvents/Integration/RecordActionPlacementTest.php` | `a8877ac80e5f32e6d830eb2b0fe66b394a2eee6f` | Keep | Record lifecycle action placement and visibility, scoped slug validation. |
| `tests/src/Rewards/Support/PhaseAExtensionsTest.php` | `c29efca676f4fee96ff30d0055d55cbbf9965acb` | Keep | Reward version selection, prefix reader and coupon identity/terms guards. |
| `tests/src/FilamentProducts/Integration/CategoryHierarchyGuardsTest.php` | `bf5e15f7f5c8c0071b0fac32d2aadd82e03d0375` | Keep | Category self/descendant cycle prevention, valid move and bounded owner-scoped ancestry. |
| `tests/src/Affiliates/Unit/CommissionRulePerformanceBonusTest.php` | `c9fd2b227edd20e3fffd07c0a2a69dec57e6822a` | Keep | Performance bonus calculation outputs for four distinct rule types. |
| `tests/src/FilamentAuthz/Unit/CommandsTest.php` | `76ccd6a9dd76568205e070d9b2fc0209a62c655a` | Keep | Authorization command registration, guard-specific serialization and role API integration. |
| `tests/src/Shipping/Unit/Data/ShipmentDataTest.php` | `2378ba972c81e98b10871bbb3d79f1c22fe14938` | Keep | Shipment DTO defaults, optional fields, package versus item weight and COD. |
| `tests/src/Chip/Unit/Services/LocalAnalyticsServiceTest.php` | `522fa68dd2cd6b9f37521531ce1ed9a23655c70b` | Keep | CHIP analytics gross/net refunds, transaction statuses, method breakdown, provider timestamps and failure metrics. |

| `tests/src/Jnt/Unit/Actions/ActionsCoverageTest.php` | `060c04329b3da9ec7346252d046054674dbe83e8` | Consolidated | Remove four constructor-only smoke tests subsumed by executed actions; retain all provider argument variants and verify tracking-number response. |
| `tests/src/Chip/Unit/Events/PayoutEventTest.php` | `cd8ea9e1989fdcaf5b651240810cefb5f901358e` | Consolidated | Consolidate success payload getters and pending status with event construction; retain provider error, null error, card metadata and live/test variants. |
| `tests/src/Inventory/Unit/Events/Concerns/HasInventoryEventDataTest.php` | `ec3863e9f82bc794950a944dd5aeebd3ab36a6e8` | Consolidated | Consolidate inventory identity and event timestamps, verify actual distinct event IDs, retain allocation, null, payload and immutable persistence behavior. |
| `tests/src/Cart/Unit/Events/CartLifecycleEventsTest.php` | `2b30978318af122dc95e208e86a2718ddc9de62d` | Consolidated | Consolidate merge count, source/target identities and conflict flags; retain zero count, alternative strategy, destruction ownership and serialization. |
| `tests/src/Customers/CustomerNoteTest.php` | `dbd5005e4c1daaa5de180fcfec741bd783843281` | Consolidated | Consolidate persisted defaults and customer identity, visibility predicates and pin/unpin lifecycle; preserve authorization, cancellation, validation and scopes. |
| `tests/src/Cart/Unit/Models/CartItemLineItemTest.php` | `495f3080a02ed17ae9662d1200fccc4742ac3e5c` | Consolidated | Consolidate default line item identity, money and absent attributes; retain nonzero discount, tax sources, discount application modes and explicit attributes. |
| `tests/src/Docs/Feature/DocApprovalVersionTest.php` | `94224e93c9d662fffec0db5159151521265e33d0` | Consolidated | Consolidate relationship identities with creation; retain approval decisions, expiry, version ordering, snapshot and cascading deletion. |

| `tests/src/FilamentVouchers/Feature/ResourceOwnerScopingTest.php` | `0d4db121de3ea47433037409d969e001a7d53b8f` | Keep | Exact resource inclusion and exclusion for vouchers, usage and wallets across owner contexts. |
| `tests/src/Orders/RefundCompletionReplayTest.php` | `65d2f89850c3838fe89b179bfe203c42eb707ee4` | Consolidated | Removed duplicate event-count replay case already covered by provider identity and terminal timestamp replay test; retain failure and rollback. |
| `tests/src/Cart/Feature/Console/MarkAbandonedSnapshotsCommandTest.php` | `d8bc4fe89925d71ec7f51908d5da2e69a07d5f62` | Keep | CLI scope, malformed owner tuple handling, thresholds, confirmation and dry run. |
| `tests/src/FilamentEvents/Integration/VenueExtensibilityAndImporterAuthTest.php` | `8cdf0d55806ab4669cbd262c605330b888368dcf` | Keep | Configured model and relation filtering; independent importer and UI authorization. |
| `tests/src/Events/RegistrationBulkInsertTest.php` | `53fd8b8bd26e9d30b0ae8ae9ac909e4f5e1aea29` | Keep | Persisted participant payload, chunk query budgets, answer preload and foreign participant rejection. |
| `tests/src/FilamentAddressing/AddressAreaImporterTest.php` | `ae6b211767f9817e3ff51545acfbefb9dfa12190` | Keep | Import metadata, parent clearing, read-only and persisted identity guards, exports and cycle rejection. |
| `tests/src/Affiliates/Unit/NotificationsTest.php` | `385b5ba3cbdcd583499da3b831cd7bad46a897a9` | Keep | Join and conversion notifications, replay, forged event rejection, disable, route and currency. |
| `tests/src/Growth/MetricsAnalyticsConsistencyTest.php` | `d51999ef56d45731e6d65c87a1288c5794e25744` | Keep | Historical status handling, empty query budget, projection and context indexing. |
| `tests/src/Communications/OwnerIsolationTest.php` | `7ac690188b9f4b4366e2846f75815966e15bb70c` | Keep | Exact communication and batch scopes, foreign writes and provider event rejection. |
| `tests/src/Cashier/Unit/ChipPurchaseOperationsTest.php` | `5eebc05f19d5289370e2b791c87115e04c91093b` | Keep | Provider mutation authorization, monetary arguments and rate-limit contracts. |
| `tests/src/FilamentAffiliates/Unit/AffiliateLinkPageTest.php` | `3309981f350eafd56359f3a8cba115838dece295` | Keep | Permission and route wiring, owned form mapping, foreign and malformed input rejection. |
| `tests/src/Orders/OrderTransitionsTest.php` | `495d85a5b1a10c0b3abdfe944278a447d2778e9b` | Keep | Independent payment, shipping, delivery, cancellation and partial/full refund transitions. |
| `tests/src/Authz/Unit/TeamResolverScopeSwitchingTest.php` | `d8367a61f9996517ba887165723cb86a4dc41747` | Keep | Default and custom resolver, invalid scope, nested restoration and immutability. |
| `tests/src/CashierChip/Feature/CrossTenantIsolationTest.php` | `b131c78269b44a4266466645f22e5282991d84e1` | Keep | Cross-tenant lookup and mutation, absent owner, alias and configuration behavior. |
| `tests/src/Shipping/Feature/Actions/UpdateShipmentStatusTest.php` | `2368def646a2b7505afae32ae326895126753935` | Keep | Tracking event variants, stale transition and rollback. |
| `tests/src/FilamentGrowth/Feature/ExperimentResourceTableActionsTest.php` | `a4d9a5eb868be24e90dedf7fe5dfef309116a1c4` | Keep | Real table action transitions and stale request rejection for terminal states. |
| `tests/src/Signals/Feature/IngestionPrivacyTest.php` | `105d6fc6d6bd646116ed56160e316d63fbe6ba1e` | Keep | PII handling, auth linkage, malformed data, blocked cookies, replay, write keys and size bounds. |
| `tests/src/Docs/MoneyMinorUnitsTest.php` | `6d551bbef83b272f362ba1e4a336876b3108428d` | Keep | Integer amounts, range and currency checks, idempotency and distinct document boundaries. |
| `tests/src/Shipping/Feature/Actions/ShipShipmentTest.php` | `e86f1c5797fada081651ca5cadc83b6c05887f4f` | Keep | Success and carrier lock contract, ambiguity and timeout; sequential lock probe is not proof of actual concurrency. |
| `tests/src/Vouchers/Unit/VoucherServiceProviderTest.php` | `55f36f0335afac7042b00a9d26614873a357f0a8` | Keep | Distinct container registration and owner resolver configurations, optional integration listener. |
| `tests/src/Authz/Feature/PermissionMigrationTest.php` | `c60ed3b9ced416558e289e0d052cec994ace5614` | Keep | Actual migration, absent cache table, nested rollback and stale or broken cache. |
| `tests/src/Inventory/Unit/Models/InventoryStandardCostTest.php` | `a74bf5b65f9afb7da0d8baf7d0d844af3a23bf6c` | Keep | Persisted cost identity and casts, active/future/expired scopes and expiry mutation. |
| `tests/src/Tax/Unit/Actions/ScheduleCountryTaxRateActionTest.php` | `46b32ac900eb3b9ada6128c8cdddfabe645f2786` | Keep | Exact effective boundary, CLI confirmation, owner scope and transaction rollback. |
| `tests/src/Vouchers/Unit/ProductMatchersTest.php` | `8022a866d20368cab3e126bb7a430141c6a801d1` | Keep | Distinct SKU, category and price matcher modes, bounds and serialization. |
| `tests/src/FilamentProducts/Integration/ProductStatsAggregatorTest.php` | `e8e75c014ff352b3a86f7a2d9a810a49f10edb58` | Keep | Empty results, date window, owner partition, query budget and type distribution. |
| `tests/src/Affiliates/Feature/ScheduledPayoutAllocationTest.php` | `1a649fa908024cd6f58ba67df850e963311de43b` | Keep | Currency, payable prefix, bounded hydration/paging and paused or deactivated affiliates. |
| `tests/src/Inventory/Unit/Services/AlertDispatchServiceTest.php` | `1bb4b821472c1936beff10d61834220ce9a19148` | Keep | Registration, missing notification, dispatch conditions and notification behavior. |
| `tests/src/FilamentCart/Feature/Listeners/SendCartAbandonedNotificationTest.php` | `ff80c807dc424150751c5ed98d292bc926585b56` | Keep | Owner resolution, deleted owner, snapshot identity and global context. |
| `tests/src/Affiliates/Unit/TopPerformerBonusRuleTest.php` | `b4a6c14975be40fe29ec17f0a2a5843ad149bf57` | Keep | Scoped rankings, include-global overrides and fail-closed behavior. |
| `tests/src/Checkout/CalculateTaxStepTest.php` | `af607972a75f07c1830ba79c8f1cdec9a8ad7851` | Keep | Exact amount, exemption, row identity, mismatched totals and included taxes. |
| `tests/src/Signals/Unit/Services/RetentionReportServiceTest.php` | `86b0b5d2bcfa703710693e474340f2d8592320cf` | Keep | Cohort date windows, owner filtering and report configuration. |
| `tests/src/Shipping/Unit/Drivers/ManualShippingDriverTest.php` | `38622cafef10c68dd52e256b14c45a4309dfeda2` | Keep | Carrier capabilities, weight and threshold pricing, validation and fulfillment methods. |
| `tests/src/Authz/Unit/GlobalRoleFreshnessTest.php` | `7a6240789af71e243528bb57c358d447acec0ba6` | Keep | Fresh and stale instances, grant/revoke/sync and independent scope transitions. |
| `tests/src/Cart/Feature/Conditions/ItemsScopeResolverTest.php` | `3a9cdb5cb9924c66c4cafbc14fb0edc3f7456346` | Keep | Eager/lazy resolution, monetary caps, groups, dynamic rules and snapshots. |
| `tests/src/Orders/OrderDocsIntegrationTest.php` | `4002a2dde39ac709fc3cf912387eea7102b07f08` | Keep | Real invoice and partial settlement, disabled integration and foreign/deleted events. |
| `tests/src/Cart/Feature/Conditions/ShippingConditionsTest.php` | `28a1b735d709ffb4b0244b243c3a4d1dce125038` | Keep | Shipping lifecycle, numeric and percentage forms, free shipping and pipeline variants. |
| `tests/src/Customers/AddressModelTest.php` | `7b68baf732fedbfdeb2fd0c445c8a6263c53cdb7` | Keep | Typed primary pivots, independent address types, persisted validation, resolver and merge/delete contracts. |
| `tests/src/FilamentDocs/Unit/PagesLogicTest.php` | `462b25efaaadf9e4401eb832438c19433e1e5460` | Keep | Aging buckets, owner-filtered reports, approval counts and currency/partial payment boundaries. |
| `tests/src/Inventory/Unit/Services/FulfillmentLocationServiceTest.php` | `4893cc04c60cb56b028ca24c836ef3e947bf3517` | Keep | Aggregated component demand, active location filters, shortage and tenant stock exclusion. |
| `tests/src/Events/Regression/SearchInventoryAndCartRegressionTest.php` | `7e5de73f8d33bf68dbe12cdcaaf6b398b12d4e86` | Keep | Search identity, stale facets, query budgets, request-cache invalidation, pass and inventory replay and protected cart fields. |
| `tests/src/Events/Regression/PassIssuanceAndExpansionTest.php` | `5dcec755ffa97562df99d0ccc83734e9301e5f87` | Keep | Aggregate quantities, terminal statuses, bundle replay, contact answers and agent lifecycle. |
| `tests/src/FilamentAffiliateNetwork/Feature/OfferLegsSurfaceTest.php` | `f805f038b033f68b0481e93db5b1c6a077606ee8` | Keep | Relation surfaces, authorized root reversal, token encryption, blank update and rotation. |
| `tests/src/Events/FormExtensionAttributesTest.php` | `3fdb2c217250e6a9108e47593b2ffa08131d1a03` | Keep | Extensible models, protected lifecycle and owner fields, missing venue and metadata merge. |
| `tests/src/FilamentEvents/Integration/EventPublicPreviewOwnerContextTest.php` | `98ed164905d11b98c67dec174f2c92398a95151d` | Keep | Route and hydration security, owner switching, malformed IDs and permission revocation. |
| `tests/src/FilamentCashier/Unit/GatewayBackedListDelegationTest.php` | `206c17e8d183643899d22289bdd8ceb417f439c1` | Keep | CHIP-only list setup differs from multi-gateway filtering test; invoice gateway delegation separate. |
| `tests/src/Vouchers/Integration/VoucherAppliedCountTest.php` | `33ad3ea94b9c014b6a0a99fa384dc1a6a78a5f7d` | Consolidated | Removed single increment fixture subsumed by multi-application test; retain event, tracking switch and statistics. |
| `tests/src/FilamentAffiliates/Unit/SchemasAndTablesTest.php` | `dce9ed192811d5cf09d638bdc20c96780c22f373` | Keep | UI reference, authorization, state and styling contracts; source assertions not removed without behavioral replacements. |
| `tests/src/Events/DefaultEventCheckoutIntentResolverTest.php` | `d888c6924b07fa757a9e784ebe88166fd03286ae` | Keep | Occurrence and session paths have distinct participant identity and checkout metadata. |
| `tests/src/AffiliateNetwork/Unit/Models/AffiliateOfferLinkModelTest.php` | `c5d2f73c74cd2e3e9d791f6fc007ce4d395b30b0` | Keep | Persisted backing link, tracking, expiration, identity boundary and counters. |
| `tests/src/Affiliates/Unit/AffiliateDailyStatModelTest.php` | `75066f2b24b655f89b1b821378be5648a37e3281` | Keep | Persisted statistics, identity API and numeric/date/breakdown casts. |
| `tests/src/Rewards/Core/RewardTimelineApplicabilityTest.php` | `3f2aad24a7aa68fc5ff4059032ebed39e17f0be7` | Keep | Advance consent, preclaim lookback, exact version boundaries and invalid retroactive publication. |
| `tests/src/Chip/Unit/Webhooks/MoreWebhooksTest.php` | `76e6d8120fbbc6dd101a387fb5d09aad9a471e88` | Keep | Dispatcher event variants, handler resolution, retry delays and explicit owner replay. |
| `tests/src/AffiliateNetwork/Unit/Models/AffiliateOfferApplicationModelTest.php` | `2bca206f2291b0a22fb1f6826020abf31b22cbda` | Keep | Application lifecycle, identity contract, metadata and global owner read/write guards. |
| `tests/src/Vouchers/Unit/Models/VoucherUsageModelTest.php` | `6a09303ba07c8e3eb23437363a5874c912d02cf2` | Keep | Mass assignment whitelist, nullable fields, channel semantics and morph alias safeguards. |
| `tests/src/Shipping/Unit/Strategies/RateSelectionStrategiesTest.php` | `e418c321bed63946b02becd7d56983ed1da49df3` | Keep | Different selection algorithms, empty cases, preference fallback and equal-priority tie. |
| `tests/src/Ticketing/Feature/OrderTerminalPassRevocationTest.php` | `bb5a7a6272cdffea5ff5623699090d08965d0a72` | Keep | Cancellation replay, fraud, partial versus full refund, used timestamps and owner isolation. |
| `tests/src/Inventory/Unit/Exports/ExportServiceTest.php` | `a474c624936323be90494f0c7c9202355940d234` | Keep | CSV, file, array and stream APIs, empty data, formula safety, no overwrite and multibyte output. |
| `tests/src/FilamentCashier/Unit/ListSubscriptionsPageTest.php` | `00acac6e3979c6170c2949c95fbe571a2778d097` | Keep | Multi-gateway subscription tabs, status filtering and composite record keys. |
| `tests/src/CashierChip/Feature/WebhookTest.php` | `0b555b7e5abf170d274bc292cbed8f25ac429db0` | Keep | Payment success/failure, secret redaction, recurring token, state transitions and tenant billable resolution. |
| `tests/src/Communications/QueuedDispatchTest.php` | `c4cbe6797f5e3694f894fe482c83311e4e83a75e` | Keep | Queue payload and after-commit, dispatch replay, delivery sequencing; retain ordering intent. |
| `tests/src/Affiliates/Unit/AttributionWinnerProtocolTest.php` | `51fb882dc74e05bf415a263a360982f800a22378` | Keep | Newer touch, ties, repeat clicks, abstention and absent marker/timestamp. |
| `tests/src/Affiliates/Unit/TaxCurrencyTest.php` | `33a830af79c56f67065addfc235b6efa2ea9bb9f` | Keep | Threshold currency, excluded payouts, exact boundary, rendering, idempotency and file rollback. |
| `tests/src/Affiliates/Unit/AffiliatePayoutMethodTest.php` | `882dd6d9836f305f8c1507fe65f6a3d09608dcdc` | Keep | Verification, default uniqueness, cross-affiliate rejection, masking, manual type and unresolved operation protection. |
| `tests/src/Orders/OrderCreationValidationTest.php` | `6d33ed09cd397324e8c14d15789fae39ed51c319` | Keep | Validation before persistence, monetary range, lock timeout, intake replay and owner boundaries. |
| `tests/src/Orders/FulfillmentHandlerTest.php` | `cc1845a65311dff0146cecd348440fcb278071f0` | Keep | Carrier discovery, fallback, canonical address mapping, rejection and missing address. |
| `tests/src/Affiliates/Unit/AffiliatePayoutModelTest.php` | `50ffaf4493985b77351a6ec6ea5925064fb8732f` | Consolidated | Duplicate payee accessor is covered by polymorphic relationship; default external reference moved into creation case. |
| `tests/src/Cart/Feature/Conditions/ConditionOwnerScopingTest.php` | `71d3d0e44f11acedd6bffb9aff9792852e386d23` | Keep | Global context, corrupt partial scope, include-global override, name uniqueness and guarded writes. |
| `tests/src/AffiliateNetwork/Feature/OwnerContextWriteHardeningTest.php` | `86a0460746b71fb199a14ad5cf349ab376e083d4` | Keep | Independent ledger transitions and prepaid mutation under correct owner; deleted creator rejection. |
| `tests/src/Feedback/FeedbackAnalyticsTest.php` | `0a2920c8a9361cac6b12b2c96a8b2884aadc1cc7` | Keep | NPS/CSAT, owner cache, cross-owner answers, reviewed response totals and privacy projection. |
| `tests/src/Rewards/Core/RewardCoreRaceTest.php` | `38fe2637bc4ff41a46da3db011e07a4f86184312` | Keep | Actual isolated PostgreSQL worker races for publish, enroll and acceptance sequence. |
| `tests/src/Products/GenericCompositePackageTest.php` | `0b7bdfd3ce137ec59f16c6a4cc83796c51cf5465` | Keep | Nonshipping and mixed packages, snapshot fingerprint, capacity, draft changes, variant and contextual availability. |
| `tests/src/Engagement/EngagementAuditRegressionTest.php` | `e62f4ae24f3b52a24150b978cf3b91527fd4c83a` | Keep | Unsaved identities, event-owner partition, muted follow, subscriptions and cancelled persistence side effects. |
| `tests/src/Chip/Feature/WebhookSignatureBrandBindingTest.php` | `394ca48c42a81c5c48b88137fc7bec70ae853c2c` | Keep | Brand-bound RSA signature, unknown brand, single verification, cache scope and proof binding. |
| `tests/src/Orders/OwnerScopingTest.php` | `9a89081014652c57d2c89d28103c60d81171f254` | Keep | Corrupt partial owner rows, explicit global context, conflicting owner and auto-assignment. |
| `tests/src/FilamentDocs/Unit/PermissionsTest.php` | `a86fbbf53994cbd480876f68c17e159782da1109` | Keep | Resource/action permission isolation, denied legacy purchase grants, assigned approvals and custom actions. |
| `tests/src/Affiliates/Feature/GlobalAffiliateAccountingTest.php` | `7fa8eb528a00362dabc7827e7d8230867dc5513d` | Keep | Global balance, upline allocation, rule visibility, conversion, manual payout and scheduled claim. |
| `tests/src/Signals/Unit/Services/PageViewReportServiceTest.php` | `d584055d8de397366c56dc812d41d18f65a63dbd` | Keep | Owner-scoped aggregations, date bounds, anonymous/root normalization and aggregate query budget. |
| `tests/src/Membership/Unit/ApplyForMembershipActionTest.php` | `dc612e36727dc2fe95ef211559054e87715807f2` | Consolidated | Merge metadata, subject identity and submission event assertions into pending creation case; preserve distinct repeat and rollback cases. |
| `tests/src/Signals/Feature/AlertEvaluationTest.php` | `f8309b639f23a2c4806d11df1cef1770d4f6409b` | Keep | Filtered sum/rate, operators, detached currency, deleted property and cascade. |
| `tests/src/Events/Regression/EventOwnerWriteGuardTest.php` | `4e3b333c44d5bafea1e1b5f80835a46000204a48` | Keep | Cross-owner parent writes, dirty parent state, scope reads and original submission guards. |
| `tests/src/Affiliates/Feature/ConversionApprovalReleasesHoldingTest.php` | `a218ec9e918f9d59fe116b7b9cf62886a5425ebc` | Consolidated | Verify first approval and repeat idempotency on one fixture; retain distinct off-record, neighboring hold and adjustment cases. |
| `tests/src/Cart/Unit/Traits/ManagesConditionsTest.php` | `a8405ea99a8010115969e3fab0f05b439d310b66` | Keep | Removal and missing cases, shipping method and numeric/operator variants, traversable and array inputs. |
| `tests/src/Addressing/Geography/UruguayGeographyProviderTest.php` | `4a048e9d46872b77d65d86013d7fdc1e8ad481f6` | Keep | Verified administrative hierarchy and postcode primary/multileg data regression. |
| `tests/src/Events/IssueEventPassesStepTest.php` | `cb079de5e3c3e2046cc2fd74e7c2153da06d4cfe` | Keep | Delivery, compensation and separate duplicate-ticket order items. |
| `tests/src/Orders/OwnerScopingChildReadsTest.php` | `a7e0a78e513f15e3f2b366bed511e93cb41d16a1` | Keep | Item, payment and note owner filtering with and without global inclusion. |
| `tests/src/Events/EventOccurrenceActionsTest.php` | `98adbe20a8d623a3d42ea710ddacbf81773ef411` | Keep | Batch create, normalization, update, validation, transaction events and atomic change log. |
| `tests/src/Cart/Unit/Conditions/ConditionFilterTest.php` | `2abfdda3da58642ccac30c8087e149c17b5fc4c0` | Keep | Input validation, array and JSON roundtrip, DSL operators and escaping. |
| `tests/src/AffiliateNetwork/Feature/MarketplacePowerFeaturesTest.php` | `36630634969539aa88263024a285b59a6d54fe8b` | Keep | Invitation authorization/revocation, deal rate restoration, coupons and unique site codes. |
| `tests/src/Chip/Unit/Gateways/ChipGatewayExtendedTest.php` | `776791ee0339fa321fe7c9149435ba30472d9671` | Keep | Provider gateway methods, full and partial amount arguments, failures and filter delegation. |
| `tests/src/Growth/OwnerBatchOwnerKeyTest.php` | `61e0428a7982d6488c6028c753ec259f6dc9aaf2` | Consolidated | Single archive success subsumed by eligible-only idempotent archive case; retain dry run, lookback, owner repair and quarantine. |
| `tests/src/Cart/Feature/Events/CartEventsTest.php` | `bc4ff11e7a4c356a9f64355561f34e852490f540` | Keep | Event dispatch, payload, monetary impact and lost savings; disabled-events assertion should be hardened against its own dispatcher. |
| `tests/src/Vouchers/Unit/VoucherAssigneeTest.php` | `8d1a9738cf653e32a775792795bcee5626dae950` | Keep | Assignee and malformed marker validation, usage, expiry and idempotency/redeemer guards. |
| `tests/src/Jnt/Unit/Cart/JntShippingConditionProviderTest.php` | `3214be3b9c0053ea24f5802868d666df8a5d71f0` | Keep | No address/weight, quote cache invalidation, destination and rate changes, malformed metadata. |

| `tests/src/FilamentCashier/Unit/WidgetCalculationTest.php` | `971c9bdc68010f286a338cdf2f2effc3268f791a` | Keep | Currency-specific totals, zero-decimal values, active summary, single-scan and bounded hydration contracts. |
| `tests/src/Inventory/Unit/InventoryOwnerScopeTest.php` | `603187854eb5be62063ead10d45b7fedc06de7fd` | Keep | Inventory owner relations, explicit global context, cross-owner write restrictions and scoped queries. |
| `tests/src/Docs/Feature/DocumentLifecycleTest.php` | `65c2d140340e07cc0299e76c8ec139a88d3cc274` | Consolidated | Approval-only deletion repeats the combined history, versions, emails, approvals and share-link cascade; retain paid and PDF rollback guards. |
| `tests/src/Signals/Feature/Engine/SignalsEngineIdentityRaceTest.php` | `f7c1adb31ead31d2fedfc4ddb7c9f7eed23c2529` | Keep | Actual concurrent identity collisions, winner consistency and transaction boundaries. |
| `tests/src/Signals/Feature/IngestionTransactionBoundaryTest.php` | `3942af4833459b64ac1133e21656df4cba83fdfb` | Keep | Ingestion replay, rollback, nested transactions and after-commit dispatch. |
| `tests/src/Cart/Feature/Core/CartAutoDestroyTest.php` | `32074c461bf3d757a99447e803c71f9740b6ce0e` | Consolidated | Merge last-item destruction, storage absence and event assertions; three-instance isolation subsumes two-instance case; retain quantity modes and storage policies. |
| `tests/src/Vouchers/Unit/Events/HasVoucherEventDataTest.php` | `044f971942c6dfd01eff90b9f014e518a7de6d12` | Keep | Voucher event identity, exact amounts and clone/persistence behavior. |
| `tests/src/Events/PromoteInterestedToConfirmedActionTest.php` | `5e6736384c7840d73f0b81f7ff20215e2d6b8193` | Consolidated | Add pass issuance assertion to the identical successful promotion fixture; retain capacity, group and session overrides. |
| `tests/src/FilamentProducts/Integration/NavigationBadgeCacheTest.php` | `6b4eb52eb14bd01f7c6d2d0e9e4623648b15cbbb` | Keep | Navigation badge owner-aware caching, invalidation and query budget. |
| `tests/src/Cashier/Unit/GatewaysTest.php` | `d62a3880e1541b5fab95b1cc18d7b746dbf541f1` | Keep | Gateway delegation, provider-specific configuration, contract and idempotency behavior. |
| `tests/src/Jnt/Unit/Services/FieldNameConverterTest.php` | `9b07abf7e7c5911c2de7b450f42f1584cf946fdc` | Keep | Carrier request/response field mapping, amount conversion and precedence. |
| `tests/src/Affiliates/Integration/PerformanceBonusConcurrencyTest.php` | `5cba5a3ac4b657f9f28b55dd55c6a1fe281d769d` | Keep | Retain bonus replay, balance and owner ranking assertions; sequential replay is not proof of concurrency. |
| `tests/src/FilamentCashier/Unit/ListInvoicesPageTest.php` | `a0c7bf4a72e4d7996dcf57a415bbbeb87cbeec65` | Keep | Invoice listing filters, billing states and query/display boundaries. |
| `tests/src/Affiliates/Feature/AffiliateIdentityClaimTest.php` | `27ca3f92d2c24b7c4335c32cf5e804bfeb56f440` | Keep | Affiliate identity claim and authorization, credential and ownership checks. |
| `tests/src/Signals/Feature/RecursivePrivacyFilterTest.php` | `9457df604f693e7d6a9eba1e7323e12b83d94154` | Keep | Recursive privacy filtering and depth/shape boundaries. |
| `tests/src/Affiliates/Unit/AffiliateTaxDocumentModelTest.php` | `387a8579240dbc6b7f17775a3bdbb653eace2683` | Keep | Tax document persistence, recipient/directory identity, timestamps and status variants. |
| `tests/src/Vouchers/Unit/Data/VoucherValidationResultTest.php` | `c3c4dc4d94159ac6815caa70bf9213cec9b23e20` | Keep | Validation DTO constructors, failure details and public result accessors. |
| `tests/src/Tax/Unit/Models/TaxZoneDeletionTest.php` | `a3f0644361e118066d1685ffbbb7344e68de7862` | Keep | Tax zone deletion, dependent data and owner partition guards. |
| `tests/src/Communications/AutoCaptureTest.php` | `fb7e0eb30c11934401fcd3e068b08d67b240fe32` | Keep | Communication auto-capture across channels, allowlists and record handling. |
| `tests/src/Customers/HasCustomerProfileTest.php` | `62f499dd9c7ff08c881f45f0e4a7eab4548d1ad9` | Keep | Customer profile relationships, address identity, absence and marketing flags. |
| `tests/src/Events/EventSessionTicketingActionsTest.php` | `65099a5db2dd2c3ae9167f470ab7c36635fa0896` | Keep | Event session ticketing lifecycle, capacity and checkout interactions. |
| `tests/src/Events/RegistrationServiceTest.php` | `840519e594ea4526ba90b4b3c1e2cf4901e9b5a5` | Keep | Registration lifecycle, transition restrictions, refund replay and timestamp preservation. |
| `tests/src/Cashier/Unit/CashierFrozenCustomerTransportTest.php` | `c7bcd7a2df1f375200cf098877a2ceb79f15e54a` | Keep | Cashier frozen customer transport and provider identity contract. |
| `tests/src/AffiliateNetwork/Unit/Models/AffiliateOfferModelTest.php` | `f1392689d9f38dee10bce481ddfd18ad434bd84f` | Keep | Offer status, relationships, persistence and cascade behavior. |
| `tests/src/Cashier/Unit/StripeIdempotencyTransportTest.php` | `865767592aac769d8128227fa2b269237b056748` | Keep | Stripe idempotency and transport request/header contracts. |
| `tests/src/Inventory/Unit/Models/InventorySerialHistoryTest.php` | `383611d8d5876508f3b395e456776d0a92c1fdb4` | Keep | Serial history movement, location, sold morph and scope behavior. |
| `tests/src/Affiliates/Unit/AffiliatePayoutEventModelTest.php` | `7438dfdeaec01982a81dcb6b29f09c9abcd28a19` | Consolidated | Merge payout relationship into creation, remove repeated processing-status and metadata-array checks; retain transition history and notes. |
| `tests/src/Vouchers/Unit/Compound/Matchers/AbstractProductMatcherTest.php` | `39aa7428570c840b62e103c1aa771d5ecb13381a` | Keep | Product matcher normalization, filter and invalid operand contracts. |
| `tests/src/Affiliates/Unit/PublicHandleTest.php` | `ad453dc82968e9931936b3f3610d10c0345c91de` | Keep | Public affiliate handle and tracking-link identity and lookup boundaries. |
| `tests/src/Affiliates/Unit/MerchantNetworkPostbackExtensionsTest.php` | `6c21153b5139ec1169c91d15b277ea926aff78c2` | Keep | Merchant network postback payload extensions, queue and failure handling. |
| `tests/src/Cart/Unit/Events/AllEventsTest.php` | `a0283c278702afb7932ef93a7b0b9fe1744803e8` | Keep | Event DTO payloads and serialized fields for distinct event classes. |
| `tests/src/Growth/AssignmentOwnerScopingContractTest.php` | `4873d4814a0319072b20da5872c9dd0980e44176` | Keep | Assignment ownership, global scope and mutation restrictions. |
| `tests/src/Cart/Feature/Conditions/ConditionsTest.php` | `75f593041e1a04d67a1b2b72aab42c0420d87dc1` | Keep | Condition calculation, ordering, application and boundary behavior. |
| `tests/src/Signals/Unit/Services/ContentPerformanceReportServiceTest.php` | `fd5fef64007b9bbe44bc0c1e619544970a05ac1e` | Keep | Content performance aggregation, saved dimensions and owner-specific queries. |
| `tests/src/Chip/Feature/ChipWebhookOwnerResolutionTest.php` | `5f5ce5b4886bbbb271fca105f261015c772998f9` | Keep | CHIP webhook owner resolution, explicit mappings and rejection of inaccessible identities. |
| `tests/src/Addressing/Actions/ReseedingPerformanceContractTest.php` | `f4e49190514ea5af64bd79b42ed1fe5f41484e01` | Keep | Geography reseeding query budget and persistence behavior. |
| `tests/src/Affiliates/Unit/AffiliateFraudSignalTest.php` | `6caa0769d59df5a95c0be7d850864bbb75b36b0f` | Keep | Fraud signal evidence, state and review behavior. |
| `tests/src/Tax/Unit/Models/TaxRateTest.php` | `166f59393e91ef919d1369b70c29a57277d6ae72` | Keep | Tax rate persistence, calculation, formatting and applicability boundaries. |
| `tests/src/AffiliateNetwork/Feature/AffiliateProfileRequiredTest.php` | `08f954ea87d94c8e902a1269d8a96e2ef587d3a3` | Keep | Affiliate profile requirement and application authorization behavior. |
| `tests/src/FilamentVouchers/Integration/RecordWidgetsOwnerContextTest.php` | `3a2377c2b4cc30b5f88d5985928bb6ba4fd63cb4` | Keep | Record widget owner-context authorization and resource visibility. |
| `tests/src/Affiliates/Unit/ThresholdDenominationsTest.php` | `aa2bb101f5b60b885d99260a9d3111cfcdf8ae4f` | Keep | Threshold denomination and exact monetary calculations. |
| `tests/src/Checkout/PromotionsAdapterTest.php` | `fd6405f93cdcbac83dda32e1087a8de22a74f6a6` | Keep | Promotion adapter targeting, discount stacking and integration outcomes. |
| `tests/src/Addressing/Actions/SyncAddressAreaAssignmentsAuthoritativeTest.php` | `bcd29692d328ddc6e2816ceff2c4b1460a628606` | Keep | Authoritative address-area assignment sync, stale models and source identity. |
| `tests/src/Rewards/Core/RewardTemporalIntegrityTest.php` | `f647e86b136933e8f6d4cf4abd5f88620aabb595` | Keep | Reward temporal integrity, effective version boundaries and invalid changes. |
| `tests/src/FilamentAffiliates/Unit/AffiliateConversionsTableActionsTest.php` | `c2ab36fa316c13e13e039fdc651dc536cd110d5c` | Keep | Conversion table state transitions, permissions and financial action outcomes. |
| `tests/src/Ticketing/Feature/IssuanceSecurityTest.php` | `8214a37d2bb8fdc375aeca37336d638c375d494c` | Keep | Ticket issuance identity, holder authorization and capacity/security constraints. |
| `tests/src/Affiliates/Feature/ConversionApprovalHoldingShortfallTest.php` | `7dfe9c5ea3a0e74f56e69238672369819a83bbaa` | Keep | Commission approval holding shortfall and accounting safeguards. |
| `tests/src/Events/Regression/OrdersDriverAsyncRefundTest.php` | `fef58eee629b51481d3eac9bdea080567dad20f8` | Keep | Async refund driver dispatch, settlement and failure/retry behavior. |
| `tests/src/CashierChip/Feature/BillableTest.php` | `8a43a872d5718ae9e4d4aa8ef683ba5ed2f97b35` | Consolidated | Merge CHIP ID and subscription lookup/price assertions into the corresponding identical fixtures; retain payment method and distinct subscription scopes. |
| `tests/src/Events/RegisterForFreeActionTest.php` | `1e4f03eb045a0809bfd7d035106f25a35c6d998e` | Keep | Free registration paths, pass issuance, idempotency and participant handling. |
| `tests/src/Rewards/Core/RewardEnrollmentCoreTest.php` | `00603278d3051f5976339ef0189419a7b2cde5b2` | Keep | Reward enrollment lifecycle, acceptance, eligibility and temporal boundaries. |
| `tests/src/FilamentProducts/Integration/ProductDuplicationTest.php` | `17ad6fd65f0eba74520521508107ff48e2bb521d` | Keep | Product duplication, relations and independent duplication options. |
| `tests/src/FilamentCart/Feature/OwnerScopingTest.php` | `b25c9953a4792b97153b9dc469999f1a65b867ec` | Consolidated | Merge identical provider boot configuration checks, including absence of adapter config; retain separate visibility/security cases. |
| `tests/src/Tax/Unit/Services/LayeredTaxCalculationTest.php` | `1dbfb12ef5ab326926a09ff3d7f1f2400228347b` | Keep | Layered jurisdiction selection, inclusive prices, exemptions, effective timestamps and owner constraints. |
| `tests/src/FilamentCustomers/Feature/MergeCustomersPageTest.php` | `4a845641b5261a7758f74aef7c5c9367697dce68` | Keep | Customer merge permission, wildcard literal matching and bounded search queries. |
| `tests/src/Jnt/Unit/Enums/CancellationReasonTest.php` | `c94b15d3c74000b0244f6cedea8c46cbb7f87dc8` | Consolidated | Remove five real-world restatements of cancellation enum predicates, moving unique system-error contact assertion into its keeper. |
| `tests/src/Jnt/Unit/Enums/ErrorCodeTest.php` | `0f544e12ce5df56aba81101017c55790f2002c67` | Consolidated | Remove duplicate data-not-found and success scenarios; retain distinct provider error classifications and missing description coverage. |
| `tests/src/Membership/Unit/MembershipInvitationTest.php` | `4e5a0841d4517aa1a3a9e3836bd7e5ee27f384f8` | Keep | Invitation token hashing, unique tokens, expiry deadline, state validity and veto rollback. |
| `tests/src/Addressing/Actions/MatchGapToAreaActionTest.php` | `2524037193b80640861d4b786aea80ae94841c1f` | Keep | Resolution gap curation and alias identity, hierarchy, role and country rejection. |
| `tests/src/FilamentCashier/Unit/PortalAndGatewayHardeningTest.php` | `2057e3977ec8c551c9940a8f351bb03a77b8b951` | Keep | Portal query limit, gateway cache/forced probes, redacted errors and user authorization. |
| `tests/src/FilamentDocs/Unit/OnlineDocumentRoutesTest.php` | `124279ec89f33446b7befe9884b7c80b34868487` | Keep | Online-document routing and share-token revocation, secure headers, attachment authorization and URL rejection. |
| `tests/src/Jnt/Unit/Data/DataCoverageTest.php` | `f6ef9809dd12e045d98ca55f1ce07c1598bb2583` | Keep | Carrier DTO API round-trip, chargeable weight, immutability and malformed payload handling. |
| `tests/src/Ticketing/Feature/TransferNotificationsTest.php` | `e5b6ee62fc3a2401474b43d3921a464957cecd74` | Keep | Transfer recipient identity, bulk query budget, blank email, stale and serialized notification behavior. |
| `tests/src/Products/VariantGenerationTest.php` | `332dacd7d26798740692caebd1d88800edd6658e` | Keep | Variant generation owner isolation, job payloads, collision, empty matrix and overflow guards. |
| `tests/src/FilamentAffiliates/Unit/ValidateAffiliateParentAssignmentActionTest.php` | `320577003d77202ec937b6ac4b76af51f2a30970` | Keep | Parent assignment authorization, global inclusion, malformed UUID and hierarchy cycles. |
| `tests/src/Checkout/VerifyWebhookSignatureMiddlewareTest.php` | `8a116833c3235514b07ab1f6ec6f1655cf1be794` | Keep | Webhook signature trust, production fail-closed, query injection and replay normalization. |
| `tests/src/Affiliates/Unit/AffiliateCommissionRuleTest.php` | `b8371bc277f6039ab8e271bd8e33273c625cb2fc` | Consolidated | Merge scalar product match success/failure on same rule; preserve independent condition operators and invalid operands. |
| `tests/src/Inventory/Unit/Services/FifoCostServiceTest.php` | `33bbf412398d71a04d553ea638ca1ccb1dbef67e` | Consolidated | Check remaining persisted quantity in single-layer consumption and estimate in identical FIFO multi-layer fixture; retain currency, tie and rollback coverage. |
| `tests/src/Affiliates/Unit/AffiliateCommissionPromotionModelTest.php` | `aa9d3913ecc1477f3ebff63603cc47e0358f6bef` | Keep | Commission promotion windows, caps, affiliate eligibility, usage and distinct bonus formulas. |
| `tests/src/Shipping/Feature/Models/ShipmentEventTest.php` | `931e8771d42629a6af6587df63699850d54e4a72` | Consolidated | Merge shipment relationship identity into event creation; retain event ordering, optional fields, cascade and classifications. |
| `tests/src/Cashier/Unit/ActionsTest.php` | `340de16a47c05153a5c9d8bf5a9bc195df9b8a1e` | Keep | Cashier actions dispatch and provider delegation, partial/full refund and cancellation modes. |
| `tests/src/Cart/Feature/Core/CartOperationsTest.php` | `421237d1d6f99a9b0178420e83d5d5706a3a905b` | Consolidated | Merge cart condition apply/remove into one fixture with exact totals before and after removal. |
| `tests/src/Customers/CustomerGroupTest.php` | `83f4ecacf57f2c26d3f1753d6fbaafc9c0a2ecef` | Consolidated | Merge group creation into lifecycle and positive membership into removal fixture; retain relationship, role and deletion veto cases. |
| `tests/src/Cart/Unit/Events/ItemEventsTest.php` | `7b473689a8120a224e3ba422b7b3a0bb1bd9804a` | Keep | Item and metadata event identity and serialization, condition impact and optional reason. |
| `tests/src/Cashier/Unit/CartIntegrationRegistrarTest.php` | `0be46a8b45ddd5b0858c41766c74c59b535ef136` | Keep | Persisted cart identity, inventory commit/release, metadata fallback and cleanup exception preservation. |
| `tests/src/FilamentCashier/Unit/CreateSubscriptionPageTest.php` | `e65a1577bb41ac439bc35c8835b91def59ceb78b` | Keep | Subscription page setup, quantities, trial, payment method and billable authorization. |
| `tests/src/Jnt/Unit/Console/ConsoleCoverageTest.php` | `ecad9296ce77350687e099aaaf8c87e7d4d1bfb0` | Keep | CLI cancellation, confirmation, tracking and printing argument variants, HTTP status and response redaction. |
| `tests/src/Inventory/Unit/Exports/StockLevelExportTest.php` | `fbde2603b297ad6c361618f08540335ae9ff0e05` | Consolidated | Full export details subsume stock-only export; retain row count plus all fields and filter/status variants. |
| `tests/src/Rewards/Core/RewardMaterialFingerprintTest.php` | `781322bc51113ce77405806de4dc7ddd6492b6a6` | Keep | Reward material fingerprints, canonical ordering, material and nonmaterial edits and mandatory clauses. |
| `tests/src/Growth/BuildExperimentSignalPropertiesTest.php` | `a6b82cba02c293750ecca10217f6fc571f830fed` | Keep | Assignment signal context rejection for foreign experiment, variant, property and owner. |
| `tests/src/Signals/Feature/SessionTrustTest.php` | `97ddd05117a8bd161f029517902827973036b6ed` | Keep | Proxy trust, session identifier and revenue integer validation, privacy and identity retention. |
| `tests/src/Orders/CancellationRefundTest.php` | `3558a12da8525a195fc3cabb019eb0a684f3c654` | Keep | Refund reservations across settled/pending amounts, partially paid orders, per-payment allocation and replay. |
| `tests/src/Checkout/CashierProcessorTest.php` | `772e5c3100a6de92649051246e4e93241bf78abc` | Keep | Cashier payment status, charge delegation, refund contracts and native provider callback settlement. |
| `tests/src/FilamentCashier/Unit/CustomerPortalSubscriptionsTest.php` | `8875664e82f3b1ad3e426168e1d241ef8311b4c6` | Keep | Customer portal subscription actions and independently bounded pagination. |
| `tests/src/CashierChip/Unit/SubscriptionTest.php` | `88efa9ca71b75a5a9cddc427b201b6568e938b79` | Keep | Subscription state predicates, persisted cancellation/resume/trial operations and billing interval count. |
| `tests/src/AffiliateNetwork/Feature/MerchantPortalTest.php` | `e1eceea7004bf9c8ca0c63301ad1d0700c8a94da` | Keep | Merchant site verification and distinct offer publication/application/link/postback authorization paths. |
| `tests/src/Orders/ChildParentIntegrityTest.php` | `629e5d89680c9d96315e93d7d0632d0727c762c3` | Keep | Child parent immutability, cross-owner association checks, cached financial totals and supported updates. |
| `tests/src/Growth/VariantOwnerScopingContractTest.php` | `ade7c14bef4936a058a0299265671da837419aab` | Keep | Variant explicit and ambient owner scopes, immutable parent and disabled-scope foreign property guard. |
| `tests/src/Products/VariantSkuPolicyTest.php` | `3d007433c1294fc5fceb5bf0209557bc7f230fd3` | Keep | SKU combination identity, default disambiguation, custom collision rollback and replay. |
| `tests/src/Affiliates/Unit/PayoutProcessorsTest.php` | `f5320429b60189241f3d9b45bb66ec56ef482783` | Keep | Payout factory processor types, provider-specific fees and validation, manual workflow operations. |
| `tests/src/Growth/ExperimentLifecycleValidationTest.php` | `6e8beaf166d20c0348731316b1da3c70045235e2` | Keep | Experiment/variant lifecycle timestamps, invalid transitions and persistence veto handling. |
| `tests/src/Affiliates/Unit/AffiliateOwnerForeignKeyGuardTest.php` | `3077e5da9d4d614e4c7d56f49c33da1520038ea8` | Keep | Affiliate foreign-key owner guard, support message laundering and global writes. |
| `tests/src/Signals/Feature/SignalAlertDeliveryReliabilityTest.php` | `3467b90d0387d802050eb33309d80762d4f2fc47` | Keep | Alert delivery persistence/queue, partial success, retry, cooldown and signature header cardinality. |
| `tests/src/Signals/Feature/AggregateDailyMetricsCommandTest.php` | `f08497e5699a645afb2288f024572ca6fd08c187` | Keep | Daily aggregate values, owner batching, foreign property rejection, idempotency and query budget. |
| `tests/src/Signals/Feature/Engine/SignalsEngineIngestionRaceTest.php` | `7cc3e666a52616b2acb609b00fe3489829507f5b` | Keep | Actual concurrent ingestion rendezvous, winner record integrity and browser/trusted source separation. |
| `tests/src/CashierChip/Integration/SubscriptionBuilderIntegrationTest.php` | `e769a08920c60a718eba5ed0735a957afe7ffe0f` | Consolidated | Fold item persistence into basic creation and next-billing timestamp into monthly creation; retain distinct builder methods. |
| `tests/src/Vouchers/Unit/Support/AffiliateIntegrationRegistrarTest.php` | `a26ecf471c9b26e807ac915bf45a2b8f82c1e610` | Keep | Affiliate voucher registrar configuration, real lifecycle events, commit/rollback, forged references and uniqueness. |
| `tests/src/Addressing/Actions/SavePostalCodeActionTest.php` | `e6039d6da8506c8163c73471e9977e74931c1857` | Keep | Postal code writer normalization, immutable identity, manual/imported coverage constraints and lock order. |
| `tests/src/FilamentAffiliates/Unit/InteractsWithAffiliateTest.php` | `714a0e3859583d298a532ae0df7603a137e5ebaf` | Consolidated | Merge identical no-affiliate queries and zero/empty defaults into one fixture; retain per-currency formatting, portal actor and rank projection. |
| `tests/src/Chip/Unit/Clients/ChipSendClientTest.php` | `2c7d5b6bdaf263972592e1d6b1d0b4d9810a7b22` | Keep | CHIP Send authentication, HMAC, HTTP verbs, provider errors, masked logging and rate-limit behavior. |
| `tests/src/Jnt/Unit/Support/TypeTransformerTest.php` | `2f357b571a42128926fa9e0bb0988e25a9be915a` | Consolidated | Group carrier conversions by public method; keep all integer, float, string, rounding, flag, and money-boundary assertions. |
| `tests/src/CashierChip/Unit/InvoiceTest.php` | `bd0badd14e4dd96ff0a8a671a1641d162f53744a` | Consolidated | Reuse identical paid/pending fixtures; retain statuses and financial assertions; verify serialization entry points agree. |
| `tests/src/Cashier/Unit/ContractsTest.php` | `eee519739b65fd18791de56ff8f411c743d1a15e` | Consolidated | Fold redundant interface-existence declarations into method reflection contracts; keep provider-neutral exclusions. |
| `tests/src/Affiliates/Unit/AffiliateUplineModelTest.php` | `78810d0a2594a439abbfce8f7982cc59e7379db7` | Consolidated | Reuse network fixtures for complementary queries; direct-children assertions duplicate the depth-one result; preserve depth and removal. |
| `tests/src/Chip/Unit/Events/OtherEventsTest.php` | `cfac05e26c89d71439f0b443d611475a42aaa34f` | Keep | Distinct webhook resource types, malformed payloads, default values, live/test and raw/parsed accessor boundaries. |
| `tests/src/Inventory/Unit/Strategies/AllocationContextTest.php` | `faded8739fff713fda801dca9999b3adc09c7d99` | Keep | Independent immutable builders, default/custom expiry, origin coordinate combinations and chained preservation of fields. |
| `tests/src/Affiliates/Unit/AffiliateFraudSignalModelTest.php` | `4ce0c28b2aef211c833d0a7dd0113a50fe10e358` | Keep | Fraud status transitions, persisted reviewer data, severity, filtering and non-ORM identity resolution. |

| `tests/src/Membership/Unit/HasMembersTraitTest.php` | `f9bbfb92ed7e616070355fb41c16b7c95f45d5c0` | Consolidated | Combine relationship type assertions; retain subject filtering, lifecycle and rollback. |
| `tests/src/Signals/Feature/Engine/SignalsEngineAlertCommitTest.php` | `4ee372d31064323e6e6fc8c045ee5170a4a3874e` | Keep | Queued and inline alert commit/rollback and exception reporting. |
| `tests/src/FilamentAffiliates/Unit/PortalRegistrationCoverageTest.php` | `9099b2111e87e2bc43359dc147fc5e53c8c0646d` | Keep | Registration owner, forged input, schema and case guards. |
| `tests/src/Affiliates/Feature/NonCommercialCommissionBoundaryTest.php` | `f1e18f397f10e27e5de5a9d778d802f53d2cfce3` | Keep | Distinct commission paths, mixed attribution, settlement and unknown affiliate. |
| `tests/src/FilamentAffiliates/Unit/PayoutExportServiceTest.php` | `58e5f2011a9c5531dc11420bbbf3875621ba73ac` | Keep | CSV/XLSX/PDF rendering and export security. |
| `tests/src/FilamentCashier/Unit/AdminSubscriptionScopeTest.php` | `646b24dc253f16130dcbc779289e44220703b991` | Keep | Admin/portal ownership, bulk authorization and events. |
| `tests/src/Chip/Unit/Services/Collect/PurchaseIdempotencyTest.php` | `62dc7c88cc8b98f3df14f370f94e7a2e0c01dd76` | Keep | Cache/durable replay, collision, credential and webhook adoption. |
| `tests/src/Affiliates/Unit/RevenueVolumeThresholdsTest.php` | `0e9bf18ab0b15aa5ce47b01223753936a9605d3b` | Keep | Exchange rate boundaries and independent threshold consumers. |
| `tests/src/Vouchers/Unit/Compound/Conditions/CompoundVoucherConditionTest.php` | `a87eb7c8560744109973842a7d36c03eb8ae0299` | Consolidated | Combine voucher identity/rule context and cart condition caching. |
| `tests/src/Affiliates/Feature/AttributionFreeOutcomeTest.php` | `184bb736719a27016d15bab458a9b85db3be08b2` | Keep | Standalone and attributed outcomes, provenance conflicts and replay. |
| `tests/src/Rewards/Ledgers/RewardBenefitCouponReplayTest.php` | `79879078aabbf977f2128a352beb1f9596e16112` | Keep | Voucher/wallet replay, collision, freeze, used revocation and claim release. |
| `tests/src/Rewards/Core/RewardProgramLifecycleTest.php` | `8f2f9002af0d06c646742e8849c9dc9e4db249d4` | Keep | Lifecycle, timeline, immutability and bounded policy queries. |
| `tests/src/Cart/Feature/Concurrency/CartMutationRetryResultsTest.php` | `269488b3507e3a7328c1245709509db660d7f3bf` | Keep | Losing attempts, cleanup modes and exhausted retries. |
| `tests/src/Products/CompositePackageSnapshotTest.php` | `aad22d2c439e293104e9e68cd0b76596d121d4e1` | Keep | Unit conversion, pricing, fingerprints, availability and concern bridge. |
| `tests/src/Chip/Feature/ListenersIntegrationTest.php` | `f9dac496e29350ce8070e29031cba0f0c204a986` | Keep | Unsupported and stale webhooks, idempotency, refunds and owner email. |
| `tests/src/Events/EventPassIssuerTest.php` | `6202f593df99d221bb98b54fb989a22ca42b46d4` | Keep | Seat map precedence, terminal revocation, delayed allocation and eligible options. |
| `tests/src/Cart/Feature/OwnerScopedCartManagerIsolationTest.php` | `faedfd20cdb5e486a2593f627fce465fb2351dde` | Keep | Ambient/pinned/global cache and snapshot isolation, custom resolver. |
| `tests/src/Rewards/Core/RewardQualificationBoundaryTest.php` | `a012eda3e9009b8b8f2b0ff977211dbf13cb77bb` | Keep | Invalid sources, timestamps, protection flags and beneficiary rules. |
| `tests/src/Orders/RegisterOrderRefundTest.php` | `e81d74e6bd7f1dbab4340e9db40eb917412a29ad` | Keep | Refund limits, claims, replay, correlation and overflow. |
| `tests/src/Cart/Unit/LazyConditionPipelineTest.php` | `c69434e052d68aea78860c819b0c67bd173ed761` | Consolidated | Share subtotal memoization and total fixture; retain invalidation and phase checks. |
| `tests/src/Events/Regression/ResolvedEventOwnerScopeTest.php` | `ca71b77c4c05c1f9bf62314f453cc337a2028072` | Keep | Custom event owner scope and fail-closed graph behavior. |
| `tests/src/Authz/Unit/ImpersonationSecurityTest.php` | `6d45764ed84431a6ea0c4e8240cc97516295fbd3` | Keep | Permission, session and guard transitions and malicious URLs. |
| `tests/src/Growth/CommerceSignalsRecorderGrowthIntegrationTest.php` | `ed7245849511e14b44db91f806f06add4e2a1304` | Keep | Growth enrichment, strict attributes and trusted revenue guards. |
| `tests/src/Chip/Unit/Services/ChipSendServiceTest.php` | `ac520edf2841a67925ecfae5ff3068e0b9ecade7` | Keep | Independent provider endpoints, payloads and validation. |
| `tests/src/Signals/Unit/SignalsServiceProviderTest.php` | `f1004b0ccf7521222bbfa5984fb47b81e6e7118d` | Keep | Registration, listeners, bindings, routes and report registry. |
| `tests/src/Docs/Unit/Services/DocumentServiceTest.php` | `97b55b5ac3ec940978006646a3aaec3b8fbf13dd` | Keep | Independent document mutations, snapshots and validation. |
| `tests/src/CashierChip/Unit/AllowsCouponsTest.php` | `bd333bc7b1a2265a80ad512c1fcf32afa9c823f6` | Consolidated | Combine fluent coupon/promotion options and assert null clearing return. |
| `tests/src/Signals/Feature/CommerceIntegrationTest.php` | `64dcdf7f60ee3dd87349dbde2ed5338702d200cf` | Keep | Independent commerce events and owner-specific revenue. |
| `tests/src/AffiliateNetwork/Feature/LinkRedirectTest.php` | `fcb4b17ec335a7b0fdb423e2df35c1cf2e174465` | Keep | Link creation paths, expiry, bot, approval and attribution. |
| `tests/src/Inventory/Unit/Services/ExpiryMonitorServiceTest.php` | `83f5565fe94c0ff86148e7f84a65b95102a48358` | Keep | Risk/time windows, disposal, write-off and alert boundaries. |
| `tests/src/Cart/Feature/Database/DatabaseStorageIntegrationTest.php` | `a57ff64299c27df5c0488af478ca95f07c1ff891` | Consolidated | Combine owner getters; assert stored items, conditions and metadata. |
| `tests/src/Signals/Feature/IngestionAbuseSecurityTest.php` | `0697e5d41a66d7479ad3f5f5631245319f7fef8d` | Keep | Browser abuse, rate limits, signature replay and cache fallback. |
| `tests/src/AffiliateNetwork/Unit/Services/FulfillmentTest.php` | `797842f57062103dab47641d29ca43d00bc35bdc` | Keep | Host/engine fulfillment, idempotency and receipt guards. |
| `tests/src/Events/CrossTenantIsolationTest.php` | `c32ece746562e37a027e687266cce820ffaa83d3` | Keep | Cross-tenant graph reads/writes, tickets and policies. |
| `tests/src/Growth/ExperimentTrackedPropertyValidationTest.php` | `63d571c09c5504f910d36148b7d64983067b613f` | Keep | Owner configuration axes, immutability, drift and uniqueness. |
| `tests/src/Cart/Feature/Core/CartInstancesTest.php` | `7f215d1deb4b6f17f1a2743511aad73614910ee2` | Consolidated | Fold duplicate identifier restoration into original-content restoration. |
| `tests/src/Vouchers/Unit/BOGOVoucherConditionTest.php` | `b31b4f81d7199a22d3faa63454d5138de17ce212` | Consolidated | Combine voucher identity/config and insufficient-item discount/application assertions. |
| `tests/src/Inventory/Unit/Models/InventoryDemandHistoryTest.php` | `6d5c7d5d1367d5d7701314f674e3987c9d5b215d` | Consolidated | Combine period scope fixture while retaining three independent queries. |
| `tests/src/Communications/CommunicationTest.php` | `e580759f13823897cc783d530889678718afd0e7` | Consolidated | Combine persisted enum and recipient/delivery assertions. |
| `tests/src/Vouchers/Unit/Compound/Matchers/CompositeMatcherTest.php` | `ce6b901330bee8a5e987a24ca87e9152f7f69602` | Consolidated | Combine addMatcher fluent identity and count; correct empty OR description. |

| `tests/src/Chip/Unit/Http/HttpTest.php` | `4a7f8008fb4318af011d774d906c36cc6718ff76` | Keep | purchase/payout/unknown/malformed webhook handling, signatures, replay and middleware. |
| `tests/src/Customers/RebuildAllSegmentsActionTest.php` | `19220c5ecccfc147ffb041bf0f668fb2a8a74781` | Keep | owner, automatic/manual memberships, bounded batches, events and orphan rejection. |
| `tests/src/Engagement/ReminderCommandTest.php` | `db36bb8bf7d645d8c3b1ce4acd53f899cead5999` | Consolidated | sent status and timestamp already covered by terminal transition test. |
| `tests/src/Engagement/ReminderClaimTest.php` | `b3f1048d03de5ed1e76d05f89df92e0a24e2e2ac` | Keep | claim fencing, cancellation, attempt limit, retry and foreign owner. |
| `tests/src/Membership/Unit/SyncMembershipRolesActionTest.php` | `6c14a51e629c6237b6256d0b1056724bf8268ace` | Consolidated | role creation and idempotent identity share a test; retain team failures and managed scope guards. |
| `tests/src/Signals/Feature/RecognizedRevenueTest.php` | `13eeb5bb6f2c48b3eabc10c1600ff22677399166` | Keep | abandonment, actual payments, partials, retries, refunds and cart amounts. |
| `tests/src/Inventory/Unit/Exports/ValuationExportTest.php` | `fcb43f66aab8f9846de4af373558ad890172e7e3` | Consolidated | costing label and location already verified by complete export row. |
| `tests/src/Communications/CommunicationDeliveryTest.php` | `8e71da6b14dadf0f8ef82c312e5c6caafc909896` | Keep | delivery relations, provider metadata, privacy, event replay and rollback. |
| `tests/src/Shipping/Feature/Models/ShipmentTest.php` | `177ca2980a3d3bd251dd877357d7c4409b9de1ae` | Consolidated | ULID validation in creation/default test; retain casts, relations and transitions. |
| `tests/src/FilamentAuthz/Unit/ImpersonateControllerTest.php` | `aeb5bf699ed3d442572d9509b11b0e6983898b67` | Keep | routes, authorization, redirect sanitization, cross-guard password and recovery. |
| `tests/src/FilamentAddressing/AddressAreaResourceTest.php` | `ba9670e89ebab5d3f716f605b4d43bc816d66047` | Keep | navigation/read-only settings, cyclic parent guard and hierarchy choices. |
| `tests/src/FilamentCashierChip/Feature/CustomerOwnerScopingTest.php` | `fffbe951f8284b0cf8e5ace767df3c3b5228af63` | Keep | list/access across direct, linked, owned and explicit global customers. |
| `tests/src/Rewards/Ledgers/RewardAppealAdjustmentTest.php` | `7c4ab7258e76f70be323913234fc3569fa3efc13` | Keep | deadlines, identity separation, immutable decisions and idempotency. |
| `tests/src/Shipping/Unit/Cart/ShippingConditionProviderTest.php` | `3ba2555a4f8b020474d4e813f711acc7d50a5241` | Keep | missing/invalid address, rate selection, shipping eligibility and package weight. |
| `tests/src/Inventory/Unit/Services/StandardCostServiceTest.php` | `b039e2af790fca25d76f7fda1f12d2a0d7976783` | Keep | currency timelines, effective periods, variance, scheduling, rollback. |
| `tests/src/Inventory/Unit/Services/BatchServiceOwnerScopeTest.php` | `aad8ed126a8fd8375d27b9c44e8e9772953fbc6c` | Keep | lookup visibility versus exact allocation/write owner and transfer. |
| `tests/src/Affiliates/Unit/AffiliateRankHistoryModelTest.php` | `b32b0a556828631106a2355d355ead4cbf4b182b` | Keep | relationship identity, first/lost rank, directional transitions and casts. |
| `tests/src/Signals/Unit/Services/JourneyReportServiceTest.php` | `e6ae415b39c61e658b91c56afc33bf04498c6375` | Keep | owner isolation, segment filter and saved dimension grouping. |
| `tests/src/Vouchers/Unit/VoucherModelScopesTest.php` | `22a931b7371ae85cb16ff622726eeeda95a82ea7` | Keep | inclusive time window, usage, filtered relation, statistics and stacking. |
| `tests/src/Cashier/Unit/StripeOwnerWebhookTest.php` | `23f3e9a713b6904e2597cd87cf8eaa0599453ae3` | Keep | customer ownership, global/missing context, event type and fetched replay. |
| `tests/src/Checkout/DocumentsDispatchedEventTest.php` | `865582c4531bda3a9a3e1e42d73a3e0fa9def1d2` | Keep | routed issuance, disabled configuration, rollback, owner and payment guards. |
| `tests/src/Feedback/FeedbackInvitationTokenTest.php` | `82c16afaadaf246490b3c50c04986a349325e41d` | Keep | raw token/hash security, throttling, expiry, idempotency, events and rollback. |
| `tests/src/Affiliates/Unit/AffiliateDiscountConditionProviderTest.php` | `99546821c5750d211c053782afbe8ded23e832a3` | Consolidated | provider type and priority share a test; retain discount and tampering scenarios. |
| `tests/src/AffiliateCashPosting/RecordAffiliateAwardRaceTest.php` | `959c58d0e0a17be04b5fd0f06f4bb325cdcfc6cc` | Keep | actual concurrent same/rival recipient and locked deactivation regressions. |
| `tests/src/Addressing/Support/AddressAreaStateBridgeTest.php` | `960de30eb0a5eed3bff3a171d0b8a07680306455` | Consolidated | typed relationship reverse mapping with explicit null parent; retain cache invalidation. |
| `tests/src/Affiliates/Feature/OpenRegistrationApprovalTest.php` | `6541a78994c704ed7812185ed8b5357600832d30` | Keep | conversion/approval modes, fraud age, rejected/zero values and repeat events. |
| `tests/src/Docs/Unit/Models/DocTest.php` | `53352bf6a5cbd9985c42772c62b65a5bf2fbffb0` | Consolidated | paid/sent/cancelled/overdue transitions assert state and history together. |
| `tests/src/Orders/Engine/OrderRefundAllocationRaceTest.php` | `dfe1b44f4145dc4111dedeb13d1f16500cddedaa` | Keep | concurrent over-allocation, idempotent split and payment capacity races. |

| `tests/src/Docs/Feature/DocServiceTest.php` | `ae8ac853a18280d5f78950ddd3c96b5beeaf1639` | Keep | service lifecycle, tax, defaults, templates, payments and owner behavior. |
| `tests/src/Signals/Feature/AlertDeliveryFailureTest.php` | `173a0789d0f43600b10899a8b947dde45ed1aa5a` | Keep | ownership, terminal states, retry, orphan and veto scenarios. |
| `tests/src/Communications/NotificationInboxTest.php` | `3907079fc2e3f0fd2d6a901c96bd9c5cbf9c7041` | Keep | UUID, enum hydration, relationships, scopes, authenticated recipient and JSON; remaining shared-fixture candidate. |
| `tests/src/Orders/FreeOrderInventoryDeductionTest.php` | `46d6fb1165b93355e1f9c1c37badeada6f891b23` | Consolidated | caller status sync covered by stronger prior-read scenario; retain financial and stock boundaries. |
| `tests/src/AffiliateNetwork/Unit/Actions/ApplyToOfferTest.php` | `8bf7d3074746bbdc16e37e02aed8dac028d43dff` | Keep | eligibility, reason, cooldown, approval, events and transaction boundaries. |
| `tests/src/Events/EventSearchIndexingObserversTest.php` | `d120b7166abfc8af7feb66818b74e7c51eb1f21c` | Keep | distinct event, occurrence, session and parent lifecycle indexing paths. |
| `tests/src/Products/CategoryModelTest.php` | `a1d01af2f01bcbf4ca63094ee292ac6fbd55a40a` | Keep | independent hierarchy operations, product counts, paths, scopes and media; fixture consolidation candidate. |
| `tests/src/Cart/Feature/Conditions/DynamicConditionPersistenceTest.php` | `b77a31a00021593fbe302f879b329215e973304d` | Consolidated | remove three overwritten duplicate fixture keys; preserve restoration scenarios. |
| `tests/src/Rewards/Ledgers/RewardCapStackingTest.php` | `938ee56c9f1ac9a0c2a069e67e96b9a16fe96139` | Keep | bilateral stacking, recipient and family caps, window accounting. |
| `tests/src/Rewards/Ledgers/RewardPayoutPostgresRaceTest.php` | `1c5d146307eb904048c1ee181f6f7a7697cc0071` | Keep | true concurrent payout confirmation, cancellation and replacement. |
| `tests/src/Addressing/AddressAreaSearchTest.php` | `82e834e8c082f450baa7a703e24e890adf2e4a47` | Keep | hierarchy, role, aliases, postal matching and configured scopes. |
| `tests/src/Cashier/Unit/MoneyLifecycleTest.php` | `713092938fde5f2b604552cf56c12571d0a068e5` | Keep | payment values, currency, token redaction, event serialization. |
| `tests/src/Chip/Unit/Models/ModelsTest.php` | `afa3c8cfcb933cbc7b2279d7a36f6a0622eafc9e` | Keep | model-specific financial accessors, mass assignment, owner tuple, timestamps and provider identity. |
| `tests/src/Cashier/Unit/ActionValidationTest.php` | `d1387097ed86647916e4d9485bb7ccccc0e88bec` | Keep | invalid inputs, provider failure, owner and cross-tenant guards. |
| `tests/src/Vouchers/Unit/Support/CartManagerWithVouchersTest.php` | `a1dce0465b213a438822bb0ca3e9301d539a9b32` | Keep | forwarding contracts, null/non-null owner, wrapper identity and cart factory. |
| `tests/src/Membership/Unit/MembershipActionsTest.php` | `3f443fe815084117fe2d1abc09e22afd7ad80fc1` | Keep | membership and role idempotency, stale model, ownership, pivot veto and connection guards. |
| `tests/src/FilamentAffiliates/Unit/BridgesTest.php` | `074c6053dad8ff8fff11c1b93f1af727e911e704` | Keep | integration toggles, cart/voucher owner checks, URL behavior. |
| `tests/src/Growth/MetricsRowCapsTest.php` | `864dac7118b7edceaa6eed719d26cc3b9213b99d` | Keep | batch/single bounds, timestamp tie ordering and authorized cache query budget. |
| `tests/src/Affiliates/Unit/PublicAffiliateReferralTest.php` | `f87ebca9907f2d0e7b594ce846995c756d88842b` | Keep | routes, referral context, rendering, privacy, cookie rotation and veto. |
| `tests/src/FilamentCashierChip/Feature/WidgetsCoverageTest.php` | `1557673e4185c996f5886b7da3cedda43b3b81c5` | Keep | widget execution, owner isolation, access and read-only authorization; smoke assertions could be strengthened. |
| `tests/src/Addressing/Actions/ResolutionGapOwnerScopingTest.php` | `19f1324c6ac85a91ec873961bd6e292c3d11d66b` | Keep | tenant/global partition, dedupe, counters, export/report and fixed owner. |
| `tests/src/FilamentProducts/Integration/ProductImportExportTest.php` | `0cd9e9ad93d3813045aef1a9ac8edc8a26254ab4` | Keep | invalid input, exact decimal precision, rollback, authorization and spreadsheet safety. |
| `tests/src/Checkout/DiscountCompositionServiceTest.php` | `c4268335334f1b967073e26c7ce19b319e0f6cbd` | Keep | allocation ordering and cap, commit/release rollback and free shipping. |
| `tests/src/Docs/Feature/DocEmailServiceTest.php` | `c60f72fb827797f978f55b90ebf46d5f80fc25b7` | Consolidated | reuse one email for pixel and tracked link URL assertions; keep token and delivery guards. |
| `tests/src/Docs/Feature/DocServiceOwnershipTest.php` | `6b54218c806c04c8918f198a3fd0b0d96359506a` | Keep | cross-owner payment, copy, deletion, PDF, email templates and evidence consistency. |
| `tests/src/Communications/Engine/ThreadResolutionEngineRaceTest.php` | `4fe8c320258e96ac58cb9f20ec9fe663c0466ea8` | Keep | actual contention, tenant/global uniqueness and repeatable-read retry. |
| `tests/src/FilamentChip/Feature/WidgetAggregatesTest.php` | `06a5c5f546b874d5688db555a59eddf4db8e4124` | Keep | exact financial aggregations, SQL query budget and fail-closed owner cache. |
| `tests/src/Cashier/Unit/WebhookSecurityTest.php` | `e4c41bda7e79db47da90a1628c6e9c92bdb46f31` | Keep | signature verification, header ambiguity, replay authenticity and handler failure. |
| `tests/src/Orders/OrderCurrencyImmutabilityTest.php` | `69f164d1a66f84d934bdf91e0135e6f58fd128b9` | Keep | normalized currencies, partial model, payment/refund states and mutation paths. |
| `tests/src/Addressing/Geography/SouthAfricaGeographyProviderTest.php` | `d34dc208d4201092bdd81dbb03810ecf4af2d544` | Keep | exact hierarchy cardinalities, postal links and boundary mappings. |
| `tests/src/Communications/CommandTest.php` | `1b5927bf98f143b464b5fcb3f7037fa6feb04d46` | Consolidated | five weaker dry-run success-only tests subsumed by specific existing assertions. |
| `tests/src/FilamentCart/Feature/Models/CartTest.php` | `73011bb267b04b7d84ad3700cbdc56e860251aa7` | Keep | persisted default currency, money formatting, owner scope, conditions and instance resolution. |

| `tests/src/Chip/Unit/Events/PurchaseEventTest.php` | `1e735962d2ab3c329475578ae8b0d229a1e3de82` | Consolidated | Shared payload for identifiers, amount, currency, customer, recurring token, metadata and absent optional fields; keep distinct status and payment fallback. |
| `tests/src/Tax/Unit/Models/TaxClassTest.php` | `3bbacfbe59ec2247d83a1904787a2e48ad55d52f` | Consolidated | Combine slug lookup controls and default selection with exact default scope ID; preserve owner and rollback cases. |
| `tests/src/Affiliates/Unit/AdditionalEnumsTest.php` | `70f16e6f4c4709260e5eea075922f4fe0c74e3e9` | Consolidated | Consolidate each enum's value and metadata contracts, retaining all original assertions and distinct performance and status rules. |
| `tests/src/Jnt/Unit/Services/JntTrackingServiceTest.php` | `ea42a646836f6ff119e27121fecc78e35eec2fa7` | Consolidated | Remove constructor-only smoke test already exercised by every service behavior; keep provider mapping, batch failure and owner guards. |
| `tests/src/Vouchers/Unit/Models/VoucherModelTest.php` | `f4f5a0e443849608a8ee59c793787bc1c646ae40` | Consolidated | Replace trait inspection with generated UUID assertion; consolidate affiliate, status and date predicates retaining all cases. |
| `tests/src/Affiliates/Unit/AffiliateLinkModelTest.php` | `1b4e1ee40db3fd57c4fbeee6859119839164ac8c` | Consolidated | Combine persisted identity, required fields, default enabled and fallback URL; consolidate slug, campaign and sub IDs; preserve authorization and history guards. |
| `tests/src/Checkout/CheckoutStepRegistryTest.php` | `9ddf0898b2681700f0c728a9883027803da785a6` | Consolidated | Combine registration and missing lookups, disabled order and identifier checks; preserve freeze and idempotent registration. |
| `tests/src/Affiliates/Unit/AffiliateBalanceModelTest.php` | `0b64f4e81b08a04d43425b3a3e8b3646e959e3d2` | Consolidated | Combine persisted identity and total, plus formatting of all monetary balances; preserve financial boundaries and accounting transitions. |
| `tests/src/Vouchers/Unit/CashbackVoucherConditionTest.php` | `486bd74691d3b9dcdb1830ffd9a729d4bd8ee0f7` | Consolidated | Consolidate identity and exact configuration getters plus configured and absent limits; retain discount and credit calculation scenarios. |

| `tests/src/Inventory/Unit/Services/SerialServiceOwnerScopeTest.php` | `bcb370814d3ae4aa77428bfae7cdd87e460be2fd` | Keep | Distinct read visibility, foreign/global mutation denial, uniqueness, shipped history and owner controls. |
| `tests/src/Signals/Feature/ProcessSignalAlertsCommandTest.php` | `6ab3b816c42ab11d0a5a7179110e846462b4ab60` | Keep | Scoped versus fan-out processing, property filtering and delivery outcomes. |
| `tests/src/Products/VariantSkuLengthTest.php` | `4b195f44734601c9e7f5857825c7ae50e04006dc` | Keep | Exact prefix, max length, multibyte and collision limits, queued paths and atomic rejection. |
| `tests/src/Feedback/FeedbackDeletionTest.php` | `bf7cfbf7f80931262e23d0ca5438c71df025684d` | Keep | Aggregate deletion, query budget, nullable references, disabled owner mode and veto rollback. |
| `tests/src/Orders/OrderAddresslessInvoiceTest.php` | `a25ef99a6bd8436d86392aeda44a5ea34ec8ee70` | Keep | Digital persistence, canonical address rendering and detachment, shipping fallback and owner authorization. |
| `tests/src/FilamentCashier/Unit/CashierOwnerScopeTest.php` | `8cb2c564fe58d4bda32495e9a42154ee4568d1ac` | Keep | Distinct billable and target-model scope modes, no-owner denial and cross-tenant UI authorization. |
| `tests/src/Cart/Feature/Concurrency/CartEmptyCleanupGuardTest.php` | `8979ffca7514c1cdf63b52a9089a1d3fe52b6709` | Keep | Independent event-listener and postcommit interleavings, clear/destroy/preserve and recreated rows. |
| `tests/src/Affiliates/Unit/AffiliateProgramTierTest.php` | `c1f21b6a64a3205411234f2eae289793e6cc4929` | Keep | Membership, eligibility thresholds, revenue semantics, deduplicated and scoped conversion volume. |
| `tests/src/Affiliates/Unit/AffiliateApiControllerTest.php` | `95210e6c11a6f7c93bf5278b21757ea3dff9048f` | Keep | Separate endpoint response, owner, link options and creative normalization paths. |
| `tests/src/Orders/OrderRefundTest.php` | `5bc3090d3990c5beeeccf2b719873484c89a2481` | Consolidated | Persist refund fields and verify order relationship in one case; preserve payment association, state actions, currency and negative amount accounting. |
| `tests/src/Checkout/PersistCustomerStepTest.php` | `a5b778ff2e2a688aea18f722d0bebb72a3bc469c` | Keep | Post-payment customer creation, merge, billable preservation, owner isolation and stored actor identity. |
| `tests/src/Affiliates/Unit/AffiliatesServiceProviderTest.php` | `d8d6ec6a85dac53406d9efe582c9646ebf1f83a7` | Keep | Independent feature flag, real listener conversion and middleware registration/order contracts. |
| `tests/src/Vouchers/Unit/HasVouchersTest.php` | `2246a65427a410db082cf5f42d8a14f9c4eee608` | Consolidated | Combine apply/remove lifecycle and cart identity assertions; preserve static condition, stacking, expiration and invalid code scenarios. |
| `tests/src/Tax/Unit/Models/TaxZoneTest.php` | `6a17368dd4f36af5d5d28e0e7718e8a2988e50d0` | Consolidated | Reuse country match for negative country and retain exact state match with wrong-state and missing-state controls. |
| `tests/src/Chip/Unit/Services/WebhookEventDispatcherTest.php` | `cdc5b70f2c3d4690696bf0c9b79fffee66936bc2` | Consolidated | Remove identical purchase extraction payload, verify exact ID, combine pending/success payout extraction; retain event/payload rejection and dispatch assertions. |

| `tests/src/Signals/Feature/LifecycleIdempotencyTest.php` | `c2565583f8708b18383d8f4572695d4de3dea823` | Consolidated | Verify started and completed retries together with exact row counts; keep distinct payment, refund and identity bounds. |
| `tests/src/Communications/DurableIdempotencyTest.php` | `7baadaa56ff56a0881c070a3786465a3abfb8b9b` | Keep | Distinct durable/strict paths, blank keys, cache loss, owner identity, reference uniqueness and in-flight contention. |
| `tests/src/Affiliates/Unit/RegressionTest.php` | `50b963b93c66aeea9487b04e04bb6b4e58da0e0d` | Consolidated | Verify completed payout and forbidden regression with one fixture; retain distinct provider reconciliation, balances and signing guards. |
| `tests/src/FilamentAffiliates/Unit/FilamentAffiliatesPluginTest.php` | `37caf32c732639409e8ebf9ca6224734c1247e74` | Keep | Separate feature gates with exact resource/page/widget inventories and public entry points. |
| `tests/src/Customers/SegmentationServiceTest.php` | `6ed9da0cf9f0f7c627a3db1369e818810c7f5fa7` | Consolidated | Merge manual add/remove lifecycle and duplicate operation negatives; strengthen bulk rebuild result. Preserve matching and stale record paths. |
| `tests/src/FilamentCashier/Feature/UnifiedBillingResourceRuntimeTest.php` | `ad46b44922467effb28107d818901b6b354f95b4` | Consolidated | Retain actual list rendering assertion within rendered row cancel case; preserve detail, bulk, invoice and default authorization. |
| `tests/src/Engagement/CrossTenantIsolationTest.php` | `4e6ed6f32b89e4614bf861a6225295b1744b7568` | Keep | Tenant-specific read/write isolation, global mutation denial, database uniqueness and mass assignment. |
| `tests/src/Membership/Unit/InvitationChannelTest.php` | `ddf74a0d0ab545b7f05c40c3e4f413728f46d3bf` | Keep | Custom and default channels, validation, verifier authorization, owner isolation, deduplication and rollback. |
| `tests/src/Products/VariantCombinationIdentityTest.php` | `4777aae93f484b997a0754f4c6485112e3373655` | Keep | Different collision shapes, regeneration, rename/reorder, stale repair, uniqueness and owner identity. |
| `tests/src/References/ReferenceDefensiveTest.php` | `226f5891fb63cee635b0d3f8d05c3b65ddb8c66e` | Keep | Owner tuple validation, quiet-write validation, query budgets, inheritance and host vocabulary. |
| `tests/src/FilamentAddressing/ResolutionGapResourceTest.php` | `16840a763029f271aa3d937396c74cfe243eb5b5` | Keep | Action visibility, explicit policy/readonly gates, persisted matching, area filters and owner/table cache. |
| `tests/src/Vouchers/Unit/Listeners/ValidateVoucherOnCheckoutTest.php` | `c929932d8ed4dbfac0d4fde260f0c769e7aa8945` | Consolidated | Remove subsumed all-valid and single-code cases; verify exact invalid-code reasons and remaining cart codes. |
| `tests/src/Inventory/Unit/Models/InventoryAllocationTest.php` | `8237eb520a47d567c32012ece591980c2c2eb3a0` | Consolidated | Combine persisted fields, casts and relationships; active/expired scopes assert exact IDs and all predicates; preserve wrong identity, batch and extension. |
| `tests/src/Docs/Unit/Jobs/SendDocReminderJobTest.php` | `bbf0ab873d7a395400bad7526ba2cced2ff5446c` | Keep | Unique scheduling, delivery, template choice, due and overdue eligibility, owner fan-out, stale reservation and starvation. |
| `tests/src/FilamentAffiliates/Unit/PayoutBatchPageActionsTest.php` | `3054d8a96311ce928ef47ddfc7404ab678f7b975` | Keep | Independent permissions, payout method absence, persisted rejection, batch and denied authorization. |
| `tests/src/FilamentAffiliates/Unit/FraudReviewPageActionsTest.php` | `25ab67640546110371e51a510bff39a7b204de8c` | Keep | Distinct standalone and conversion-linked review, permissions, bulk mutations and recorded evidence. |
| `tests/src/Orders/OrderItemsAndAddressesTest.php` | `51e3f2097163e801a4b2d7440e8a14cf2b69ba33` | Keep | Line arithmetic and currency behavior, primary address identity, metadata and detached defaults; candidate fixture consolidation not essential. |
| `tests/src/Jnt/Unit/Data/PrintWaybillDataTest.php` | `659d64223fdae07fa7f0e2f0ae859ff47c57f7f4` | Consolidated | Share base64/URL availability and absent-content fixture; preserve carrier response, byte-exact storage and invalid-content guards. |
| `tests/src/FilamentAffiliates/Unit/OwnerScopingRegressionTest.php` | `55ac1967d186e22ea1f8829e5f184c6b6b8965fa` | Keep | Explicit scope predicates, denial through admin actions, name projection and owner immutability. |
| `tests/src/Communications/ManageInboxEntriesTest.php` | `d8b5fa049b0dd0e48eb66387a396b101e97bf91a` | Keep | Recipient relation, single and bulk state, pruning threshold, owner and recipient boundaries; transaction smoke retained pending rollback-specific comparison. |
| `tests/src/FilamentAffiliates/Unit/AdapterOperationsTest.php` | `7d0a98252cf1f83c4130e3b7ce443ca1e495837a` | Consolidated | Combine program currency surfaces, batch actions and settings form/save contracts; retain independent sweep financial and media tests. |

| `tests/src/Ticketing/Feature/TransferSecurityTest.php` | `9df392c52fa6a755d1395e64965d7d3adafc89f8` | Keep | Distinct ownership, recipient validation, token and API authorization boundaries. |
| `tests/src/Chip/Unit/Data/AdditionalDataObjectsTest.php` | `7f5e849287767f30fea49e412efa3bc082673cb0` | Consolidated | Reuse webhook health and result fixtures while retaining failure rate and default message. |
| `tests/src/Chip/Unit/Services/WebhookServiceTest.php` | `214a00404927d31a10e8f10d7da81812bf02af39` | Keep | Distinct verification algorithms, keys, raw payload and configuration behavior. |
| `tests/src/Orders/Engine/OrderPaymentRaceTest.php` | `16213c57d95bde2cccf6a42da008ccc2b64e927f` | Keep | Independent real payment concurrency and settlement invariants. |
| `tests/src/Addressing/Actions/ExportResolutionGapAliasesActionTest.php` | `85acb67039ec352f55cdfef71f6b364a99240526` | Keep | Separate export data, grouping, filters and command contract. |
| `tests/src/Authz/Unit/AuthzRequestCacheTest.php` | `bc7edeba3bb4dc649293dfa8774ce9e3bc4f0a85` | Keep | Distinct request cache invalidation and authorization boundaries. |
| `tests/src/Inventory/Unit/InventoryServiceTest.php` | `b87d756ae727f5582fb5382bcf11e04af4be1e3d` | Consolidated | Check availability before and after location deactivation in one fixture. |
| `tests/src/Authz/Unit/RoleDefinitionTest.php` | `bcee4c007cbc9ff477278b62ddfb241425e1cd7c` | Keep | Independent role validation and permission definitions. |
| `tests/src/Authz/Unit/RejectedTeamScopeRestorationTest.php` | `9d932e9a4594e4228dae05a76c67ace1b8f4b50b` | Keep | Independent scope restoration after rejected operations. |
| `tests/src/FilamentRewards/RewardAdminQueryBudgetTest.php` | `e7b3166a13259079ab64ea797f3fbbfbc814fcee` | Keep | Independent admin authorization and query budgets. |
| `tests/src/Addressing/Actions/ImportPostalCodeAdminDataActionTest.php` | `a52ce1e53e5c92df0ca8410d106dbb4783a81b40` | Keep | Distinct geography validation, import and locking scenarios. |
| `tests/src/Jnt/Feature/JntExpressServiceTest.php` | `4b1881fd9ed94e21db3a8b1b4bf85cbcde0fdf07` | Consolidated | Assert outgoing request in success case; retain 503 type and message together. |
| `tests/src/Rewards/Ledgers/RewardBadgeMilestoneTest.php` | `5510514f058d915a31790f328474c397ddf31c41` | Strengthened | Compare replay ledger count to pre-replay count, not itself. |
| `tests/src/Vouchers/Unit/Stacking/StackingPolicyTest.php` | `ae806585c75862967f9942a6a8985f5077d4c9aa` | Consolidated | Single fluent configuration fixture retains every setter and getter. |
| `tests/src/Tax/Feature/CrossTenantIsolationTest.php` | `46b1db028641d2feea332ab8052eae8864784599` | Keep | Separate tenant isolation of tax entities and operations. |
| `tests/src/Affiliates/Unit/AffiliateRankModelTest.php` | `889cc8d1825b968e0d30e28460ce7869c58899fc` | Consolidated | Reuse rank fixtures for comparisons, override lookup and all qualification boundaries. |
| `tests/src/FilamentAffiliateNetwork/Feature/Phase4UiSurfaceTest.php` | `e05bf1553e0d4eb49253d16eaeb3acbebbc748a3` | Keep | Separate UI registration, gates and executable actions. |
| `tests/src/FilamentChip/Feature/CoverageGapFillTest.php` | `629db7d43d739789233aa2bd34a4b08d414801be` | Keep | Distinct exporter, resource, action and integration surfaces; broad smoke assertions retained pending stronger replacement. |

| `tests/src/Jnt/Unit/Models/ModelsCoverageTest.php` | `c90e9d4d0fd0c61f3a0b9d3981756c705ef2a68f` | Consolidated | Reuse parcel fixture for complete and incomplete volume. |
| `tests/src/Affiliates/Unit/CreateTrackingLinkActionTest.php` | `a25e6896aa8635663244d33ed8cda28f527cf874` | Keep | Tracking identity, program ownership, human clicks and deactivation. |
| `tests/src/Checkout/PaymentIdempotencyPropagationTest.php` | `90844e3aa73e450f80d6182f4d097323c57b6d2d` | Keep | Provider options, replay and definitively failed retry keys. |
| `tests/src/Cashier/Unit/AbstractGatewayProtectedMethodsTest.php` | `f24c99dc9244da6f3c8e63d4c5bdda51dbe1bfbc` | Keep | Configuration fallbacks, owner fail-closed and public gateway aliases. |
| `tests/src/Cart/Feature/Migration/SwapTest.php` | `eb8f2d81c38d0ca121b1cde10ca47e8447d9b4d3` | Strengthened | Remove duplicate array keys and unused schema setup; missing-source test now uses actual fixture. |
| `tests/src/Orders/OrderIntakeTest.php` | `f7e1d942296406561279694019e3eb81b1150543` | Keep | Intake idempotency, events, database uniqueness and transaction locks. |
| `tests/src/CashierChip/Unit/SubscriptionExtendedTest.php` | `7fda8ff81ca5d1a9599d1e1d5e53d6a6b0bdf98c` | Keep | Independent subscription lifecycle, scopes and timestamp input modes. |
| `tests/src/Customers/SegmentModelTest.php` | `0433fec3a8335325d1cc2978cc10169e141b2a1e` | Consolidated | Combine actual membership attach and detach lifecycle. |
| `tests/src/AffiliateNetwork/Feature/AuditBugFixRegressionTest.php` | `8f7c93bbc46deddfabcf6ecaf4c9941853a7f45e` | Keep | Separate network redirects, conversions, tenant identity and site lifecycle. |
| `tests/src/Signals/Feature/SignalsSegmentsAndSavedReportsTest.php` | `bcd5eed9c1a23d1e90306d3820d7ec2d773c9b24` | Keep | Tenant references and validated reporting definitions. |
| `tests/src/Growth/ResolveExperimentMiddlewareTest.php` | `d629b5042dff5fd03b59c504e1269c1d5b8d5f83` | Keep | Middleware context, bypass, authorization and configuration errors. |
| `tests/src/Orders/OrderOwnerScopingContractTest.php` | `01d10bd889714884a9a7775cd5b81cdb83715ecb` | Keep | Shared contract execution and owner-scoped financial and outbox operations. |
| `tests/src/Addressing/Postgres/ReseedingTest.php` | `d367fa8207954b46392d578a3d33f1f2ead78ca5` | Keep | Real PostgreSQL locking, stable reseeds and reference export. |
| `tests/src/Orders/OrderPoliciesTest.php` | `9d47eb6cbaba3c7ac6f68054f83ef6e54ac502db` | Keep | Independent permission and lifecycle gates. |
| `tests/src/Inventory/Feature/OrderInventoryIdempotencyTest.php` | `50dda2db26d839a3bf007008ba1fff1169879304` | Keep | Separate operation creation, retry, stock movement and restore behavior. |
| `tests/src/Checkout/CalculateShippingStepTest.php` | `e2d3ab54a60ccfd602e5c487d80c24cbff6b6fa0` | Keep | Separate shipping origin, snapshots and voucher commitment scenarios. |
| `tests/src/Tax/Unit/Models/TaxExemptionTest.php` | `51654857dcc7e5e8ab3979758b7854b5aecd94b7` | Consolidated | Assert zone relationship using existing exemption creation fixture. |
| `tests/src/FilamentVouchers/Integration/CartWidgetsTest.php` | `5da8d7c46c8e5ce91f03446998d4a7b6e42c7394` | Keep | Widget operations and owner and policy guards. |
| `tests/src/Communications/ActionOwnerGuardTest.php` | `004e16a80cd8b14e0ffdf2e6f2a023482d4f8548` | Keep | Dataset covers distinct action entry points and scope modes. |
| `tests/src/Affiliates/Unit/AffiliateCommissionTemplateModelTest.php` | `5d4aa4f455e488936ff900bcc61a46339dc40331` | Consolidated | Assert default scope and default lookup using the same rows. |
| `tests/src/Affiliates/Unit/AffiliateReportServiceTest.php` | `9af9a6875a5ba39a6eeb35f93afc79ccbf78bc56` | Keep | Separate attribution, currency and traffic filtering invariants. |
| `tests/src/Orders/OrderPaymentTest.php` | `d2d263d6da1783b3ee69ab1028258131d3e56d83` | Consolidated | Assert order relationship in existing creation fixture. |
| `tests/src/Vouchers/Unit/Compound/Matchers/AttributeMatcherTest.php` | `a0f4efc8d25a12cf05aa8fd0232bb47715573309` | Consolidated | Remove partial serialization assertion already covered by exact serialized array. |
| `tests/src/Vouchers/Unit/TieredVoucherConditionTest.php` | `3b68f508bf9d4b2ce51209c82e77803f3a2ee306` | Consolidated | Combine construction, name and voucher accessors. |
| `tests/src/Checkout/CallbackTokenHardeningTest.php` | `af42abe620d7da7ae73e999d219ded398db9e4ad` | Keep | Replay, expiry, authorization, lock and malformed issuance tests. |
| `tests/src/Inventory/Feature/CheckoutReservationConcurrencyTest.php` | `bc76a45bb7e580ac9ec84393ea8954b01c2ec7c7` | Keep | Concurrency scenarios are distinct; SQLite-specific harness requires separate PostgreSQL migration review. |
| `tests/src/Affiliates/Integration/UplineFlowTest.php` | `42f1e624bb5ef7ff8ed3b39d5fec31797f4dee35` | Keep | Network hierarchy, sales, rank event and active downline calculation. |

| `tests/src/Chip/Unit/Services/SubscriptionServiceTest.php` | `0abb0e078a50af3ce9edf4e0bc084583af2ec448` | Keep | Distinct subscription provider configurations, validation and idempotency precedence. |
| `tests/src/FilamentChip/Feature/AdminHardeningTest.php` | `d3f9ac3c584fd49ad9144a93a2c90c66788d1eaf` | Keep | Independent owner isolation, export safety, filtering and query budgets. |
| `tests/src/FilamentProducts/Integration/WidgetsAndPagesTest.php` | `6556094d9e02880f10bb0c62b3874e0138112a6c` | Keep | Distinct rendered widget, query and product page contracts. |
| `tests/src/Checkout/CheckoutServiceProviderTest.php` | `252c1b78c1d169c2d71111bd36499061e3d971c2` | Consolidated | Assert each configuration exception on one invocation, including message details. |
| `tests/src/Checkout/ResolveCustomerStepTest.php` | `791b2963794ac4162b798659f9cd71788fef3a7d` | Keep | Independent identity resolution, contact source and address mapping paths. |
| `tests/src/Chip/Feature/WebhookHandlersIntegrationTest.php` | `852077ad41287296274b253fb06c617fb0873717` | Keep | Independent webhook handling, status transitions and failure precedence. |
| `tests/src/Chip/Unit/Testing/TestingUtilitiesTest.php` | `f3b6162a3345f3ddf9b8191fd9f58a7972763e31` | Consolidated | Fold payment and history checks into existing payload fixtures; assert amount in builder test. |
| `tests/src/Docs/Feature/DocRenderServiceTest.php` | `14fd0b30afd964646842d93a3e841df0db5d28c0` | Keep | Distinct rendering, security, share lifecycle, cache invalidation and render race. |
| `tests/src/Addressing/Actions/SyncAddressAreaAssignmentsActionTest.php` | `a27d69575f2c17a2265c79fa2f646d10377bc0db` | Consolidated | Use the same persisted assignments to verify creation and empty-map removal. |
| `tests/src/Affiliates/Unit/AffiliateProgramMembershipTest.php` | `5ec74220c65ab9e2ef36e96cd6dd6b9547e58673` | Keep | Distinct persistence, approval, expiry, tier boundaries and administration paths. |
| `tests/src/Chip/Unit/Webhooks/WebhookRetryManagerTest.php` | `71fa2b45aaee9b84c879cfdf232bb8d68dd84e58` | Consolidated | Remove purported exception test that only repeats a weaker failed-result assertion. |
| `tests/src/Cart/Unit/Storage/InMemoryStorageContractTest.php` | `0118c8bd93ce4c0da5ca2c16fbedc46426cf0a71` | Keep | Independent revision and cleanup contracts across both storage doubles. |
| `tests/src/Signals/Feature/Engine/SignalsEngineIdentityBoundsRaceTest.php` | `6c1d2517cea8daad05b0b6a99d484e514fe49d73` | Keep | Distinct actual database races, isolation levels and caller retry. |
| `tests/src/Checkout/PaymentAttemptRevisionFenceTest.php` | `b5c965cb65cdb7edef10745eb22f621486e13951` | Keep | Distinct stale result, revision fence, event ordering and persistence veto paths. |
| `tests/src/Jnt/Feature/WebhookEndpointTest.php` | `e036f55a68f9a5963c629ebf1e96a3106b9b1470` | Keep | Provider signature, payload, optional fields, logs and replay security. |
| `tests/src/Cart/Feature/Conditions/DynamicConditionsTest.php` | `fa833f3b749769d44fafe980ae72bc4f1e753920` | Consolidated | One volume condition lifecycle covers activation and removal; remove equivalent threshold variant. |
| `tests/src/Addressing/Geography/PostalCodeLookupKeysTest.php` | `d2afac06f0adb8c920f8916fd042250e4c68d650` | Keep | Country-specific normalization and bundled-code integrity. |
| `tests/src/Vouchers/Unit/VoucherValidatorTest.php` | `b644acbcd7eab5a6eb0478b254b1f43f87addbda` | Keep | Distinct validation reasons, targeting, currency and guest boundaries. |
| `tests/src/Checkout/DataObjectsTest.php` | `47ed8ee648c15792629659bdd0a35d24aed81ed7` | Consolidated | One exact client payload already verifies absent phone and address. |
| `tests/src/Affiliates/Unit/AffiliateAttributionModelTest.php` | `18d7f1adfd039d11cb878a1e11add2069e7f179d` | Consolidated | Merge identity lookup into creation; remove empty conversion query that exercises no relationship. |
| `tests/src/Affiliates/Unit/AffiliateDataDtoTest.php` | `690fdfb5f9a823b33f3c06aeaf3a206952fe3102` | Keep | Distinct DTO defaults, formatting, encoding and architectural constraints. |
| `tests/src/Events/MixedScopeFreeTicketOrderCapacityTest.php` | `f16d31e90e446f841df4b218886df170043a196b` | Keep | Independent scope capacity, paid bypass and registration side effects. |
| `tests/src/Signals/Unit/Services/SignalsDashboardServiceTest.php` | `fbd2c451d6d6877945145e5c2577c5f60bf0dd21` | Keep | Tenant metrics, explicit global access and rollup-only query contract. |
| `tests/src/Customers/CustomerNotePolicyTest.php` | `8c2ff8ea2ec432031d40ae4bdc01574c605077bb` | Keep | Distinct permissions, missing identity and tenant checks. |
| `tests/src/Chip/Unit/Testing/WebhookSimulatorTest.php` | `556aecd91321436253006260dd06dd8871edf1c8` | Keep | Separate simulator API methods, payload types, owner propagation and runtime dispatch. |
| `tests/src/Affiliates/Engine/AffiliateCreativeConcurrencyRaceTest.php` | `b890ddda65e321fbb4f2c921f8be4335faf19fef` | Keep | Distinct concurrent shared/exclusive locks and media replacement. |
| `tests/src/Shipping/Feature/Models/ReturnAuthorizationTest.php` | `2fbf038f526b76007e792ec23da9c87b80d358bc` | Keep | Separate lifecycle helpers, shipment linkage, deletion restrictions and expiry. |
| `tests/src/Docs/Feature/DocWorkflowTest.php` | `7ecd83099068b1a3a342fb7b74df547b403b47cc` | Consolidated | Verify ordered steps then cascade deletion against same workflow. |
| `tests/src/Orders/RefundSpecifiedPaymentResolutionTest.php` | `33833d04d320ed607615a465c9e5a954c32a14ea` | Keep | Distinct stale/forged payment identity, owner isolation, receipt capacity and immediate refund. |
| `tests/src/Inventory/Unit/Services/LocationTreeServiceTest.php` | `48f0d0a38db17fb426f3aa438afbbfd132a83324` | Keep | Independent tree projections, movement validation, hierarchy integrity and rebuilding. |
| `tests/src/Rewards/Core/RewardRuleValidationTest.php` | `904d74deed2624d160056e07285bb8fe1ad79e49` | Keep | Independent validation shapes, amount bounds, exact messages and publication contracts. |
| `tests/src/Affiliates/Integration/FraudDetectionTest.php` | `ae2480a150790643c0f197e6c1d589b907cbd32c` | Keep | Separate fraud signals, clean paths, aggregation and threshold behavior. |
| `tests/src/Feedback/FeedbackAuditRegressionTest.php` | `de9bf34c29af89e6654b1e6782a84f1a0e8ad25c` | Keep | Independent database uniqueness, ownership, veto and rollback regressions. |
| `tests/src/FilamentAffiliates/Unit/CreateAffiliatePayoutPageTest.php` | `4c78a94183bc90ef46d2671a7212a2f97fe5b607` | Keep | Independent money reservation, owner validation, tampered fields and net-positive amount boundary. |

| `tests/src/Inventory/Unit/Models/InventoryCostLayerTest.php` | `b5be1a7315ce2920927341e4f6ddd62f0619eb71` | Consolidated | Combine remaining quantity and consumption predicates; assert exact selected layer identity and both monetary values. Retain owner denial and consumption boundaries. |
| `tests/src/Inventory/Unit/Models/InventoryValuationSnapshotTest.php` | `c76af866c4ba22fa6f5980ef1d8c42d78d96c5f4` | Consolidated | Share location, costing and date fixtures; assert exact scope results and combine positive, negative and missing variance checks without losing percentage boundaries. |
| `tests/src/Jnt/Unit/Enums/EnumsCoverageTest.php` | `3dbd701a237edd77b7735eb57e8dbc358cfa5b8f` | Keep | Distinct carrier codes, labels, descriptions, categories and status predicates; preserve external contract assertions. |

| `tests/src/Events/ScopedSyncActionsTest.php` | `25adbf69fef919ee7f460274ba53dd0bdcce396e` | Consolidated | Combine empty and out-of-filter role rejection on one existing involvement; assert typed failures and unchanged row identity after each. |
| `tests/src/Inventory/Unit/InventoryBatchTest.php` | `34e08f1f87099d99cee3881e73a90c7a0f9d1f6e` | Consolidated | Share relation, expiry accessor/method and null expiry fixtures; retain exact expiry and stock mutation boundaries. |
| `tests/src/Inventory/Unit/InventoryBackorderTest.php` | `4cfec3caba1c69e8ad56bbdf099a785836b63489` | Consolidated | Share relation and open/pending scope fixtures, assert exact IDs and combine closed/fulfillable predicates; preserve separate lifecycle transitions. |

| `tests/src/Cart/Unit/Traits/ManagesBuyablesTest.php` | `248fcea42c709255f67e03fed255af83020006f9` | Consolidate | Share add/get/remove and explicit quantity/attribute fixtures; retain stock, currency, owner and canonical attribute failures. |
| `tests/src/Checkout/ProcessCheckoutPaymentNotificationTest.php` | `ef18f6f0c01e1c6569ab4851d8134de917a5f0a8` | Consolidate | Share the never-invoked callback mock for missing and unknown references; retain status, provider and replay boundaries. |
| `tests/src/Customers/AddressPolicyTest.php` | `71d48af7e9f9d087e9ae687ce9e7265c9ef7669d` | Consolidate | Remove unrelated customer fixtures and combine permission controls in explicit global scope so denial cannot be masked by missing owner context. |
| `tests/src/Cart/Unit/Services/BuiltInRulesFactoryTest.php` | `931ca77f1a94a385757ff438c17fa725aac368e8` | Consolidate | Share complementary rule setups and remove redundant item-level quantity predicate; preserve flat metadata context and total threshold. |
| `tests/src/Cart/Unit/Collections/CartConditionCollectionTest.php` | `fbee2934d6117a88845c247f128a9b373d9fdb77` | Consolidate | Combine add/remove and discount/charge presence and filtering; remove overwritten duplicate fixture keys; preserve monetary and target cases. |
| `tests/src/Rewards/Ledgers/RewardAwardLifecycleTest.php` | `0ff5461ee55d60a279b10f9169da1585ceccd1a4` | Keep | Distinct audit timestamps, actor authority, financial readiness, recognition, award reversals and dispute accounting. |
| `tests/src/Events/EventSubmissionSessionLinkTest.php` | `fa37ac5e66f55d97db42b4027903e559a203a8d8` | Keep | Distinct target and occurrence ownership, global/disabled contexts, orphan deletion and session cascades. |

| `tests/src/Inventory/Unit/Reports/InventoryKpiServiceTest.php` | `798b86f4816ce1d981de874b336f5d92796fe14a` | Consolidate | Share turnover and days-on-hand fixtures; assert exact 0.5 turnover, 60 days and location-specific depletion. Remove simple SKU counts covered by stronger combined classification. |
| `tests/src/Inventory/Unit/Services/BackorderServiceTest.php` | `744710ce6444cad73da7c53c38aea5b9a3b06641` | Consolidate | Share open and global backorder query fixtures with a distinct other item, verify exact IDs and priority allocation amounts. |
| `tests/src/Inventory/Unit/Traits/HasLocationHierarchyTest.php` | `d7170f9f16707441b6f9eb5109f8a286f833c05a` | Consolidate | Share persisted hierarchy fixtures across ancestry, sibling, leaf, root, breadcrumb and scope assertions; keep owner isolation and mutation tests. |
| `tests/src/Jnt/Unit/Services/WebhookServiceTest.php` | `0856744f5db82a6ebbcf157df8bee6999e59aa80` | Consolidate | Verify response fields, UUID format and uniqueness together without changing carrier wire values or signature rejection cases. |
| `tests/src/AffiliateNetwork/Unit/Services/OfferManagementServiceTest.php` | `a2004f5db220abddf133cecd51841074452eb245` | Consolidate | Assert default draft in required-data creation; identical mirrored-offer fixture already tests approved application with absent source program. |
| `tests/src/Inventory/Unit/Services/SerialServiceTest.php` | `3d5e0a860877e0289e3fbe3411e7e4191547e78b` | Consolidate | Share serial lookup and history fixtures; retain unsellable conditions, stale state, rollback and separate lifecycle transitions. |
| `tests/src/Events/SiblingSessionParentCapacityTest.php` | `8e0513eca6d56f6f6f14d2080065ad7ed1ce223e` | Keep | Separate aggregate capacity, direct bookings, null bounds, cancellation, rollback, owner and parent lock order. |
| `tests/src/Rewards/Core/RewardPreviewTest.php` | `80990c124ce973a60aab2b977dee123896774c18` | Keep | Distinct rule eligibility, identity, enrollment, version, lookback, hold, and malformed-input cases. |
| `tests/src/AffiliateNetwork/Feature/BugFixRegressionTest.php` | `be2d320249034d924e7bca252683dee56b09ae49` | Keep | Distinct pending reversals, reconciliation, coupon key partition, real SDK bridge, authentication order and deletion cascade. |
| `tests/src/Affiliates/Feature/AffiliatePurposeExclusionTest.php` | `a2e6f8dac3e5507cb4bb982c93cab3dc870a14e5` | Keep | Independent payout, rank, upline, conversion maturity, bonus and leaderboard financial exclusion boundaries. |

| `tests/src/Events/EventCheckInServiceTest.php` | `885962617957248131a6fc983b97173cd4bd919b` | Consolidate | Participant identity, occurrence inference and idempotent check-in share the same fixture. |
| `tests/src/Affiliates/Unit/SpatieTaxWorksheetWriterTest.php` | `a83bdb12060e5b41cca062e8a7e76ed444003184` | Consolidate | Share document generation and content fixtures while retaining uniqueness, privacy, masking and renderer boundaries. |
| `tests/src/FilamentGrowth/Feature/RegressionTest.php` | `4e76ce8c24884db3062ae167185267aec63c25c0` | Consolidate | Direct settings write denial already exercised by both owner-enabled and disabled dataset cases. |
| `tests/src/Products/CompositeVariantCompositionTest.php` | `7ccc8c7e9056a0650304db047bba668739171a5e` | Keep | Distinct graph pricing, shipping, ownership, publication and deletion boundaries. |
| `tests/src/FilamentAddressing/RegressionTest.php` | `4b940199013a158349d236928280da3a9a073267` | Keep | Distinct model overrides, actual import, caches, queries, permission and active-area behavior. |
| `tests/src/Products/NestedCompositePackageTest.php` | `7cd2393bf7835013388a460205fe24547f195993` | Keep | Distinct nested quantity, pricing, stock, rollback, provenance and query-budget cases. |
| `tests/src/Signals/Feature/Engine/SignalsEngineDeliveryRaceTest.php` | `a89153805a4186b92d206854e03ad6fc1d28f4bf` | Keep | Real concurrent terminal-state and paused-transport regressions. |
| `tests/src/Checkout/CanonicalTaxSnapshotTest.php` | `0e7570b764cdbd6a72f080bddcda2a85bae6555b` | Keep | Distinct canonical allocations, payment validation, jurisdiction and memoization. |

| `tests/src/Products/OwnerScopingTest.php` | `6cc9645314363b33002a2396c978ec71ce7e787d` | Consolidate | Share category product relationship and correlated count fixture, retain both access checks. |
| `tests/src/Inventory/Unit/Models/InventorySerialTest.php` | `a1b6d075c70a10df1d5109b01356b64831b66cee` | Consolidate | Combine serial creation, relationship, warranty, status scope and transition assertions without losing distinct outcomes. |
| `tests/src/FilamentAddressing/AddressFormSchemaTest.php` | `7f22babc16e7e506f075d6af9639b3deafea2011` | Consolidate | Share district narrowing and fallback fixture. |
| `tests/src/Inventory/Unit/Reports/MovementAnalysisReportTest.php` | `0cc77587cbfce19c42b3c82f16f8c2b7cf35d960` | Consolidate | Move schema assertions into existing populated report tests; eliminate conditional assertion that could pass vacuously. |
| `tests/src/CashierChip/Feature/SyncChipPurchaseStatusTest.php` | `ae761d07f7e383b897b65606c357190428342457` | Keep | Distinct payment success/failure dispatch and reconciliation/late-payment accounting outcomes. |
| `tests/src/FilamentAffiliates/Unit/UpdateAffiliateFraudSignalStatusActionTest.php` | `ac68cffda3a8ad07c6555c629c62cad05ef76cfb` | Keep | Distinct authorization permissions, cross-tenant denial, review metadata and payout accounting. |
| `tests/src/Checkout/CheckoutCompensationTest.php` | `9166bad6fdb1a0540154c47de2ba07c8003cab51` | Keep | Reverse-order compensation, rollback audit and provider refund uncertainty/retry. |
| `tests/src/Affiliates/Unit/OrderCommissionAttributionListenerTest.php` | `3d6d2b14b2d4b3e2e9cc2e8da230b3bf681a1682` | Keep | Distinct commission scope, key namespaces, frozen attribution, zero values and replay accounting. |

| `tests/src/Affiliates/Unit/ServicesTest.php` | `d5903ae7a00e3286be868604551073c7f0f0daa9` | Consolidate | Join, read and leave share membership lifecycle fixture; remove unused writer lookup. |
| `tests/src/Chip/Feature/CommandsFeatureTest.php` | `b45177e1ca5c60713698804b04eaaf0d840a8bb7` | Consolidate | Verify dry-run, declined confirmation and confirmed deletion in order on one persisted webhook. |
| `tests/src/Shipping/Feature/Models/ShippingZoneTest.php` | `f3dbd74bf064ac6c28df73962e861330cfb681e1` | Consolidate | Include absent state, postcode and address coordinates in corresponding zone match tests. |
| `tests/src/Inventory/Unit/Services/DemandForecastServiceTest.php` | `5d8cb270e54a62116d7e3779f9ada46520ce202b` | Consolidate | Share zero-loss accumulation, constant-history and insufficient-history fixtures; retain separate trend and variability assertions. |
| `tests/src/AffiliateNetwork/Unit/Services/CreativeMirroringTest.php` | `44419cf3be82ff79da2b15efad1a0a78d400d5cc` | Keep | Distinct creative mirroring, atomic rollback, SSRF boundaries, local/remote assets and rate locks. |
| `tests/src/FilamentAddressing/AddressAdminCapabilitiesTest.php` | `74bd94c35071f144a3df503f469eb4db42e0ee95` | Keep | Mounted actions, immutable identities, country validation, cross-owner and navigation safety. |
| `tests/src/Events/SyncPrimaryEventOccurrenceActionTest.php` | `304293c19944220c83c00d5722a1b54213d4ad17` | Keep | Distinct lifecycle status, nullable end, timezone, audit, reschedule and forged-owner guard. |
| `tests/src/Shipping/Feature/Services/ShipmentServiceTest.php` | `8af7062757754f49cd1bf50f075835693055d981` | Keep | Separate shipment creation, transition and carrier boundaries including negative guards. |

| `tests/src/Products/Policies/PolicyTest.php` | `137c12db1d1259941e9d0e4899ba4db392830e53` | Consolidate | Share user and policy fixtures for list/create, retain both permissions and record-level denials. |
| `tests/src/Tax/Unit/Services/TaxCalculatorTest.php` | `0b6a2cdc08e1b8ec829189dd9fd5d774c68baf51` | Consolidate | Unknown-zone zero behavior is strictly subsumed by the earlier fallback test including null IDs. |
| `tests/src/Cashier/Unit/BillingOwnerScopeTest.php` | `2248515903d7a4448b7a59cb2dccf7710166a8aa` | Consolidate | Share identical native-model and gateway override configuration while preserving enforcement assertions. |
| `tests/src/Vouchers/Unit/ActionsTest.php` | `6d73f4ea0febb8dc352b52158c26cea3d35183a8` | Consolidate | Preserve action return contract in compound voucher test; claim metadata and code normalization in wallet test. |
| `tests/src/Tax/Postgres/TaxReferenceLockConcurrencyTest.php` | `407fab2e25925ae5cfc22f012609ec5a96a43df6` | Keep | Distinct PostgreSQL two-connection lock/rollback/delete and lock order checks. |
| `tests/src/Signals/Unit/Services/GoalsReportServiceTest.php` | `e98ef8d80ee206ee1e19e97d4b498533fdcc1f22` | Keep | Distinct owner safety, typed filters, write validation and malformed persisted condition handling. |
| `tests/src/Jnt/Feature/WebhookHardeningTest.php` | `e77c8773adf6f932844680af2dbc367ace9c7441` | Keep | Distinct ASCII/multibyte payload boundaries, queue parsing, replay, owner and stale identity checks. |
| `tests/src/Shipping/Feature/Integrations/PackageUnitWorkflowTest.php` | `8b98022ac084e2ca35ab50e28cdccefd0479acd4` | Keep | Independent package shipment, return/refund, idempotency, multi-payment and carrier uncertainty. |
| `tests/src/Addressing/Support/AddressFormatRendererTest.php` | `17a82bfaa4b9652e397228149daef78f0a4f5cca` | Keep | Country-specific formatting, grammar errors and summary operation boundaries. |

| `tests/src/Vouchers/Unit/BundleVoucherConditionTest.php` | `b97aab9bea244488c2d44f87c867c3e83a32d546` | Consolidate | Shared bundle fixtures retain value, eligibility, missing products, discount and description assertions. |
| `tests/src/Addressing/Support/CountryAddressLabelTest.php` | `b9b01fa82d8c09fbdf2b455f862890a491364a0c` | Consolidate | Three standalone labels already asserted in request cache and scope tests. |
| `tests/src/Shipping/Feature/Drivers/ZoneBasedShippingDriverTest.php` | `03fc7ef512a9fbf63c98dd8b2040c4d3513cc2ad` | Consolidate | Shared capability, rate and address validation fixtures retain all assertions. |
| `tests/src/AffiliateNetwork/Unit/Services/OfferImportServiceTest.php` | `247bd7c71827de81b0d0e79326a0547679bd6fab` | Keep | Distinct remote precedence, partial import, locks and manual persistence. |
| `tests/src/CompositeCheckout/CompositePackageCheckoutTest.php` | `0ddf70c63aee521fd4deadd733649c20c553b93b` | Keep | Distinct package inventory, shipping, price and payment boundaries. |
| `tests/src/Signals/Feature/Engine/SignalsEngineSessionRaceTest.php` | `fe75aeced40a26921d2713075849dfd6a1fc5728` | Keep | Real concurrent session and lock regressions. |

| `tests/src/Inventory/Unit/Services/ReplenishmentServiceTest.php` | `a7a23cac8254c982147564fd3b7b7823a5b287e8` | Consolidate | Shares pending and critical suggestion fixtures and asserts exact IDs. |
| `tests/src/Affiliates/Unit/AffiliateConversionModelTest.php` | `4c1c78485dc953a0e1c9bd129da2d0d75eb711aa` | Consolidate | External reference already verified on persisted approved record. |
| `tests/src/FilamentGrowth/Feature/PolicyAccessTest.php` | `9b6110dcc20e9da0a7e24b27aacf8a18410a56fa` | Consolidate | Shared experiment and variant authorization fixtures retain resource assertions. |
| `tests/src/Cashier/Unit/StripeHardeningTest.php` | `d8d6a93f50c8b2c9569bdcc8156e54b112cf7df9` | Keep | Distinct provider endpoints, canonical customer and refund owner boundaries. |
| `tests/src/Inventory/Unit/Listeners/CompositeInventoryDeductionTest.php` | `d7fa223852b22ca8a15fbb64f41d09a9558c9020` | Keep | Idempotence, immutable identity, recalled batches and rollback. |
| `tests/src/Rewards/Ledgers/RewardManualPayoutLifecycleTest.php` | `be06062c9bea1ec2add4debab0271706bb7ea137` | Keep | Native cash settlement, missing operation or confirmation and frozen terms. |
| `tests/src/FilamentVouchers/Unit/AffiliateReportingContextResolverTest.php` | `bc4af2502f5fe6a0866b0f53a9ffb8df4751f6d1` | Keep | Distinct reporting fallback, autoload, filtering, guard and UI contracts. |
| `tests/src/Customers/CustomerResolverTest.php` | `bd71e97efed18ed8824e7e8216d51cdc05c4c069` | Keep | Guest identity, contact normalization, merge and owner isolation. |
| `tests/src/Jnt/Unit/Services/BatchOperationsTest.php` | `3734621789647552f344a0aa42893d4bdfa61b66` | Keep | Distinct batch APIs, partial failures, owner context and end-to-end response composition. |

| `tests/src/Addressing/Actions/SaveAddressAreaActionTest.php` | `d9a804d0e767d439198ed81d254cdeafbb0aad43` | Consolidate | Shares activation creation and update fixtures. |
| `tests/src/Chip/Feature/OwnerScopingTest.php` | `907025228517161277b68a1b5798c901d5ffcb4c` | Consolidate | Two duplicate read-isolation fixtures; corrected misleading write-only test titles (no write performed). |
| `tests/src/FilamentChip/Feature/OwnerScopingAndWidgetsTest.php` | `958f3745d2f1e56d02ed29a9d3e841d0842a2c63` | Consolidate | One missing-owner fixture checks all three widget read surfaces. |
| `tests/src/Rewards/Ledgers/RewardBenefitLedgerTest.php` | `953cf3f96f9a9e124b5e1df18026716ac19b0972` | Keep | Distinct stock, grant and points ledger lifecycle boundaries. |
| `tests/src/Inventory/Unit/Services/BatchAllocationServiceTest.php` | `664b9617d9d4188c8604e8bc44731d1504ceabec` | Keep | Different allocation strategies, stock amounts, stale plans and batch mutation paths. |
| `tests/src/AffiliateNetwork/Feature/VoidNetworkConversionTest.php` | `1371a3e83d8f84fde1cf34d2755705db2cc7bb6b` | Keep | Distinct financial reversal, replay and HTTP owner boundaries. |
| `tests/src/Rewards/Ledgers/RewardRoleAttributionTest.php` | `70b91f68675c8eb5c1ddfd55062a182769ffd84b` | Keep | Distinct candidate attribution, role eligibility and milestone behavior. |
| `tests/src/Inventory/Unit/OwnerScopingTest.php` | `a5bb83f08fb9b3985f0c973aad8f5a6f8b588230` | Keep | Owner scope config, override, corruption and mutation guards. |
| `tests/src/Tax/Unit/Services/TaxCalculatorEdgeCasesTest.php` | `bf8514f5453bce4b9bf6400fb1ecec8e193f2d79` | Keep | Independent financial rounding and settings fallback branches. |

| `tests/src/Vouchers/Unit/StackingRulesTest.php` | `4198bb7d0b0451bdaf11c93bbb7e231bbac55297` | Consolidate | Each rule's type and priority now checked alongside existing allowed behavior. |
| `tests/src/Vouchers/Unit/VoucherInputGuardsTest.php` | `4f0b22a94a5b114ffd8af1a844d2fb2bbbbd304d` | Clarify | Alphabet and length assertion cannot prove randomness or uniformity. |
| `tests/src/Jnt/Unit/Webhooks/ProcessJntWebhookTest.php` | `c9e811c87b60b4436956094697ea95f215906696` | Consolidate | Shared webhook event type fixture retains all fallback inputs. |
| `tests/src/FilamentAffiliates/Unit/BulkPayoutActionTest.php` | `365a30c4ea27fee990bd3c539aeb794afbbcfd5f` | Keep | Distinct provider success, rejection, unknown outcome and selection authorization. |
| `tests/src/Affiliates/Feature/OutcomeRedispatchTest.php` | `418001217e64c5e85b2e437c548ad353fba55df3` | Keep | Outcome replay, winner accounting, deadlock retry and rollback boundaries. |
| `tests/src/Vouchers/Unit/VoucherOwnershipAndManualRedemptionTest.php` | `120db5cf87a23781e355fbfc9b5a7bac42ebf4fa` | Keep | Distinct owner override, order scope, redemption guard and batch deletion. |

| `tests/src/Inventory/Unit/InventoryAllocationServiceTest.php` | `42af01a5849a20030fca894cb88f2624ca2719e3` | Consolidate | Shares stock fixture for allocation retrieval and availability; asserts exact identities. |
| `tests/src/Cart/Unit/Models/CartConditionTest.php` | `4a4d895889cba8f322ac01274d0d9de559fde94c` | Consolidate | Removes repeated classification and discount-value checks and duplicate input key. |
| `tests/src/Jnt/Unit/Shipping/JntShippingDriverTest.php` | `963e8147f0538f667bb9945e322349a6f483cdd1` | Consolidate | Combines all carrier capability and identity checks, and method tracking assertions. |
| `tests/src/References/ReferenceIntegrityTest.php` | `c2ff577347f85f354d3218ceb28968aa7b96ed06` | Consolidate | Direct publishing timestamp already asserted in direct draft transition test. |
| `tests/src/Products/AttributeValueIntegrityTest.php` | `18dd24ae1512979d213c5822d0eb2c247e7f8bd6` | Keep | Distinct value constraints, owner boundaries and locale behavior. |
| `tests/src/Jnt/Unit/Builders/OrderBuilderValidationTest.php` | `b5dbba1a01ef9497ce33ff4bf2335cfc270be363` | Keep | Distinct field and order validation boundaries. |

| `tests/src/Affiliates/Unit/ProcessScheduledPayoutsCommandTest.php` | `b50292ee5947fd774ace779f9501cd19950e51c2` | Consolidate | Combines pending status, balance debit and audit event assertions; real command execution supersedes registration smoke. |
| `tests/src/Inventory/Unit/Services/StockThresholdServiceTest.php` | `4531a2a3af63ab1a84dbd5634178ac8314ca9e33` | Consolidate | Shares identical alert dispatch and persistence fixture and maximum quantity boundary fixture. |
| `tests/src/Communications/WebhookTest.php` | `d1f5d3ce636ad3051c28174773492e9c5e13e19d` | Consolidate | Combines accepted response and queued payload verification, plus null audit recorder contract. |
| `tests/src/Affiliates/Unit/ProgramFeatureApisTest.php` | `48206c976549e93d260f649ed4a1572f504ce75f` | Consolidate | Applied timestamp shares approved enrollment; stronger retry test supersedes duplicate ID test. |
| `tests/src/Events/EventSearchDocumentBuilderTest.php` | `d9796f1ae5d123baec2dfa2a700582c0b767c706` | Consolidate | Enabled indexing already proven by three more complete persistence tests. |
| `tests/src/Jnt/Unit/Data/WebhookDataTest.php` | `459e1e014d43265fe705faf7991ad20ef0121021` | Consolidate | Combines empty details and null order ID serialization; empty detail helper assertions. |
| `tests/src/Jnt/Unit/Cart/JntShippingCalculatorTest.php` | `0430322af3deb18b192910a28495c8f06b57fca8` | Keep | Distinct regional pricing, integer rounding, composite item trust and weight cases. |
| `tests/src/AffiliateNetwork/Feature/CreatorPostbackPowerFeatureTest.php` | `82512d97ee8342a1e1bd6aef954240baf34ebfa5` | Keep | Distinct transport security, lease, retry and macro behavior. |
| `tests/src/Inventory/Unit/Strategies/NearestLocationStrategyTest.php` | `cae034c9e77bb065b97b5681ff1e9bfc125b4535` | Keep | Distinct distance, capacity, preference, injection and selection contracts. |
| `tests/src/Jnt/Unit/CarrierSafetyGuardsTest.php` | `28022ae09a91c89c91099bf9a63e800c5053543c` | Keep | Independent carrier security, payload, notification and query guards. |
| `tests/src/AffiliateNetwork/Unit/Services/OfferLinkServiceTest.php` | `676260d105fccad315d2e10fcd54264b2d058298` | Keep | Distinct link options, authorization, identity, attribution and accounting. |
| `tests/src/AffiliateNetwork/Unit/Services/NetworkBooksTest.php` | `5310fdedf62b687f08e0e3545e7b3404ddc4decb` | Keep | Independent ledger balance, reversal, idempotency, fee and cap conditions. |
| `tests/src/Signals/Unit/Services/AcquisitionReportServiceTest.php` | `9107b942400771acb9768e6e9807a02e59824914` | Keep | Distinct owner safety, attribution configuration and historical search cases. |
| `tests/src/Addressing/Models/StateReferenceIntegrityTest.php` | `68d260a68e76a6dcdc1dd2b9a3b298cba23979d5` | Keep | Distinct reference cleanup, owner bypass, snapshots and bounded query regression. |

| `tests/src/Affiliates/Unit/Services/CohortAnalyzerTest.php` | `941f04718afa125ef65b39cd201a7cafb9812892` | Clarify | Remove overwritten canonical value keys while preserving effective fixtures; correct misleading legacy-preference name. |
| `tests/src/Cart/Feature/Database/CartRevisionContractTest.php` | `2471d114b082d8d35609e2d0d88331f1a09784c2` | Consolidate | Combine initial and incremented revision checks on one cart; retain stale and replacement-row guards. |
| `tests/src/Affiliates/Unit/FraudDetectionServiceTest.php` | `f4b6a9e8d4d8f20a5a51693f8331830e6e0ff8f5` | Consolidate | Correct disabled-velocity probe to seed actual hashed key, share risk profile shape and scoring assertions; exact event-count regression supersedes generic dispatch. |
| `tests/src/Affiliates/Unit/MerchantSeamTest.php` | `0610abea8d9780d4ae3f93bb37b2b7cd37a543ce` | Consolidate | Share posting/reconciliation and void/balance/reconciliation fixtures; preserve owner and collision cases. |
| `tests/src/Inventory/Unit/Services/ValuationServiceTest.php` | `8224b7a680fc8370d51e174e0b3cbd930ca49b60` | Consolidate | Standalone unpriced standard quantity assertion subsumed by stronger product/aggregate/snapshot test. |
| `tests/src/AffiliateNetwork/Feature/ReportNetworkConversionTest.php` | `f38d81197f6d32b29c6211f9c39c17571e9d0a01` | Consolidate | Preserve explicit null-engine-touch and posted status in stronger valid-credentials case. |
| `tests/src/Products/OptionParentageIntegrityTest.php` | `526086393125f44eced623b68c416a864a5ff959` | Keep | Distinct lineage, immutable parents, global owner, disabled assignment and cancellation rollbacks. |
| `tests/src/FilamentAffiliates/Unit/RegressionTest.php` | `48e2dfefe77e46a66f799ded028ea0adf3661cad` | Keep | Independent payout restoration, authz, XSS, export, settings validation, owner filtering and report safety. |
| `tests/src/FilamentAuthzScoped/UserAuthzFormTest.php` | `9993a0fdc0856ae07bbae051ca8e83462e7525c3` | Keep | Role mode, active scope vs no team, mutation authorization, resource binding and disclosure boundaries. |
| `tests/src/Rewards/Ledgers/RewardCorrectionSweepTest.php` | `5efb4dca9967f7a02dc1f034217cc722ff96605a` | Keep | Independent explicit correction, queue and CLI surfaces, orphaned owner and tenant-safe financial reversal. |

| `tests/src/FilamentEvents/Integration/ResourceSurfaceTest.php` | `e512e088de2fa62b4d9be2283e6a0302f366b08c` | Consolidate | Manually adding a resource to a vendor panel only tests the vendor method; retain actual resource behavior. |
| `tests/src/FilamentAddressing/AreaAdminCapabilitiesTest.php` | `421a22455a46ae1cad19bb6e45cf6436e44673e5` | Consolidate | Mounted create/edit/delete actions and provider protection already exercise alias action registration. |
| `tests/src/Addressing/Actions/ReferenceExportTest.php` | `8844fae321e84ecd6e41daa6d054c2ce32b759ab` | Strengthen | Assert both relationship and link metadata secrets are excluded from export, using existing fixtures. |
| `tests/src/Events/CreateRegistrationsFromOrderActionTest.php` | `e3dd5d40d0b8908e712aca9fc30d9cbbb5f57c47` | Consolidate | Preserve occurrence ticket identity in the existing paid registration and pass retry fixture. |
| `tests/src/Inventory/Unit/Models/InventorySupplierLeadtimeTest.php` | `c593be7b394048b8ac93a32a76129d0c4c5446b9` | Consolidate | Share persisted model casting and scope fixtures; retain distinct minimum, multiple, overflow and rollback behavior. |
| `tests/src/Inventory/Unit/Models/InventoryLevelTest.php` | `0d1be94584bf2fa9a322a270ad0d08c6a525db26` | Consolidate | Combine stock creation and relationships, available quantity bounds; remove duplicated fixture keys. |
| `tests/src/Affiliates/Unit/RankQualificationServiceTest.php` | `9fe4c470ae45eb9373ab1d039fbdeb5bf1a16dd9` | Consolidate | Share rank transition/history and replay, exact metric shape and amounts; remove redundant batch count and refresh checks. |
| `tests/src/Signals/Feature/AffiliatesIntegrationTest.php` | `c6aceb00cac3456ad38793ce3084f1db499c1b69` | Keep | Distinct attribution, conversion, forged event and duplicate delivery behaviors. |
| `tests/src/Communications/ActionsTest.php` | `40205f8e08c4936bc791bb7caed5af03f0807e8b` | Keep | Independent delivery mutations, suppression lifecycle, owner references and sensitive payload redaction. |
| `tests/src/Affiliates/Unit/AttributionConversionOwnerScopingTest.php` | `7d091f57dcdc11b40b85127cac9d1c43761c8ea0` | Keep | Distinct attribution/conversion owner boundary, corruption, hidden history, statistics and beneficiary locking. |

| `tests/src/Events/CreateEventRegistrationsStepTest.php` | `299c2dd3fb5d13dd8baca367a559a45242f29e7f` | Consolidate | Removed duplicated purchaser contact-method fallback; broader snapshot test verifies email, phone and multiple participants. |
| `tests/src/Membership/Unit/RegressionTest.php` | `902eb8ccfd981fbcb159b8d692b15006606091b3` | Consolidate | Merged pre-expiry validity and persisted expiry checks; corrected misleading test names. |
| `tests/src/Products/Actions/ProductActionsTest.php` | `a6d6d78269dde71bf374634996e43202fea9e69e` | Consolidate | Combined identical draft activation scenarios, retaining publication and exact event count. |
| `tests/src/Signals/Feature/IngestionTest.php` | `6aac2d46fc42b866abe109d957774918e9fb3a22` | Consolidate | Corrected name: fixture submits no client idempotency key; repeated-event semantics remain covered. |
| `tests/src/Vouchers/Unit/VoucherWalletTest.php` | `8a4b9fc048ecce7c7519a9c8e9f9163b90890ab5` | Consolidate | Combined identical active/expired fixtures; retained both expiry and eligibility checks. |
| `tests/src/FilamentAffiliates/Unit/ProcessAffiliatePayoutTest.php` | `878957c7370d351c104c2d4cf08ac08384964a46` | Keep | Distinct payout authorization, provider results, stale-response fencing, integrity and override paths. |
| `tests/src/Rewards/Ledgers/RewardLedgerClosureTest.php` | `7a005491d2de3e238635b6b1fc6e9cf3ffc841c5` | Keep | Distinct reservation, debit and refund identity, frozen rules, corrected milestone and merit overrides. |
| `tests/src/Cart/Feature/Engine/CartMergeSourceRaceTest.php` | `8e2d8c4486e7c21dcd6eb21452fb5b7f3333018d` | Keep | Independent real PostgreSQL races for source mutations, recreation and competing consumers. |
| `tests/src/CashierChip/Unit/RenewSubscriptionsCommandTest.php` | `18ffa2e8b9f6a4e0f372bc9c5786f797c1dd8380` | Keep | Distinct charge quantities, zero and unknown prices, lease claims, token selection and transport recovery. |
| `tests/src/Persons/PersonIntegrityGuardsTest.php` | `1019bc1b3cdccc21c6a1c7fcfc9c0b448f924129` | Keep | Independent validation, ownership, stale order, cancellation and atomic deletion guards. |

| `tests/src/AffiliateNetwork/Feature/PowerFeatureEndToEndTest.php` | `e85d0d67096b4cc1a20ee73477bf3487b6e85555` | Consolidate | Corrected reversed test description; assertion explicitly expects no restriction violation when country is unspecified. |
| `tests/src/Shipping/Unit/Services/ShippingZoneResolverTest.php` | `c961ba6534064708f406ca41ea3f79b60d073eea` | Consolidate | Combined identical matching-address and cache fixtures; retained identity, type, name and invalidation assertions. |
| `tests/src/CashierChip/Integration/SubscriptionIntegrationTest.php` | `57243f9026115c84a4d3aa79f587080f9be7d3eb` | Consolidate | Consolidated swap, missing-coupon and empty-history checks while preserving every original API assertion. |
| `tests/src/Inventory/Unit/Models/InventoryLocationTest.php` | `c67532a628cbe2a09306f90b8c943237973ed9a7` | Consolidate | Combined default identity, persisted idempotency and regular-location distinction. |
| `tests/src/Inventory/Unit/Traits/HasSerialNumbersTest.php` | `30a1a6b62e66cf0aa1447eaeccbb19ff5a64b637` | Consolidate | Merged matching and absent serial lookups with corresponding boolean checks; retained independent inventory filters and accounting. |
| `tests/src/Cart/Feature/Migration/MigrationTest.php` | `6dd8b39fab8337c4b6cbb3f6df0623057ea65868` | Keep | Distinct merge strategies, configuration fallback, event metadata, login listeners and owner boundaries. |
| `tests/src/Signals/Unit/Services/ConversionFunnelReportServiceTest.php` | `3c58abb44df50daa098fdc09777d99f10b59d540` | Keep | Separate tenant isolation, segmentation, configurable primary outcome, saved definitions and sequential window cases. |
| `tests/src/Cashier/Unit/OwnerScopedQueryTest.php` | `6e58e2f80c135bd40290b5cc064c60fd2923aec7` | Keep | Distinct scope configurations, native and billable mapping, tuple qualification and fail-closed paths. |
| `tests/src/FilamentCart/Feature/RegressionTest.php` | `fde0f282de7dc34ccef4428a247ed464612104c1` | Keep | Independent UI access, URL security, notifications, caching, owner checks and query budgets. |
| `tests/src/FilamentAddressing/PostalCodeAdminCapabilitiesTest.php` | `18bb05227d6cc318f9a6aeb82470e319e76e3f22` | Keep | Distinct importer, exporter, mounted UI, identity lock, authorization, read-only and model overrides. |

| `tests/src/Inventory/Unit/Services/SerialLookupServiceTest.php` | `073020649ec7f7f17a707f6f8a432eff3e43164a` | Consolidate | Combined exact and missing lookup contracts, and identical model/batch fixture; preserved distinct lookup APIs. |
| `tests/src/Vouchers/Unit/VoucherScopeAndCheckoutTest.php` | `ecb2decf847b25374da4c5134c0f6e4f21572204` | Consolidate | Combined identical wallet and expiry fixtures, retaining snapshot identity and database live-scope assertions. |
| `tests/src/Products/CollectionModelTest.php` | `4c129e3c2096c88df633077e54b7f49dcaaaaa92` | Consolidate | Replaced four permissive positive-only filter assertions with exact inclusion/exclusion checks; removed tautological count >= 0 test. |
| `tests/src/Products/AttributeModelTest.php` | `7e50441202b82a7a50480d9b479a08e07900d40e` | Consolidate | Combined casting/serialization and options helpers; scopes now assert both inclusion and exclusion. |
| `tests/src/Affiliates/Unit/PerformanceBonusServiceTest.php` | `f14f342631bab5032c0acaf1053c8369915b3b2d` | Consolidate | Existing replay test verifies successful award count; exact empty-array check subsumes standalone type assertion. |
| `tests/src/Signals/Feature/SignalModelOwnershipTest.php` | `40997be720fe82dcf5d4f48f6700f1900503ed0b` | Keep | Independent owner boundaries, property mismatch, immutable relations, dangling references and batch authorization. |
| `tests/src/FilamentCart/Unit/Services/CartConditionBatchRemovalTest.php` | `5f121bb81aeaa3b69f1e9527ef4e6cae60382574` | Keep | Separate success, load and sync failures, identity collision, stale snapshot and global context scenarios. |
| `tests/src/Rewards/Ledgers/RewardPointsLedgerTest.php` | `c946978d3c13aca2e21e465e11a0aa6ffebd828b` | Keep | Distinct point lot, expiry, reservation, refund, foreign identity, query budget and rollback paths. |
| `tests/src/Checkout/ThirdPartyPaymentGatewayTest.php` | `58a0d22cb961167d7a4555d8159080e977ed77f9` | Keep | Independent adapter discovery, boot, callback, signed webhook, settlement and frozen customer contracts. |
| `tests/src/Customers/PoliciesTest.php` | `07ba68e1e18c8a3c2f581696ecdd49caa364d693` | Keep | Separate permission checks and fail-closed authorization for customer and segment operations. |

| `tests/src/Products/HasAttributesTraitTest.php` | `191c76c149c2ad83ebc856ad7440889e85af912b` | Consolidate | Combines attribute lifecycle assertions and makes code filter non-vacuous. |
| `tests/src/Affiliates/Unit/AffiliateProgramModelTest.php` | `64f919dd7d5f68ca2a05d3524ab8fdb5111bdf33` | Consolidate | Reuses program creation, membership and ordered tier fixtures. |
| `tests/src/Chip/Unit/Builders/PurchaseBuilderInterfaceTest.php` | `489473970626dc3f195636f7b58db09b26ddb3d7` | Consolidate | Identical checkout fixture retains notes omission and provider total fields. |
| `tests/src/AffiliateNetwork/Feature/AttributionDecisionTest.php` | `52323b814f764743484b04549e53dec6752ac2e9` | Clarify | Corrects misleading title to match revenue preservation assertions. |
| `tests/src/Inventory/Unit/Services/BatchServiceTest.php` | `ef0b7ae9d6931a1d3c5b3e573c23548bc84def26` | Consolidate | Combines positive and negative batch number lookup. |
| `tests/src/Checkout/VouchersAdapterTest.php` | `aa23e7529c211dac6b79226975ab835c79fc29ed` | Keep | Distinct live and frozen vouchers, identity, event, commitment and monetary boundaries. |
| `tests/src/Checkout/FrozenBillableIdentityTest.php` | `eaf492d6b73b5fc5977600295d0892a2cadc0129` | Keep | Distinct native, guest, owner, morph map and frozen identity protections. |
| `tests/src/AffiliateNetwork/Unit/NetworkSeamTest.php` | `8feec32662bef2ad2f35003f0f31a25ea9cb2f43` | Keep | Architecture seams, adapters, eligibility, reconciliation and standalone identities. |
| `tests/src/Orders/RefundPaymentCapacityTest.php` | `f8693941761417202002ea6b6ff16ad64388cd6e` | Keep | Independent monetary capacity, allocation, idempotency, events and currency cases. |
| `tests/src/FilamentRewards/RewardAdminAuthzTest.php` | `604ace3e1e1bd9ea2bd1e182c920d20de937be21` | Keep | Separate real policy, permissive host, handler bypass and owner isolation checks. |

| `tests/src/Vouchers/Integration/CartIntegrationTest.php` | `930053f616361e1a6f40f26cad2874648360c02a` | Consolidate | Combines applied code and dynamic metadata checks, and removal with metadata cleanup. |
| `tests/src/Affiliates/Unit/UplineServiceTest.php` | `eb62230631b16f5c54c73fd96135ad38353a62e8` | Consolidate | Combines sponsor count and tree stats with existing fixtures; checks empty ancestors explicitly. |
| `tests/src/Chip/Unit/Clients/ChipCollectClientTest.php` | `9dfa5e8930263262be8d095ff478a916c72404cb` | Consolidate | Same POST fixture verifies content type and absence of undocumented idempotency header. |
| `tests/src/Vouchers/Unit/VoucherServiceTest.php` | `27509eb4db74a27ba8c324820d02c5369bcacb14` | Consolidate | Shares existing and missing code lookup fixtures between find and findOrFail. |
| `tests/src/References/ReferenceContributorsTest.php` | `b78020d9ec9d1cf1f233746444b3f8325960c987` | Keep | Distinct role, inheritance, identity, authorization, write guards and query bounds. |
| `tests/src/Checkout/StepFailureObservationFencingTest.php` | `aa925a30196b5f1fbbde8854376974680e2fe7fe` | Keep | Independent callback winner and execution-origin fencing cases. |
| `tests/src/Feedback/FeedbackSubmissionTest.php` | `b5d82f4248e135393ef34964af1f7ec7af6f3608` | Keep | Distinct submission, draft, anonymity, ownership, race and rollback boundaries. |
| `tests/src/Inventory/Unit/Cart/CompositeInventoryCartTest.php` | `214202f42ef0b8369f34bb27667a71539a2a9c4e` | Keep | Separate cart validation, manager allocation, add and checkout listeners, rollback and metadata. |
| `tests/src/AffiliateNetwork/Unit/Services/NetworkLedgerBridgeTest.php` | `379184243d19f10418185ed112d06b432fecc704` | Keep | Distinct fee, currency, settlement, adjustment, reversal and reconciliation accounting. |
| `tests/src/Rewards/Ledgers/RewardPayoutLifecycleGuardTest.php` | `c6dcef74acef33520a86c1a697d41fbe8f5fe55e` | Keep | Independent provider ambiguity, transaction, lease, retry and reversal safeguards. |

| `tests/src/Products/ProductModelTest.php` | `f7afa3caa724a51b3e60c71b11d54f59cd2a84f0` | Consolidate | Combines discount and status helper fixtures; verifies included and excluded scope records. |
| `tests/src/Orders/OrderModelTest.php` | `9dcdf336763a96dc28454c1f91bab94e7f3c885f` | Consolidate | Shares money formatting and full payment fixtures; checks item quantity on existing relationship fixture. |
| `tests/src/Persons/PersonIdentityModelsTest.php` | `76196ad0f27c5ec71f44afdbb0347b0f26d574fb` | Consolidate | Checks enum value on existing title fixture. |
| `tests/src/Tax/Unit/Services/TaxCountryRegistryTest.php` | `ea05440347c2364197b6988e12aaed68d7cb113b` | Keep | Distinct jurisdiction rates, effective windows and catalog coverage. |
| `tests/src/Orders/OrderServiceTest.php` | `74fd1e68507036e08d6798e780cb3987299009f1` | Keep | Distinct creation, cart monetary, owner and payment transition boundaries. |
| `tests/src/Signals/Feature/CurrencyExplicitSignalsTest.php` | `d25a73fed97f641b547696a89e3f991f21f1184b` | Keep | Independent ingestion, aggregation, reporting and alert currency boundaries. |
| `tests/src/Events/RegressionTest.php` | `67846bc82132c5aad4108183cc895aa85089a1fb` | Keep | Separate identity, payload, capacity, cascade and authorization regressions. |
| `tests/src/CashierChip/Feature/RenewalAmountMismatchTest.php` | `f751ed85214a2e03584dc27ce8653f53a4c0d145` | Keep | Distinct frozen claims, monetary mismatch, replay and rollback. |
| `tests/src/Chip/Unit/Builders/PurchaseBuilderTest.php` | `e180877ab4aaee6eec95ba1ec31701b3d141b825` | Keep | Independent provider wire fields, fluent API aliases, quantities and validation. |
| `tests/src/Docs/RegressionTest.php` | `6dfc47cfd6f398ed59e21d9c4cb14092621b98db` | Keep | Distinct numbering, storage, rendering, delivery, security and payment regressions. |

| `tests/src/Affiliates/Unit/AffiliateProgramCreativeTest.php` | `df6e5584b92359676a0fd3cb91a5c62e8606559c` | Consolidate | Checks relationship type and persisted program identity in creation fixture. |
| `tests/src/Inventory/Unit/Models/InventoryReorderSuggestionTest.php` | `592b5c1571ec020981988b20c8150150decfac57` | Consolidate | Shares relationship and enum fixtures. |
| `tests/src/Inventory/Feature/CheckoutReservationServiceTest.php` | `486af81a8a37dbf6cb48573a85f88b5d354a35a3` | Consolidate | Checks persisted commit through find; corrects misleading concurrency label. |
| `tests/src/Cart/Unit/Collections/CartCollectionTest.php` | `5c92a3107e13283c138a2e9581c01d7a5f0c6ca7` | Consolidate | Checks retrieval before removal, exact quantity-filter identities and actual duplicate-name deduplication. |
| `tests/src/Rewards/Ledgers/RewardPayoutCoreTest.php` | `6bf11ed843c43a4378e2b7e05e23d06faae75a05` | Keep | Distinct durable payout, confirmation, replay, binding and payee lifecycle guards. |
| `tests/src/Growth/ProjectExperimentContextIntoSignalPropertiesTest.php` | `e236434f3693621d4b627078d3734d95c8fcce21` | Keep | Distinct source payloads, strict model mode, tenant policies and replay context. |
| `tests/src/Shipping/Unit/Policies/PoliciesTest.php` | `5b6c766334ee8bfc7cef318c09d9e591f16dfc38` | Keep | Distinct operations, permission branches, state and global ownership restrictions. |
| `tests/src/Shipping/Unit/Services/RateShoppingEngineTest.php` | `05730086fbbcfa733619556517900a89e217433c` | Keep | Distinct quote selection, cache, carrier error, fallback and concurrency behavior. |
| `tests/src/Rewards/Ledgers/RewardFinanceLedgerTest.php` | `8bb7a995fcabac9a45f89c21f2d5c9446dd8115a` | Keep | Independent recovery, expiration, job ownership, monetary consistency and rollback. |
| `tests/src/FilamentCashier/Feature/CoverageBoostTest.php` | `d55c387cb241095fc17697ab80d16996cb47c2a0` | Keep | Mixed smoke test includes concrete gateway formatting, filtering, policy and portal calls; avoid wholesale deletion without runtime coverage evidence. |

| `tests/src/FilamentCart/Feature/Services/NormalizedCartSynchronizerTest.php` | `f3a0723eda72cd6d64d337c0191896fda5f89f1f` | Consolidate | Removed duplicated configuration and corrected overclaimed event test title. |
| `tests/src/Products/VariantModelTest.php` | `207eaecc2f9488e2d57493837842b47f1c99c190` | Consolidate | Consolidated price and enabled-state assertions into existing behavior cases. |
| `tests/src/Cart/Unit/Traits/ManagesDynamicConditionsTest.php` | `7f2d31cbbf5dfa3b6a0e6fc02b07d592edf2eb7e` | Consolidate | Corrected misleading test titles; retained all behavior checks. |
| `tests/src/Events/EventSessionActionsTest.php` | `d5af50231846a4778a996c76c84a592f0bb1a46c` | Consolidate | Three-collision test already checks first and second suffixes; retain wildcard, cross-event and update uniqueness. |
| `tests/src/Vouchers/Unit/Cart/VoucherConditionProviderTest.php` | `5dee7b5d624c91933ff8a6e1ba3d5c63dc4a5982` | Consolidate | Moved target checks into corresponding voucher behavior tests. |
| `tests/src/Affiliates/Unit/PayoutReconciliationServiceTest.php` | `8c039441ff261f7d6dc6e29959fcdf0800f69a7e` | Consolidate | Report and audit shape assertions consolidated with actual result and discrepancy checks. |
| `tests/src/FilamentAffiliates/Unit/ResourcesTest.php` | `574aec24203c64ec5dfc1d876577e41ed4a99991` | Consolidate | Shared permission fixtures while retaining checks for all three resources. |
| `tests/src/Engagement/PostgresConcurrencyTest.php` | `ebe6b9f45aedeb3b97e2e5fee8e33ff60abbbd68` | Keep | Independent PostgreSQL locks, insert races, idempotency and notification fencing. |
| `tests/src/Orders/OrderOutboxRelayTest.php` | `7f68853d4f63bee23ca7ad64cf3582c969a37b2b` | Keep | Distinct live commit, captured hooks, stale claim tokens, refunds, suppression, owner fences and real command execution. |
| `tests/src/CashierChip/Feature/RegressionTest.php` | `006a687d060df0aa14d55215cd2aaeb445b5e750` | Keep | Distinct money, webhook idempotency, renewal recovery, token secrecy, ownership, redirect and voucher rollback contracts. |

| `tests/src/Shipping/Feature/Models/ShippingRateTest.php` | `90f307a1f62c78045e7dc2122654a8574767af19` | Consolidate | Shared creation/relationship fixture, weight tier overflow, empty/null rate table and condition states; retain all distinct monetary and condition boundaries. |
| `tests/src/FilamentGrowth/Feature/ResultsAndDashboardTest.php` | `f5607147427c8c37232b9cf6db67ca12d43f90d6` | Consolidate | Combines identical limited-dashboard fixtures; retains exact active count, sampling description and non-mixed currency check. |

| `tests/src/FilamentAffiliates/Unit/PortalCoverageTest.php` | `979da698ed0451aec3dd64753c32b3a252412bf6` | Consolidate | Reuses existing affiliate and pending conversion for status badges; checks default link before and after mount in generation test. Retains ownership, profile, payouts, program eligibility and media contracts. |

| `tests/src/Products/CompositePackageCompositionTest.php` | `473c4b534c17048e0b2f64c4dc951e01e3dc623f` | Keep | Distinct package creation, deletion versus mutation guards, component graph rollback, tenant boundaries, inventory and monetary invariants. |
| `tests/src/Inventory/Unit/Reports/StockLevelReportTest.php` | `8a180eb340f5bf351a9be44e35156e9f326ea690` | Consolidate | Shares identical report fixtures and validates exact location quantities, item identity and report shape. Retains separate valuation, currency, expiry, thresholds and zero-limit contracts. |
| `tests/src/Cart/Unit/Models/CartItemTest.php` | `12cdb8ceb998aac66cbc79c70c18a22003d21cb6` | Consolidate | Combines discount arithmetic, both JSON APIs and associated object identity. Preserves distinct input normalization, immutable mutation, money and validation cases. |
| `tests/src/Affiliates/Unit/AffiliateModelTest.php` | `490ea77790318fd939d31a9470e3413b1819755d` | Consolidate | Combines empty feature readers, parent-child relation contracts, casts and hold transitions. Funded payout scenarios prove active-hold and inactive-state restrictions; preserves no/zero balance and positive eligibility. |

| `tests/src/Engagement/RegressionTest.php` | `6004e5f6af15cbe8f37ea3a66d967fc2f05fde06` | Consolidate | Explicit token override already tested with encoded special characters; generated tokens, query preservation, policy boundaries and reminder/event contracts stay independent. |
| `tests/src/Rewards/Ledgers/RewardCorrectionClosureTest.php` | `7e0b7a413b67dfb3f374cd0d68fefae3d4aeca1a` | Keep | Distinct full/partial refund netting, cross-award attribution, reservation submission, void, expiry, replay and atomic milestone invalidation. |
| `tests/src/Addressing/GeographyData/CountryAddressFormatterShard1Test.php` | `6268c2df4433d8db12334ef71a22e8053564584f` | Keep | Exact country-specific format and optional field variants; compared all 409 input/expected rows across four shards with no identical input or exact row; preserve parallel execution. |
| `tests/src/Addressing/GeographyData/CountryAddressFormatterShard2Test.php` | `843075d16b8e4b9944db67481b19ee40d98d3599` | Keep | Exact country-specific format and optional field variants; compared all 409 input/expected rows across four shards with no identical input or exact row; preserve parallel execution. |
| `tests/src/Addressing/GeographyData/CountryAddressFormatterShard3Test.php` | `916e49b401521d56aab74569b9b438b1cd5f245e` | Keep | Exact country-specific format and optional field variants; compared all 409 input/expected rows across four shards with no identical input or exact row; preserve parallel execution. |
| `tests/src/Addressing/GeographyData/CountryAddressFormatterShard4Test.php` | `d92f5fecbc077066317c3166e127ceada61520e6` | Keep | Exact country-specific format and optional field variants; compared all 409 input/expected rows across four shards with no identical input or exact row; preserve parallel execution. |

| `tests/src/FilamentAffiliateNetwork/Feature/PowerFeatureAdminSurfacesTest.php` | `25dfea6f0034a53d97bb6d7ba4ecb2d473cf5f46` | Consolidate | Actual form dehydration feeds the commission integration; preserve the exact keyed map and blank-row check. Compare endpoint identity against pre-update affiliate ID. |
| `tests/src/FilamentAffiliateNetwork/Feature/RegressionTest.php` | `43066448764ff2251b55fd720ed0c8aab5a1ead7` | Strengthen | Empty stats must be exactly zero, not merely integers; retain separate transitions, scope, validation, currency and UI behavior. |

| `tests/src/Orders/OrderStateMethodsTest.php` | `f888aca751b39157e36ba5f2020dc637d909aabe` | Consolidate | All 79 state assertions retained across 12 persisted state fixtures, plus separate default-state configuration test. |

| `tests/src/Cart/Unit/Models/ConditionModelTest.php` | `bd674b92e82d546109069b82bd4f725cf439e6b0` | Consolidate | Fold UUID and boolean accessor tests into equivalent persisted fixtures. Assert exact scope membership rather than vacuous every predicates. |
| `tests/src/Rewards/Ledgers/RewardAwardEvaluationTest.php` | `3262052567c9216f181e129e9e8a357f0a523908` | Strengthen | Retain distinct award, rejection, hold, consent, correction, cap, role and snapshot branches; assert no award after both unknown-source paths and correct misleading role description. |

| `tests/src/Addressing/GeographyData/CountryAreaNamesTest.php` | `3743507275ff851bb131d53faea3633f98ee7066` | Keep | Distinct 400 canonical source IDs across 145 providers. No duplicate provider row or source ID. |
| `tests/src/Addressing/GeographyData/CountryAreaTypeLabelsTest.php` | `f40fbe4177b5a67fab2b2a0bd7e3a57dc7b30b51` | Keep | 228 distinct provider datasets; exact localized labels and overrides, independent interface and hierarchy consistency tests. |

| `tests/src/FilamentCashierChip/Feature/RegressionTest.php` | `79df71f86650bbbfef2e9753f14bba8abbd14760` | Consolidate | Remove redundant customer refetch and repeated infolist state evaluation; retain separate billing, owner, security, queue and performance regressions. |
| `tests/src/Feedback/RegressionTest.php` | `ccd859fe19526dd96d11874b5e278b6f013ecc16` | Consolidate | Assert the one-query analytics budget using the existing populated response fixture; preserve distinct owner, validation, lifecycle, database index and token contracts. |

| `tests/src/Tax/Unit/Services/CountryTaxCalculationTest.php` | `8a3c82998b0abda09a0fc38403f08fba83967b7a` | Keep | Distinct canonical geography, legal rate boundaries, explicit sourcing, tax relief, memoization and unsupported jurisdiction contracts. UTC and non-UTC boundary cases remain independent. |
| `tests/src/Affiliates/Feature/PayoutCompletionGuardsTest.php` | `09fa00198cb74b4f33589db7b5539539efecd41d` | Consolidate | Parameterize rejected and paid table transitions; assert reserved conversion state and payout identity after each rejected attempt. Retain all distinct financial, reservation, owner and rollback guards. |
| `tests/src/Chip/Feature/WebhookProcessingTest.php` | `11ae7629c9b925fd49fe2c217990ff62c3691cee` | Consolidate | Parameterize ten purchase event dispatch cases preserving original event types, statuses and wire payloads. Independent refund, idempotency, payout, extraction and monitoring scenarios retained. |

| `tests/src/Growth/AggregateExperimentMetricsTest.php` | `06569f64201b5e3d0f4d9c93b8f9e1cc2fede39e` | Consolidate | Reuse the zero-assignment fixture to check the no-outcome state after an assignment; remove a fixture-only variant ID assertion. Keep distinct conversion-rate, ownership, currency and nested-context cases. |

| `tests/src/Chip/RegressionTest.php` | `7c7bb6ebe0fc6f3cb88cdee90ce017b7a9966182` | Keep | Distinct provider mutation semantics, signature ordering, durable reservation, reclaim, refund identity, owner isolation, money precision, rate limits and rollback. |
| `tests/src/FilamentCart/Feature/Listeners/CleanupSnapshotOnCartMergedTest.php` | `8daf960763783979c0518389d230eb099e347fd2` | Strengthen | Remove repeated owner configuration and fixture-only checks; assert exact transferred item and condition identities and compare owned target snapshot ID against deleted global snapshot ID. Preserve listener and live migration boundaries. |

| `tests/src/Events/EventCloneActionsTest.php` | `930875646490cd292df281b8935187f58970b51b` | Consolidate | Merge the misleading runtime-data test (which created no registrations or attendances) into the default event-level clone case; retain actual occurrence exclusion. Service location smoke subsumed by the stronger scoped-location case with persisted clone identity. Preserve direct/service boundaries, template and media rollback, configured models and tenant checks. |

| `tests/src/Rewards/Ledgers/RewardLedgerRepairTest.php` | `83e0767245413bfe43c9272294fd521e06ea6241` | Strengthen | Remove redundant fixture wrapper and correct claim-only test title. Distinct expiry, reservation, inherited refund terms, replay, transition chronology, cap, appeal, milestone and rollback cases preserved. |

| `tests/src/Addressing/Actions/ImportAddressAreasActionTest.php` | `dd9ca69ce0672ff62b9c1d07d236456109493124` | Consolidate | Combine stable-identity upsert with updated field/count assertions, attach source payload and sync timestamp to successful import, and parameterize missing-parent failure across real and dry-run modes. Preserve distinct hierarchy, cycle, observer, deactivation, provider relationship and query-budget cases. |

| `tests/src/Cart/Unit/Models/CartTest.php` | `4e1f8efc1f157ea7707ca8bdf5329162dd143f0d` | Consolidate | Reuse existing seeded cart for update/remove/clear, combine count contract with update and remove repeated zero-quantity assertion and item count. Rename sequential name-update case to accurately reflect behavior. Preserve stress, monetary, storage, condition and normalization scenarios. |

| `tests/src/AffiliateCashPosting/RecordAffiliateAwardTest.php` | `71b59ad05ecfad803dbb5a10c7c83e906aa419ea` | Consolidate | Parameterize below/above commercial limits with exact amounts and full balance checks; replace manual empty-catch exception sentinels with typed assertions. Preserve denial, invalid input, idempotency, transaction, rollback and accounting scenarios. |

| `tests/src/FilamentCart/Feature/Cart/GlobalConditionsTest.php` | `6e19b1ef50d777b27cafbe647cc161202fcb2989` | Consolidate | Merge global snapshot flag and activation checks, empty-cart check with clear/rebuild lifecycle, and parameterize minimum item counts 2/3/4. Preserve both queue sync modes for total-at-least, all distinct target, deactivation, boundary and multi-rule scenarios. |

| `tests/src/Chip/Unit/Services/ChipCollectServiceTest.php` | `56dc3e8bf265ece9a7b85e9b547d9c3e1b7de122` | Strengthen | Assert exact public key and remove assertions already implied by exact response equality. All distinct provider endpoint, request, response, cache, validation and token contracts preserved. No provider wire fixtures changed. |

| `tests/src/Growth/ResolveExperimentAssignmentTest.php` | `9c27c2225c816fd4fd9b29f4b35fd50cdf1e352d` | Consolidate | Merge visitor-key priority into cross-session reuse, remove prefix assertion implied by exact key equality, and prove the weight-mutation hook actually ran. Preserve independent unique indexes, owner and direct-write fences, identity migration and query budget. |

| `tests/src/Checkout/ActiveGenerationFailureFencingTest.php` | `43aa6ddbd0492b26d30f29441b9d42f634cd0957` | Keep | Distinct replacement claim, recorded response, redirect, owning execution failure, mid-compensation races, validation and same-generation recovery authority checks. |
| `tests/src/Checkout/FrozenGatewaySelectionTest.php` | `80f8060c053cc67f11e69c84bd8ae4519f8887e9` | Keep | Distinct frozen gateway/provider adoption, unavailable versus absent selection, concrete Cashier defaults, new generation, compensation, polling, inbound routing and notification boundaries. |
| `tests/src/Checkout/UncertainPaymentRecoveryTest.php` | `d8f0bee2a1a6ecc3c80e211410381067ae6e0b81` | Consolidate | Parameterize identical real CHIP/CashierChip timeout and recovery fixtures, retaining both processors, exact frozen keys, gateway and remote identities. Distinct retry-limit, callback, known processing, competing recovery and concrete Cashier paths retained. |

| `tests/src/FilamentGrowth/Feature/OwnerScopingTest.php` | `56704a4f3fe6e603c37cad66ba1ff8d2db4d1dd4` | Consolidate | Share a global experiment/variant fixture across explicit global and tenant mutation gates; remove inequality implied by exact cache key assertions and correct title to match enabled growth scope. Preserve separate tracked-property, drift, bulk delete, and query-budget safeguards. |

| `tests/src/Checkout/CreateOrderStepTest.php` | `081c328dc59d3f195ae73a4568a2b0aadb0c7306` | Keep | Distinct live-cart and snapshot paths, voucher attribution, missing and mismatched payment values, order drift, free-order exceptions, metadata sanitization and frozen line taxes; preserve independent financial failure contracts. |

| `tests/src/FilamentRewards/RewardAdminAdaptTest.php` | `e32d30fe525a54c8d38d2b9ba6d703a52464251a` | Consolidate | Standalone held-award approval duplicated approval preceding reversal; carry over held-state and table-visibility assertions. Preserve separate fraud, finance, eligibility, owner and payout lifecycle checks. |

| `tests/src/Checkout/PaymentAttemptClaimFencingTest.php` | `d147ae9f114b073ea48be15144dab82edd932cbf` | Keep | Distinct stale replay, redirect, callback-before-create success and failure, cancelled claim, retry limits, free checkout and frozen request/billable contracts. Similar callback fixtures exercise opposite compensation behavior; retain. |

| `tests/src/Rewards/RewardOwnerScopingTest.php` | `0ecc13b1bc47f7f3df6fd69f37e3cabfe5b78b41` | Keep | Distinct owner contract wrappers, foreign program/award/adjustment/recovery/enrollment guards, refund and reservation replay, expiry, scoped directories, funding, payees and global-program balance isolation. Preserve each independent authorization boundary. |

| `tests/src/Events/VenueFacilitiesTest.php` | `a400bd63b2ed6afec63a4c5f07d4aa1b5a8c4a35` | Consolidate | Share a catalog across all three facility shapes and combine seeding idempotency with customized reseeding; assert deleted wide and template rows are absent. Preserve independent owner deletion, scope, remapped tables, invalid IDs and rollback boundaries. |
| `tests/src/Customers/RegressionTest.php` | `e71d467ef95194ffad408fee57d0fadfce647db4` | Consolidate | Combine default consent with opt-in/out lifecycle; require exact matching count, clarify sequential profile reuse (not a race). Preserve independent owner, authorization, uniqueness, veto and transaction rollback cases. |

| `tests/src/FilamentAuthz/Unit/RegressionTest.php` | `09d0fb8d4d6c194ec99caaddce0ddfa7cd4b62f6` | Consolidate | Parameterize exact permission key variants, combine JS escape assertions, config-only badge behavior and central eager-load toggle; retain independent guard, authorization, scope, query budget and escaping boundaries. |
| `tests/src/Chip/Unit/Services/Collect/PurchasesApiTest.php` | `86c5e685feae891f371ea81228cd58ea3ed3ba11` | Consolidate | Parameterize identical client/client_id exclusivity failures, preserving both empty variants and exact payloads; explicitly forbid remote POST on validation failure. All provider, monetary, idempotency and refund contracts retained without wire changes. |

| `tests/src/Communications/RegressionTest.php` | `cfe7ae68c70083c6575058e1e9051d66be6a1ee0` | Strengthen | Eliminate repeated tracking token queries and a tautological array-size assertion; verify attachment persistence and vetoed parent survival. Clarify sequential thread reuse; retain distinct actual unique-race, provider, fencing, owner, security, transaction and notification cases. |

| `tests/src/Checkout/CallbackIdentityFencingTest.php` | `2938bf254dc14e4c52b8393bb2ae88d3b8320dc5` | Consolidate | Parameterize stale failure and cancellation callbacks independently in recorded and pre-response phases; preserve exact payloads, generation evidence, no-compensation and no-event assertions. Keep distinct polling, token rotation, success, provider mismatch and inbound notification cases. |
| `tests/src/Checkout/RegressionTest.php` | `25d4fc14d608121d2c1caa537e0b7cada067b311` | Consolidate | Parameterize payment ID resolution for Stripe and standalone payloads; remove unused fixture collection, clarify foreign priceable fallback and assert persisted global catalog subtotal. Retain owner validation, amount normalization, transaction, retry, callback security and performance contracts. |

| `tests/src/Checkout/Engine/CheckoutStaleThrownExceptionRaceTest.php` | `08d9f69c7803ffbb30d6571d97b31eeabc439382` | Keep | Seven isolated PostgreSQL multi-process races exercise distinct callback completion, newer generation, replacement during compensation, same-generation recovery before/after failure token, stale returned result and unresolved adoption windows. Keep synchronization fixtures and independent financial, side-effect and event assertions. |

| `tests/src/Checkout/PaymentFlowTest.php` | `2694ab546aa260cd67dec739726d78b19a572cf7` | Consolidate | Parameterize missing session, terminal failure/cancel and tax dependency cases with independent dataset rows; preserve callback security and provider payloads, free/paid reservation, retry, revision fencing and state contracts. Clarify missing cancel redirect; assert persisted order identity and incomplete confirmation before retry. |

| `tests/src/Addressing/Geography/MalaysiaGeographyProviderTest.php` | `58b22fb691d5e73db12b98b652be67b4d18206cc` | Consolidate | Remove four exactly repeated assertions (Perlis locality roles and Selangor 42500/42920 primaries) covered in preceding cases; combine repeated secondary-list lookups without deleting any expected locality. Preserve all independent curated geography, import lifecycle, aliases, hierarchy and postal code regression facts. |

| `tests/src/Rewards/Ledgers/RewardLedgerRaceTest.php` | `93ba20fd007197c06104abfd792d5de695b25c5f` | Consolidate | Remove six redundant worker exit-code assertions already guaranteed by assertLedgerWorkersExited with diagnostic output; preserve every distinct isolated PostgreSQL contention case, idempotency, ledger balance, conflict, rollback and recovery assertion. |

| `tests/src/Referrals/ReferralLifecycleTest.php` | `ba987a158f711aaf2e687b00012cae3ba788dc26` | Consolidate | Share invitation fixture for wrong-contact and referrer rejection with pending-state checks after each; remove single-owner expiry case subsumed by tenant/global due/future expiry coverage; remove redundant recipient alias. Retain all independent expiry, authorization, points, vouchers, persistence veto, idempotency and correction rollback cases. |

| `tests/src/Signals/Feature/AffiliateLifecycleIntegrationTest.php` | `36df239e3960a9dcbf57dba3de57436dabb56e83` | Consolidate | Parameterize absent and ambiguous property routing with all three lifecycle outputs and strict recorder calls; preserve zero persisted events in both variants. Retain all distinct source, owner enforcement, privacy, deduplication, transaction timing and forged-reference regressions. |

| `tests/src/Signals/Feature/CommerceSignalFailureIsolationTest.php` | `1f4f75f43cbf0004c520a13c2fa754277cf69f31` | Consolidate | Share a single malformed automatic dispatch across reporting, later-listener continuation and ambient-owner restoration assertions; retain strict direct calls, active overrides, every independent outer transaction, commit/rollback, connection replacement, savepoint, retry and alert isolation regression. |

## Merge with PostgreSQL-only main (PR #85)

- Merged main `c78acb5d905c4758751c1a0eba3c5fd9a68af74e` into audited head `214be58a2f2d5bc0fa8bf0838456f2582c5499ad`. Three-way tree comparison reconciled all 104 overlapping paths; all 778 upstream-only changes and 792 PR-only changes were retained, with two intentional adaptations: the renamed ReferenceExportTest carries the prior cleanup to its new ReferenceIntegrity path, and the CHIP missing-purchase handler fixture uses a PostgreSQL-valid UUID. The three previously deleted overlapping duplicate suites remain deleted because upstream only changed their fixture identifiers; keeper coverage retained. Retained the new malformed/missing priceable dataset, batch pricing recovery assertions, native snapshot tests, and global slug uniqueness case from main. Converted merged UUID fixtures and JSONB assertions rather than reverting upstream database changes. No production or workflow differences from main.
- Prior 100% review was verified for the pre-merge head. New and changed test blobs are not automatically credited: 2,138 of 2,413 conventional test files match the existing full-source ledger, and 275 need re-review after the upstream merge. Nonstandard support/fixture audit and final CI remain pending. A branch merge is not a PR merge or a test pass.

## Post-merge reconciliation — 28 files

- Re-reviewed 28 full sources against PostgreSQL-only merge head `cf405edce8eaf601650100aa16b28001ae668b60`. Three files consolidated, retaining all individual input cases; three fewer declarations and 26 net lines removed. No whole-file removals or production/workflow changes. Current conventional inventory: 2,166/2,413 matching reviewed hashes; 247 remaining. CI pending.

| File | Reviewed blob | Disposition | Reason |
| --- | --- | --- | --- |
| `tests/src/Rewards/RewardDeadlockTest.php` | `eec3ac651eec21cf9170c2238fba2699e50df64a` | Retain | Distinct PostgreSQL deadlock and serialization retry SQLSTATE positives and negative controls. |
| `tests/src/CommerceSupport/CanonicalJsonTest.php` | `d62b6f766005ffa09601ffee58d0bfd88b26b7bc` | Retain | Actual JSONB round trip, recursive key normalization, list ordering and scalar-type distinction. |
| `tests/src/Orders/PaymentIdentityMigrationTest.php` | `d9e065db8bc262c7be21749de63b2cdac44fd11a` | Retain | Owning migration and custom table index name without obsolete index. |
| `tests/src/Rewards/RewardUniqueViolationTest.php` | `98e43efb2c5f5f741114dbf69ea96bf9850505ca` | Retain | SQLSTATE matching and negative foreign-driver/error cases. |
| `tests/src/Shipping/GlobalZoneUniquenessTest.php` | `b8ce41528ed8fef0fede1259c4d902016e8b98b2` | Retain | Shipping table global uniqueness and canonical scope key. |
| `tests/src/Orders/PaymentIdentityConflictTest.php` | `15c6ad78a86b030e16443c92c90f372315027c89` | Retain | Domain translation of unique race and unrelated query exception propagation. |
| `tests/src/PostgresHarness/PostgresTestDatabaseTest.php` | `8191887482a1d3c72526d230a98052a3c4cd06a0` | Retain | Real stale transaction and independent schema survival on worker reset. |
| `tests/src/Chip/Unit/Webhooks/HandlersTest.php` | `429a1a3c9b98f35cd47468675c31fa8858162e7a` | Retain | Four distinct provider event handlers, empty and partial payloads, valid UUID fixture. |
| `tests/src/Signals/Unit/Support/DuplicateKeyViolationTest.php` | `a135a3e5c58e99e1e20055cb931e2bccb489143f` | Consolidate | Single dataset covers unique SQLSTATE and all three negative cases, including missing error info. |
| `tests/src/Docs/Feature/DocBodyUpdateTest.php` | `507d6b3a7ba68cc06ca1024f504da3629e4a7282` | Retain | Independent rich content, HTML normalization and clearing an existing nonempty body. |
| `tests/src/CommerceSupport/ValidatesConfigurationTest.php` | `7ceb508a99ceb492f9ac8e6a9e1d0af27ba45ee7` | Consolidate | Shared validator and production environment fixture across enabled and disabled cases; restore environment and config in both. |
| `tests/src/FilamentCart/Unit/Widgets/WidgetsTest.php` | `9d0434e9c0b1b8b8be2c98e57927a7ab0af46128` | Retain | Widget registration and PostgreSQL JSONB email search SQL are separate contracts. |
| `tests/src/CommerceSupport/TagTablesTest.php` | `d33a41f62a2403ce5bd8f86076d99521b4f57c2b` | Retain | Independent default UUID, configurable integer morph key and configured table naming contracts. |
| `tests/src/Cart/Feature/Conditions/ConditionProviderRegistryTest.php` | `83c065586078daed0bdda90f7b5cd6dbe0074bb4` | Retain | Provider attribution and repeated read version stability with JSONB nested attributes. |
| `tests/src/CashierChip/Feature/CancelChipSubscriptionTest.php` | `c238ea34c235cd14a0bcc207f52eac4c6495856e` | Retain | Cancellation and past-due transition dispatch different events and audit values. |
| `tests/src/Inventory/Unit/ReceiveInventoryTest.php` | `d40c3f1c54abd11099e1a78c3529d341958b3852` | Retain | Receipt movement and event metadata versus repeated receipt quantity and unique level persistence. |
| `tests/src/Orders/PendingLedgerExerciseTest.php` | `df17a442c524e73fd9870edf989915891767ecd3` | Retain | Crash-window fail-closed behavior and explicit reconciliation recovery. |
| `tests/src/Signals/Feature/GlobalUniquenessTest.php` | `4f1de121f7c7afac28ae1e26b7c289622305d908` | Retain | Global duplicate rejection and separate owner slug reuse with exact scope keys. |
| `tests/src/Engagement/ModelFactoryTest.php` | `c76b9c3f28af11ef43fb9279ceb207bd3bc3d0f8` | Retain | Six public model factories exercise independent UUID-backed tables and persistence; no established equivalent factory coverage. |
| `tests/src/Vouchers/Unit/VoucherCascadeTest.php` | `90794438aa82d8823a48fe88262adbb6452aca68` | Retain | Real FK cascades in isolated schema via both model and service deletion. |
| `tests/src/Docs/GlobalTemplateUniquenessTest.php` | `b03215e6dd43dad4b98398547376a645258060c4` | Retain | Global and same-owner uniqueness with cross-owner reuse. |
| `tests/src/Orders/CancelOrderTest.php` | `de3286f24798101df6635b0ed108fb4b5d7c1a29` | Retain | Successful cancellation, terminal-state refusal and stale-record rejection with persisted first reason. |
| `tests/src/Vouchers/Unit/VoucherServiceRecordUsageLimitsTest.php` | `dbe15092453b47c5cf504b542565a1355068bb34` | Retain | Global and per-user usage caps and exact redemption event identity. |
| `tests/src/Shipping/Feature/Actions/ReturnAuthorizationStateTransitionTest.php` | `ee37e29bad1c6ec04e0ab5b7222ce421e76bdaf5` | Retain | Distinct approve/reject audit fields and non-pending transition refusal. |
| `tests/src/Vouchers/Unit/VoucherTest.php` | `3eed74f618a4070626b7fe96701e51c54f34900a` | Retain | Model usage-limit predicates and wallet counts/query budget are independent from service limit enforcement. |
| `tests/src/Docs/Feature/DocumentApprovalRequestsTest.php` | `3704f8d21fd49a03ee9c21e8370e04ce0000cdd0` | Retain | Creation/removal, expiry, atomic evidence preservation and cross-document rejection. |
| `tests/src/Engagement/TraitDelegateParityTest.php` | `5f8e324c9976135c4f745e35dad85f201bfe3a7e` | Retain | Public trait and manager share persisted follow identity and follower count. |
| `tests/src/Pricing/OwnerScopedPricingReferenceTest.php` | `13958eb7716603316efbf45dcecd3f3c741c70b1` | Consolidate | Parameterize invalid concrete/non-model/abstract references; preserve broken aliases and default-column authorization controls. |

## Post-merge reconciliation — 10 additional files

- Reviewed 10 additional full sources and refined the previously reviewed configuration test to preserve the original nonproduction enabled path. Six redundant test declarations removed, 38 net test lines removed; no whole-file removals or production/workflow changes. Current conventional inventory: 2,176/2,413 matching reviewed hashes; 237 remaining. CI pending.

| File | Reviewed blob | Disposition | Reason |
| --- | --- | --- | --- |
| `tests/src/Checkout/ApplyDiscountsStepIsolationTest.php` | `ad7a0e97d0eb775b2b824fd9367aaedcb29a0478` | Retain | Session-specific compensation and disabled-provider isolation are distinct boundaries. |
| `tests/src/Addressing/Support/GeoDistanceTest.php` | `c6c6034167506ad59e93d1b79e6669d906db3c44` | Retain | Retain independent spherical edge cases, radius clamping, pole reach and executed PostgreSQL haversine SQL. |
| `tests/src/Affiliates/Unit/ProgramCatalogControllerTest.php` | `6ef4f99cfaa868b1ad51f9d1e6623cce09a9cf60` | Retain | Index/show contracts, resolved rate, draft/missing/malformed IDs and disabled catalog. |
| `tests/src/Membership/Unit/MembershipUniqueViolationTest.php` | `9b90f2265e287a7815ff2c9bb46d9508b6d89962` | Consolidate | Remove mislabeled SQLite case duplicating identical PostgreSQL SQLSTATE and exception-class checks; retain normalized detail assertion. |
| `tests/src/Ticketing/Feature/CreateTicketTypeTest.php` | `7a605341edf26619f3528b735161cf8dc6174615` | Retain | Creation and hidden/public query filtering with persisted identities. |
| `tests/src/Communications/CommunicationBatchTest.php` | `1c4bbaf0b0b96ddaa2d5686a196789061c37432a` | Consolidate | Share persisted defaults and metadata update fixture; keep relationship and cascade lifecycle separate. |
| `tests/src/Addressing/Actions/CreateAddressSnapshotNavigationLinksTest.php` | `490bcd4c4a2e03d865ea22481da44b901c2623bb` | Retain | Model and DTO source paths are distinct, including Google identifiers. |
| `tests/src/Orders/OrderTaxAggregateTest.php` | `35a0d13e6d7bb13ac65048e262853a87dc551a80` | Consolidate | Single end-to-end taxed-cart fixture preserves all order, line, invoice and receipt monetary assertions. |
| `tests/src/Moderation/InstallationTest.php` | `39f7b1014b70f5f20840a4be594f275c461642cb` | Consolidate | Group provider/config, model identity and physical schema checks while keeping singleton contract. |
| `tests/src/Persons/Database/MigrationIndexesTest.php` | `20daabb1ebb6665dcc97d19b70ee11068ee25063` | Retain | Direct-write uniqueness violations, primary name action and PostgreSQL-generated affiliation UUIDs. |
| `tests/src/CommerceSupport/ValidatesConfigurationTest.php` | `1b16c19c3b39f1a04a4720ae91ab3a109ce97a25` | Consolidate | Preserve original enabled nonproduction branch alongside explicit production enabled/disabled cases. |

## Post-merge reconciliation — 100 additional files

- Reviewed the next 100 complete sources in ascending blob size order, preserving security, financial, provider, physical-schema and real-concurrency regressions. Consolidated 10 files, removed 17 redundant test declarations and 227 net test lines; no whole-file removals or production/workflow changes. Current conventional inventory: 2,276/2,413 matching reviewed hashes; 137 remaining. CI pending.

| File | Reviewed blob | Disposition | Reason |
| --- | --- | --- | --- |
| `tests/src/Chip/SubscriptionMonthlyRetryTest.php` | `d2a7e80aee680356e76bdcdb152c190984c9105a` | Retain | Keyed initial and recurring purchase attempts retain distinct outbound idempotency keys. |
| `tests/src/Chip/AdversaryCrashRecoveryDoublePostTest.php` | `909e704c52178a9c5910dc68393241781b734f1a` | Retain | Durable purchase protection after cache loss. |
| `tests/src/Docs/Unit/Models/DocApprovalTest.php` | `20624cd0c057cd36d679f013f8ac1c5c50176061` | Retain | Approval and rejection timestamps, expiry, settled-state and authorization checks. |
| `tests/src/Affiliates/Unit/AffiliateSupportTicketTest.php` | `5ce758fc0e5c6bf7be5013bf923e4713112875e7` | Retain | Ticket creation, categories, ownership and rollback contracts. |
| `tests/src/CommerceSupport/HelpersAndMigrationStubsTest.php` | `58be5b797b91c9c8099c007d4f99eace3a97f2c7` | Retain | Actual morph types, JSONB source guard and migration stub columns. |
| `tests/src/Orders/RegisterOrderPaymentTest.php` | `ea848dd54ddb4a1f18f3e5d5c4a0dd42eccf1de0` | Consolidate | Share successful payment and replay fixture; preserve metadata, transition, unique payment and mismatched amount rejection. |
| `tests/src/References/ReferencePostgresConcurrencyTest.php` | `0c1e0e5a64dd711d23d14d544ffd300964de3803` | Retain | Real independent PostgreSQL connections and lock timeout/recovery. |
| `tests/src/Chip/AdversaryKeylessCheckoutPurchaseTest.php` | `29b53603719aae20e6c57362cc2a6e68599b9054` | Retain | Keyless checkout purchase path has independent idempotency risks. |
| `tests/src/Growth/UnionNullCastTest.php` | `00703224a24c500ab86cd02845b5195a9b4cc03c` | Retain | Real batched union SQL preserves null casts and typed projection. |
| `tests/src/Customers/VerifierCustomerEmailUniquenessTest.php` | `fed1757dc8b754fcb23067d5701896c46d13dfd4` | Retain | Physical unique indexes and direct writes distinguish owner, global and contact types. |
| `tests/src/Vouchers/Unit/HasVoucherOwnershipTraitTest.php` | `a6fdb5fd44c2d9ca457221073e669d979e787b26` | Retain | Owner-filtered voucher queries and usage relations are separate contracts. |
| `tests/src/Promotions/PromotionSchemaTest.php` | `9ce4b8b95eb4cda46afccecd653d79e6b3a325bf` | Retain | Physical index shape, owner uniqueness, memoization and cascades. |
| `tests/src/Inventory/Unit/Actions/ShipInventoryTest.php` | `ad03e744295ce3feaebf1dba2fe97f95bbc3180e` | Retain | Shipment movement, missing stock, insufficient stock and reservations. |
| `tests/src/Products/EnsureProductBySlugPostgresConcurrencyTest.php` | `101af6700fcb673a3c4bd4b72a67323e4c027e9c` | Retain | Actual concurrent workers must produce a single slug identity. |
| `tests/src/Affiliates/Feature/LifecycleTimestampParityTest.php` | `bdc38e284dab6f7bf336b18dc87d35729a52d49d` | Retain | Lifecycle timestamps across public, administrative and fraud paths. |
| `tests/src/FilamentAffiliates/Unit/WidgetsTest.php` | `9b7a787d819f962e8b202f31706aea5720d8140f` | Retain | Widget mount, missing affiliate, root data and stats behavior. |
| `tests/src/Checkout/CanonicalVariantCheckoutHandoffTest.php` | `ff8b9993f292530ea8fa293d40844a08418e9279` | Retain | Snapshot and in-memory order handoff paths are distinct. |
| `tests/src/Customers/RebuildSegmentsCommandTest.php` | `865400b4c7953def51ad74304e49f986c7243a43` | Retain | Command registration, options, manual rebuild and missing segment. |
| `tests/src/Persons/IdentityTopologyTest.php` | `2bcaba3f8249f45c916399d06d08838b2a4dea8c` | Retain | Create, update, link and malformed or missing person references. |
| `tests/src/Events/VenueAddressingIntegrationTest.php` | `ff9ed4a8740462e5664101cd23f11ef543435243` | Retain | Configurable venue pivot and owner isolation. |
| `tests/src/Pricing/TierResolverTest.php` | `b36a3a088b28a197878a0a2c3936e8a27ad62815` | Retain | Generic and list-specific tier resolution, eligibility, amounts. |
| `tests/src/Addressing/Models/AddressSnapshotImmutabilityTest.php` | `96fea7d3573d3b1136e35879a88989b6ab9a23ef` | Retain | Persisted immutability, direct write veto, formatting and empty data. |
| `tests/src/Affiliates/Unit/ProgramMembershipControllerTest.php` | `8257fded09d0ed3464c7a515a41b888383dfbb2d` | Retain | Membership join, replay, reader errors and approval behavior. |
| `tests/src/Vouchers/Unit/VoucherUsageModelTest.php` | `aa54301e00e1b34c5cee7f0cdc74990478b32211` | Retain | Usage fields, channels and polymorphic redeemer behavior. |
| `tests/src/Inventory/Unit/Actions/AdjustInventoryTest.php` | `e2258563fb8c73f48d163036ac29f00f714d2420` | Retain | Stock creation, negative adjustment, reservation floor and event. |
| `tests/src/Addressing/Support/AddressingTableResolverTest.php` | `5cb37c702fc29ab097050b2d06a8862fdd1d1e56` | Retain | Actual configurable schema resolution and fail-closed paths. |
| `tests/src/CashierChip/AdversaryChargeDropsIdempotencyKeyTest.php` | `d643141d0918a9543454f19059ef88aa45094e91` | Retain | Charge action must propagate the provider idempotency key. |
| `tests/src/Inventory/Unit/ScopedCapacityReservationTest.php` | `7f37e13885c11f2aad2bac966db6db970d866f8c` | Retain | Reservation replay, release, commit, expiry and terminal states. |
| `tests/src/Products/ProductWriteValidationTest.php` | `8dcb3bba862bdb3b0fab0eaae55adae39522bd7d` | Retain | Currency and identity validation, publish lifecycle, swatch safety and cache. |
| `tests/src/VouchersEngine/VoucherSchemaEngineTest.php` | `07931146c1cd870b5816ea75bba2dc422123e979` | Retain | Physical uniqueness across voucher, promotion and wallet plus JSON matching. |
| `tests/src/Chip/Feature/WebhookCoreProcessingTest.php` | `798e7e52af20679055277d1458114a357d3a95e9` | Retain | Processor and simulator cover separate webhook entry points. |
| `tests/src/FilamentVouchers/Unit/SuggestionWidgetTest.php` | `04a0f1cf1e3a7d587b4d453d9a5d0990fba0c92e` | Retain | Widget identity validation, malformed input and query budget. |
| `tests/src/Orders/OrderHoldFraudReturnTest.php` | `4e853ae4da30b223f888b59f8ce4e3ed25acbac4` | Retain | Hold, release, fraud, return and illegal transitions. |
| `tests/src/Signals/Unit/Services/SignalSegmentReportFilterTest.php` | `d12a8b79b96c3571c034384c057e76e8cc62b376` | Retain | Owner-safe report filters, session identity and event count semantics. |
| `tests/src/Cart/Unit/Models/CartModelTest.php` | `684b74046b2f4c66742c596dff5b932cb73b4c13` | Retain | Owner context and JSON null/empty persistence. |
| `tests/src/Events/SyncEventOrderRegistrationsActionTest.php` | `f204764175796b06d249bc918e93f70e1716838b` | Retain | Pending, confirmed and refunded registration synchronization and payment conditions. |
| `tests/src/Signals/Feature/SignalEventScaleIndexTest.php` | `acfa98f6f1bf753dd22ee619feccd988752e4260` | Retain | Large indexed query and physical relation index coverage. |
| `tests/src/Events/PostgresRegistrationConcurrencyTest.php` | `17daf908d0cd404ab390f455f05c4f23f39d494c` | Retain | Real PostgreSQL locking and capacity protection. |
| `tests/src/Addressing/Models/AddressLifecycleTest.php` | `e9547444a277b3bd0e0271cee2a4c3123c3cc83b` | Retain | Address lifecycle, format regeneration, overrides and deletion rollback. |
| `tests/src/CashierChip/AdversaryRecurringTokenDoubleChargeTest.php` | `e5aa5ad851e37cd48baee5cc494d7d4565678c0a` | Retain | Separate recurring token charge and provider idempotency contracts. |
| `tests/src/CommerceSupportEngine/WebhookClaimRaceTest.php` | `5f19c20303b754c9877329dba7135be511c14898` | Retain | Real worker claims, failed/stale holders and owner isolation. |
| `tests/src/Signals/Unit/Services/SignalConditionLikeEscapeTest.php` | `d4604fed8659479c1d5c41ec374aac89b7461e7e` | Retain | Literal wildcard matching and distinct JSONB expression predicates. |
| `tests/src/Vouchers/Unit/CartManagerVouchersTest.php` | `38ced1e46b3dfbedc8356139aff89fc2dfbb1e81` | Retain | Voucher validation, stacking and cart manager integration. |
| `tests/src/Addressing/Actions/CreateAddressSnapshotActionTest.php` | `2fa4234f49682611b8039b1b9a12f220d650a91b` | Retain | Snapshot model and DTO inputs, default reason and labels. |
| `tests/src/FilamentTax/Unit/Support/ValidateExemptableEntityActionTest.php` | `2c4905468ce61ed2cae89c67b26b7bf57e1b179f` | Retain | Entity aliases, malformed identifiers, missing owner and global checks. |
| `tests/src/AffiliateNetwork/Unit/Actions/SiteLifecycleActionsTest.php` | `673b4deed8ca53db33da8d920880ae37f3ef2464` | Retain | Verification, suspension, reinstatement, state guards and cross-owner rejection. |
| `tests/src/Growth/ProjectionDecompositionTest.php` | `f7e1337655b83ca93ceeaf4da2e6b9c933fabd6b` | Retain | Projection resolution and merged context behavior. |
| `tests/src/CommerceSupport/SupportServiceProviderTest.php` | `05879b0b28bcd60727de41ac8a92d8a9b5bef2a4` | Retain | Service bindings, fallback and owner/environment setup. |
| `tests/src/CommerceSupport/LikeSearchTest.php` | `7339d981bd0288757b8ba9dd83674e299087055b` | Consolidate | Remove duplicate PostgreSQL SQL compilation test; assert ILIKE and exact escape literal on the actual connection. |
| `tests/src/AffiliateNetwork/Unit/Models/AffiliateOfferCategoryModelTest.php` | `6d28d4d82aea018a834ed633fb44dea7522a5fe0` | Retain | Parent/category ownership, cascade and uniqueness. |
| `tests/src/Shipping/Feature/Models/ReturnAuthorizationItemTest.php` | `aa8694850e012e86ae097edd0306aff1ba6781a7` | Retain | Approval and receipt quantity predicates retain different boundaries. |
| `tests/src/CommerceSupport/CrossConnectionTransactionTest.php` | `d2709f0d2a6fd18d2469aab301a7fa944e0c594d` | Retain | Independent commit, rollback, nested outer transaction and null result cases. |
| `tests/src/Authz/Feature/PermissionMigrationTest.php` | `ad2f1b14a874c1e40915a624d4d35bef52ccb845` | Retain | Missing or malformed cache schema and nested transaction handling. |
| `tests/src/Communications/EventReferenceTest.php` | `37891fe8777723a2b42c96d36af23bc4ae972cb1` | Retain | Event reference normalization, idempotency metadata and construction paths. |
| `tests/src/Pricing/PriceModelExtendedTest.php` | `5c581cf68f9ebb1da136f526d123e6df84d54689` | Retain | Date eligibility, discounts, currencies, quantities and auditing. |
| `tests/src/Contacting/Database/MigrationIndexesTest.php` | `f4b5b49705d00efb37401b6720ad1cdfe0d09377` | Retain | Direct database duplicate rejection and dirty-data preflight. |
| `tests/src/FilamentInventory/Unit/WidgetsTest.php` | `7757425354a845eb726790c6333bcd4c10d85c39` | Retain | Actual stats, table, chart and optional widget construction. |
| `tests/src/Chip/Feature/StoreChipWebhookPayloadTest.php` | `7f66e06a2c6e4801f2499fef5daef8c68261e639` | Retain | Webhook payload persistence, serialization and attachment security. |
| `tests/src/Addressing/Models/AddressIntegrityFixesTest.php` | `310ec984830ef476daba7a44e820d22668e99267` | Retain | Address integrity, pivots, global gaps, indexes and factory behavior. |
| `tests/src/FilamentDocs/Unit/MiscRegressionTest.php` | `a85650dfaf006444e5ac0fd3be0ca5ded080ffc8` | Retain | Template duplication, approval/rejection, authorization and expiry. |
| `tests/src/Addressing/Actions/SeedAddressCountriesActionTest.php` | `f59fecbb11e0372ef7f9a45deee539d019d9d75c` | Retain | Seeding query budget, observers, country codes and reference links. |
| `tests/src/FilamentOrders/Unit/Widgets/OrderStatsWidgetTest.php` | `1a3bd9b7f8918f79454f0b7979846b65aa503e59` | Retain | Owner-scoped financial aggregates with currency and time boundaries. |
| `tests/src/Affiliates/Unit/AffiliatePayoutEventModelTest.php` | `49bf3ec40d6416984abe85bdf3bcb32c2e3925f3` | Consolidate | Merge metadata persistence into required-field and relationship fixture; retain transitions and failure notes. |
| `tests/src/Pricing/LifecycleHygieneTest.php` | `c6ddc9e50a948c3b1dfc2fbb7e47e2bfd6a6e263` | Retain | Inactive list/price resolution, physical default uniqueness and parser behavior. |
| `tests/src/Growth/ExperimentPresetInitializationTest.php` | `c74b7075bcc7f8d8655897f126537ad0abddc53b` | Retain | Preset/custom defaults and distinct module-switching behaviors. |
| `tests/src/Rewards/InstallationTest.php` | `b6b6fbc77b9608340a0bc1b7a005e138d38e6462` | Consolidate | Combine provider/config and physical schema checks; retain table count, UUID owner, generic payout columns, fail-closed contracts and feature ownership. |
| `tests/src/Signals/Feature/LinksIntegrationTest.php` | `416c7845435eb85cc689d97c1d52444f0880db4b` | Consolidate | Merge event mapping and replay on same owner property; require exact persisted event identity; keep missing and ambiguous property cases. |
| `tests/src/FilamentPricing/Unit/Pages/PriceSimulatorCalculateTest.php` | `2f45406d1b42d94c9a46b65130a77ff58824774b` | Retain | Product, customer, variant and missing-ID simulator paths. |
| `tests/src/Addressing/Support/AddressLocationScopeTest.php` | `8f9f80e6cac998b49ad07c8a886cc65a8f44fe05` | Retain | Canonical fields, typed assignment, empty criteria and relation paths. |
| `tests/src/Shipping/Feature/Models/ShipmentItemTest.php` | `c817a94d081c4b5a09bd03c38f25555b7f9ad393` | Consolidate | Merge required fields and shipment relation; consolidate total weight/value calculation while retaining optional and cascade cases. |
| `tests/src/Affiliates/Unit/AffiliateAttributionDataTest.php` | `5a04081d2e8ee1ce90b38d905cbb40769bbb2f1d` | Consolidate | Reuse identical immutable constructor fixture for exact serialized output; retain null expiry and persisted model projection. |
| `tests/src/CommerceSupport/ReportWorkflowTest.php` | `c5bc2c4bab2ce25e9aaf0e85efc5fc5df09d384e` | Retain | Privileged assignment authorization and terminal transition behavior. |
| `tests/src/Affiliates/Unit/AffiliatePayoutHoldModelTest.php` | `22a07fcac7bf9bf7110c91ca51ccffce580a4f66` | Retain | Hold activity boundaries, date casts, release authorization and idempotency. |
| `tests/src/CommerceSupportMigration/SettingsBaseTableMigrationTest.php` | `8938b979aae8945e4969057badfae9f47aa5f01a` | Retain | Migration order, repeat and published-settings stub. |
| `tests/src/Pricing/CurrencyResolutionTest.php` | `a58a8717546ae23fdb43f9268058ce862114b365` | Retain | Currency mismatch across independent resolver contexts and defaults. |
| `tests/src/Addressing/Actions/UpdateAddressAttachmentActionTest.php` | `0b3ef5307f609d4b22e7159962eb406428f791b0` | Retain | Attachment identity, label, rollback, duplicate, detach and primary behavior. |
| `tests/src/FilamentEvents/Integration/OwnerAwareAsyncActionsTest.php` | `4cc36e19b5c9023f61e9056a3d0aeef7c0c1e124` | Retain | Captured scope, explicit global and invalid contexts across async jobs. |
| `tests/src/Products/VariantIntegrityTest.php` | `9ebeccc88423157a11d4a889566e7d161c08acaf` | Retain | Variant parent identity, tenant isolation, fallback, query budget and lineage. |
| `tests/src/Inventory/Unit/Traits/HasInventoryTest.php` | `15eda6225b8a7713999d928d0f366fffbbe8493f` | Retain | Inventory level lookup, aggregation, availability and stock ordering. |
| `tests/src/Pricing/PriceTierModelExtendedTest.php` | `23c43b8373391865fce5af323b299dcb5759d72a` | Retain | Tier range, singleton and discount descriptions plus model contracts. |
| `tests/src/FilamentCashierChip/Feature/CrossTenantIsolationTest.php` | `75e0389b8c1e3b1bfca23870ff12629755b82485` | Retain | Separate invoice/subscription cross-tenant paths and no-owner handling. |
| `tests/src/FilamentInventory/Unit/InventoryStatsAggregatorTest.php` | `2ea06506ed2dafa6f536fa7509ccece209f0b738` | Consolidate | Reuse overview fixture for low/out-of-stock count assertions; retain movement and scoped aggregation. |
| `tests/src/Inventory/Unit/Actions/TransferInventoryTest.php` | `075887725fd5d355e327fa2d6f5ae429848219b1` | Consolidate | One successful transfer verifies source/destination quantities, destination creation, single ledger movement and event identity; keep malformed, missing, insufficient and reserved-stock rejection. |
| `tests/src/Signals/Feature/RecordingConfigTest.php` | `7d8af4cd7b80e67b5ada4363110e6a9d8feba511` | Retain | Literal dotted config names, transition-specific refund key and disabled reads. |
| `tests/src/Affiliates/Unit/AffiliateConversionDataTest.php` | `1613355bd14c3e01906fdd731eaa584e5abf01a8` | Consolidate | Reuse identical immutable constructor fixture for exact serialization; retain null timestamp, model projection and readonly contract. |
| `tests/src/Signals/Unit/RecordingTransactionTest.php` | `a9e99af32a24d8b0c71a0841366aa371f9cf8b7a` | Retain | Callback identity, concurrency/lost connection passthrough and transaction machinery failures. |
| `tests/src/Orders/CompositeOrderFromCartTest.php` | `612d87eb0478a28294470a443513ac022d34ff3c` | Retain | Package snapshot, standalone distinction, stale price and unit refund allocation. |
| `tests/src/Events/Regression/NotificationQueryBoundsTest.php` | `47dadffd482a99e830bf2d23e4ec1c5c2c3efc79` | Retain | Distinct audience deduplication, query bounds, chunk threshold and integer identifiers. |
| `tests/src/Cart/Unit/ContextualBuyablesTest.php` | `e26306c3ed622be2da6c1ad1c8ce9f16e238a957` | Retain | Context canonicalization, tamper rejection, cart line identity and capacity revalidation. |
| `tests/src/Authz/Unit/ScopedPolicyExceptionPropagationTest.php` | `af7f2e1714fbc80c57b728c1f33e439f3b852416` | Retain | Policy exceptions and fail-closed scope resolution across all resolver modes. |
| `tests/src/Docs/Feature/DocApprovalVersionTest.php` | `aeb9309dbc198b8fba064b286b596e4a5949691a` | Retain | Approval persistence, expiration, multiple approvals, version snapshots and cascade. |
| `tests/src/Chip/Unit/Services/LocalAnalyticsServiceTest.php` | `eb3bedb12a7184a321f5f97b9308621391c3f943` | Retain | Provider time, full/partial refunds, revenue, methods, failures and dashboard contracts. |
| `tests/src/Addressing/Traits/HasAddressesTest.php` | `9230c70f29464ae543a11180ca78809bfbe87809` | Retain | Primary switching, relation invalidation, attachment type isolation and validity windows. |
| `tests/src/Checkout/CompositeCartRevalidatorTest.php` | `0dbdcb2d61ab45453da8f694c0cddbd365b2ee29` | Retain | JSONB roundtrip and distinct stale cart contents, catalog, price, archive and discount cases. |
| `tests/src/Shipping/Feature/Actions/UpdateShipmentStatusTest.php` | `5fbc5fb99f8cbfd9f4ecbe9b38ee54627b74984c` | Retain | State transitions, tracking metadata, stale state rejection and atomic event rollback. |
| `tests/src/Checkout/CalculateTaxStepTest.php` | `66ae9600338a539abc7048320f62047971fcdc46` | Retain | Tax contract, exemption, row identity mismatch, order independence and inclusive tax. |
| `tests/src/FilamentCashier/Unit/GatewayBackedListDelegationTest.php` | `67d9edc6fc3454882f435b21d48656c3ba02d7e0` | Retain | Gateway-backed subscription owner scope and invoice delegation. |
| `tests/src/Chip/Unit/Webhooks/MoreWebhooksTest.php` | `353c5658ef1a36525368436ea008fc2ce897f074` | Retain | Dispatcher-backed event types, retry schedule, custom handler and owner context. |
| `tests/src/Authz/Unit/GlobalRoleFreshnessTest.php` | `f8200b75aa234785067400e28976fc2e0f3eef7d` | Retain | Fresh role grants, revocations and sync across loaded instances, teams and scoped global bypass. |
| `tests/src/Authz/Unit/TeamResolverScopeSwitchingTest.php` | `ab4227a0914fa4044946a9bf1d835f2dd3a907ed` | Retain | Default/custom resolver, immovable resolver rejection, invalid references and nested restoration. |

## Post-merge reconciliation — 100-file structural screen and 14 full reviews

- Retrieved the next 100 files at `1384f3946480447afc0f54a75b35f1ffd81febc9`. Screened Pest test declarations and normalized assertion-line similarity for potential consolidation. This is candidate detection, not a proof of duplicate behavior or complete manual review. Read 14 complete sources and consolidated 7; removed 15 test declarations and 128 net test lines. No production or workflow changes. Remaining 86 screened files are deliberately not credited as manual reviews. Current manual inventory: 2,290/2,413 matching reviewed hashes; 123 remaining. CI pending.

| File | Reviewed blob | Disposition | Reason |
| --- | --- | --- | --- |
| `tests/src/FilamentSignals/Unit/InteractionRulePageGuardsTest.php` | `f094f89878e0a04790f164d08c8211942b4681f1` | Retain | Retain separate permission, owner slug uniqueness, bounded bulk scan allocation and authenticated operator preview isolation. |
| `tests/src/FilamentCashier/Unit/ListSubscriptionsPageTest.php` | `4ce78d8ee9670fd6adacdf79ea05553354d5fa22` | Retain | Retain both gateway configuration and Livewire tab/status/record-key behavior beyond the earlier owner-wide list smoke test. |
| `tests/src/Docs/Feature/DocumentLifecycleTest.php` | `ab8ee871ecf77afc22bbea207a08c10899cd7e7d` | Retain | Retain lifecycle, transaction rollback, terminal financial and e-invoice evidence, canonical storage paths and dependent deletion. |
| `tests/src/Events/DefaultEventCheckoutIntentResolverTest.php` | `518d4b447c5631893f96939cbcd59645d1485178` | Retain | Retain occurrence and session resolution because the session-specific ticket identity and participant attributes are separate contracts. |
| `tests/src/Orders/OrderCreationValidationTest.php` | `a3a3c7479e6083ba30183467e9c1a38802d76eeb` | Retain | Retain validation and atomicity, cache lock timeout, owner isolation, whitespace retries, conflict message redaction and monetary range. |
| `tests/src/FilamentDocs/Unit/PermissionsTest.php` | `6cf2b57af90058273582ee81c30882cbded83bf5` | Retain | Retain separate action abilities, resource namespaces, approval assignment, reporting and version restore authorization. |
| `tests/src/Products/GenericCompositePackageTest.php` | `7b97d029d03777f6d9d1f11673d11322bb81a05b` | Retain | Retain non-shipping and mixed capacity paths, component replacement/deletion, variant support, contextual capacity and snapshot fingerprint. |
| `tests/src/Inventory/Unit/Models/InventorySerialHistoryTest.php` | `4261cf78ce14e6c25f501f16a344c0d8db7ff531` | Consolidate | Consolidate three independent relationship assertions on a persisted transfer with distinct source/destination; keep polymorphic identity, event enum, scopes and casts. |
| `tests/src/Cart/Feature/Conditions/ConditionsTest.php` | `4147a15a94d517db6b86d0e10c0d38be3541c449` | Consolidate | Combine single removal with clearing a restored set of cart conditions; keep calculation variants, item paths, lazy/eager and cap behavior. |
| `tests/src/Affiliates/Unit/AffiliateFraudSignalModelTest.php` | `27d784f86dfb9f91a2a52f8554ccdd727424af47` | Consolidate | Combine required-field persistence and feature-directory identity resolution; keep no ORM relation, fraud status scopes, distinct review actions and enum check. |
| `tests/src/Affiliates/Unit/AffiliateLinkModelTest.php` | `f84696b8df3ee27fde8c4876e58a66f9f983f3bb` | Consolidate | Combine click/conversion counter increments on one link with explicit independence checks; keep zero-rate, history deletion protection and program ownership validation. |
| `tests/src/Communications/CommandTest.php` | `f242de4feef5d01b5870be7d1102425bf849fdcd` | Consolidate | Consolidate the five empty-event replay command smoke cases into one test with each exact option set; retain independent owner conflict, prune, expiry and dry-run outcomes. |
| `tests/src/Communications/NotificationInboxTest.php` | `933965d7a89a01a5846163386aa638f38f5170c8` | Consolidate | Consolidate UUID identity with minimal creation, three enum casts on one reloaded row, and default/custom table resolution; retain recipient isolation, scopes, relations, timestamps and JSON. |
| `tests/src/Affiliates/Unit/AffiliateCommissionTemplateModelTest.php` | `c3fb00b6848d572d1abaa0f423896850b50f111e` | Consolidate | Consolidate the three rule readers on one populated template; preserve empty-rules case, distinct creation modes, default demotion, casts and administration boundaries. |

### Screened only — full manual review still required

- `tests/src/Communications/AutoCaptureTest.php` at `c11de5e9f990f55081b876bf94dd288cf888a09b`
- `tests/src/Signals/Feature/RecursivePrivacyFilterTest.php` at `5c94bd10af9cd810e1d149719b8511d908eed6d6`
- `tests/src/Ticketing/Feature/IssuanceSecurityTest.php` at `4cf6ec2e74fde47061636e2eaee7bffb9ee9d58b`
- `tests/src/Seating/Feature/ConvertHoldsToAllocationsActionTest.php` at `74bbf160781c1f6206a4527e45b2ae5701e7288a`
- `tests/src/Chip/Feature/ChipWebhookOwnerResolutionTest.php` at `14d564b703df73e089000916c748dc16b196423a`
- `tests/src/FilamentCashier/Unit/AdminSubscriptionScopeTest.php` at `53d95bfc3ec16ca3d229a1c4d6bfe91c1c158af9`
- `tests/src/FilamentCashier/Unit/CustomerPortalSubscriptionsTest.php` at `80529f17eee0358110e37b9ab6344dff10618608`
- `tests/src/Engagement/ReminderCommandTest.php` at `f6c7ec8a80d48f291ef2d6d15817d81776cec077`
- `tests/src/CommerceSupportMigration/SettingsMigrationPathTest.php` at `2b6f2ca3ae9ebdb20f7d65dd8eaa02a6ec443746`
- `tests/src/Chip/Unit/Services/Collect/PurchaseIdempotencyTest.php` at `276e0a646cb4eef464870052275e3bafd9f53cb0`
- `tests/src/Signals/Feature/CommerceIntegrationTest.php` at `ea6e8a88593fd25a458d917f2f7c781bd2b33266`
- `tests/src/Growth/CommerceSignalsRecorderGrowthIntegrationTest.php` at `67b08d54db75eb66208cf61f6eb5379e8040d443`
- `tests/src/Chip/Feature/ListenersIntegrationTest.php` at `0a8ec3f93d63922863b8943b019aeaaa7acb1773`
- `tests/src/FilamentFeedback/Unit/FeedbackAuditUiTest.php` at `45194c91592d8f4155c9a6f93a9653a4f01447d2`
- `tests/src/Promotions/IssueVouchersFromPromotionTest.php` at `75acddddc8033ee16992967b8453decd92dcf88b`
- `tests/src/Signals/Feature/RecognizedRevenueTest.php` at `fdec4cb460ab43e5d3a5a68cecb0a717a453ae25`
- `tests/src/Chip/Unit/Http/HttpTest.php` at `ec969267d9b2b54dc11b176a61ae5dfbe210be0a`
- `tests/src/FilamentCashierChip/Feature/CustomerOwnerScopingTest.php` at `7929d98b61c8a4d32697617568bb0c54bd485e51`
- `tests/src/Vouchers/Unit/VoucherModelScopesTest.php` at `4bdb192f828d6cd9c75190a25c03138aff162cc4`
- `tests/src/Checkout/DocumentsDispatchedEventTest.php` at `22fd1c43d8c20ade09e17c11a42187e734ee7552`
- `tests/src/Rewards/Ledgers/RewardAppealAdjustmentTest.php` at `3b2ea7b759a7098f0e8fc321ddb70b2b4ac3cf3a`
- `tests/src/Communications/CommunicationTest.php` at `711f7c7cffc0035e5427bfb5a9d9680058ef71a9`
- `tests/src/FilamentAffiliates/Unit/BridgesTest.php` at `c57e56bc7419ed17977baf4c704b32b07dd2bee7`
- `tests/src/FilamentProducts/Integration/ProductImportExportTest.php` at `cbc656134eb76fed917959e48451045c3ea3c22b`
- `tests/src/Addressing/Traits/HasAddressesPrimaryAddressTest.php` at `65626b12bfdc858731ef97b4233089b0c1570c28`
- `tests/src/FilamentChip/Feature/WidgetAggregatesTest.php` at `5994b68817fdb9dc0dd0c5a865ab5074b9954d1e`
- `tests/src/Chip/Unit/Services/WebhookEventDispatcherTest.php` at `8b19f4876548f98be7eae9817dfda94b65423b63`
- `tests/src/FilamentInventory/Unit/ResourcesTest.php` at `4a84c4363018e3a633912adf3b8c16bee7e001c0`
- `tests/src/Inventory/Feature/CheckoutReservationConcurrencyTest.php` at `f17787538d99e955c95aebfb0377260540b50e18`
- `tests/src/Signals/Feature/LifecycleIdempotencyTest.php` at `aef6610c7f496911b18ec9ceb65f21c511149dbc`
- `tests/src/FilamentCashier/Unit/CashierOwnerScopeTest.php` at `4feb124500e484bbdec0f48e656d433973ed07f7`
- `tests/src/Affiliates/Unit/AffiliateApiControllerTest.php` at `c37ee34a090a99d36a2f48e5b388fa3ee00681b3`
- `tests/src/FilamentCashier/Feature/UnifiedBillingResourceRuntimeTest.php` at `4ba47024c5206ef32998335c8c0603acd3c249f4`
- `tests/src/Products/VariantCombinationIdentityTest.php` at `9cb6807c5d4b6b0eabf8cad27fd9126f8df3db64`
- `tests/src/Inventory/Unit/InventoryServiceTest.php` at `e2b4d52937291f9278449951260feb46845a3cf9`
- `tests/src/Orders/Engine/OrderPaymentRaceTest.php` at `fa3ea804c337169dfd20fc37a86bafa3d67086d8`
- `tests/src/Addressing/Actions/ImportPostalCodeAdminDataActionTest.php` at `e907e568cd683c020043742a7031771eca78b52a`
- `tests/src/Rewards/Ledgers/RewardBadgeMilestoneTest.php` at `22c4901578942092bcaa44739b0e51d25bc088a3`
- `tests/src/Authz/Unit/AuthzRequestCacheTest.php` at `78d18be0e42febc21a2b7e5c33b232900d836f2c`
- `tests/src/Affiliates/Unit/CreateTrackingLinkActionTest.php` at `36f29d99ce234929a5b28475503e0041ab7b36ff`
- `tests/src/Orders/OrderIntakeTest.php` at `5fa1af3f4bb6a7ebc36a85ed5076389a3e578198`
- `tests/src/Affiliates/Unit/AffiliateAttributionModelTest.php` at `5dc2a44f60f5dbe4e48adcd95d047ecec62f6a9a`
- `tests/src/Authz/Unit/RejectedTeamScopeRestorationTest.php` at `15bf03e3aa0e36f64c9013c351085ce59d28a7aa`
- `tests/src/Chip/Feature/WebhookHandlersIntegrationTest.php` at `ee2286764b2ebf8b43df796a8d63a0897cbc8907`
- `tests/src/Affiliates/Unit/AffiliateProgramMembershipTest.php` at `6fd41fa7dd0ac1dca7a64f86b0761fbf09c07c20`
- `tests/src/Chip/Feature/OwnerScopingTest.php` at `70f8cc423a72846ba2df24828fdc85e244a4f864`
- `tests/src/CommerceSupport/OwnerCacheTest.php` at `b2cb1bb13257c9999141bb3a5de4a298f99ca7bc`
- `tests/src/Pricing/CalculateManyTest.php` at `18c5fa3d7af4da9ee581b02566d379b7c94692ae`
- `tests/src/Inventory/Unit/InventoryBackorderTest.php` at `1337aef8b9395e6da3702a2c844e2e3acd945eb4`
- `tests/src/CommerceSupport/WebhooksTest.php` at `2e9c8cb2b73075c4593929517a28e8bbfd7bb5f5`
- `tests/src/Cart/Unit/Traits/ManagesBuyablesTest.php` at `cb96d39ce506cc0ef18b5f5c2bc40b968c32bb2f`
- `tests/src/Vouchers/Unit/VoucherValidatorTest.php` at `1e975afd2268e418c7253bfaa23b9dfae1558414`
- `tests/src/Vouchers/Unit/ActionsTest.php` at `dca189646d53256b12c725066aaac5ef92f08660`
- `tests/src/Chip/Unit/Testing/WebhookSimulatorTest.php` at `9476f920f08016d0cc649b6b9f5eca8fa0600a56`
- `tests/src/Affiliates/Integration/FraudDetectionTest.php` at `6f6ed21ffcbe796d330b2b75abbf350db0349b10`
- `tests/src/Feedback/FeedbackAuditRegressionTest.php` at `4c76ba2f1932b0d9c991beceda1c628e23cbc3a4`
- `tests/src/Shipping/Feature/Models/ShippingZoneTest.php` at `d3e967939061531f17c533c936ca2703b317e002`
- `tests/src/Events/SiblingSessionParentCapacityTest.php` at `a8bf051ae998b57f4d687b3d59cb5b41099151cd`
- `tests/src/Inventory/Unit/InventoryBatchTest.php` at `138f1df0961e6a92af3afe9cd1d0cbfda3b70616`
- `tests/src/Shipping/Feature/Models/ReturnAuthorizationTest.php` at `d8de67fbd8db305265c5e3b92084b1e889bd4408`
- `tests/src/Inventory/Unit/Services/BackorderServiceTest.php` at `62daac70ff2eb3cb6015da1e688f3ce6a86986b3`
- `tests/src/Cart/Unit/Storage/InMemoryStorageContractTest.php` at `fb25e97937a950f562e699ad6b788a7efa03b17a`
- `tests/src/Inventory/Unit/Services/SerialServiceTest.php` at `67796a787b8fefe206d960a673f629d722d07aa1`
- `tests/src/Shipping/Feature/Drivers/ZoneBasedShippingDriverTest.php` at `dccc6f5a787be6a86dd8579dce7729ac5f9ef07e`
- `tests/src/Tax/Postgres/TaxReferenceLockConcurrencyTest.php` at `efa7b31af68a6cd4a23fb6b9d4569321218da4b7`
- `tests/src/Pricing/PriceListModelExtendedTest.php` at `5a1d0e5ddd81447bd430ed14d44ab4e94ea0e1c8`
- `tests/src/Inventory/Unit/Services/ReplenishmentServiceTest.php` at `c10bd4736230637fb59dcc1b0f0827f43e782196`
- `tests/src/Shipping/Feature/Integrations/PackageUnitWorkflowTest.php` at `878db017d3386715d6da33b19ad6adeae437c873`
- `tests/src/Shipping/Feature/Services/ShipmentServiceTest.php` at `8bef773ba8e5991f31b8d3aeb4a3f212d55ea0f8`
- `tests/src/FilamentChip/Feature/OwnerScopingAndWidgetsTest.php` at `28a31d517aab7c905b6048bff4ed7affb7a00c04`
- `tests/src/FilamentVouchers/Unit/AffiliateReportingContextResolverTest.php` at `9912b055f70c917b5ddb09890b4dfc6de2bc5bb8`
- `tests/src/Events/CreateEventRegistrationsStepTest.php` at `350fc07a3782dc26eb4cd2821a2c9ef648bbb603`
- `tests/src/Affiliates/Feature/OutcomeRedispatchTest.php` at `d4aa43a5d48542e34143404955941025130bd650`
- `tests/src/CommerceSupport/OwnerScopeTest.php` at `e95b8800af4a6e0d29b24a087e9a920bcc53571c`
- `tests/src/Affiliates/Unit/ProgramFeatureApisTest.php` at `849e8e6abe3ecd5ca4734f78434c5c21d0586fcc`
- `tests/src/Affiliates/Unit/FraudDetectionServiceTest.php` at `74287a1a0592551b29acdc9a26d95ad3effc4631`
- `tests/src/Promotions/PromotionModelExtendedTest.php` at `e5d2be9e19c8e8143425ce99a85b2f3722ce5228`
- `tests/src/AffiliateNetwork/Unit/Services/OfferImportServiceTest.php` at `60f7837db60355852c3b88b95058c92bca43c29d`
- `tests/src/Signals/Feature/AffiliatesIntegrationTest.php` at `d2424ed5c39a37d773eb0a249b6449473c041321`
- `tests/src/Communications/ActionsTest.php` at `922674ac73d32d3bd886443d936aef6ec43290cf`
- `tests/src/References/ReferenceDeletionTest.php` at `712bc2be754d8912191d31301d09d8fb2bf4ec63`
- `tests/src/Vouchers/Unit/VoucherWalletTest.php` at `d926da2f987121aa3cda8ebf1acdcaa4395cb014`
- `tests/src/Addressing/ReferenceIntegrity/ReferenceExportTest.php` at `5fd8a94abed958105a23bdb771fba1466aadc9fa`
- `tests/src/Cart/Feature/Database/CartRevisionContractTest.php` at `25551ff7da0a8ac335e4d127f4934f8684185401`
- `tests/src/Shipping/Unit/Services/ShippingZoneResolverTest.php` at `bc7779fc18a811ce91db8a2c4ffc66dfd1926f8d`
- `tests/src/CommerceSupport/WebhookOwnerDedupTest.php` at `404155f6165597ea2d95444453a940ff6dac8d5b`

## Additional full-source reviews

| File | Blob | Disposition | Reason |
| --- | --- | --- | --- |
| `tests/src/Communications/AutoCaptureTest.php` | `c11de5e9f990f55081b876bf94dd288cf888a09b` | Keep | Distinct aggregate creation, multi-channel deduplication, delivery transition, disabled feature, unknown family, allowlist and managed-context boundaries. |
| `tests/src/Signals/Feature/RecursivePrivacyFilterTest.php` | `5c94bd10af9cd810e1d149719b8511d908eed6d6` | Keep | Preserve nested map/list redaction, allowlist semantics, depth/node budgets, public endpoints, direct action, trusted recorder and key normalization. |
| `tests/src/Ticketing/Feature/IssuanceSecurityTest.php` | `4cf6ec2e74fde47061636e2eaee7bffb9ee9d58b` | Keep | Independent issuance limits, collision retry, holder validation and authorization, transfer entrypoint, bounded random retry rollback and ownership modes. |

| `tests/src/Seating/Feature/ConvertHoldsToAllocationsActionTest.php` | `74bbf160781c1f6206a4527e45b2ae5701e7288a` | Keep | Distinct ownership, active-allocation uniqueness at action and DB boundaries, stale/expired holds, bidirectional capacity, atomic rollback and persistence veto. |
| `tests/src/Chip/Feature/ChipWebhookOwnerResolutionTest.php` | `14d564b703df73e089000916c748dc16b196423a` | Keep | Preserve mapped/unmapped/malformed brand ownership, disabled mode, cross-owner deduplication and forged queued metadata rejection. |
| `tests/src/FilamentCashier/Unit/AdminSubscriptionScopeTest.php` | `53d95bfc3ec16ca3d229a1c4d6bfe91c1c158af9` | Keep | Distinct privileged lookup, cross-owner denial, bulk atomic validation, customer self-service boundary and successful cancellation event. |
| `tests/src/FilamentCashier/Unit/CustomerPortalSubscriptionsTest.php` | `44857026d646bbd023b3ae1fc81e46de12f33d20` | Consolidate | Share identical subscription schema setup and remove redundant billable config assignments; preserve portal lifecycle, missing lookups and pagination cases. |
| `tests/src/Engagement/ReminderCommandTest.php` | `f6c7ec8a80d48f291ef2d6d15817d81776cec077` | Keep | Independent due/terminal state, exactly-once command, tenant dispatch, selected cancellation, expiry, bounded reads, absent listener and partial uniqueness. |
| `tests/src/CommerceSupportMigration/SettingsMigrationPathTest.php` | `2b6f2ca3ae9ebdb20f7d65dd8eaa02a6ec443746` | Keep | Actual subprocess harness validates both provider orders before and after independent config and route cache boundaries. |
| `tests/src/Chip/Unit/Services/Collect/PurchaseIdempotencyTest.php` | `276e0a646cb4eef464870052275e3bafd9f53cb0` | Keep | Distinct credential/reservation, cache/durable replay, fingerprint conflict, deterministic projection, identity promotion and webhook-first adoption. |
| `tests/src/Signals/Feature/CommerceIntegrationTest.php` | `ea6e8a88593fd25a458d917f2f7c781bd2b33266` | Keep | Independent event entrypoints and owner routing for checkout started, completed and order paid, including distinct payload and revenue contracts. |
| `tests/src/Growth/CommerceSignalsRecorderGrowthIntegrationTest.php` | `67b08d54db75eb66208cf61f6eb5379e8040d443` | Keep | Preserve experiment attribution, strict missing-attribute mode, foreign ambient resolver and missing revenue failure. |

## Additional 50 full-source reviews

| File | Blob | Disposition | Reason |
| --- | --- | --- | --- |
| `tests/src/Chip/Feature/ListenersIntegrationTest.php` | `0a8ec3f93d63922863b8943b019aeaaa7acb1773` | Keep | Distinct nonpurchase, missing identity, config, stale snapshot, payment/refund deduplication and owner boundaries. |
| `tests/src/FilamentFeedback/Unit/FeedbackAuditUiTest.php` | `45194c91592d8f4155c9a6f93a9653a4f01447d2` | Keep | Anonymous redaction, owner authorization, enum labels, query budget and export scope. |
| `tests/src/Promotions/IssueVouchersFromPromotionTest.php` | `75acddddc8033ee16992967b8453decd92dcf88b` | Keep | Owner modes, collision retries, limits, cross-connection and atomic rollback. |
| `tests/src/Signals/Feature/RecognizedRevenueTest.php` | `fdec4cb460ab43e5d3a5a68cecb0a717a453ae25` | Keep | Revenue recognition across payment lifecycle, partial payments, refunds and retries. |
| `tests/src/Chip/Unit/Http/HttpTest.php` | `ec969267d9b2b54dc11b176a61ae5dfbe210be0a` | Keep | Response payload variants, signatures, deduplication and middleware branches. |
| `tests/src/FilamentCashierChip/Feature/CustomerOwnerScopingTest.php` | `7929d98b61c8a4d32697617568bb0c54bd485e51` | Keep | Query visibility and record authorization under separate owner contexts. |
| `tests/src/Vouchers/Unit/VoucherModelScopesTest.php` | `4bdb192f828d6cd9c75190a25c03138aff162cc4` | Keep | Availability, redemption counters, usage limits, relationship and aggregate behavior. |
| `tests/src/Checkout/DocumentsDispatchedEventTest.php` | `22fd1c43d8c20ade09e17c11a42187e734ee7552` | Keep | Routing and real document emission, rollback, settlement and global scope. |
| `tests/src/Rewards/Ledgers/RewardAppealAdjustmentTest.php` | `3b2ea7b759a7098f0e8fc321ddb70b2b4ac3cf3a` | Keep | Role separation, appeal windows, forgery, immutable evidence and adjustment idempotency. |
| `tests/src/Communications/CommunicationTest.php` | `711f7c7cffc0035e5427bfb5a9d9680058ef71a9` | Keep | Communication lifecycle, payloads, associations and dependent removal. |
| `tests/src/FilamentAffiliates/Unit/BridgesTest.php` | `c57e56bc7419ed17977baf4c704b32b07dd2bee7` | Keep | Bridge configuration, adapter resolution and owner boundaries. |
| `tests/src/FilamentProducts/Integration/ProductImportExportTest.php` | `cbc656134eb76fed917959e48451045c3ea3c22b` | Keep | Authorization, transactional import, limits, monetary data, formula handling and export. |
| `tests/src/Addressing/Traits/HasAddressesPrimaryAddressTest.php` | `65626b12bfdc858731ef97b4233089b0c1570c28` | Keep | Primary address cache, partial projections, owner switching, global overrides and pivot integrity. |
| `tests/src/FilamentChip/Feature/WidgetAggregatesTest.php` | `5994b68817fdb9dc0dd0c5a865ab5074b9954d1e` | Keep | Widget-specific aggregation, query budget, cache and owner handling. |
| `tests/src/Chip/Unit/Services/WebhookEventDispatcherTest.php` | `8b19f4876548f98be7eae9817dfda94b65423b63` | Keep | Payload extraction, invalid types, metadata and event contracts. |
| `tests/src/FilamentInventory/Unit/ResourcesTest.php` | `4a84c4363018e3a633912adf3b8c16bee7e001c0` | Keep | Resource-specific schemas, stock badges, serial filters and cross-tenant batches. |
| `tests/src/Inventory/Feature/CheckoutReservationConcurrencyTest.php` | `f17787538d99e955c95aebfb0377260540b50e18` | Keep | Real concurrent reservation races, barriers, locks and rollback. |
| `tests/src/Signals/Feature/LifecycleIdempotencyTest.php` | `aef6610c7f496911b18ec9ceb65f21c511149dbc` | Keep | Retry identity, identifier limits, delimiter collisions, refund listeners and affiliate semantics. |
| `tests/src/FilamentCashier/Unit/CashierOwnerScopeTest.php` | `4feb124500e484bbdec0f48e656d433973ed07f7` | Keep | Owner-scoped billing query behavior, disabled scope and independent schema variants. |
| `tests/src/Affiliates/Unit/AffiliateApiControllerTest.php` | `c37ee34a090a99d36a2f48e5b388fa3ee00681b3` | Keep | API response branches, creative data, tracking links and access boundaries. |
| `tests/src/FilamentCashier/Feature/UnifiedBillingResourceRuntimeTest.php` | `4ba47024c5206ef32998335c8c0603acd3c249f4` | Keep | Actual Livewire resource row, header and bulk actions and billing policy. |
| `tests/src/Products/VariantCombinationIdentityTest.php` | `9cb6807c5d4b6b0eabf8cad27fd9126f8df3db64` | Keep | Variant identity, option changes, drift, manual records, constraints and owner isolation. |
| `tests/src/Inventory/Unit/InventoryServiceTest.php` | `e2b4d52937291f9278449951260feb46845a3cf9` | Keep | Stock operations, events, reservations, query budgets and ledger rollback. |
| `tests/src/Orders/Engine/OrderPaymentRaceTest.php` | `fa3ea804c337169dfd20fc37a86bafa3d67086d8` | Keep | Preserve actual parallel payment races and repeated concurrency rounds. |
| `tests/src/Addressing/Actions/ImportPostalCodeAdminDataActionTest.php` | `e907e568cd683c020043742a7031771eca78b52a` | Keep | Provenance, replacement scopes, conflicts, atomicity and locking. |
| `tests/src/Rewards/Ledgers/RewardBadgeMilestoneTest.php` | `22c4901578942092bcaa44739b0e51d25bc088a3` | Keep | Milestone cycles, awards, corrections, revocations and scope. |
| `tests/src/Authz/Unit/AuthzRequestCacheTest.php` | `78d18be0e42febc21a2b7e5c33b232900d836f2c` | Keep | Authorization cache invalidation, rollback, teams, queues, connections and Octane. |
| `tests/src/Affiliates/Unit/CreateTrackingLinkActionTest.php` | `36f29d99ce234929a5b28475503e0041ab7b36ff` | Keep | Caller tokens, invalid references, no-cart outcomes, owner modes and human clicks. |
| `tests/src/Orders/OrderIntakeTest.php` | `5fa1af3f4bb6a7ebc36a85ed5076389a3e578198` | Keep | Intake idempotency, persistence, conflicting data and event dispatch. |
| `tests/src/Affiliates/Unit/AffiliateAttributionModelTest.php` | `7e97830e3b3b10bd9ff57543ce998ccf032b72c1` | Consolidate | Five tracking-field tests into one persisted and refreshed record with every exact value assertion. |
| `tests/src/Authz/Unit/RejectedTeamScopeRestorationTest.php` | `15bf03e3aa0e36f64c9013c351085ce59d28a7aa` | Keep | Failure restoration, nested scopes and callback exceptions. |
| `tests/src/Chip/Feature/WebhookHandlersIntegrationTest.php` | `ee2286764b2ebf8b43df796a8d63a0897cbc8907` | Keep | Distinct failure classifications, handlers and payment-state outcomes. |
| `tests/src/Affiliates/Unit/AffiliateProgramMembershipTest.php` | `6fd41fa7dd0ac1dca7a64f86b0761fbf09c07c20` | Keep | Membership state, eligibility, approval, custom terms and dates. |
| `tests/src/Chip/Feature/OwnerScopingTest.php` | `95690761ed60d36bd1b62748e3e39761fc711a51` | Strengthen | Capture owner A's global row before switching to owner B; previously both reads used the B context. |
| `tests/src/CommerceSupport/OwnerCacheTest.php` | `b2cb1bb13257c9999141bb3a5de4a298f99ca7bc` | Keep | Owner-separated caching, default values, invalidation and store capability branches. |
| `tests/src/Pricing/CalculateManyTest.php` | `18c5fa3d7af4da9ee581b02566d379b7c94692ae` | Keep | Exact batch pricing, parity, owner handling and per-table query budgets. |
| `tests/src/Inventory/Unit/InventoryBackorderTest.php` | `1337aef8b9395e6da3702a2c844e2e3acd945eb4` | Keep | State transitions, fulfillment, cancellation and priority boundaries. |
| `tests/src/CommerceSupport/WebhooksTest.php` | `d0d3eb8744fbe3a43aa8c94c3337d0e762499b24` | Consolidate | Assert initial successful processing and unchanged replay on the same row; preserve independent provider deduplication. |
| `tests/src/Cart/Unit/Traits/ManagesBuyablesTest.php` | `9e013a9465e9c7e8bd50ab3e5d3dfb9eedf9f254` | Consolidate | Assert single and combined weights as successive steps in one cart fixture. |
| `tests/src/Vouchers/Unit/VoucherValidatorTest.php` | `1e975afd2268e418c7253bfaa23b9dfae1558414` | Keep | Validation of targeting, lifecycle, codes, usage caps and snapshot/live contexts. |
| `tests/src/Vouchers/Unit/ActionsTest.php` | `dca189646d53256b12c725066aaac5ef92f08660` | Keep | Creation, optional fields, wallet usage, affiliation and owner constraints. |
| `tests/src/Chip/Unit/Testing/WebhookSimulatorTest.php` | `22169398ecb06edf3d011f7b25503aa0851e8851` | Strengthen | Replace instance-only assertion for specific event factory with exact event type and status. |
| `tests/src/Affiliates/Integration/FraudDetectionTest.php` | `6f6ed21ffcbe796d330b2b75abbf350db0349b10` | Keep | Independent fraud rules, clean paths, risk score aggregation and event behavior. |
| `tests/src/Feedback/FeedbackAuditRegressionTest.php` | `4c76ba2f1932b0d9c991beceda1c628e23cbc3a4` | Keep | DB uniqueness, owner policy, archived lifecycle, template precedence, cross-owner metrics and veto rollback. |
| `tests/src/Shipping/Feature/Models/ShippingZoneTest.php` | `d3e967939061531f17c533c936ca2703b317e002` | Keep | Country/state/postcode/radius matching with distinct missing-input and negative cases. |
| `tests/src/Events/SiblingSessionParentCapacityTest.php` | `631954838ee35e0d0ce034f379554ec85e446cab` | Consolidate | Parameterize both null-capacity directions without dropping either case; preserve races and rollback. |
| `tests/src/Inventory/Unit/InventoryBatchTest.php` | `138f1df0961e6a92af3afe9cd1d0cbfda3b70616` | Keep | Expiry boundary, allocation states, quarantine guards and stock mutation paths. |
| `tests/src/Shipping/Feature/Models/ReturnAuthorizationTest.php` | `65b239e4111b85a99edb93f8568673b004be0c39` | Consolidate | Draft creation and unique RMA number generation share the first persisted record. |
| `tests/src/Inventory/Unit/Services/BackorderServiceTest.php` | `62daac70ff2eb3cb6015da1e688f3ce6a86986b3` | Keep | Stale quantities, priority fulfillment, aggregate reads, location exclusion and rollback. |
| `tests/src/Cart/Unit/Storage/InMemoryStorageContractTest.php` | `fb25e97937a950f562e699ad6b788a7efa03b17a` | Keep | Both in-memory doubles must enforce revision, ABA prevention, JSON equality, merge and guarded cleanup contracts. |

| `tests/src/Cashier/Unit/OwnerScopedQueryTest.php` | `0997d03aaddc1ed71891a873c09af58b1a47573d` | Consolidate | Combine identical plain-owner fixtures; preserve null-owner and include-global reads, assert exact matching subscription ID for dual ownership. All distinct fail-closed paths retained. |
| `tests/src/FilamentReferrals/FilamentReferralsTest.php` | `e44bbc643e4139d56b42145616c4262e56d5c67a` | Consolidate | Share the owner pair across invite and reward lists; retain pending visibility and add qualified invite visibility checks; remove redundant pre-create list smoke. Preserve validation, privacy and fulfillment cases. |

- Follow-up at baseline `d377663aef8e7edbb9459dd47f5c5d6e2a91c230`: two full-source reviews, two edited files, 2 fewer test declarations and 28 net test lines removed. Runtime verification pending.

| `tests/src/Inventory/Unit/Services/SerialLookupServiceTest.php` | `33e69ee15d06f31be395070d38a64b59652fbc40` | Consolidate | Combine exact lookup, missing, existence and validation tests; share model/batch/location and sellable/location fixtures and assert exact persisted identities. |
| `tests/src/Inventory/Unit/Services/SerialServiceTest.php` | `c70b772afcaa3f629d3e8175154b0739b8760d83` | Consolidate | Remove three duplicate lookup tests now covered by the dedicated SerialLookupService suite; retain history and all write/lifecycle/rollback tests. |

- Follow-up at baseline `a5a3cb3f1d177b6e69a28468f36ad162b0a39904`: one additional full-source review and one previously reviewed file revisited; 8 fewer test declarations and 98 net test lines removed. Runtime verification pending.

| `tests/src/Affiliates/Unit/PerformanceBonusServiceTest.php` | `f0d17420d7e110472cf3197e4676357354590b79` | Consolidate | Remove two reflection-only tests that restate the typed PerformanceBonusQueries interface. Consolidate balance credit and conversion assertions with exact financial values. Preserve idempotency, missing balance, inactive/missing affiliate, adjustment and leaderboard cases. |

- Follow-up at baseline `a33449ef5151fe5cfc8bad665615bb20dc1023c5`: one full-source review, 4 fewer declarations and 71 net test lines removed. Runtime verification pending.

| `tests/src/FilamentCart/Feature/RegressionTest.php` | `fcd5023d1854b4fea69de99a848a20412d0d0d0a` | Consolidate | Share badge fixtures and query logging, guarantee log cleanup, and test feature flag plus permission transitions together. Preserve distinct security, queue, money and query-budget regressions. |
| `tests/src/FilamentAddressing/PostalCodeAdminCapabilitiesTest.php` | `8da436965e75bed965a5ee26676ca1a418906d66` | Consolidate | Remove repeated generic user authentication already performed by beforeEach; preserve separate panel-user login and all independent import/export, metadata, authorization, read-only and model-selection cases. |

- Follow-up at baseline `f6e3c3cefe309ddc75baf2ccd1b1e8a33617f6ed`: two full-source reviews, two edited files, 2 fewer declarations and 23 net test lines removed. Runtime verification pending.

| `tests/src/Checkout/VouchersAdapterTest.php` | `c1acd8150222cecc6601f11a5d0e0717d278a5ca` | Strengthen | Remove unreachable interface-absence branch from the installed-voucher integration test; require the actual normalization contract. Assert that empty and promotions-only commitments dispatch no voucher redemption job instead of rechecking fixture length. Preserve all independent financial, tenant identity and live/frozen paths. |

- Follow-up at baseline `80bf7d237ed7010295a9c159e4297f5edb19f2d0`: one full-source review, 8 net test lines removed. Runtime verification pending.

| `tests/src/CommerceSupport/OwnerBatchRunnerTest.php` | `16058e0516ad284fed70e22b0c1934d259ae41f0` | Consolidate | Share the two-owner fixtures for four distinct reduction cases and the explicit-global run/forEach cases; strengthen include-global suppression to assert the exact number and values of callback results, not vacuous every predicates. Preserve fail-closed orphan, malformed tuple, and mixed-model cases. |

- Follow-up at baseline `485f38fccd134b2afae1804ed071e2427008f119`: one full-source review, 4 fewer declarations and 107 net test lines removed. Runtime verification pending.

| `tests/src/Feedback/FeedbackSubmissionTest.php` | `fb17439fc635d2677ac3c580adfd59fc321b926c` | Consolidate | Share foreign form fixtures across invitation and question injection rejections, assert no persisted answers or responses; retain distinct respondent modes, real concurrency, morph alias, anonymity and persistence veto paths. |
| `tests/src/FilamentRewards/RewardAdminAuthzTest.php` | `63fd3a57f3035b1f4390ade14c2e9b2bf3485b1d` | Keep | Distinct real Gate and permissive-host policy boundaries, action handler bypass, per-operation financial authorization, owner picker and projection isolation. No removal justified. |

- Follow-up at baseline `2b4ac5ad511694ae7052c14d34955008a6884006`: two full-source reviews, one edited file, one fewer declaration and 1 net test lines removed. Runtime verification pending.

| `tests/src/References/ReferenceContributorsTest.php` | `e30ee7472adbd1cc577d1d664e0c9eabd318384a` | Consolidate | Combine unordered-set and replay identity tests while retaining both persisted link identities; preserve role, authorization, constructor, chunking and query-budget cases. |
| `tests/src/Inventory/Unit/Models/InventoryReorderSuggestionTest.php` | `d08569730b762deb0b1c9201cf3ab19cbe7d475a` | Consolidate | Share scope fixtures and persisted cast fixture with exact values; retain individual state transition and stale-state regressions. |

- Follow-up at baseline `a95bb5d709877594aa44f930cf78992287122bc1`: two full-source reviews, 8 fewer declarations and 71 net test lines removed. Runtime verification pending.

| `tests/src/Orders/OrderServiceTest.php` | `3a4ffb23a3bf33f94899f80e17dd0fd4a44d5e41` | Consolidate | Share draft order for item and address administration, preserving monetary, persisted contact and nonmutation assertions. Retain distinct cart tax, owner, lifecycle and refund paths. |
| `tests/src/Persons/PersonIdentityModelsTest.php` | `375ec5fd1854743b1c31b1e8c961e56b7a1167af` | Consolidate | Share primary-name replacement and independent type scope fixtures; preserve all distinct identity, ordering, privacy, schema and rollback cases. |

- Follow-up at baseline `8201599298e0b8d84ec18f7fa29503dae6f9d2b2`: two full-source reviews, 2 fewer declarations and 21 net test lines removed. Runtime verification pending.

| `tests/src/Rewards/Ledgers/RewardPayoutCoreTest.php` | `036a1a94306a74bce698b71a46c08744e6518f49` | Consolidate | Share the manual payout submit-confirm lifecycle and confirmation evidence replay fixture, retaining reserve/spend totals, status, audit evidence and rejection of changed replay. |
| `tests/src/Inventory/Feature/CheckoutReservationServiceTest.php` | `3eb11e1c825c0b481e9878e3d05cd4f5e79e5853` | Consolidate | Combine exact reserve replay/conflict and commit/replay/conflicting-order fixtures; verify stock remains unchanged after replay and rejection. Preserve distinct rollback, locks, expiry, isolation and overflow cases. |

- Follow-up at baseline `30c14ec8d2070c08f68db7cfe6aab43c46dca261`: two full-source reviews, 4 fewer declarations and 42 net test lines removed. Runtime verification pending.

| `tests/src/Growth/ProjectExperimentContextIntoSignalPropertiesTest.php` | `8c7158f24f8120ad092a4c239f177a2e78dc32fd` | Consolidate | Combine single assignment projection and null-preservation fixture, keeping strict attribute mode, fallback, multi-context and owner policy cases. |
| `tests/src/Shipping/Feature/Models/ShippingRateTest.php` | `3d1f205f012a7240e6dcbc23a5bb762eac00c9df` | Consolidate | Use a shared persisted zone fixture and exact refreshed cast values; preserve all independent rate formula, eligibility, fallback and boundary cases. |

- Follow-up at baseline `5c6b75ab212c86e2ce1cd70864c03e398bfdc970`: two full-source reviews, 1 fewer declarations and 226 net test lines removed. Runtime verification pending.

| `tests/src/Engagement/PostgresConcurrencyTest.php` | `aeb85505d13526a04b14da4f365c58d73c2ffb5d` | Keep | Independent PostgreSQL two-connection claim fencing, existing/missing counter locks, owner partitions, savepoint recovery, dispatch race and durable deduplication. Do not collapse race boundaries. |
| `tests/src/Pricing/PriceCalculatorTest.php` | `dbb0061c06796de93d0eae82d7eae9d61823df35` | Consolidate | Share tier fixture while retaining bounded/open-ended results, strengthen unmatched batch results, remove unreachable installed-promotions skip and retain targeting, schedule and privacy cases. |

- Follow-up at baseline `de12086161c0942d8e91abef3adf82f098230b9f`: two full-source reviews, 1 fewer declarations and 14 net test lines removed. Runtime verification pending.

| `tests/src/Chip/Feature/WebhookProcessingTest.php` | `c09185b6df29d460180d911fe2168e0e854096d5` | Consolidate | Parameterize payout dispatch fixtures with all three unchanged provider payloads and event classes; retain refunds, deduplication, monitor and purchase contracts. |
| `tests/src/Cart/Unit/Models/ConditionModelTest.php` | `1670f2c2af619243d9d4fe114f3c158784fc1c0c` | Consolidate | Combine rule-context normalization and model scope fixtures; retain every input, exact normalized values, and exact scope membership; preserve independent operator, dynamic-rule and factory paths. |

- Follow-up at baseline `38f47fad245edcc73dab4480c26604b4fa19da1f`: two full-source reviews, 15 fewer declarations and 126 net test lines removed. Runtime verification pending.

| `tests/src/FilamentAffiliateNetwork/Feature/PowerFeatureAdminSurfacesTest.php` | `5a5876a354e2db37d752acde7a889120eda0d1c5` | Consolidate | Share the cache-cleared stats card fixture for both widget and merchant dashboard; preserve independent mounted editor, commission, restriction, postback authorization, encryption and statement transitions. |
| `tests/src/Rewards/Ledgers/RewardAwardEvaluationTest.php` | `728bebb2885552fd88a7b472fdb9ba57685465b4` | Keep | Distinct eligibility variant, monetary readiness, frozen evidence, cap and replay, actor-role, correction, preview and source-change branches; no consolidation justified without changing independence. |

- Follow-up at baseline `a7fa913aa3afb2fa2dd14207189b747a87842496`: two full-source reviews, one fewer declaration and 2 net test lines removed. Runtime verification pending.

| `tests/src/FilamentCashierChip/Feature/RegressionTest.php` | `38f203082478ae277945069054ffd605cb5607ff` | Consolidate | Share active/trialing fixture across subscriber and distribution assertions; assert exact owner visibility; preserve independent regression cases. |
| `tests/src/Affiliates/Unit/AffiliateModelTest.php` | `4b780523c034b0dc05c71698a5180a8a0a2c0c18` | Consolidate | Share empty affiliate reader fixture and creation-to-activation event lifecycle; preserve each reader and dispatch assertion. |

- Follow-up at baseline `2313485b51e17737b1da6ea6a8c2ac62bae5773e`: two full-source reviews, 6 fewer declarations and 62 net test lines removed. Runtime verification pending.

| `tests/src/Feedback/RegressionTest.php` | `614829b0dee6ba78897401a307dc743e2cf671db` | Consolidate | Fold analytics DTO assertions into real score calculation; share invitation fixture while preserving due, fresh, terminal, null expiry and serialization checks. |
| `tests/src/Chip/RegressionTest.php` | `2dd2cbd3af13e1485e079b9e25c6f8f232065881` | Retain | Distinct provider mutation caching, signature ordering, durable reservation and refund replay, owner context, retry recovery, timestamp/money and validation boundaries. |

- Follow-up at baseline `72788178295cce2b60f2ffe16f82a9fc1eba079b`: two full-source reviews, 3 fewer declarations and 12 net test lines removed. Runtime verification pending.

| `tests/src/Chip/Unit/Services/ChipCollectServiceTest.php` | `bd45ac1e78ba7c54d60a08bfe75c3a6b70a904ad` | Consolidate | Share identical client DTO fixture and balance transport setup; retain all endpoint and payload assertions and provider response cases. |
| `tests/src/Checkout/CreateOrderStepTest.php` | `6d5da1854cec9f7e994c25b39a31d6942a377db3` | Consolidate | Parameterize order reconciliation failures while preserving each error, reconciliation field, warning and forbidden confirmation expectation. |

- Follow-up at baseline `5731ba78568a87082cd04cfad0adb1ca6b76b7cd`: two full-source reviews, 4 fewer declarations and 67 net test lines removed. Runtime verification pending.

| `tests/src/Checkout/PaymentAttemptClaimFencingTest.php` | `4db5fdde7eb824989def1384befb31ed1b8fb4aa` | Retain | Preserve separate stale replay, callback race, cancellation, retry and frozen identity boundaries; these are not interchangeable. |
| `tests/src/FilamentAuthz/Unit/RegressionTest.php` | `c2b4ea8b7d4a4bb76d3a93c2e5c17334e0ca64d7` | Strengthen | Keep independent impersonation, tenant cache, guard, escaping and scope contracts; require explicit fluent scoping to change true settings rather than merely preserve false defaults. |

- Follow-up at baseline `8fa3572559d0611b5fd15b5800878a40be84a2be`: two full-source reviews, strengthened configuration precondition, no declaration removed and three test lines added. Runtime verification pending.

| `tests/src/Chip/Unit/Services/Collect/PurchasesApiTest.php` | `ced004cfde66e61c5db9f852ee2a425ed4f52b6b` | Consolidate | Fold duplicate unkeyed create DTO check into stricter exact transport assertion; reuse identical payload fixture; retain all currency, amount, validation, response-shape, idempotency and provider mutation cases. |

- Follow-up at baseline `82f4add9a131bc98e33e1baef6f0530e2c72a23a`: one full-source review, 1 fewer declarations and 37 net test lines removed. Runtime verification pending.

| `tests/src/Signals/Feature/CommerceSignalFailureIsolationTest.php` | `27e4335d4234be3a3246621fb6b413ee572146c9` | Retain / simplify | Retain transaction-control, reporter, savepoint, connection replacement, retry and rollback cases; remove unused host-owner query. |
| `tests/src/Checkout/RegressionTest.php` | `1b23e2337d6d5fce7214ad1825efd5d4f22ad699` | Consolidate | Reuse guarded creation fixture for protected update assertions; retain distinct callback, owner scope, monetary, timing, query and concurrency boundaries. |

- Follow-up at baseline `01bd26ba04f48082ed362ad562d4128283363000`: two full-source reviews, 1 fewer declarations and 8 net test lines removed. Runtime verification pending.

| `tests/src/Signals/Feature/AffiliateLifecycleIntegrationTest.php` | `a1990f99600db81f167a23378fc59123ae72649e` | Consolidate | Assert duplicate creation and membership events against the original persisted signal; verify initial real join in the leave/rejoin scenario; retain optional fraud-reference replay and owner boundaries. |
| `tests/src/Checkout/PaymentFlowTest.php` | `3ab96577f06c559ee3e9a73f0c8d401e937085f9` | Consolidate | Failed confirmation already covered by stored-order retry, including incomplete status. Parameterize six state capability cases without losing distinct states; retain payment, callback, cart and inventory scenarios. |

- Follow-up at baseline `d14c6d05d793a20384c448815b79263b2dbcd04e`: two full-source reviews, 9 fewer declarations and 132 net test lines removed. Runtime verification pending.


- Follow-up at baseline `67a8eb59fedf6a30a0247ffb43cb2fbde5ac91a8`: three FilamentInventory files use the shared fixed owner resolver rather than a duplicate implementation; all assertions retained.

| `tests/src/FilamentInventory/Unit/InventoryOwnerScopeTest.php` | `d58381d9781704be21787ece272a3c568114ac27` | Simplify | Shared fixed owner resolver; identical owner-scope behavior, all assertions retained. |
| `tests/src/FilamentInventory/Unit/InventoryStatsAggregatorTest.php` | `2c262a91a282f887af93ef52ddd013c735af4cf5` | Simplify | Shared fixed owner resolver; identical owner-scope behavior, all assertions retained. |
| `tests/src/FilamentInventory/Unit/ResourcesTest.php` | `60d1fc2766eaad41775e0d091a1ae9ae1c19fa8d` | Simplify | Shared fixed owner resolver; identical owner-scope behavior, all assertions retained. |

## Resume procedure

1. Reconcile inventory against current head using a non-truncated recursive tree. Compare each reviewed blob with the ledger; if changed since review, re-read before counting current coverage.
2. Read pending files by suite, including each complete test body. Compare candidate duplicates against keeper bodies and relevant production contracts; record decision and reason per file. Batch safe changes, then update this ledger in the same commit.
3. Review nonstandard test filenames and test infrastructure; verify all remaining paths are covered, every deletion has a keeper or explicit no-value rationale, and all required CI checks are green. Do not mark audit complete based on automated duplicate scans alone.

## Affiliate bridge fixture follow-up

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/FilamentAffiliates/Unit/BridgesTest.php` | `71f5ac52dd0ec6a753c50aa820d7375a7ef365b2` | Simplify | Reuse shared snapshot schema with owner columns; remove obsolete local schema override, six inline owner-resolver duplicates and one immediately overwritten binding. Retain all six bridge tests and assertions. |

## Shared Signals and Cart fixture follow-up

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/Signals/Feature/RecordingConfigTest.php` | `9e857607fa8a3659c9ea844867893c9e6899ffda` | Simplify | Use shared canonical Orders/Checkout migration setup instead of copied local schemas; retain all behavioral cases. |
| `tests/src/Signals/Feature/RecognizedRevenueTest.php` | `4e31fcd469d0056c87188a22b99e1fd78ada859a` | Simplify | Use shared canonical Orders/Checkout migration setup instead of copied local schemas; retain all behavioral cases. |
| `tests/src/Signals/Feature/CommerceIntegrationTest.php` | `62e5477ef162fda20fbedebc30876143e3fd0955` | Simplify | Use shared canonical Orders/Checkout migration setup instead of copied local schemas; retain all behavioral cases. |
| `tests/src/Signals/Feature/LifecycleIdempotencyTest.php` | `42fe4e273196483b14af24481191a42b9b02d712` | Simplify | Use shared canonical Orders/Checkout migration setup instead of copied local schemas; retain all behavioral cases. |
| `tests/src/Cart/Unit/Models/ConditionModelTest.php` | `6bb6e98bd5c6eaf947fd3c89281b25f8fc4635ab` | Simplify | Remove unreachable fallback condition schema and inherited duplicate RefreshDatabase registration; exercise an actual custom table override. |

## Shared order owner-fixture follow-up

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/Orders/OwnerScopingTest.php` | `02f288343e12ecad4a665edbc39645aec9db591a` | Simplify | Reuse identical UUID owner table setup and shared fixed/null owner resolver; retain existing owner identities, resets, test cases and assertions. |
| `tests/src/FilamentOrders/Unit/OwnerScopingTest.php` | `5fd33723cfdabbeb21e044667459183b49fd86a6` | Simplify | Reuse identical UUID owner table setup and shared fixed/null owner resolver; retain existing owner identities, resets, test cases and assertions. |
| `tests/src/FilamentOrders/Integration/OrderTimelineWidgetTest.php` | `171b43975715dfd10c7cdc90b4e41aafedca4e96` | Simplify | Reuse identical UUID owner table setup and shared fixed/null owner resolver; retain existing owner identities, resets, test cases and assertions. |
| `tests/src/Orders/OrderServiceTest.php` | `5955019d146e3b57cc10af6f1710222e71dddf61` | Simplify | Reuse identical UUID owner table setup and shared fixed/null owner resolver; retain existing owner identities, resets, test cases and assertions. |
| `tests/src/Orders/OrderIntakeTest.php` | `2f37813e61b20d4def10c91007ab72747326249c` | Simplify | Reuse identical UUID owner table setup; retain existing owner identities, resets, test cases and assertions. |

## Customer and Filament UUID fixture follow-up

| Path | Reviewed/final blob | Decision | Rationale |
| --- | --- | --- | --- |
| `tests/src/Customers/GlobalSegmentUniquenessTest.php` | `67668df767e5cd816884da0557fc1421cabc796f` | Simplify | Reuse identical root UUID owner-table reset; preserve test cases, owner model identity and isolation. |
| `tests/src/Customers/CustomerPolicyIsolationTest.php` | `3d27bb9619cb21a88e5fe95acb91ed418d2d1d26` | Simplify | Reuse identical root UUID owner-table reset; preserve test cases, owner model identity and isolation. |
| `tests/src/Customers/PoliciesTest.php` | `58a7a30cffe82a3226946162bd5c46566f86d366` | Simplify | Reuse identical root UUID owner-table reset; preserve test cases, owner model identity and isolation. |
| `tests/src/Customers/CrossTenantIsolationTest.php` | `999ec0b1e76bca7c973f8dbccb994b35754ad1c3` | Simplify | Reuse identical root UUID owner-table reset; preserve test cases, owner model identity and isolation. |
| `tests/src/Customers/CustomerEmailUniquenessTest.php` | `d6901bb02e63c827ed14a22bca7c76d51d947fb4` | Simplify | Reuse identical root UUID owner-table reset; preserve test cases, owner model identity and isolation. |
| `tests/src/Customers/AddressPolicyTest.php` | `1459deeca3af2cb7948f086c6721f31d0b135330` | Simplify | Reuse identical root UUID owner-table reset; preserve test cases, owner model identity and isolation. |
| `tests/src/Customers/HasCustomerProfileTest.php` | `6a3e7c8f8120b11cb913ae9e446ea3f66587648e` | Simplify | Reuse identical root UUID owner-table reset; preserve test cases, owner model identity and isolation. |
| `tests/src/FilamentShipping/Unit/WidgetsTest.php` | `e69f22b7c4da4f61ef87ebccea9737c8aec4d9b2` | Simplify | Reuse identical root UUID owner-table reset; preserve test cases, owner model identity and isolation. |
| `tests/src/FilamentShipping/Unit/OwnerScopingTest.php` | `41888cfa617303c3a7b54c5141c0ba9fce95fadb` | Simplify | Reuse identical root UUID owner-table reset; preserve test cases, owner model identity and isolation. |
| `tests/src/FilamentProducts/Unit/OwnerScopingTest.php` | `7aac77842fbeeca480c5039fe506b3916352b9ca` | Simplify | Reuse identical root UUID owner-table reset; preserve test cases, owner model identity and isolation. |

Reviewed the other indexed owner-table definitions: Products uses an isolated Orchestra base, FilamentVouchers adds a display_name field, and Addressing omits name. These nonidentical/independent fixtures remain separate. Runtime verification required.
