# Paired PR 3 execution ledger

Temporary tracking for the complete implementation contract in this branch's pull request description. Remove before final merge.

- Baseline inventory: pending
- Runtime implementation: pending
- Exact-head verification: pending
- Dependency synchronization: pending

Record exact SHAs, source evidence, test counts, query budgets, CI links and unresolved blockers here or in the PR description; do not duplicate previous work.

## Wave 6 batch 1 — identity claim integrity

- Reviewed exact initial head `d8c7306b10305a4c8a530eef5bef1c3375c5146b`, Identity manifest, ClaimAffiliateIdentity, ManageIdentityProofs, IssueOwnershipCapability, AffiliateClaim, and AffiliateOwnershipCapability. Existing canonical claim writer and immutable one-claim semantics are retained.
- W6-C2 partial: revalidate locked capability owner/affiliate/verifier; require matching owner on replay; reject presealed identities without a claim; fail atomically on vetoed seal, claim, or consume writes. Sensitive verifier parameter marked. No schema or dependency changes.
- Added regression cases to `tests/src/Affiliates/Feature/AffiliateIdentityClaimTest.php` for three model-write vetoes and superseded capability replay. Existing identity race tests retained. Tests not executed locally; exact-head CI pending.
- W6-C1 partial: upstream Identity, Attribution, Conversions, Reporting, Fraud and Rewards Points/Entitlements are existing domain surfaces; downstream currently uses canonical claim and outcome posting but still directly mutates affiliate/credential/link/conversion records in AffiliatesShareTrackingService and lifecycle restoration. No extraction completion claimed.
- W6-C3/C4 and W7-C1/C2/C3 remain open. Synchronize after #100/#19 merge; verify sibling impact and all exact-head gates. No merge authorization.

- W7-C1 (partial): queued reward rechecks now reverse confirmed-fraud facts even when their correction status is current, refuse mismatched source keys, and retain canonical reward transitions. Regression covers repeat execution. Credential activity additionally checks exact owner tuple and excludes global rows from tenant scope. CI verification pending.

- W6-C3/W7-C1 (partial): outcome insert, rejection and fraud-review persistence vetoes fail closed before accounting or review side effects. Preserved deliberate replay event redispatch (explicitly tested in OutcomeRedispatchTest) for downstream idempotent effects. Added veto rollback regression; CI pending.

- W6-C3/C4 (partial): introduced exact-reference, transaction-scoped owning writers for activity credential revocation, tracking disarm, and zero-money non-paid conversion cleanup. All use existing owner/profile locks, explicit child owner tuple checks where present and preserve payout-linked/settled/nonzero conversions. Claim revocation now refuses model vetoes. Identity regression added for exact-reference authorization, stable replay and ownership proof preservation. Downstream adoption and verification pending.

- W6-C3/C4 partial: selective attribution cleanup now runs through DeleteAttributions with exact owner/reference validation, refuses to detach any still-referenced conversion, removes dependent touchpoints before deleting attributions, and retains specified financial evidence. ManageTrackingLinks supports excluding retained links while preserving public redirects. No migration or duplicate table writer added. Consumer cutover and tests pending.

- W6-C2/C3 partial: canonical owned history restoration actions in Identity, Attribution, and Conversions accept a typed AffiliateHistoryRow. Exact owner/profile/reference checks, UUID collision checks, disabled links/profiles, expired attribution capabilities, program/parent/reference validation and nonfinancial-only conversion replay are enforced inside owning transactions. Sealed/network/rank-bound profiles refuse raw replay; no creation events, credential replay, ledger writes or ownership transfer. Monetary cleanup also preserves paid_at evidence. Consumer adapter removal and runtime verification pending.

- W7-C1 partial: confirmed review of a linked conversion emits AffiliateConversionFraudConfirmed only with validated affiliate/conversion ownership and a canonical SHA-256 idempotency identity, after commit. Immutable event carries exact conversion/attribution/affiliate references, digest and external reference; no Rewards dependency added to Affiliates. Review remains durable when optional conversion void is refused by payout guards. Owner-history restore now also checks actual persisted ambient owner even if owner scope config is disabled. Host integration and runtime tests pending.

