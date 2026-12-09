---
title: Filament Vouchers Context
package: filament-vouchers
status: current
surface: filament
family: growth-and-incentives
keywords:
  - filament
  - vouchers-ui
  - wallets
  - stacking
---

# Filament Vouchers Context

## Snapshot
- Composer: `aiarmada/filament-vouchers`
- Role: Filament admin for vouchers/usage/wallets + stacking/targeting pages.
- Triggers: filament, vouchers-ui, wallets, stacking
- Search first: `src/Resources, src/Pages, src/Widgets, config, docs`
- Related: `vouchers`, `filament-cart`
- Paired: `vouchers` (core domain owner)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../vouchers/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Adapter only: no domain models/actions/calculations. Keep all business rules in `vouchers`.
- Filament tenancy is not a security boundary; revalidate every submitted ID server-side (owner scope).
- If behavior or calculations change, move them to `vouchers` and keep this package UI-only.
- Update `docs/*.md` in the same pass when public behavior or config changes.

- Voucher UI factories compose native Filament `Action` instances using the existing names and form, confirmation and authorization contracts. Domain APIs are typed callback dependencies resolved by Filament when invoked; do not resolve owner-specific services during rendering.
- Money form state stores integer cents and basis points (`1050` displays as `10.50`); the voucher amount field caps percentages at 100 while other types stay unbounded.
- Widget Livewire inputs are tamperable: the redemption trend accepts only its offered ranges and otherwise falls back to 30 days, and voucher suggestions pass the record key (never the code), resolving the code server-side in the current owner scope. Savings estimates delegate to the domain discount calculator so they cannot drift from checkout math.
- Condition-target display and edit hydration fall back to the default preset when a legacy or hand-edited definition is rejected by the current DSL parser, instead of breaking the page.

## Decide fast
- Use when: Voucher admin UI.
- Skip when: Redemption math — see vouchers.
- Owner/security: Filament adapter.

## Key surfaces
- Resources: `VoucherResource`, `VoucherUsageResource`, `VoucherWalletResource` (all declared `final` — not subclassable)
- Relation managers: `VoucherResource/RelationManagers/{VoucherUsagesRelationManager,WalletEntriesRelationManager}`
- Pages: `Pages/StackingConfigurationPage`, `Pages/TargetingConfigurationPage`
- Widgets (panel-registered): `VoucherStatsWidget`, `RedemptionTrendChart`; cart-integration: `AppliedVouchersWidget`, `QuickApplyVoucherWidget`, `VoucherCartStatsWidget`, `VoucherSuggestionsWidget`, `VoucherUsageTimelineWidget`, `VoucherWalletStatsWidget`
- Actions/Support/Exports/Integrations: `Actions/{ActivateVoucherAction,AddToMyWalletAction,ApplyVoucherToCartAction,BulkGenerateVouchersAction,ManualRedeemVoucherAction,PauseVoucherAction}`, `Support/{ConditionTargetDisplay,ConditionTargetFormData,ConditionTargetPreset,MoneyHelper,OwnerTypeRegistry,VoucherStatsAggregator}`, `Exports/VoucherUsageExporter`, `Extensions/CartVoucherActions`, `Integrations/FilamentCartBridge`
- Config `filament-vouchers.php` keys: `navigation.group`, `resources.navigation_sort.{vouchers,voucher_usage,voucher_wallets}`, `pages.navigation_sort.{stacking_configuration,targeting_configuration}`, `polling_interval`, `order_resource`, `owners`, `default_currency`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-widgets.md`, `06-cart-integration.md`
