---
title: Filament Membership Context
package: filament-membership
status: current
surface: adapter
family: foundation
keywords:
  - filament
  - membership-ui
  - invitation-ui
  - application-ui
---

# Filament Membership Context

## Snapshot
- Composer: `aiarmada/filament-membership`
- Role: Reusable Filament relation managers for subjects using `AIArmada\Membership\Traits\HasMembers`; no panel-wide resources.
- Search first: `src/EntryPoints/Filament/RelationManagers`, `tests/src/FilamentMembership`.
- Related: `membership`, `filament-organizations`, `commerce-support`.

## Read next
- `../membership/CONTEXT.md` for domain rules and core actions.
- `../filament-organizations/CONTEXT.md` for organization integration.

## Guardrails
- Install `aiarmada/filament-membership` and extend the three abstract relation managers under `AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers`. Register the concrete managers in the host resource's `getRelations()`. Implement `authorizeSubject(Model $subject): void`, throwing an authorization exception on denial. Direct addition is disabled by default. Organizations use recipient-bound invitations and approved applications. Only a trusted host with independently established consent may enable direct addition by overriding both `allowsDirectAddition()` and `findEligibleUserByEmail()`. Return only a uniquely eligible persisted user in the current subject scope using an indexed normalized email lookup. Existing memberships are rejected under the subject lock. Mutations delegate to core membership actions. Owner assignment and transfer are excluded; use the subject's ownership workflow. No panel-wide resources are registered automatically.
