---
title: Authz Usage
---

## Permission Keys

```php
use AIArmada\Authz\Facades\Authz;

$permission = Authz::buildPermissionKey('Order', 'viewAny');
```

## Scoped Checks

```php
use AIArmada\Authz\Facades\Authz;

$allowed = Authz::userCanInScope($user, 'orders.view', $team);
```

`$team` is an `AuthzScope`, a model that owns an `AuthzScope`, or an Authz
scope id when the Authz scope resolver is active; with the owner-context team
resolver it is an owner model or a raw owner key; with Spatie's default
resolver or a custom resolver it is a Spatie team id (persisted models resolve
to their key). Passing `null` checks the deliberate global scope, and
`Authz::userHasPermissionAcrossScopes($user, 'orders.view')` is the explicit
cross-scope surface.

The check fails closed: when a non-null scope cannot resolve, or the active
resolver cannot honor the requested team switch, `userCanInScope()` returns
`false` instead of checking global permissions. Run scoped work through
`withScope()` when you want the failure to surface instead:

```php
use AIArmada\Authz\Exceptions\ScopeResolutionException;
use AIArmada\Authz\Facades\Authz;

try {
    $result = Authz::withScope($team, fn (): bool => $user->can('orders.view'));
} catch (ScopeResolutionException $exception) {
    // The requested scope does not exist for the active team resolver.
}
```

`withScope()` restores the entry scope identity and override state on every
exit path, including nested scopes and throwing callbacks. A setup failure
that has already changed the resolver's state is rolled back to the entry
scope before the original error surfaces; if that rollback cannot be honored
either, `AIArmada\Authz\Exceptions\ScopeRestorationException` is thrown and the
service never continues under an unknown scope.

Only scope resolution and team-switch setup failures are classified as a
denied scope. An exception thrown by the ability or policy callback — even a
`ScopeResolutionException` — propagates unchanged in every resolver mode after
the previous team/owner/scope state is restored. A failed rollback is never
classified as a denied scope: it always surfaces as `ScopeRestorationException`
from both `withScope()` and `userCanInScope()`.

## Wildcard Permissions

When `authz.wildcard_permissions` is enabled, a granted permission containing
`*` authorizes every matching ability through the Gate:

- Every wildcard segment participates in the match. `orders.*.own` matches
  `orders.view.own` but not `orders.view.read.own`, and `*.view.*` matches
  `orders.view.own` and `orders.view.own.deep`.
- A pattern ending with `.` followed by `*` matches the whole trailing
  subtree: `orders.*` matches `orders.view` and `orders.view.own`.
Registered model policies always run: neither the super-admin hook nor the
wildcard hook grants an ability whose first argument is a model instance or
class-string with a registered Gate policy. Inside such a policy,
`$user->can(PermissionKey::forModel(Model::class, 'viewAny'))` has no
arguments, so the super-admin and wildcard hooks apply there.

- Scoped wildcard permissions and global role verdicts are cached per request.
  Writes to the permission and role tables invalidate those caches, including
  schema-qualified queries and `insertOrIgnore()` grants. Grants, revocations,
  role changes, role permission syncs, and super-admin
  role removals apply to the next Gate check — including on user instances
  that were loaded before the change and with permission teams enabled or
  disabled — without manually clearing the cache. Transaction rollbacks,
  queue job starts, and Octane request starts also invalidate the caches.

## Impersonation

```php
use AIArmada\Authz\Features\Impersonation\Api\ImpersonationApi;

$manager = app(ImpersonationApi::class);
$manager->take($administrator, $target, 'web', '/admin');
```

`take()` requires the impersonator to be the current authenticated identity and
be allowed to impersonate (via `canImpersonate()` or the super-admin role).
The target must allow impersonation, self-impersonation is refused, and the
tenant scope guard must pass. Authorization cannot be bypassed.

## Role administration

Use the feature API from authorized administrative entry points rather than writing permission tables or relationship pivots directly.

```php
use AIArmada\Authz\Features\Authorization\Api\RoleAdministrationApi;
use AIArmada\CommerceSupport\Data\RecordReference;

$roles = app(RoleAdministrationApi::class);
$roles->ensureRole('manager', 'web', $scopeId, ['orders.view']);
$roles->assignExistingRole(new RecordReference($user->getMorphClass(), (string) $user->getKey()), 'manager', 'web', $scopeId);
```

`saveRoleDefinition()` is strict by default: every name in `$permissionNames`
must already exist for the role's guard or `PermissionDoesNotExist` is thrown
and the transaction rolls back. Callers with a server-validated allowlist may
pass the optional sixth `$ensurePermissionNames` parameter to atomically
ensure the intersection of `$permissionNames` and `$ensurePermissionNames`
inside the same database transaction after role validation and save, and before
permission attachment. Entries present only in `$ensurePermissionNames` are
ignored, and any failure rolls back both the role and ensured permissions.

Role reconciliation validates the requested guard and permitted scope mode before mutation. Direct permission reconciliation is restricted to the active team and guard. The caller must authorize the administrative operation and supply the trusted scope restrictions.

## Console commands

```bash
# Sync roles and permissions declared in config('authz.sync')
php artisan authz:sync
php artisan authz:sync --flush-cache

# Assign the configured super-admin role (authz.super_admin_role)
php artisan authz:super-admin --user=<user-primary-key>
php artisan authz:super-admin --create
php artisan authz:super-admin --panel=<filament-panel-id>
```

`--user` takes a primary key. Omit it for an interactive email search, or pass
`--create` to create a new user interactively. Existing email addresses are
rejected by `--create`; select an existing account explicitly with `--user`.
An explicit invalid panel or guard is rejected rather than falling back to a
different guard. Both commands refuse to run when
`CommandProhibitor::prohibitDestructiveCommands()` has prohibited them (for
example in production).


## Scoped account lifecycle

The `ManageScopedRoleLifecycleAction` snapshots, detaches, and restores only non-global role and direct permission assignments for a canonical `RecordReference`. Invoke it from the authorized account lifecycle workflow, inside the host transaction when one exists. Restoration validates the snapshot identity and shape, locks surviving scopes and definitions, rejects incompatible guards or role scopes, and does not recreate deleted definitions or scopes. Global assignments are untouched. `ScopedRoleCatalog::roleNamesFor()` reads role names for an actor and an existing scopeable reference without creating a scope.
