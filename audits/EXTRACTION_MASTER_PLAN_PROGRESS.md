# Commerce × Ilmu360 extraction — implementation ledger

## Locked baseline

- Commerce main: `c78acb5d905c4758751c1a0eba3c5fd9a68af74e`, primary [CI passed](https://github.com/AIArmada/commerce/actions/runs/47491195489). Scheduled [TIA baseline](https://github.com/AIArmada/commerce/actions/runs/47513512329) failed with a ParaTest worker crash; investigate separately, do not claim green TIA.
- Ilmu360 refactor: `3a9d8123c68f1d3bcfa966df45fb273815c0e4a7`, [Quality passed](https://github.com/AIArmada/ilmu360/actions/runs/47496791505) and [style passed](https://github.com/AIArmada/ilmu360/actions/runs/47496791537).
- Membership architecture checks: from `packages/membership`, run `composer arch:check` (boundaries and writes). Full package inventory remains pending.

## Wave 0 — baseline and inventory

- [x] Verify exact branch heads and primary CI baseline.
- [x] Search default branches of commerce, ilmu360, asah, rizq, promise, duniamedia for MembershipInvitationSent. Matches returned in Commerce only (event, action, tests, contract, docs). Default-branch search is not proof of complete refactor-branch coverage.
- [ ] Complete exact-ref caller inventory across all changed contracts and consumers.
- [ ] Establish progressive Ilmu360 architecture tests.
- [ ] Confirm deployment database rebuild strategy and investigate scheduled TIA baseline.

## Wave 1 — Membership

- [x] Implement token-free invitation event DTO; private channel delivery retains raw bearer token.
- [x] Update directly identified event tests and package docs. Regression checks distinguish delivery token from serialized event.
- [ ] Run candidate CI; no green status claimed for changes.
- [ ] Verify and wire Ilmu360 email channel, delivery failure recovery, exact-ref consumer callers.
- [x] Require nonempty matching acceptance token, lock invitee on the same database connection and reject Owner invitations at issue/accept boundaries. Updated targeted tests and docs.
- [ ] Add verified contact state and verify after locking invitee; audit remaining callers and run concurrency tests.
- [ ] Implement PostgreSQL partial uniqueness, typed conflicts, bidirectional invitation/application exclusion.
- [ ] Enforce owner bootstrap/transfer/removal/demotion invariants and role revocation on subject deletion.
- [ ] Execute PostgreSQL concurrency/rollback tests and validate Ilmu360 against exact candidate commit before merging.

## Remaining waves

- [ ] Wave 2: venue facilities, event languages, reference lifecycle, passive attribution.
- [ ] Wave 3: communications and affiliates single-writer cleanup.
- [ ] Wave 4: Events and Seating core lifecycle.
- [ ] Wave 5: admission, registration tree and attendance.
- [ ] Wave 6: Persons, References, Engagement, Referrals, Addressing.
- [ ] Wave 7: all 18 applicable gates per wave; exact candidate consumer CI, no legacy or compatibility shims.

Keep this ledger updated with verified commits, tests, callers and blockers. No merge before consumer validation.

### Wave 1 implementation batch

- Implemented verified-email actor snapshot after locking, PostgreSQL pending invitation uniqueness, typed duplicate exceptions and shared subject-locked conflict guard. Candidate tests and consumer updates still pending.

- Implemented explicit owner bootstrap and initial-owner approval, protected owner role changes/removals, generalized ownership transfer, and moved membership deletion/role cleanup into HasMembers. Organization create/transfer delegate to the authoritative membership actions. Consumer and candidate CI verification remain pending.

- Candidate `9738bbb3` passed full CI (47516181132). Candidate `2432bc3f` passed PHPStan and Rector but failed Pint and Dune (actor DTO importing Eloquent). Moved actor construction into support and corrected identified formatting; subsequent CI required.
- Added direct PostgreSQL uniqueness and bidirectional conflict regression tests. Configured invitation model resolver preserves host auditing in package writer and guarded reads; consumer wiring pending.

- Reject acceptance of a stale invitation once the recipient has become a member; do not mutate the existing role. Added package and consumer regression coverage.
- Resolve the configured application model for package application writers and relations so host persistence hooks remain active. Use stored morph identity for package approval and notification mapping. Runtime verification pending.

- Add PostgreSQL partial uniqueness on the configured organization owner role in the base organization-members migration. The role mapping must be stable for the lifetime of the schema. Direct duplicate-owner insertion has regression coverage; CI is pending.

- Correct subject-deletion regressions to assert removal of mapped scoped roles and pivots, and extend veto rollback coverage to those records. Match the unconditional package owner-removal guard. Latest verified prior candidate `268afce2` passed PHPStan, Rector, Pint and Dune; runtime checks were still running.
- Default-branch sibling code searches across asah, rizq, promise and duniamedia for the planned changed contracts returned no matches; exact-ref inventory still requires verification.

- Audited exact sibling main revisions and Composer declarations: asah `e7da4c57`, rizq `589b267d`, promise `c434c899`, duniamedia `dd9d45f6`. None declares membership directly; code search and likely source callers found no direct changed membership APIs. Transitive dependency and complete exact-ref source scan remain unverified.
- Reviewed exact Commerce candidate organization wrappers, Filament membership relation managers and relevant tests. Handle the new typed domain conflicts at the Filament mutation boundary without swallowing unexpected infrastructure exceptions; use stored morph identity for configured subclasses. Add duplicate-invite UI regression.
- Subject deletion request cleanup validates the locked subject before its cross-owner cascade and resolves configured request models. Bulk terminal-history transitions intentionally retain the preexisting bulk-update behavior.

- Verified exact sibling `composer.lock` revisions previously recorded: none installs membership, organizations, filament-membership or filament-organizations; no installed dependency declares those packages. Earlier default-branch source searches found no direct changed membership APIs. This establishes no dependency on the Wave 1 packages for the audited sibling revisions, not a complete scan of all Wave 2–6 contracts.
- Rejecting a pending application after account detachment retains the rejection event and terminal history but skips recipient notification when applicant attribution is null. Regression covers the configured notifier path without relaxing the recipient DTO.

## Wave 2 — implementation in progress

- Venue facility replacement locks the venue in the package transaction; checks connection consistency and model persistence vetoes.
- Event language replacement locks the exact event/occurrence/session scope inside the package transaction and rejects changed scope identity and persistence vetoes.
- Passive landing touch uses a caller transaction, strict owner guard, active landing restriction, and does not change expiry or acquire affiliate/link locks.
- Dedicated PostgreSQL scope-lock regressions and passive expiry regression added. Consumer delegation and reference lifecycle consolidation remain to complete. Full final CI required before merge.

- Reference lifecycle now recognizes all seven statuses, enforces an explicit transition matrix for canonical statuses, separates publication eligibility from moderation state, centralizes lifecycle timestamps on package persistence, and permits explicit verifier UUID attribution. Existing host-defined status extension behavior remains for packages using that extension point; Ilmu360 will use canonical statuses only. Stale state-change timestamps are checked under the existing lock. Added lifecycle regression.

## Wave 3 — work in progress

- Typed recipient preference upserts and default insertion, locale writes, system-only email synchronization, and recipient-locked push lifecycle are package-owned. Host notification catalog and authentication remain outside Commerce.
- Routing and inbox snapshot/detach/restore helpers enforce recipient and owner tuples and keep routing credentials excluded from the snapshot, consistent with the existing deleted-account retention policy.
- Remaining affiliate extraction and full verification pending.

## Candidate CI correction

- Exact candidate 8ab98bd1 failed PHPStan (three type errors), Pint (20 files), and Dune (cross-feature private imports in Communications and Events). Runtime jobs were skipped. Introduce a public recipient lifecycle validation seam, normalize snapshot lists, convert verified timestamps to immutable values, and resolve escalation event identity through the package guard. Candidate verification, remaining style issues, Waves 4–6 and Wave 7 gates remain open.

## Wave 4 — lifecycle implementation

- Venue-space deletion guard now runs before model cascade, uses strict cross-owner reference checking and a restrictive PostgreSQL foreign key in the base migration. Atomic cascade and regression added; rebuild and real contention validation pending.
- Published-event minimum occurrence guard now runs under a parent event lock before cascade, with scoped full-event deletion exemption and rollback on dependent veto. Sequential regressions added; full PostgreSQL contention tests pending.
- Separate Seating attachment/detachment operations and Events orchestration replace destructive bulk selection changes. Attached maps cannot be silently transferred, detachment preserves rows and rejects live reservations, and reuse of maps with reservation history is rejected. Explicit transfer, ticket constraints, full reservation race and query-count review, and active layout protection remain open. No green verification claim.

- Added real two-connection PostgreSQL contention tests for occurrence deletion guards and both directions of venue-space attachment versus deletion. These exercise the guard and FK protocol with isolated fixture deletion; full cascade rollback remains a separate integration gate. Seat-map reservation checks use bounded existence queries instead of per-seat lookups. Runtime verification pending.

## Wave 5 — registration and attendance

- Implemented package registration-tree preflight: exact event lock, unfiltered integrity scan limited to the authorized event and its child edges, deterministic leaf-first ordering, rejection of foreign/missing parents and cycles. Host integration, configured model deletion, participant-dependent cleanup and all execution gates remain outstanding.

- Wave 5: existing registration and attendance cascade actions now own model-preserving leaf-first deletion. Added catalog preflight before scope cascades, scoped deletion batch state, participant-linked attendance/answer cleanup, and veto rollback. Register and component creation now lock the event before validation/write. Added a narrow checkout metadata merge that preserves unrelated data and rejects changes to existing batch or agreement evidence. Ilmu360 cutover and exact-candidate tests required; direct graph mutations and remaining Wave 5/6 gates are still open.

## Wave 6 — engagement removal

- Return an atomic typed removal result containing the interaction ID and whether it was active, preserving muted-follow removal without double-reversing active outcomes. Conditional response cancellation checks the expected response type under the same row lock. Sequential idempotency regressions added; full CI and consumer cutover pending.

- Subject engagement cleanup now requires an explicit bookmark status and response type, validates the persisted subject, uses strict owner scope, locks selected bookmarks before removing their collection items, rejects cross-owner item references, and preserves unrelated interactions. Existing bulk-delete semantics retained for subject deletion; targeted owner/filter regression added. Runtime and contention verification pending.

- Added real PostgreSQL two-connection contention regressions for all three atomic interaction removals and a concurrent response-type change. Tests require lock timeout before the winning transaction commits, then a no-op on retry. Execution pending.

- Wave 6 Persons titles: package bulk synchronization reuses AssignTitleAction, locks person and selected titles, rejects duplicate/foreign IDs and conflicting title replacements, retains selected metadata on ID-only sync, and preserves transaction rollback/model events. Added identity and veto regressions; consumer cutover and runtime verification pending.

- Wave 6 Persons names: typed name data and explicit locale, package-owned replacement, single-name patch/create and bounded deletion via SavePersonName. Preflight foreign/duplicate identifiers under the person lock, preserve per-language/type primary rules, and add rollback and explicit locale regressions. Host single-primary form policy remains outside Commerce.

- Corrected PHPStan collection-count diagnostic from run 47533311396 by plucking the locked title keys and counting the resulting array. The SELECT retains its shared row locks; no aggregate lock bypass or static-analysis suppression.

- Wave 6 Persons affiliations: package synchronization, attach/update/update-for-institution/detach/record deletion compose SaveAffiliation under the person lock. Typed selection and nullable-field patch data, explicit host subject-validation contract, exact subject scoping, dependent role cleanup and duplicate/ambiguous selection rejection. Host audit integration and runtime/query-count verification pending.

- Exposed the existing registration deletion lifecycle through DeleteRegistrationDependents::deleteRegistration, preserving the configured model's transactional delete and veto return value, so consumer adapters no longer directly invoke Eloquent deletion. Also tightened affiliation selected-key handling for nullable institutional references.

- Wave 6 references: contributor attachment takes shared target-row locks in the same transaction, deletion takes an exclusive target-row lock and checks contributor links across reference owners; Ilmu360 maps the typed in-use error. Cross-connection attachment is rejected because a single database transaction cannot guarantee the invariant. Runtime and contention verification pending.

- Added PostgreSQL two-connection regression for both lock orders (deletion check blocks attachment; attachment blocks deletion check), in-use rejection after commit and missing-target rejection after deletion. Execution remains pending CI.

- Wave 6 referrals: both direct acceptance and typed landing outcomes now share one transaction and re-read the invitee under a row lock; lock and recheck the scoped program, pending token and invite status, reject inactive programs and require the current persisted verified email/phone hash. No caller-supplied contact can bypass verification. Tests cover stale verification, changed contact, and inactive program. Consumer cutover and runtime verification pending.

- Wave 6 Addressing: atomic primary-address writer composes existing record/assignment/attachment APIs, checks canonical subject and shared connection, locks subject then address, scopes writes strictly, verifies selected primary attachment, rejects shared-address edits, and detaches only the selected link while deleting an unshared address atomically. Shared-address and deletion-veto regressions added; consumer cutover and runtime verification pending.

- Corrected the verified-contact boundary to match the master plan: package ResolveReferralInviteLandingAction and AcceptReferralInvite share the canonical transaction and require a host-bound scalar VerifiedReferralContactReader. Removed the package user-column assumptions completely. Referrals test fixtures implement the contract. Corrected the two reported reference-test Pint failures (run 47535270992); latest runtime gates still pending.

- Wave 4: shared reservation guard now protects attachment, active layout/version/status changes, and explicit seat-map deletion (including historical reservations). Added regression for held and allocated seats, release, and retained history. Ticket-reference constraints, direct model/cascade paths and transfer authorization remain open; fresh CI required.

- Wave 5: package participant attendance action now owns explicit decisions, clearing, immutable audit logs, event/pass/participant/registration lock ordering, typed outcomes and pass selection. Added rollback and foreign-scope regressions. Consumer authorization and attribution delegation, caller audit, full CI and contention validation remain outstanding.

- Wave 5: admission configuration coordinates package-owned catalog flags/policy, ticketing driver, Seating layout creation, and TicketTypes section attachment inside the event transaction. Minor-unit prices remain explicit; validate capacity and roll back all writes on failure. Added package regression. Exact CI and consumer wiring pending. Attendance pass lookup now exposes an injected scalar contract instead of Eloquent in public API.

- Wave 4: seat-section reference checks are extensible through a scalar Seating contract, with Ticketing supplying the strict cross-owner existence guard. Map changes, attachment and explicit deletion check ticket options while section deletion checks before cascading. Base ticket seating-option migration adds a restrictive seat-section foreign key. Atomic model deletion rolls back vetoed descendants. Added package-level regression for detach, explicit and direct section deletion, and raw FK enforcement. Fresh CI and contention validation pending.

- Wave 5: canonical offline admission issue and confirmation orchestration now lives in Events Commerce, composing Orders metadata/notes/payment and the registration/pass pipeline. Typed receipt, shared database connection, event/order identity, terminal-order rejection, and single root registration checks. Attribution is an explicit transaction callback, not an application dependency. Consumer cutover and runtime verification pending.

- Follow-up: confirmed complimentary admission uses zero-total Processing/Completed evidence rather than paid_at, returned orders cannot settle, all event scope connections must match, and vetoed ticket writes abort admission configuration. Runtime verification pending.

- Wave 4/5: explicit authorized transfer locks both source and destination in deterministic table/key order, preserves the map, and blocks reservations including historical usage and ticket references. Admission setup uses a transactionally stored canonical SHA-256 request fingerprint on the event; identical replays skip all writes and conflicting requests are rejected (initial configuration is not the editing API). Added authorization/history/replay regressions. Corrected reported PHPStan nullsafe expressions and intersection spacing; exact candidate CI pending.

- Offline issuance accepts a mandatory caller request UUID; order intake identity is stable within event/actor, normalized business fields and host evidence fingerprint bind the request, and replay returns the persisted registration without re-running attribution or payment. Confirmed retries settle the existing order. Both confirmation and settlement lock event before order to align issuance. Conditional public OfflineAdmissionService binding is enabled only with the Orders integration. Fresh CI and independent package-without-orders run pending.

- Admission settlement now preserves paid registrations that have already checked in or completed, and rejects invalid lifecycle states. Event-scoped seat reservations recheck the attachment under the map lock; direct section allocation locks its active map before the section. Added a PostgreSQL two-connection regression for hold-versus-detach in both directions and included the Events concurrency suites in the dedicated PostgreSQL CI job. Execution remains pending.

- Wave 4: canonical map deletion now checks reservation history and ticket references before cascade, including direct model deletion and disabled owner scoping. The explicit action delegates to that lifecycle; removed repeated seat locks and updated previous destructive-cascade expectations while retaining unused-map cleanup coverage. General seat-map save locks and revalidates the persisted host on the shared connection before map creation/update. Regression covers stale host and direct deletion. Runtime verification pending.

- Wave 7 sibling dependency inventory at the earlier exact lockfile revisions: asah `e7da4c57` installs addressing, communications, events, seating, ticketing and orders; duniamedia `dd9d45f6` installs addressing and persons. Rizq `589b267d` and promise `c434c899` install no directly affected Waves 2–6 packages (rizq uses affiliate-network, not affiliates). Exact source caller inventory remains pending; no claim that dependency absence alone proves compatibility.

- Wave 7: exact candidate `a8edee4c` passed PHPStan, Pint, Rector, Dune and the dedicated PostgreSQL spatial/concurrency job [47544165615](https://github.com/AIArmada/commerce/actions/runs/47544165615); logs confirm five membership tests (36 assertions), two event registration/language/facility tests (38 assertions), and one admission seat contention test (11 assertions). Full shard completion remains unverified. Added Engagement and References concurrency suites to the dedicated fail-on-skipped job and a fresh isolated Composer install of Events with only required packages, testing actual absence of Orders, Cart, Checkout and Affiliates, boot, core container resolution and explicit unavailable-driver behavior. New gate execution pending.

- Exact-ref downstream review: inspected 30 targeted Asah PHP files at `e7da4c57602bccd5057c3ed154593248d0e80608`, including event/occurrence observers, StandardOccurrenceTicket, checkout, event projections, provider/config and feature tests. Existing ticket creation/sync uses EnsureTicketTypeForOccurrenceAction and EnsureTicketTypeAction; no direct calls to the extracted offline admission APIs identified. Inspected 15 targeted DuniaMedia files at `dd9d45f60ad24a27f335172855cba723ff0a530f`; direct Person creation in CreatePartyWithContact and addressing geography configuration remain distinct from extracted title/name/affiliation or primary-address operations. Rizq/Promise exact trees and lockfiles reviewed; none installs the directly changed packages. This is a targeted caller audit, not an exhaustive source scan or sibling runtime test.

- CI follow-up `0c007bc0`: static checks passed; runtime exposed title ordering fixtures, intentional venue-space FK vs old lint, missing media schema in reference race fixture, seat-map action naming and host authorization exception. Corrected these without relaxing DB or owner constraints. Fresh isolated install rejected Laravel 13.40.0 for Packagist advisories; now resolves within the declared supported framework and Testbench ranges without suppressing advisories, and runs after concurrency so advisory failures do not hide race results. Security advisory remediation remains mandatory if no safe compatible version resolves.

- Late shard 12 failure: split-order PostgreSQL fixture now migrates seating before ticketing, respecting the new required seat-section foreign key. Retains the database-level protection and all three split-connection regressions.

- Wave 4: remove the destructive reservation-cleanup API and persistence writer; direct seat/section deletions now use locked persisted layout records and fail on reservation history across owners, rather than deleting holds or allocations. Strict record mutation scope applies to direct map/section/seat deletion. Added history and cross-owner regressions plus real PostgreSQL hold-versus-seat/section-deletion tests in both execution orders. No new foreign keys or legacy aliases. Default-branch searches of all four siblings and Ilmu360 plus candidate PR patch found no calls to the removed cleanup methods; exact full-tree inventory still required. CI execution pending.

- Wave 5: replace the public offline admission participant array/payment-state string and nullable transaction Closure with a typed participant input, payment-state enum and optional host-bound recorder contract carrying scalar registration/event/actor/participant identity. Recorder remains in the same transaction, runs only for newly created registrations, and is absent in generic hosts. Replay now locks the persisted order and rejects terminal states. Generic callers without an evidence fingerprint bind all metadata to the request fingerprint; the host-supplied stable evidence fingerprint remains explicit. Consumer cutover and runtime verification pending.

### Additional PostgreSQL concurrency acceptance

Added independent PostgreSQL schemas and backend PID assertions for competing person title/name/affiliation replacements, recipient preference upsert/ensure, primary-address creation/clear, and verified referral contact revocation/acceptance. The dedicated integration workflow now runs these suites with `--fail-on-skipped`. Execution remains pending on the resulting candidate.

### Runtime verification corrections

- CI 47550105353 passed PHPStan, Pint, Rector and Dune; 14 of 18 runtime shards passed. Corrected split seating migration order, persisted relation-manager fixture identity, ownership rollback mock resolution and multi-command seat-map architecture expectation. The isolated Events boot fixture explicitly registers Livewire.
- Communications snapshot restoration now separates validated guarded identity and timestamps from mass-assignable payload in both routing and inbox lifecycle writers. Added strict Eloquent restoration, foreign-recipient rejection, idempotency and routing credential exclusion regression coverage. Exact candidate CI remains mandatory.

- Integrate main `db26f317f1f965f6c398aa796d23448fd60a9910` CI optimizations; preserve all 18 shards, new PostgreSQL configuration and timing reports, extraction concurrency suites, and isolated Events check. Fresh full CI required.

- CI 47558279562 on `51b6a5ef` passed all 18 Pest shards, PHPStan, Pint, Rector, Dune, PDF, spatial and every dedicated PostgreSQL concurrency suite. Isolated Events installation succeeded but boot failed on the undeclared Filament HasColor interface used by OccurrenceStatus. Declare filament/support as an actual Events runtime dependency (not an optional Commerce integration or a fixture-only dependency); rerun isolation and full CI.

### Final audit follow-up

- Exact head 8d9c313d passed CI 47610436159, including all 18 shards and isolated Events. Normalize integer/string owner identity without accepting absent/foreign owner IDs; batch inbox existence checks and hydrate snapshot rows in chunks while preserving complete snapshot semantics. Remove newly introduced prose in HasMembers and restore PostgreSQL script executable mode. Keep the explicit Filament Support dependency for the existing state presentation contract; track headless separation independently. Fresh schema rebuild remains required; no legacy migrations or backfill introduced. New head requires full CI.

- User approved clarification: business unique and partial unique indexes are permitted, foreign-key constraints and database referential cascades are prohibited. Remove both extraction FKs and their test exceptions. Direct EventLocation and TicketTypeSeatingOption saves lock referenced records in the same transaction; application deletion guards retain those locks and cross-owner reference checks. Base migrations only; no backfill or compatibility path. Fresh exact-head CI required.

- CI 47624816320: 23 jobs passed; architecture rejected model save overrides, organization test expected obsolete authorization wording, and admission race fixture used a non-zero price in a free event. Move transaction-only save mechanics into shared persistence, delegate reference locking to named feature actions, keep the no-FK policy and both-direction race assertions. Correct canonical test fixture and message. Synchronize latest main ab9548554eb3ece5462dc7bbae4dc35c903d9311. Ilmu360 exact predecessor CI 47624846123 green (28 passed, 1 skipped); updated candidate requires fresh verification.
