---
paths:
  - packages/**
  - tests/**
  - demo/**
  - verify/**
---

# Verification, Hygiene & Anti-Slop Governance

## Verification
- Read the root Dune development skill for package architecture and run `vendor/bin/dune doctor`, `vendor/bin/dune diagnose --json` and the relevant canonical Dune checks. Review actual findings; do not suppress them or treat unknowns as proven violations. The demo is outside Dune governance.
- Run scoped Pint and Rector checks, `composer test:phpstan` (Level 8 with only `missingType.generics` ignored), and affected Pest tests. Run the full CI suite for cross-package structural changes.
- Test observable behavior: HTTP responses, persisted state, authorization and tenant isolation, rollback, idempotency and concurrency where relevant.
- Verify native Laravel route and configuration caches on structural changes when applicable. Use Boost diagnostics when available, and refresh guidelines with `php artisan commerce:boost-update` followed by `vendor/bin/dune sync` for development installs.

## Hygiene
- Follow the root no-comments and no-leftovers guidelines. No correctness/type suppressions, synchronization sleeps, mass-assignment bypasses or `env()` outside configuration.
- Prefer constructor dependency injection over service-locator calls in feature actions.
- Remove obsolete implementation, compatibility aliases, and temporary artifacts in the same change. Do not introduce backfills or legacy wrappers.
- Use `vendor/bin/dune rules` as the canonical source for current Dune rule identifiers and enforcement; Commerce-specific policies remain in the root PHPStan configuration and migration checks.
