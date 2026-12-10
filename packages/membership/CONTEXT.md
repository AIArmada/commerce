---
title: Membership Context
package: membership
status: current
surface: core
family: foundation
keywords:
  - membership
  - invitation
  - application
  - member-role
---

# Membership Context

## Snapshot
- Composer: `aiarmada/membership`
- Role: Polymorphic membership: applications, invitations, member pivots, Spatie role sync for any subject.
- Triggers: membership, invitation, application, member-role
- Search first: `src/Models, src/Actions, src/Drivers, src/Support, src/EntryPoints, config, docs`
- Related: `authz`, `commerce-support`, `organizations`

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. related package contexts when the change crosses boundaries
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, drivers, entry points, events, calculations, and persistence rules.
- For `organizations.Organization`, the aggregate's `membersTable()` is authoritative. Do not configure an organization membership table through `membership.pivot.table_suffix`; that suffix remains the default for other `HasMembers` subjects.
- Update `docs/*.md` in the same pass when public behavior or config changes.

- Membership pivot ID column detection is cached per actual database connection and table within the container scope. The next request or job rechecks schema capability; no process-wide static cache or manual action reset is required.

- Membership owns the mapped role assignment for a member in the subject scope. Role-definition reconciliation creates missing roles and permissions and preserves attached permissions unless `prune` makes the configured permission list authoritative; neither mode removes assigned user roles.
- Membership role changes and removals revoke only the previous mapped role in the current subject team; unrelated roles and other teams remain untouched. Authz cannot distinguish an independent direct grant of the identical mapped role in the same team; independent grants must use a different role name.
- New invitations hash bearer tokens before persistence; transitions record actors and lifecycle timestamps. `MembershipPivot` is the host-extensible base pivot, with the concrete table supplied by the host relationship.

## Decide fast
- Use when: Join/invite flows for any model.
- Skip when: Org aggregate itself — see organizations; permissions — see authz.
- Owner/security: Owner-scoped (`MembershipApplication`, `MembershipInvitation`; the host-extensible `MembershipPivot` is not owner-scoped).

## Key surfaces
- Models: `MembershipApplication`, `MembershipInvitation`, `MembershipPivot`
- Actions/Support: `Actions/AcceptInvitationAction`, `Actions/AddMemberAction`, `Actions/ApplyForMembershipAction`, `Actions/ApproveMembershipApplicationAction`, `Actions/CancelMembershipApplicationAction`, `Actions/ChangeMemberRoleAction`, `Actions/InviteMemberAction`, `Actions/RejectMembershipApplicationAction`, `Actions/RemoveMemberAction`, `Actions/RevokeInvitationAction`, `Actions/SyncMembershipRolesAction`, `Support/InvitationChannelManager`
- Entry points: `EntryPoints/Commands/SyncRolesCommand` (`membership:sync-roles`)
- Contracts: `Contracts/InvitationChannel`, `Contracts/InvitationRecipientVerifier`
- Config `membership.php`: `invitations` (`token_length`, `default_expiry_days`, `default_channel`, `channels`, `verifiers`), `pivot.table_suffix`, `role_mapping`, `role_permissions`, `owner` (`enabled`, `include_global`, `auto_assign_on_create`, `owner_type_column`, `owner_id_column`), `features.team_scoped_roles`. Application/invitation tables are canonical model literals; there is no `database`/`models` config section.

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: none — the five canonical docs cover this package
