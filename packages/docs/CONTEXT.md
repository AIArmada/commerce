---
title: Docs Context
package: docs
status: current
surface: output
family: payments-and-documents
keywords:
  - document
  - invoice-pdf
  - numbering
  - sequence
  - approval
  - e-invoice
---

# Docs Context

## Snapshot
- Composer: `aiarmada/docs`
- Role: Business documents: numbering, PDF render, email, approvals, versions, e-invoice tracking.
- Triggers: document, invoice-pdf, numbering, sequence, approval, e-invoice
- Search first: `src/Features, src/Contracts, src/Runtime, config, docs`
- Related: `filament-docs`, `orders`, `checkout`, `chip`
- Paired: `filament-docs` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-docs/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-docs`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Numbering and delivery contracts
- Document numbers come from the atomic per-owner sequence unless an explicit doc number is provided. Explicit totals must match the items-derived values (integer minor units); mismatches are rejected instead of persisted.
- The default number strategy is uniqid-based with per-type overrides via `docs.types.<type>.numbering.format` (`prefix` default INV/RCP/TKT/DOC, `year_format` default `y`, `separator` default `-`, `suffix_length` default 6).
- Persisted doc types are sanitized before interpolation into config keys: dots would traverse the config array, so only safe keys are used for lookups and unknown keys fall back to the global defaults.
- Scheduled reminders are reserved one at a time under the document lock, with eligibility re-checked after locking, so a stale batch cannot send twice or use an outdated recipient.

## Decide fast
- Use when: Generating/sending/approving business documents.
- Skip when: Order state itself — see orders.
- Owner/security: Persisted document models use `HasOwner`; write logic belongs to core Actions, not UI adapters.

## Key surfaces
- Versioning feature: `Features/Versioning` owns document version writes; use `Contracts/DocumentVersions` for capture and restore.
- Numbering feature: `Features/Numbering` owns sequence configuration and counters; document creation uses `Contracts/DocumentSequence`.
- Models: `Doc`, `Features/Approvals/Models/DocApproval`, `Features/Lifecycle/Models/DocEInvoiceSubmission`, `Features/Delivery/Models/DocEmail`, `Features/Delivery/Models/DocEmailTemplate`, `Features/Payments/Models/DocPayment`, `DocSequence`, `Features/Delivery/Models/DocShareLink`, `Features/Lifecycle/Models/DocStatusHistory`, `Features/Templates/Models/DocTemplate`, `Features/Versioning/Models/DocVersion`, `Features/Approvals/Models/DocWorkflow`, `Features/Approvals/Models/DocWorkflowStep`, `SequenceNumber`
- Actions/Services: `Features/Delivery/Actions/DocEmailService`, `Features/Payments/Actions/RecordDocPayment`, `Runtime/DocumentRendering`, `Runtime/DocumentRecords`, `Features/Lifecycle/Actions/CalculateDocumentTotals`, `Features/Delivery/Queries/DueDocReminders`, `Features/Numbering/Actions/SequenceManager`, `Numbering/DocumentNumberRegistry`, `Support/DocRichContentStorage`, `Support/TemplateBlockRegistry`
- Config `docs.php`: `defaults`, `payment_methods`, `owner`, `email`, `einvoice`, `types`, `numbering`, `storage`, `sharing`, `pdf`, `company` (no `database` section; table names are canonical literals on models, migrations, and manifests)
- Canonical tables: `docs_docs`, `docs_doc_templates`, `docs_doc_share_links`, `docs_doc_status_histories`, `docs_payments`, `docs_email_templates`, `docs_emails`, `docs_versions`, `docs_approvals`, `docs_einvoice_submissions`, `docs_sequences`, `docs_sequence_numbers`, `docs_workflows`, `docs_workflow_steps`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-pdf-generation.md`, `06-status-management.md`, `07-templates.md`, `08-tailwind-usage.md`
