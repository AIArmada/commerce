# No-Comments Guidelines

## Policy

- Policy (~99% Comment Ban): Do not write narrating comments, section banners (`// ===`, `/* |---| */`), commented-out code, workaround sermons, or PR-feedback alibis (`// X said never do this`) while editing any PHP, JS, TS, or test file.

## Only Five Exceptions May Exist

1. Legal or license headers (`SPDX-License-Identifier`, copyright).
2. Verified non-obvious behavior forced by an external dependency, platform, vendor, database engine, or protocol we cannot reshape (e.g., UPU/USPS postal rules, PostgreSQL `jsonb`/savepoint/`FOR UPDATE` behavior, SQLite WAL locking, PHP integer-key coercion, CHIP/Stripe/J&T/Spatie/Filament/Livewire quirks). Must be true on a live path today.
3. Purely stylistic formatter ignores (`// prettier-ignore`, `// @formatter:off`). Never add correctness, type, or lint suppressions (`@phpstan-ignore*`, `phpcs:ignore`, `@psalm-suppress`, `eslint-disable`, `@ts-ignore`, `@ts-expect-error`).
4. Public API contract docblocks (`/** ... */` on contracts, public APIs, PHPStan generics/`@param`/`@return`/`@property`/`@method`, and non-banner option docs in `packages/*/config/*.php`).
5. Issue or RFC links explaining an unavoidable external constraint code cannot express.

## Editing Rules

- Our-Code Surprises Are Refactor Targets (`MUST KILL`): Never add a comment explaining why our own class, helper, or pipeline behaves surprisingly. Rename, extract, narrow the return type, or reshape the owning code so the behavior is obvious without prose.
- Encode Claimed Constraints Instead of Prose: Never write `IMPORTANT`, `DO NOT REMOVE`, `DO NOT CHANGE`, `for now`, `too risky`, or `talk to X before changing` comments. Encode the invariant using the cheapest mechanical enforcer instead: stricter PHP types, runtime assertions (`LogicException`), Pest unit/architecture tests, or CI lint rules.
- Pre-Commit Self-Check: Before finishing any edit or opening a PR, audit `git diff` for newly introduced `//`, `#`, or `/* */` comments and strip anything not strictly covered by the five exceptions above.
