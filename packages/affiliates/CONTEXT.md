---
title: Affiliates Context
package: affiliates
status: current
surface: domain
family: growth-and-incentives
keywords:
  - affiliate
  - commission
  - payout
  - attribution
  - referral
  - fraud
  - tracking-link
---

# Affiliates Context

## Snapshot
- Composer: `aiarmada/affiliates`
- Role: Affiliate attribution, programs/tiers, commissions, payouts, fraud signals, and analytics.
- Triggers: affiliate, commission, payout, attribution, referral, fraud, tracking-link
- Search first: `src/Models, src/Actions, src/Services, config, docs`
- Related: `filament-affiliates`, `affiliate-network`, `vouchers`, `cart`
- Paired: `filament-affiliates` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-affiliates/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- Canonical tables: each model declares a literal `protected $table` (`affiliates`, `affiliate_*`), feature manifests own exactly those 32 logical tables, and base migrations create the same names. There is no `affiliates.database` config; physical prefixes come from the database connection. The `LOWER(code)` unique index on `affiliates` uses the native connection prefix.
- Global affiliates and global configuration are readable only when `affiliates.owner.include_global` is enabled or the caller enters explicit global context; conversion accounting and upline allocation re-enter the canonical owner (including explicit global) before writing.
- Payout reconciliation and reversal honor active processing leases; provider I/O never runs inside the payout transaction.
- PostgreSQL enforces affiliate-code uniqueness using a functional `LOWER(code)` index.
- Commission and balance money stays in integer minor units in the conversion's own currency. A payout reserves exactly one per-currency balance; mixed-currency legs are corrupt data and fail loud before completion.
- Reversal and void keep one compensating leg per conversion. The negated commission is an audit record only, creation accounting ignores `Reversed` rows, and paid conversions recover through clawback rather than rewriting the original.
- Conversion and award identities are caller-owned business keys hashed with SHA-256 for the unique idempotency key. Exact replays return the frozen stored row with no new accounting, fraud writes, or events; reusing a key with different terms fails without disclosing stored foreign data.
- Fixed awards post only the validated positive minor-unit amount after an affirmative host award-policy decision inside the posting transaction. The null policy denies with zero money effects. Awards never use commercial commission clamping or derive value from a percentage of zero.
- Fraud rules run against the real inserted conversion inside its posting transaction; replays rerun neither fraud nor accounting. Stored IP values are deterministic hashes so equality-based fraud checks work without persisting raw addresses.
- Revenue thresholds funnel through `RevenueVolume`: convert legs to the reference currency when a rate exists, otherwise count only reference-currency legs. Never silently sum money across currencies or invent missing conversion rates.
- Base-currency reporting uses the stored rate when present, otherwise the rate effective at occurrence time. Converted reporting values never drive money movement.
- Payout completion requires payable affiliate state and linked conversions still in `Approved`, except through the payout's audited creation-time override for a disabled affiliate. A conversion cannot leave `Approved` while an open payout reserves it.
- Tax worksheets render only through a configured local PDF driver, mask the recipient TIN to its last four digits, validate the generated PDF signature, and store the private `tax-documents/{year}/1099-NEC-{year}-{affiliate}-{uuid}.pdf` path behind the worksheet writer contract.
- If admin UI changes too, audit `filament-affiliates`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Decide fast
- Use when: Referrals, commissions, payouts, or affiliate fraud review.
- Skip when: Multi-merchant marketplace offers — see affiliate-network.
- Owner/security: Owner-scoped broadly; validate affiliate/cart IDs in scope.

## Key surfaces
- Models: `Affiliate`, `AffiliateAttribution`, `AffiliateBalance`, `AffiliateCommissionPromotion`, `AffiliateCommissionRule`, `AffiliateCommissionTemplate`, `AffiliateConversion`, `AffiliateDailyStat`, `AffiliateFraudSignal`, `AffiliateLink`
- Actions/Services: `Features/Identity/Api/AffiliateLifecycle`, `Features/Identity/Api/PortalActorAffiliateReader`, `Features/Attribution/Api/CartAttribution`, `Features/Attribution/EntryPoints/Middleware/CaptureAffiliateReferralFromPath`, `Features/Identity/Api/AffiliateAdministration`, `Features/Attribution/Api/TrackingLinkAdministration`, `Features/Conversions/Api/CartConversionRecording`, `Features/Conversions/Api/ConversionAdministration`
- Seams: `Contracts/MerchantLedger`, `Contracts/MerchantIdentity`, `Features/Programs/Api/MerchantCatalog` (network-facing; merchant vocabulary only). Identity's `AffiliateReferenceReader::ownerReference()` provides scoped, connection-checked immutable owner coordinates for internal consumers.
- Config `affiliates.php`: `currency`, `features`, `owner`, `cart`, `cookies`, `public_pages`, `commissions`, `payouts`, `tracking`, `events`, `webhooks`, `links`, `api`, `merchant`, `tax`, `bonuses`, `fraud`, `upline`, `registration`, `catalog`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-models.md`, `06-services.md`, `07-programs.md`, `08-payouts.md`, `09-fraud-detection.md`, `10-multi-tenancy.md`, `11-commands.md`, `12-events.md`, `13-api.md`
