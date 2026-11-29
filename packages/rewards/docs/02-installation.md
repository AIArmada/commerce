---
title: Rewards installation
---

# Rewards installation

The package is part of the commerce monorepo and installs with it.

```bash
composer require aiarmada/rewards
```

The service provider registers automatically. Publish the config when you need to change defaults:

```bash
php artisan vendor:publish --tag=rewards-config
```

Run the migrations:

```bash
php artisan migrate
```

## Requirements

- PHP 8.5+
- `aiarmada/commerce-support`
- A bound `OwnerResolverInterface` when `rewards.owner.enabled` is true (see [configuration](03-configuration.md)).

## Schema rollout for earlier installations

The owning reward migrations predate this conversion and are edited in
place. They add owner columns/keys to funding sources and payees, the payout
attempt sequence, cancellation/reconciliation phases, budget/stock/point
bucket rows, and the benefit/coupon fulfillment terms. This package ships no
data backfill.

An installation that already ran an earlier migration set must verify these
columns, indexes, and uniqueness rules exist before enabling owner-scoped
funding, payee, payout, or coupon traffic. If they are absent, plan an
operator-controlled schema rollout against the package migrations and
reconcile existing data under the host's ownership model before deployment.
Do not run these migrations against a database whose pre-existing rows have
no defined owner.

Next: [configuration](03-configuration.md).

## Upgrading from the pre-Dune rewards package

Two queued job classes moved into the Dune feature modules:

| Old class | New class |
| --- | --- |
| `AIArmada\Rewards\Jobs\EvaluateRewardEntitlementJob` | `AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\EvaluateRewardEntitlementJob` |
| `AIArmada\Rewards\Jobs\RecheckRewardAwardsJob` | `AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\RecheckRewardAwardsJob` |

There are no class aliases. A payload serialized with an old class name
cannot be unserialized after the switch. Drain the affected work under the
old code before deploying:

1. Stop dispatching new reward entitlement and source-recheck jobs, but keep
   the existing old-code queue workers running. Do not stop, drain, or
   restart those workers onto the new code yet.
2. Let every delayed (scheduled) and reserved (in-flight) payload run to
   completion under the old code while those workers stay active. Do not
   delete delayed rows.
3. Inspect retrying payloads in `failed_jobs`. Retry them under the old code
   until each either succeeds or has a terminal failure you have recorded.
4. For terminal failures, export the payload and its
   `businessKey`/`uniqueId` before deploying. After the switch, re-dispatch
   the equivalent new-class job for that business key. Both actions are
   replay-safe, so a re-dispatch does not duplicate awards or rechecks.
5. Only after the old workers have consumed the entire backlog in steps 2–4,
   stop them, deploy the new code, start the new workers, and re-dispatch the
   exported terminal failures.

Do not purge `failed_jobs` indiscriminately, do not stop the old workers
before the backlog is empty, and do not deploy while old-class payloads
remain delayed, reserved, or retrying.
