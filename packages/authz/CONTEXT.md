---
title: Authz Context
package: authz
status: current
surface: core
family: foundation
keywords:
  - roles
  - permissions
  - wildcard
  - scopes
  - impersonation
  - spatie
  - teams
---

# Authz Context

## Snapshot
- Composer: `aiarmada/authz`
- Role: Framework-agnostic Spatie Permission core: UUID schema, authz models, scopes, wildcard permissions, and impersonation services.
- Triggers: roles, permissions, wildcard, scopes, impersonation, spatie, teams
- Search first: `src/Services, src/Support, config, docs`
- Related: `commerce-support`, `filament-authz`, `membership`
- Paired: `filament-authz` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-authz/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-authz`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Authorization and impersonation contracts
- Non-null unresolved authorization scopes fail closed; never fall back to global permissions. The configured `permission.team_resolver` is authoritative: Authz and owner-context resolvers read their respective contexts, while Spatie's default and custom team-storing resolvers use the Spatie team API.
- Reject a team switch before executing its callback if the resolver cannot honor the requested team. Restore previous team/owner/scope state even after callback exceptions; propagate the original callback exception unchanged, including ScopeResolutionException. If setup rollback or exit restoration fails, fail loudly and preserve the original failure in the exception chain rather than continue under an unknown team.
- Scope switching clears loaded role/permission relations rather than flushing the global shared cache. Wildcard permissions are request-cached by model identity and permission team; assignment writes invalidate the request caches and Octane starts each request fresh. Only persisted global role definitions with global assignments qualify as global roles; scoped assignments never do.
- Permission keys honor configured case and separator. Every wildcard segment participates: a trailing separator plus asterisk matches the full trailing subtree; intermediate wildcards match exactly one segment; literal characters are escaped.
- Impersonation tracks original user, guards and return URL in the session. Quiet login rotates the session identifier without firing login events or regenerating CSRF tokens; quiet logout does not update remember tokens, fire logout events or regenerate the session. Synchronize the session password hash with the switched user to preserve AuthenticateSession behavior.
- Return URLs accept relative paths and absolute same-host URLs; reject cross-host destinations, backslashes and control characters, including WHATWG slash/backslash reinterpretation. Do not trust the Referer header.
- Production command prohibition is configured once; `GeneratePoliciesCommand::prohibit($app->isProduction())` is the usage pattern. Test resets clear prohibition state but retain sibling-package command registrations. Super-admin assignment supports existing or newly created users across configured guards.

## Decide fast
- Use when: Defining permissions, scopes, or impersonation rules.
- Skip when: Filament UI for roles/users — see filament-authz.
- Owner/security: No HasOwner; uses Spatie teams + AuthzScope.

## Key surfaces
- Actions/Services: `Features/Impersonation/Actions/ImpersonateManager`, `Services/PermissionKeyBuilder`, `Services/WildcardPermissionResolver`, `Features/Authorization/Support/AuthzScopeContext`, `Features/Authorization/Support/AuthzScopeResolver`, `Features/Authorization/Support/AuthzScopeTeamResolver`, `Support/CommandProhibitor`, `Features/Impersonation/Queries/ImpersonationScopeGuard`
- Config `authz.php`: `super_admin_role`, `guards`, `users`, `wildcard_permissions`, `permissions`, `custom_permissions`, `sync`, `scopes`, `impersonate`
- Database identity: `AuthzScope` owns the fixed logical table `authz_scopes`; `Role` and `Permission` declare fixed logical tables `roles` and `permissions` while the Spatie permission tables (including pivots) continue to follow the published `permission.table_names` configuration and Spatie teams semantics (no `HasOwner`). Physical prefixes come from the Laravel connection.

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: none — the five canonical docs cover this package
