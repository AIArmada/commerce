---
title: Contacting Context
package: contacting
status: current
surface: domain
family: foundation
keywords:
  - contact
  - phone
  - email
  - whatsapp
  - social-profile
  - normalization
---

# Contacting Context

## Snapshot
- Composer: `aiarmada/contacting`
- Role: Polymorphic contact methods (email/phone/WhatsApp) + social profiles with normalization and snapshots.
- Triggers: contact, phone, email, whatsapp, social-profile, normalization
- Search first: `src/Models, src/Actions, config, docs`
- Related: `commerce-support`, `addressing`, `filament-contacting`, `communications`
- Paired: `filament-contacting` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-contacting/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-contacting`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

- The three Contacting models and base migrations own fixed logical tables `contact_methods`, `social_profiles` and `contact_snapshots`. Native connection prefixes determine physical names, including primary-uniqueness and Customer-owned email-extension indexes.

## Decide fast
- Use when: Storing contact points or social handles on any model.
- Skip when: Message sending history — see communications.
- Owner/security: Owner-scoped (all 3 models; owner config).
- Contact rows are the sole canonical multi-value/history surface. Consumer
  models must not persist duplicate native email/phone columns or fall back to
  them.

## Key surfaces
- Models: `ContactMethod`, `ContactSnapshot`, `SocialProfile`
- Actions/Services: `Features/ContactMethods/Actions/BuildContactLinksAction`, `Features/ContactMethods/Actions/CreateContactMethodAction`, `Features/Snapshots/Actions/CreateContactSnapshotAction`, `Features/SocialProfiles/Actions/CreateSocialProfileAction`, `Features/ContactMethods/Actions/NormalizeContactMethodAction`, `Features/SocialProfiles/Actions/NormalizeSocialProfileAction`, `Features/ContactMethods/Actions/SetPrimaryContactMethodAction`, `Features/SocialProfiles/Actions/SetPrimarySocialProfileAction`, `Features/ContactMethods/Actions/UpdateContactMethodAction`, `Features/SocialProfiles/Actions/UpdateSocialProfileAction`
- Config `contacting.php`: `defaults` (`country_code`, `public_by_default`, `verified_by_default`), `features` (`owner.enabled`, `owner.include_global`, `owner.auto_assign_on_create`, `contact_snapshots`, `strict_social_platforms`, `strict_contact_types`), `contact_methods` (`types`, `purposes`), `social_profiles.platforms`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: none — the five canonical docs cover this package
