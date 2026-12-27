---
title: Organizations Usage
---

## Create and transfer ownership

```php
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Organizations\Actions\TransferOrganizationOwnershipAction;

$organization = CreateOrganizationAction::make()->handle($user, [
    'name' => 'Knowledge Circle',
]);

TransferOrganizationOwnershipAction::make()->handle(
    $organization,
    $currentOwner,
    $newOwner,
);
```

`created_by` records the founding user and is immutable. Ownership is the
`Owner` role on the membership pivot and moves only through the transfer
action; transferring ownership never rewrites `created_by`. The new owner
must already be a member, and the action locks the owner set while changing
both roles.

Slug and membership uniqueness are enforced at the database level. Slugs are
canonicalized with `Str::slug()` on create and update, and generated suffix
candidates are truncated so `-2`, `-3`, and later suffixes still fit the
255-character column. Creation retries slug collisions automatically
(`slug`, `slug-2`, …) and rethrows `23000`/`23505` violations that are not
slug conflicts; concurrent duplicate memberships on
`(organization_id, user_id)` are rejected as `AuthorizationException` instead
of leaking a query error. Updating to an already-used slug fails validation
instead of silently renaming the organization.

```php
use AIArmada\Organizations\Actions\CreateOrganizationAction;

// Explicit slugs use the same collision handling (slug, slug-2, …).
$organization = CreateOrganizationAction::make()->handle($user, [
    'name' => 'Knowledge Circle',
    'slug' => 'knowledge-circle',
]);
```

Use the supplied lifecycle actions for public/private transitions and
active/suspended/archived transitions. Use membership actions for all member
writes so the organization ownership guard is applied.

Adding a member resolves a persisted user through the membership relation and
rejects an unknown or forged user ID. The lookup uses the indexed `email`
column first and falls back to `LOWER(email)` only when the exact normalized
value misses, preserving host case semantics. Hosts with case-sensitive email
storage should add a functional index for `LOWER(email)` or normalize emails
on write. Invitations intentionally accept an email address for an
unregistered invitee; the invitation workflow, rather than member attachment,
creates the later membership.

## Current context

The middleware resolves the organization through the configured resolver and
wraps the request in `OwnerContext`. It never treats a client-provided ID as
trusted membership; the application resolver must verify the actor is a
member.

The shipped default requires context. Public or intentionally global routes
must pass `current.organization:false` explicitly and should enter an explicit global
owner context in the handler.

## Lifecycle and audit hook

Archive, restore, suspend, make-public, and make-private go through
transactional organization lifecycle actions (timestamps are retained as history); ownership transfer is a separate transactional
workflow. All six invoke `OrganizationLifecycleHook`; bind that hook to the
host activity logger when lifecycle audit records are required. Hooks run
after the outermost transaction commits, so an email, webhook, or external API
call cannot hold organization row locks and is not delivered when the
transaction rolls back.

Restoring an organization makes its status active but retains terminal
timestamps as historical facts. Use `isActive()` together with the lifecycle
timestamps when presenting current state.

Only active organizations can be made public; publishing a suspended or
archived organization throws. Restoring a public organization returns it to
private so visibility is never re-published silently — publish it again
explicitly once reviewed. Restoring an inactive public organization requires
both `organization.changeStatus` authorization and the configured
`OrganizationVisibilityTransitionAuthorizer` approval for `Private`. Going private clears `published_at`, mirroring how
publishing clears `privatized_at`. Creation input is validated up front
(name required within 255 characters, string slug and description), and
lifecycle fields (`status`, `visibility`, timestamps, `created_by`) are not
mass-assignable: use the lifecycle actions, which write them explicitly.

### Member email resolution

Member additions by email normalize the trimmed input to lowercase and query the indexed `email` column first. Only when that exact normalized value misses does the lookup fall back to `LOWER(email)`, with a two-row limit so ambiguous case variants are rejected across the fallback. An exact normalized match wins without running the case-insensitive fallback, so hosts should enforce case-insensitive email uniqueness and provide an index supporting `LOWER(email)` (for example, a PostgreSQL unique expression index on `LOWER(email)`) or normalize emails on write. Configure the equivalent index for the host database; do not rely on an ordinary case-sensitive unique index.

## Account deletion

Hosts that delete member accounts must invoke `AssertOrganizationAccountCanBeDeletedAction` within the account deletion transaction, before deleting the account row. It locks the persisted account on the shared connection and checks the configured organization membership table. An owner must explicitly transfer ownership, and every remaining organization membership must be removed through the canonical membership actions before account deletion. This fail-closed policy prevents orphaned membership references without automatically transferring tenant ownership, discarding membership history or silently replaying organization grants. The immutable `created_by` provenance is not a live membership reference.
