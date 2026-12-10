---
title: References Context
package: references
status: current
surface: domain
family: knowledge-and-references
keywords:
  - reference
  - citation
  - bibliography
  - slug
---

# References Context

## Snapshot
- Composer: `aiarmada/references`
- Role: Bibliographic references: sources, slugs, parent/child hierarchy, structured parts, media covers.
- Triggers: reference, citation, bibliography, slug
- Search first: `src/Actions, src/Models, src/Traits, config, docs`
- Related: `events`, `commerce-support`

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. related package contexts when the change crosses boundaries
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns owner-scoped reference models, hierarchy integrity, JSON reference parts,
  media collections, and persistence rules.
- Update `docs/*.md` in the same pass when public behavior or config changes.

- Inherited contributors resolve to the owning work in the hierarchy. Reference identity columns use separate owner-scoped and global partial unique indexes.
- Subtree deletion removes database rows transactionally, defers filesystem cleanup until commit, reports individual cleanup failures, and continues other file removals.

## Decide fast
- Use when: Citations or reference hierarchies.
- Skip when: No reference or citation domain is involved.
- Owner/security: `references.owner` uses commerce-support's `HasOwner` and
  `OwnerScope`; it is enabled by default. Set it to `false` only for an
  intentionally global installation.

## Key surfaces
- Actions: `SyncReferenceContributors`, `TransitionReferenceStatus`, `DeleteReference`, `LockReferenceTree`
- Models: `Reference`, `ReferenceContributor`
- Persistence: `ReferencePersistence`, `ReferenceContributorPersistence`, `ReferenceContributorLinks`
- Config `references.php`: `owner` (`enabled`, `include_global`, `auto_assign_on_create`), `slug` (`source`, `max_length`), `media.disk`; table names are canonical literals (`references`, `reference_contributors`)

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: none — the five canonical docs cover this package
