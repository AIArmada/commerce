---
title: Persons Context
package: persons
status: current
surface: domain
family: catalog-and-identity
keywords:
  - person
  - identity
  - title
  - credential
  - affiliation
  - names
---

# Persons Context

## Snapshot
- Composer: `aiarmada/persons`
- Role: Shared, global human identity: canonical persons + multi-context names, titles, credentials, and affiliations (polymorphic).
- Triggers: person, identity, title, credential, affiliation, names
- Search first: `src/Features, src/Models, src/Contracts, src/Drivers, config, docs`
- Related: `commerce-support`, `addressing`, `customers`, `organizations`, `events`, `filament-persons`
- Paired: `filament-persons` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-persons/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns identity-domain models only: `persons`, `person_names`, `title_categories`, `titles`, `title_issuers`, `title_assignments`, `credential_definitions`, `credential_assignments`, `affiliations`, `affiliation_roles`.
- Does NOT own event involvement, event roles, members, users, donations, reports, or share tracking. Event involvement links via the events package polymorphic `involveable`, wired at the application layer.
- Does NOT own institutions/organizations. `affiliations.institution_id` is a loose UUID resolved via `persons.models.institution` config.
- `Person` is intentionally shared and unscoped. `Customer` owns the owner-scoped commercial profile and may link to a person through `customers.person_id`; `Organization` remains the tenant aggregate; `EventOrganizer` remains an event-scoped role.
- `PersonName` inherits the globality of `Person`. Do not scope `Person` without scoping `person_names` in the same release.
- Assignment tables are polymorphic and morph-alias-agnostic; the app registers its morph map (`persons_register_morph_map('person')`), runtime code never hardcodes it.
- UUID primary keys, `timestampTz` lifecycle columns, JSONB columns, no DB FK constraints/cascades, no soft deletes.
- If admin UI changes too, audit `filament-persons`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

- `PersistPerson` checks contested slugs only after the savepoint has rolled back.
- The first feature assignment allocates a curated position; re-featuring appends a new position, and explicitly supplied creation positions are preserved.
- Formatted names order titles by category and then title sort order within before/after-name positions. `PersonTitleFormatting` is an Eloquent runtime integration for the accessor and its eager-loaded title graph, not a cross-feature domain API.
- Status lifecycle synchronization mutates in memory only; callers save, avoiding recursion through the saving event. `ModelResolver` resolves configured host model subclasses.
- `persons_register_morph_map` is called once from the host provider boot method; it registers a stable short alias instead of a FQCN. Table names are resolved from persons configuration.

## Decide fast
- Use when: Shared human identity with titles/credentials/affiliations, including generated slug and searchable display values.
- Skip when: Event roles — see events; customer CRM — see customers.
- Owner/security: Shared identity by design; no owner scope.

## Key surfaces
- Models: `Affiliation`, `AffiliationRole`, `CredentialAssignment`, `CredentialDefinition`, `Person`, `PersonName`, `Title`, `TitleAssignment`, `TitleCategory`, `TitleIssuer`
- Actions/Services: `Features/Identity/Actions/{CreatePersonAction,UpdatePersonAction,SavePersonName,ReorderFeaturedPersonsAction}`, `Features/Titles/Actions/{AssignTitleAction,ReorderTitleAction}`, `Features/Credentials/Actions/AssignCredentialAction`, `Features/Affiliations/Actions/SaveAffiliation`, `Support/ModelResolver`, `Support/PersonsModelReferenceGuard`
- Config `persons.php`: `database` (`table_prefix`, and 10 `tables.*` keys: `persons`, `person_names`, `title_categories`, `titles`, `title_issuers`, `title_assignments`, `credential_definitions`, `credential_assignments`, `affiliations`, `affiliation_roles`), `models` (`person`, `country`, `institution`), `integrations.addressing.enabled`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: none — the five canonical docs cover this package
