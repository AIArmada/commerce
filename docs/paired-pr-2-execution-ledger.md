# Paired PR 2 execution ledger

Temporary tracking for the complete implementation contract in this branch's pull request description. Remove before final merge.

- Baseline: initial head 40410a8a678ef8d3c03245283266f8c0eae7da0e; creation base 9d81c4696d922adf5cedccfedf473a03a3afa57f. #98 merged at e5a86e2f45dbc4ef1b131e0181e2eb3dd3932e15; #99 open at 9eb5eaa7263f161de9eb305b414dc9f8b9b21264; #88 still open. Final synchronization pending.
- W4-C1 inventory started: Delivery owns DispatchManagedNotificationAction, StartDeliveryAttemptAction, CompleteDeliveryAttemptAction, PersistDeliveryFencingAction, RecordNotificationSending/Sent/FailureAction and TransitionDeliveryAction. Reuse these, not a second state machine.
- W4-C2 partial implementation: Data/QuietHoursWindow centralizes wall-clock interval calculation and next eligible instant; overnight, inclusive second boundaries, DST gaps/folds, always-quiet and invalid time cases covered in tests/src/Communications/QuietHoursWindowTest.php. Existing host calculation returned the still-suppressed inclusive end; now next eligible is strictly outside the window. Host retains recipient policy and no database schema changes. PHP 8.4 standalone syntax check and nine deterministic calculation cases passed locally; Pest and all PHP 8.5 CI gates pending.
- W4-C2 remaining: typed exact-owner preference reads, precedence and bounded query tests; coordinate #99 preference-write changes; inspect delivery eligibility use of nextAllowedAt before marking complete.
- Wave 5: inventory and all implementation/verification pending.
- Exact-head verification and dependency synchronization: pending. Do not mark any wave complete.

- W4-C2 second batch: added ReadRecipientPreferences and RecipientPreferenceSnapshot; exact owner and all four key components, max 100 requested keys, bounded one-query read, explicit missing values and duplicate detection. Added RecipientPreferenceReaderTest covering owner/global isolation, family/trigger discrimination and query count. Integration and PHP 8.5/Pest verification pending. #99 currently open at 26e223c58d0de9c2583c770824951c8077cb862d.

- W5-C5 first batch: moved shared taxonomy/term ensure from SyncEventClassificationsAction into its canonical owning action; both classification sync and host create-option flow use it. Preserves shared catalog and existing names, serialized term creation and savepoint-based unique race recovery; guards connections and save vetoes. Updated manifests and tests for replay, distinct taxonomy and invalid term. Remaining schedule/submission work and CI pending.

- W5-C5 second batch: SyncPrimaryEventOccurrenceAction now locks its persisted event on the configured connection before writing schedule kind and checks save vetoes. SyncEventTimeExpressionAction and typed EventTimeExpressionWrite centralize exact-scope anchored expression persistence/removal and provenance merge, with connection checks, parent/scope locks, duplicate detection and tests. Host cutover and CI pending.

- W4-C1 lifecycle extraction: managed notification adoption/redrive, snapshot, cancellation, and operator reconciliation centralized in ManagedNotificationLifecycle. Exact recipient match required for replay, exact owner-scoped locking, shared aggregate connection, attempt fence checked before terminal replay. Reuses existing dispatcher, fencing and cancellation writer. Host adapter and tests/CI pending. External provider acceptance cannot be inferred from a timeout; ambiguous attempts require reconciliation.

- W5-C2: canonical RecordParticipantCheckInAction coordinates event-scope correction, occurrence/session check-in and active absence conversion via existing attendance writers. Typed result includes registration provenance and creation flag. DefaultEventCheckInService now checks shared connection, locks event before identity, revalidates registration eligibility and pass/participant provenance under lock, detects vetoed attendance/log creation, dispatches events on actual connection after commit. Host cutover and regression verification pending.

- W5-C5: canonical scope lock, scoped link/audience/profile synchronization and pending submission creation added; package manifests register owning writers. Tests cover exact scope, repeated synchronization/removal and submission provenance. Fixed PHPStan nullsafe finding from 47690726633. Host adoption and full verification pending.

- W5-C5: extend canonical locations writer to exact persisted event/occurrence/session scopes with typed selections, shared connection, persisted target verification, stable retained rows and original space snapshots; canonical reference sync verifies morph targets and exact scope, preserves ordering and unrelated reference kinds. Scope lock rejects arbitrary/unpersisted models. Host adoption and regression verification pending.

- W5-C1 partial: generic admission cart preparation with normalized typed request, exact actor/owner idempotency and complete intent fingerprint, ticket/scope/quantity/currency validation, canonical Ticketing cart writer and protection against replacing an unfinished checkout's live cart. New Checkout-owned freeze action validates pending state/owner/currency and freezes trusted context without replacing internal keys. No hard optional integration binding. Host cutover, full integration/concurrency verification and optional boot evidence pending.

- W5-C3: moved ticket commission recording to optional Events commerce action; preserves frozen commercial attribution and deterministic minor-unit allocation, adds exact order type, shared connection and locked paid order/registration/line checks. Host adapter retains its API. Verification pending.

- W5-C3: package reversal returns explicit reversed/deferred/missing outcome; validates canonical order type and ticket origin as well as existing registration/order snapshot checks. Ilmu360 retains effect receipt persistence. Verification pending.

- W5-C4: reused RegistrationMode/PricingMode enums; platform policy rejects non-free walk-in and invalid configured pricing mode without fallback. Host catalog/presentation gating remains distinct. Added mode policy tests. Verification pending.

- Base sync: three-way recursive tree comparison of creation base 9d81c4696d922adf5cedccfedf473a03a3afa57f, target e5a86e2f45dbc4ef1b131e0181e2eb3dd3932e15, and branch 8ef854cc9ccfd4635605fcf93dffad9de04c3488 found 123 target changes and zero overlapping divergent changes. Adopted all target changes with actual merge parents. #99 remains unmerged; final dependency synchronization still pending.

- Hardened exact reference synchronization by including visibility in the identity (public writes cannot disclose/delete private links). Checkout freeze replays now reject altered billing/gateway or metadata and compare JSON values independent of JSONB object key order, with no replay write. Added regression tests. Full verification pending.

- Added the canonical event-level series membership writer: exact event/series scope, bounded unique IDs, same connection, owner-checked series locks, stable retained rows and save/delete veto handling. Occurrence/session items remain independent. Regression committed; CI pending.

- Exact prior-head PHPStan run 47694563324 / job 146226159292 reported five errors. Corrected all five: retain row locks while fetching scalar keys (not a PostgreSQL aggregate FOR UPDATE), match nullable audience-profile schema in model type, and declare commission registration result type. No suppressions. Worker-cap removal commit e6ec60b5 retained. Reverification pending.

- W5-C3 follow-up: remove unscoped conversion discovery from Events reversal. Derive beneficiary owner from the visible order's frozen affiliate/program/attribution and canonical affiliate profile, verify exact registration/order/line/subject metadata and reject ambiguous conversions or mismatched deferred receipt identity. Use actual shared connection and registration lock; forward allocation excludes terminal cancelled/rejected/refunded/expired registrations while retaining their original denominator. Current affiliate ownership changes fail closed; historical ownership-transfer behavior and real concurrency remain unverified. Host deferred adapter cutover and regressions pending.