- W6-C2/C3 partial: added owning Attribution and Conversions history queries for account snapshots. Require exact persisted ambient owner, shared connection and verified affiliate identity; independently constrain owner-bearing rows by owner tuple and affiliate code even when ambient scoping is disabled. Return ordered raw historical attributes without exposing model instances or replaying credentials. Downstream adoption and negative regression verification pending; no runtime test claim.

- Exact previous candidate CI 47692800981 reported two PHPStan always-false null checks (already excluded by the preceding persisted-owner guard) and eight Pint style findings. Removed the redundant comparisons without weakening authorization, and normalized visible spacing/argument issues in the reported files. Pint/PHPStan must be rerun on the updated head; formatter/runtime execution was not available locally.

- CI 47695826962 exposed a naming collision: the new exact-owner snapshot reader accidentally replaced the existing ConversionHistoryReader implementation used by affiliate deletion and cart/Filament history guards. Restored the existing canonical reader byte-for-byte from the actual base, named the distinct snapshot query ReadOwnedConversionHistory, and will cut over the new consumer directly. No alias or fallback introduced. PHPStan rerun required.

- W6-C2/C4 partial: introduced generic ReadAffiliateIdentitiesByMetadata with explicit nonempty JSONB metadata selection, exact owned identity and active global claim resolution, persisted identity/shared connection checks and ID-only results. Host markers and authorization remain consumer policy. Added owner/claim/revocation/metadata regression with scope disabled; no executed runtime claim. Cohort-wide package read remains open.

- W6-C4: added explicit-global, type- and metadata-selected active claim ID subquery for authorized cohort reporting. Shared predicate with individual claimant identity reads; explicit context required even when automatic owner scoping is disabled. Test covers tenant refusal and exact count excluding revoked/unmarked claims. Host adoption and CI pending.

- CI 47697716564: PHPStan, Rector, architecture, spatial/concurrency and 17 of 18 Pest shards passed. Shard 3 failed the newly added owned-identity fixture because Affiliate does not mass-assign owner columns and the fixture implicitly relied on auto-assignment; corrected by explicit assignOwner before persistence and verified fixture owner tuples. Adjusted the sole Pint-reported source file (docblock alignment and boolean predicate style). Exact-head rerun required; one skip was reported on shard 3 and must be classified before final acceptance.

- Synchronized latest main 0ac2529ce5733fa288169a469ee55559e9c64fc5 with a two-parent merge. Preserved upstream migration-policy CI and auto-worker cleanup unchanged; combined upstream PostgreSQL deadlock wording with the branch's veto regression. #102 merged; #100 remains open. New exact-head gates pending.

- W6-C4: package-owned activity aggregates for link counts, touchpoint counts, historical visitor union and timezone-day counts. Identity-owned query restriction requires persisted ambient owner or explicit global context, exact affiliate ID/owner/code on facts, active global claimant association, and a shared connection, independent of automatic scoping. Host adoption and cross-owner regression pending. No new migration or compatibility path.

- W6-C4: added owning conversion metrics (status/type grouped counts and freshness), activity freshness and link-specific visitor correlation. Exact affiliate UUID + owner tuple is the access authority; historical affiliate codes are snapshots and may legitimately change via AdministerAffiliate, so the generic aggregate does not filter on current code. Excludes incomplete owner tuples and link facts attached to a different affiliate. Host adoption and tests pending.

- W6-C4 regression extends metadata/claim isolation fixture with four legitimate visit rows and one deliberately malformed foreign-owner row. Supplies all four affiliate IDs to the package metrics under member, rival and explicit-global contexts with automatic scoping disabled; expected visit and visitor counts 2/1/4. The raw inserts are test-only probes of the query trust boundary. Exact runtime result pending.

