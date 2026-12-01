# No-Leftovers Guidelines

## Repository Hygiene

- Remove superseded implementation, tests, configuration, bindings, documentation and references in the same change. Do not retain legacy fallbacks, aliases, disabled tests or dead helpers.
- Do not commit backup files, scratch files, local debugging probes, agent memory, execution ledgers, or completed session handoffs.
- Track verified outstanding work in GitHub Issues. Keep temporary audit artifacts outside the repository; retire existing historical reports after reconciling their remaining findings.
- Preserve durable architectural decisions and current usage guidance in the owning package's canonical documentation. Do not retain entire completed plans merely as historical context; Git history preserves them.
- Keep host-specific requirements and business materials outside the generic package monorepo.
- Maintain one authoritative source for each contract or rule. Generate tool-specific copies only when discovery requires them.
- Preserve legitimate fixtures, public extension points, reproducible data-validation tooling, and active configuration. Prove that a candidate is obsolete before removing it; lack of internal callers alone does not establish that a public API is dead.

## Before Opening a Pull Request

- Inspect the changed paths and search for references to removed files, symbols and keys across source, tests, docs and tooling.
- Verify that no newly introduced temporary artifact, stale documentation, or compatibility path remains.
- Reconcile unresolved findings before deleting their only record, and run the relevant repository checks.
