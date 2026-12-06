# Extraction post-merge remediation — Commerce progress ledger

## Starting checkpoint (2026-12-07)
- Base: main @ dfa0c3f3b89ebfd170e1349077e597d4e9755a81
- Original upstream: #89, final head afe61b18600e9ed6e350a25a1e6aedc46a7c6b53, merge 5568573d17ebe448375b62770b9b34b671de7f5d; CI 47628760980 green.
- Original downstream: https://github.com/AIArmada/ilmu360/pull/10, final head 1e8cca6dd3ed95f2a91efb522c301f8c7a0e838c, merge 939d96323254c72961541c637a7983127ede2dd2; Quality 47628797286 green.
- Paired downstream working branch: https://github.com/AIArmada/ilmu360/tree/fix/extraction-postmerge-remediation
- Coordination: #96/#14 paired canonical domains; #98/#17 PostgreSQL hard cut; #88 governance. Recheck current status and reconcile overlapping files before final verification. Do not duplicate those PRs.
- Status: draft handover only. No runtime fix or new test has yet been implemented. Original CI evidence is historical, not acceptance of this branch.

## Work ledger
| ID | Work | Status | Commit / test evidence |
| --- | --- | --- | --- |
| C01/F03 | Shared connection enforcement in routing update paths; negative independent-connection tests | Implemented; CI pending | Shared canonical connection guard and distinct connection regression |
| C02/F02 | Typed batch preference ensure/upsert; recipient locking, strict key validation, rollback, query budgets | Implemented; CI pending | Typed write DTO, 100-key reads, veto and query budget tests; benchmark pending |
| C03/F04 | Bounded full inbox snapshot lifecycle, including paired consumer persistence; credential exclusion | Implemented on both branches; CI pending | Streaming capture and iterable restore, row locks, delivery locks, 205-row atomicity test |
| C04/F05 | Remove Filament presentation contracts from Events domain; adapt filament-events, review consumers | Implemented; CI pending | Both state families detached, adapter mappings, isolated no-Filament assertion |
| C05/F06 | Targeted query budgets, race/rollback and configured-model tests for extracted hot paths | Partial; CI pending | Catalog reads, veto rollback and independent PG membership/inbox races; additional hot-path measurements open |
| C06/F01 | Review package membership deletion/locking protocol and coordinate host restore | Implemented; CI pending | Persisted member lock before pivot writes; typed scoped restore policy inside scope/definition locks |
| C07 | PostgreSQL 19 catalog checks, migration policy, Dune boundaries, sibling impact and full exact-head CI | Pending | |

## Resume protocol
Read the PR description, repository AGENTS.md and active guidelines, current branch diff, and this ledger. Verify target and counterpart heads; inspect overlapping PRs before changing files. Record completed items with commit SHA, test commands/results, exact CI links, measured query counts and residual blockers. Work in this branch only. Keep draft until all applicable gates are green on the synchronized heads; do not merge/deploy without explicit authorization. Historical audit records are evidence, not compatibility code. No temporary scripts or diagnostic artifacts in final diff; retain this intentional handover ledger. No backwards compatibility, legacy, leftovers, aliases, backfills or unsupported database paths.

