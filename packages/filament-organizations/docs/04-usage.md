---
title: Filament Organizations Usage
---

## Resource surfaces

The adapter provides organization list, create, view, and edit pages, plus
members, invitations and applications relation managers. Ownership transfer and lifecycle
actions call the core package actions.

## Security boundary

Filament is not the tenancy security boundary. The resource query is scoped to
organizations where the authenticated user is a member, and custom action
handlers delegate to the core authorization contract and owner-safe actions.
Applications must keep the same rule in any extensions they add.

Direct addition from the platform user directory is disabled. Use recipient-bound
invitations or approve a submitted membership application. Neither exposes a
platform-wide account lookup.
Pending invitations can be revoked from the invitations table; revoke
re-checks organization membership and the `organization.manage-members`
ability before delegating to the membership action. Ownership transfer lists
members through a capped async search and re-validates membership on submit.

## Member and invitation actions

Relation action handlers receive the relation manager as `$livewire` and
resolve the organization via `getOwnerRecord()`; type-hinting the
organization model directly is not injectable and throws at runtime.

To invite a member, select a channel and enter its recipient identifier. The
channel list comes from the membership package and includes integrations
registered by the host application. See the
[membership integration guide](../../membership/docs/04-usage.md#adding-a-channel-integration).
