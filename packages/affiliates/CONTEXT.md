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
- Config `affiliates.php`: `database`, `currency`, `features`, `owner`, `cart`, `cookies`, `public_pages`, `commissions`, `payouts`, `tracking`, `events`, `webhooks`, `links`, `api`, `merchant`, `tax`, `bonuses`, `fraud`, `upline`, `registration`, `catalog`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-models.md`, `06-services.md`, `07-programs.md`, `08-payouts.md`, `09-fraud-detection.md`, `10-multi-tenancy.md`, `11-commands.md`, `12-events.md`, `13-api.md`