- CI 47705703515: all 18 Pest shards passed (including new exact-scope test), Rector, Dune architecture, affiliate PDF and PostgreSQL concurrency/spatial jobs passed; PHPStan flagged two ConnectionInterface::query calls and Pint flagged metadata docblock alignment. Replaced aggregate outer builder creation with the owning model's concrete shared connection and aligned metadata docblocks; exact-head verification pending. Workflow validation was skipped and must be separately checked at final acceptance.

- W6-C4: centralized explicit-global metadata profile ID selection and bounded immutable reporting identity projections in Identity. Both refuse missing global context and empty selection; caller controls metadata policy, and results expose only requested identity/display fields. Added tenant-refusal, empty-selection and selected-profile projection tests; host cutover and exact CI pending.

- Global reporting selection additionally rejects incomplete owner tuples and checks list emptiness without passing an integer-keyed list to the metadata validator.

- W6-C3: added package-owned exact-token and collision reads plus explicit-global persisted landing/browser landing selectors. Landing selectors constrain affiliate ID, metadata and matching owner tuple in one query, require a real transaction for row locks, and use the write connection for browser consistency. No broad consumer scope removal is needed. Host migration and tests pending.

- Added direct package regression for exact marked token lookup, collision-only visibility, browser-key mismatch, forged owner tuple, mismatched metadata, tenant denial, and transactional persisted landing lock. Exact CI pending.

- CI 47752116914: static analysis, architecture, PostgreSQL integration, affiliate PDF and 7/8 Pest shards passed. Shard 6 identified an invalid contact_email projection: this is a Contacting-backed model accessor, not a physical column. Removed the invalid SQL projection, retaining canonical accessor behavior for bounded display identities. No schema change.

- Synchronized latest main f6770bd3bf3e920b85f6f39b6386398e3f2f8775 with two parents; 19 upstream files, no path overlap with branch work. Preserved the merged CI-selection optimization and test harness changes. Prerequisite pair remains unmerged; exact-head gates pending.

- CI 47753531234: architecture and affiliate PDF passed. Static analysis reported one Pint failure in ReadAffiliateIdentitiesByMetadata; normalized concatenation and negation. Pest shard 2 reported one failure in ManageInboxEntriesTest (2356 passed, 46 skipped): canonical inbox persistence uses getMorphClass(), but the test hard-coded the class name while three Ticketing tests install a workshop alias for User without restoring it. Corrected the assertion to the canonical configured morph identity, and restored each test's previous morph map in teardown. No production Communications/Ticketing behavior changed, and no test removed or suppressed. Exact-head CI and skip classification remain pending; prerequisite pair is unmerged.

- Synchronized main at d55076230d49ef54210e022eeeea59822d5d60dd, preserving all nonoverlapping PR blobs and upstream changes. Four overlapping test files already carry equivalent morph-map isolation and canonical recipient alias assertions on main; kept main versions, including its additional explicit alias regression. The exact earlier CI run 47754531355 passed all selected jobs; this integration requires a new full run. Prerequisite #100 still unmerged.

- W6-C2: added two-order real PostgreSQL engine race coverage using existing EngineRace independent process connections, a locked affiliate row and explicit file barriers rather than timing-only ordering. Uses canonical TouchActivityCredential and ClaimAffiliateIdentity; asserts the sole claim, revoked credential, successful pre-claim activity only, and refusal after sealing. Runtime pending.
- W7-C3 sibling dependency audit at exact default refs: Asah e7da4c57602bccd5057c3ed154593248d0e80608; Promise c434c899b310935a4010e2415ac64fbccc54d0b1; DuniaMedia dd9d45f60ad24a27f335172855cba723ff0a530f; Rizq 589b267d3e4635af787830731930c592581958c8. Inspected composer.json and composer.lock, recursive source trees (not truncated), and Rizq affiliate dashboard/marketplace/merchant/config consumers. None installs Affiliates or Rewards, including transitive dependencies; Rizq's distinct AffiliateNetwork/FilamentAffiliateNetwork uses CommerceSupport and Links, not Affiliates/Rewards. Candidate diff changes only Affiliates/Rewards production sources. No sibling modifications indicated by dependency inspection; full symbol inventory and runtime sibling tests not executed.
