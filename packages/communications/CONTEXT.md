---
title: Communications Context
package: communications
status: current
surface: domain
family: communications
keywords:
  - email
  - sms
  - notification
  - inbox
  - template
  - suppression
  - delivery
---

# Communications Context

## Snapshot
- Composer: `aiarmada/communications`
- Role: Comms records: outbound/inbound/inbox, deliveries, templates, preferences, suppressions, batches.
- Triggers: email, sms, notification, inbox, template, suppression, delivery
- Search first: `src/Features, src/Models, src/Contracts, src/Drivers, config, docs`
- Related: `filament-communications`, `commerce-support`, `contacting`
- Paired: `filament-communications` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-communications/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-communications`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Delivery fencing and provider transitions
- GuardedDeliverySend coordinates atomic delivery claims, cancellation races and external attempt fencing for context-bound channels. PersistDeliveryFencingAction runs inside the caller's existing transaction and row locks; network I/O stays outside the transaction.
- TransitionDeliveryAction accepts out-of-order provider status jumps but returns false without mutating a terminal delivery if a late event would regress it.

## Decide fast
- Use when: Sending/recording messages or managing preferences/suppressions.
- Skip when: Contact data itself (emails/phones) — see contacting.
- Owner/security: Owner-scoped (17 models, all `HasOwner`).

## Key surfaces
- Models: `Communication`, `CommunicationAttachment`, `CommunicationAttempt`, `CommunicationBatch`, `CommunicationContent`, `CommunicationDelivery`, `CommunicationDestination`, `CommunicationEvent`, `CommunicationPreference`, `CommunicationRecipient`, `CommunicationReference`, `CommunicationSuppression`, `CommunicationTemplate`, `CommunicationTemplateVersion`, `CommunicationThread`, `CommunicationTrackingToken`, `NotificationInbox`
- Actions/Services: `Features/Aggregate/Actions/{AddCommunicationRecipientAction,AttachCommunicationReferenceAction,CancelCommunicationAction,CreateCommunicationAction,CreateCommunicationBatchAction}`, `Features/Delivery/Actions/{ApplyProviderEventAction,CancelCommunicationDeliveryAction,CompleteDeliveryAttemptAction}`, `Features/{Inbox,Suppressions,Templates,Tracking}`
- Config `communications.php`: `defaults`, `planning`, `tracking`, `attachments`, `owner`, `features`, `integrations`, `http`, `webhooks`, `cache`, `logging`, `redaction`, `fencing`
- Database identity: models own fixed logical tables (`communications`, `communication_batches`, `communication_threads`, `communication_recipients`, `communication_contents`, `communication_deliveries`, `communication_attempts`, `communication_events`, `communication_templates`, `communication_template_versions`, `communication_preferences`, `communication_suppressions`, `communication_attachments`, `communication_references`, `communication_tracking_tokens`, `communication_destinations`, `notification_inboxes`). All model and migration access follows the Laravel connection prefix; no package-level table remapping.

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: none — the five canonical docs cover this package
