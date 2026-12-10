---
title: Rewards Context
package: rewards
status: current
surface: domain
family: growth-and-incentives
keywords:
  - reward
  - rewards
  - points
  - badge
  - cash
  - benefit
  - award
  - payout
  - payee
  - program
---

# Rewards Context

## Snapshot
- Composer: `aiarmada/rewards`
- Role: Configurable reward programs (recognition, points, badges, cash, benefits) with audited entitlements, immutable ledgers, and host-bound payout/coupon rails.
- Triggers: reward, points, badge, cash, benefit, award, payout, payee, program
- Search first: `src/Actions`, `src/Models`, `src/Support`, `src/Contracts`, `config`, `docs`
- Related: `filament-rewards`, `commerce-support`

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `docs/02-installation.md` when setup or publishing changes are involved
6. `../filament-rewards/CONTEXT.md` when admin UI changes are involved

## Guardrails
- Owns programs, versions, enrollments, awards, points/badges/milestones/caps/appeals/adjustments ledgers, funding, payees, payout requests, benefit catalog/grants, and recoveries.
- Host rails stay contracts, never implementations: `RewardSourceFactReader`, `RewardPayoutExecutor`, `RewardPayoutMethodCatalog`, `RewardBenefitCouponFulfillment`, `RewardRecipientResolver`, `RewardCorrectionKeySource`, `RewardGratitudePlanner`.
- The program is the tenant boundary (`HasOwner` on `RewardProgram`); ledger rows resolve tenancy through the program. Funding sources and payees carry their own `HasOwner` scope because they are tenant-owned inputs, not program ledgers.
- `reward_budget_buckets`, `reward_point_buckets`, and `reward_benefit_stock_buckets` are serialization rows owned by the ledger that writes them; never write their counters from actions.
- Canonical tables: each model declares a literal `protected $table` (`reward_*`), feature manifests own exactly those 33 logical tables, and base migrations create the same names. There is no `rewards.database.tables` config; physical prefixes come from the database connection.
- Money and points are integer minor units in one explicit currency per ledger. Budget availability follows `funded == available + reserved + net_spent`, where `reserved = reserve - release` and `net_spent = spend - recover`; recover movements require confirmed recovery evidence, and uncertain provider operations remain reserved.
- Program-paid payout fees are grossed up against the bound catalog schedule so `gross - fee == promised net` exactly; if no exact gross exists, refuse the request. Recipient-paid fees deduct from the award and a non-positive net is refused. Funding allocations are bounded by confirmed source totals and never sum or convert currencies.
- Point balances reconcile from immutable movements, not cached lot counters. Allocate available lots oldest-expiring-first under sorted lot locks; pending or reserved points are not spendable and expired lots cannot fund redemption. PostgreSQL-safe retries sit outside the failed transaction and collapse only when all bound idempotency terms match.
- Decision time selects the applicable policy version; occurrence time supplies evidence. Pre-claim credit requires an existing attribution and the published lookback. Material policy changes require prospective reacceptance without rewriting accrued obligations.
- Global lock order is source coordinator -> program -> claims -> enrollment/acceptances/periods -> milestone cycle/contributions -> award/entries -> appeals/decisions -> caps -> point lots -> point movements -> badges/adjustments. Benefit paths converge through grant -> item -> stock -> lots -> movements -> submission. Take multi-row locks in sorted key order.
- Provider payout and coupon calls run outside database transactions behind durable claims or leases. Lease expiry permits asking the provider; it never proves a send was absent. Cash fulfillment stamps only provider-confirmed receipt, and manual confirmation requires independent staff evidence.
- Null source, reservation, readiness, and fulfillment defaults fail closed: they never synthesize source proof, external cancellation, funding, payee readiness, or coupon issuance.
- Benefit stock derives as `capacity + restock - reserved - consume`, with `reserved = reserve - release - consume`. Coupon issuance is replay-safe from the grant key; coupon consumption requires canonical usage belonging to both the issued code and recipient.
- JSONB object key order is normalized by PostgreSQL and is non-semantic; list order and scalar types remain semantic during strict comparisons.
- Update `docs/*.md` in the same pass when public behavior or config changes.
- Filament UI belongs in `filament-rewards`, never here.
