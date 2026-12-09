---
title: Chip Context
package: chip
status: current
surface: gateway
family: payments-and-documents
keywords:
  - chip
  - collect
  - send
  - payout
  - purchase
  - webhook
  - malaysia
---

# Chip Context

## Snapshot
- Composer: `aiarmada/chip`
- Role: Direct CHIP gateway: Collect payments + Send payouts, webhooks, local payment data.
- Triggers: chip, collect, send, payout, purchase, webhook, malaysia
- Search first: `src/Models, src/Services, src/Actions, config, docs`
- Related: `filament-chip`, `cashier-chip`, `checkout`, `docs`
- Paired: `filament-chip` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-chip/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Fixed logical tables: `chip_purchases`, `chip_payments`, `chip_clients`, `chip_customers`, `chip_bank_accounts`, `chip_send_instructions`, `chip_send_limits`, `chip_send_webhooks`, `chip_company_statements`; all model and migration access follows the Laravel connection prefix. Webhook deliveries use the shared `webhook_calls` table owned by commerce-support.
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-chip`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Decide fast
- Use when: CHIP Collect/Send integration or webhook handling.
- Skip when: Multi-gateway abstraction — see cashier; recurring — see cashier-chip.
- Owner/security: Owner-scoped base models.

## Key surfaces
- Models: `BankAccount`, `Features/Collect/Models/ChipCustomerLink`, `ChipIntegerModel`, `ChipModel`, `Client`, `CompanyStatement`, `Payment`, `Purchase`, `SendInstruction`, `SendLimit`
- Actions/Services: `Actions/DispatchChipWebhookAction`, `Actions/Purchases/CancelPurchase`, `Actions/Purchases/CapturePurchase`, `Actions/Purchases/ChargePurchase`, `Actions/Purchases/CreatePurchase`, `Actions/Purchases/RefundPurchase`, `Actions/Purchases/SyncPurchaseRefundState`
- Config `chip.php`: `environment`, `collect`, `base_url`, `api_key`, `brand_id`, `public_key`, `send`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-multitenancy.md`, `06-payment-gateway.md`, `07-chip-collect.md`, `08-chip-send.md`, `09-webhooks.md`, `10-api-reference.md`

## Collect transport contract
- Resource identifiers accept only nonempty ASCII letters, digits, underscores and hyphens before endpoint construction; slashes, dots, encoded slashes and whitespace fail before transport. This intentionally allows non-UUID identifiers while preserving endpoint isolation. Collect API actions share one immutable transport dependency and retain their existing request and response contracts.
- Money and precision mirror the CHIP server: decimal places are string-counted from the given form (fraction digits minus exponent, floored at 0; zero keeps its decimal places) so precision-collapsed values cannot pass a float cast; tax percent is a 0–100 string with at most 5 total digits and 2 decimal places; Send major-unit decimals convert to integer minor units with half-up rounding, and Send budget increases are expressed in major units (100 means RM100). Purchase adjustments are minor-unit cents and may be negative; the invoice date is display-only (CHIP stamps the current date when omitted). Direct Post builds `?preferred=...` URLs (`razer_bank_code` per wallet, none for ShopeePay; FPX B2B uses `fpx_b2b1`), and client-detail fields CHIP can request are removed from the request list when already present.
- Integer-primary-key models mirror the CHIP Send API's integer IDs (BankAccountData, SendInstruction, SendLimit).

## Webhook retry contract
- Retry backoff is an immutable per-manager schedule. An explicitly derived manager uses the same dispatch and retry dependencies with a validated consecutive, non-negative delay schedule; it never changes another manager. The retry command applies its limit across owners and dry-run never claims a delivery.
- CHIP ignores the `Idempotency-Key` header on purchase creation (sandbox-proven: an identical body+key replay created a second purchase), so the local idempotency ledger is the only dedupe and automatic retries stay restricted to methods that neither create nor change a remote resource. A ledger reservation is released only after an operator verifies CHIP created no purchase for it.
- Webhook verification trusts only the exact signed bytes, decoded once — never the mutable input bag for brand-key or owner selection. Success callbacks verify against the company-wide public key (`GET /public_key/`); registered webhooks against their own `Webhook.public_key`; Send webhooks against the dedicated public key with SHA-512 over the resource payload (no invented status-to-event mapping, no Collect envelope). A recognised event type is the authoritative status signal over payload status fields; `refunded` covers full and partial refunds with local amount fields preserving the distinction. Send payloads carry no brand attribution, so owner-enabled hosts configure one owning tuple via `chip.owner.send_webhook_owner`. The safe payment-method lookup amount is 1000 minor units unless currency or method rules require another.
