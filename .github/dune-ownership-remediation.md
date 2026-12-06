# Dune ownership remediation

Base: e5a86e2f45dbc4ef1b131e0181e2eb3dd3932e15. Upstream: AIArmada/dune PR #2 merged at 7e677c64. This is a dedicated Commerce prerequisite to the standalone Dune hard cutover, not the full cutover.

## Rules

No backward compatibility, legacy aliases, leftovers, backfill, SQLite or weakened ownership. PostgreSQL 19 only. Keep conditional CHIP/J&T schema extensions and Commerce Support as provider-agnostic shared table owner. Preserve all owner scopes, retry fencing, atomicity, ledger consistency and existing CI. No merge until all gates and remaining scope are satisfied.

## Progress

- [x] Identify schema vs runtime ownership from actual migrations and write paths.
- [x] Introduce provider-neutral retention and order unlink APIs in Commerce Support with explicit provider/owner filters and regression tests. CHIP cleanup and J&T order cleanup delegate. Remove J&T independent table configuration and its old test. Retain conditional migrations.
- [ ] Verify these changes through PHPStan, Pint, Rector and affected/full Pest.
- [x] Move CHIP retry claim/finish into generic Support owner APIs; provider supplies backoff and extension outcome data; owner handles eligibility, row lock, token fencing and provider/owner scope. Remove CHIP's remaining shared table manifest claim, add regression tests and update explicit constructor.
- [ ] Audit all other provider webhook writes (including Spatie ingress, provider processing/creation, J&T log methods) for exclusive owner mutation; existing provider processing uses the shared action with provider outcome attributes. Verify no unauthorized direct write remains; full Dune adoption still separate.
- [ ] Inventory hard cutover: map all inherited save/delete, audit and suppression-flag callers including direct Eloquent edits, tests, factories and Filament. Move row locks, stale-original comparison, reservation checks, identity checks, movement creation and deletion eligibility into concrete owning actions/store; preserve cancellation/rollback and exact scope. Remove abstract AtomicInventoryLevelPersistence only after all callers migrated. Remove model update/delete mutation hooks and suppression flag only after explicit paths and regression coverage. Do not replace abstract class with a wrapper/alias. Validate stale update/delete, cancellation, ledger write failure, rollback, reserved stock and allocation references, cross-owner and concurrent cases.
- [ ] Verify manifest catalog has unique resource ownership and concrete writers; run all existing CI including 18 shards and PostgreSQL integration. No blanket exemptions. Full generic Dune integration remains separately scoped.

Initial code changes are pending CI; the remaining steps are not claimed complete.