## Implementation checkpoint
Synchronized with main 9d81c4696d922adf5cedccfedf473a03a3afa57f (merged #96). C01/C02 changes committed together. No local checkout/Composer/PHPStan/Pest execution available; tests and static checks require exact-head CI. C03–C07 still pending.

C04: found both OccurrenceStatus and RegistrationStatus implementing HasColor, not just the former. Removed direct dependency and both state color methods, moved mapping to filament-events, changed seat-map selection to canonical owner query. Isolated install and adapter tests pending CI; downstream and sibling consumer scan remains open.

C03: canonical snapshot now emits at most 100 rows at a time under locks; restore accepts iterable and buffers at most 100. Canonical inbox delivery validates and locks persisted recipient groups in the same transaction. Consumer must persist bounded batches, validate completeness and own retention; no array-return compatibility adapter. Package regressions committed; CI pending.

C06: membership mutations now revalidate and lock the persisted member before writing the pivot; scoped authorization restoration supports a typed application policy within its transaction and existing scope/definition locks. The host enforces its mapped membership role against the current pivot. Dedicated concurrency verification remains required.

C05/C06: added bidirectional independent PostgreSQL connection regressions for membership add vs account removal and inbox delivery vs account removal using existing race fixtures and lock_timeout. No skipped branch; execution/measurements pending. Existing typed ensure/upsert race now also exercises the shared batch implementation.

### Follow-up CI remediation
- Corrected collection generics and dynamic Eloquent class inference in inbox delivery, validating every supplied reference before deduplication.
- Inbox restore now rejects an occupied ID belonging to a different recipient; added regression coverage. Exact-head rerun required.

### Exact-head static remediation (2026-12-07)
- Run [47684439143](https://github.com/AIArmada/commerce/actions/runs/47684439143) at `4f408ffe72ad25b2b4046e2b99a8dbd3b8ab8a55`: Rector passed; PHPStan failed on dynamic `forOwner()` and cloned builder inference in ManageInboxEntries (lines 283/299); Pint reported two style issues. Replaced dynamic scope dispatch with the typed canonical OwnerQuery helper and explicit configured owner columns, following ResolveOwnedModelOrFailAction; retained exact-owner and lock checks. Fixed StateConfig import and anonymous-class formatting. New exact-head verification required; no acceptance gates closed.
- #98 and downstream #17 remain open; #88 remains open. Their unmerged changes are not credited as fresh-schema evidence. No duplicate migration scanner introduced.

## Independent re-audit refinements (2026-12-07)
- Source rechecked at `13b661af72c2278c96b8850f9cf7ff0536dde450`: F02 typed batch write and F03 three-way connection checks are present; F04 streaming capture/iterable restore is present; F05 core Events manifest and occurrence/registration presentation adapters are separated. Removed remaining inline explanation in OccurrenceStatus (no behavioral change).
- R01 (C05/F06): confirmed per-destination owner-scoped exists() in routing restore. Replaced with validated/deduplicated batches of at most 100, ordered existing-ID locks and one lookup per batch. Retained model save/veto behavior, owner/recipient checks, existing-ID skip semantics, and credential exclusion. Added cold restore and duplicate/replay SELECT-budget regression (20 rows, 40 snapshot entries, <=4 SELECTs); exact-head CI must verify threshold. No measured performance claim.
- F02 audit's 160 round-trip figure is a static estimate for the historical writer, not a measured PostgreSQL baseline; nested transaction release behavior depends on Laravel's connection implementation. Keep actual query measurements and all existing acceptance gates open. No new PR or compatibility path.

## Merged PG19 base and exact-head static remediation
- #98 merged at `e5a86e2f45dbc4ef1b131e0181e2eb3dd3932e15`; reconciled its 123 changed paths with this branch's 31 paths (only RecipientRoutingActionsTest.php overlaps, preserving its additional older verified destination regression). The canonical migration policy scripts and workflow now come from the merged base, not a duplicate scanner. #17 also merged at af85e91a12513eb6ff457714af1aeba9055876c5.
- Run 47686357490 at `5f5f79bb11d31b5cd6ca7d3f7bd55579109fc91e`: Rector passed; PHPStan flagged collection count after locked pluck (line 309); Pint flagged mb_str_functions in RecipientRoutingActionsTest. Retained actual locked row retrieval, counting the materialized scalar IDs instead of replacing it with an aggregate that would not lock rows; used multibyte trim. New exact-head execution required.

- Reconciled run [47687102275](https://github.com/AIArmada/commerce/actions/runs/47687102275), exact candidate 9eb5eaa7263f161de9eb305b414dc9f8b9b21264: Detect changes (including canonical migration policy), PHPStan, Rector and PostgreSQL spatial/concurrency integration passed. Integration logs show headless Events 5 tests/30 assertions, membership concurrency 7/51, recipient routing 13/296. Pint reported concat_space and brace position in one routing test. Align concatenation spacing with pint.json and restore the anonymous-class brace style from the verified #98 base. No production logic change in this formatting follow-up; new exact-head CI required.

### Exact-head verification follow-up
- Commerce run [47688090320](https://github.com/AIArmada/commerce/actions/runs/47688090320) at `26e223c58d0de9c2583c770824951c8077cb862d`: PHPStan and migration detection passed; Pint [146205334383](https://github.com/AIArmada/commerce/actions/runs/47688090320/job/146205334383) failed on the anonymous class definition in RecipientRoutingActionsTest.php. Replace the anonymous integer-owner test double with a named, final test-local model; the same integer key and morph assertions remain intact. This avoids cycling between the conflicting anonymous-class formatting reports. No runtime behavior or assertion changes. New exact-head CI required.
- Downstream run [47688397601](https://github.com/AIArmada/ilmu360/actions/runs/47688397601/job/146205387533) completed the exact-pin caller inventory: Commerce 13,712 tracked files / 5,672 matches; Ilmu360 5,147 / 895; Asah 594 / 0; DuniaMedia 1,967 / 48; Rizq 242 / 0; Promise 630 / 3. Zero retired-symbol lines in all six repositories. Artifact 16004356541. Source inventory is not sibling runtime certification and must be repeated at the new exact pin. No acceptance checkbox closed.

### Organization membership integrity
- Source evidence: `packages/organizations/CONTEXT.md` requires exactly one owner; `Organization::assertMemberCanBeRemoved` and the canonical `RemoveMemberAction` forbid removing an owner. Ilmu360's four host-owned pivot snapshots do not include the package-owned organization member table, so direct account deletion previously bypassed those invariants.
- Added a package-owned account deletion guard with shared-connection and persisted-account locking. The guard reads the configured pivot table, rejects owners until explicit transfer, and rejects remaining non-owner memberships until canonical removal. This is an explicit conservative lifecycle decision: do not silently detach/replay organization grants, auto-transfer ownership or add a host writer. Immutable creator provenance is deliberately retained. Host integration and real two-connection proof are required; no acceptance checkbox closed.

### Measured downstream regression and static check follow-up
- Commerce run 47689860848 at `916dab42e19194aa9fc9f55030372203231d4377`: PHPStan and Rector passed; Pint job 146210473033 reported blank_line_before_statement in RecipientRoutingActionsTest.php. Add spacing before the two query-log try blocks and the batch fixture loop; no assertions or runtime code changed. Exact-head rerun required.
- Ilmu360 run 47689942951 at `19e7422d676d7d8740f164494a494b456bcc8d5d`: Pint, PHPStan, Rector, Chromium, workflow and caller inventory passed. Shard 10 observed preferences 3/3/7 SELECTs (cold/warm/full save, within 4/4/8), inbox 205/605 rows 13/29 SELECTs (within scaling budget) but peak PHP bytes 51,426,552/109,537,064 (fails growth budget). Shard 16 event-location 2/8 spaces 10/24 SELECTs passed. No bounded-memory or historical before/after claim. Host will explicitly isolate optional debugging collectors and report phase-specific memory without relaxing the existing threshold.
- Shard 9 shows three obsolete geography test expectations conflicting with the merged PG19 addressing deletion guard. Host should assert restriction and explicit canonical reassignment/removal; do not restore cascade behavior. Neither paired acceptance checklist is closed.

### F06 measured person name replacement follow-up
- Previous downstream exact candidate 19e7422d, run 47689942951: membership restoration 3/5/5 SELECTs (20/101/replay, passed), title selection 3 SELECTs (8 retained, passed), name replacement 24/74 SELECTs (2/8), affiliations 32 SELECTs / 2 ordered audit reads (8 retained). Name reads scaled because SyncPersonNamesAction reentered SavePersonName create/update/delete for every row, each repeating person lock and PersistPerson (slug, primary-name and observer queries). This is avoidable, not merely necessary per-child lifecycle work.
- Canonical SavePersonName::replace now owns the typed replacement transaction, shared connection and person lock, validates all retained IDs before mutations, preserves the existing row order, scoped primary demotion, row saves/deletes and veto semantics. It refreshes retained or removed name rows under the already-held lock to preserve accurate original values after sibling primary demotion; recomputes and persists the parent once after complete replacement, instead of exposing intermediate parent projection updates. SyncPersonNamesAction delegates directly; no parallel writer or unlocked public primitive. Standalone create/update/delete APIs retain their existing purpose.
- Added package regression for retained identity, last-primary-wins behavior, single parent saved event and <=10 SELECTs for 8 rows with a retained and removed record; child and final parent veto both roll back prior mutations and searchable state. Host PersonName and Person observers are after-commit, so individual child effects still occur and see final committed data. Actual runtime results pending.
- Previous current Commerce ca48ff14 run 47690834054 passed Pint, PHPStan, Rector, dedicated PG integration (including 7/51 membership, 13/296 communications and isolated Events 5/30); these are superseded after this source change. Exact paired CI, measured new budget and historical comparisons required.
