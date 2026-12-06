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
- [x] Inventory core hard cutover: remove abstract persistence, manifest entry and suppressLedgerAudit; explicit InventoryLevelStore methods own balance persistence, operator movement creation and deletion. Existing actions lock and coordinate; pure model guard rejects direct balance edits/deletion and per-instance permission is cleared in finally. Update stock, transfer, shipment, reservation, restore, demo showcase and affected tests. Preserve stale original check, reservations, identity, deletion reference eligibility and rollback.
- [ ] Search all remaining production/demo/test call sites, remove any unsupported direct balance writes, verify successful deletion and movement evidence and CI. Review the expanded operator settings allowlist and caller expectations.
- [ ] Verify manifest catalog has unique resource ownership and concrete writers; run all existing CI including 18 shards and PostgreSQL integration. No blanket exemptions. Full generic Dune integration remains separately scoped.

Source audit: CHIP's monitor and batch owner runner are read paths; J&T's processing action returns outcome metadata to the shared processor; Filament J&T webhook resources are view-only. CHIP's configured Spatie ingress model still performs vendor-managed initial receipt creation; provider-specific Eloquent read models remain for existing UI/ingress contracts and must be assessed under the full Dune integration. The `run-tests` label enables full draft PR CI. The code is not yet verified by the complete suite; no merge until all gates pass.
