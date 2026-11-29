---
title: Filament References Context
package: filament-references
status: current
surface: adapter
family: knowledge-and-references
---

# Filament References Context

## Snapshot
- Composer: `aiarmada/filament-references`
- Role: Filament v5 administration for works, editions, parts, contributors and reference media.
- Search first: `src/Resources`, `src/Schemas`, `src/Tables`, `src/Actions`.
- Related: `references`, `commerce-support`.

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `docs/02-installation.md`
6. `../references/CONTEXT.md`

## Guardrails
- Owns the admin interface only; references owns persistence, hierarchy, lifecycle and contributor integrity.
- Preserve owner scopes and policy checks. Never use bulk query writes.
- Contributor model types must be explicitly allowlisted by the host.
- Update canonical docs and Boost resources when the adapter changes.
