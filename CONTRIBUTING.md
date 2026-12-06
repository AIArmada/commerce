# Contributing

## Dependency changes

Before submitting any change to `composer.json` or `composer.lock`, run:

```bash
composer install --no-interaction
composer audit --locked --no-interaction
```

Commit the lockfile produced by the intended dependency operation. Do not bypass advisory failures, add `continue-on-error`, or make the audit job optional. A temporary advisory exception must follow the owner, justification, compensating-control, expiry, and review process in `SECURITY.md`.

## Verification

Run affected package tests with Pest in parallel, then package-scoped Pint, Rector dry-run, and PHPStan using the repository configuration.

Test-harness note: Eloquent boots models once per worker with owner-enabled snapshots, so test-time `config()->set(….enabled, false)` is half-effective (global scopes still act on ambient context). Prefer the explicit `OwnerContext::withOwner(...)` convention in tests.
