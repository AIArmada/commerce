---
title: Program Catalog
---

# Program Catalog (network sync source)

Read-only snapshot consumed by `affiliate-network` over shared DB or HTTP.
See `Features/Programs/Api/MerchantCatalog::snapshotById()` for the implementation.

## Enable

```php
'catalog' => [
    'enabled' => env('AFFILIATES_CATALOG_ENABLED', true),
    'max_subjects' => env('AFFILIATES_CATALOG_MAX_SUBJECTS', 500),
],
```

## Endpoints

- `GET /api/affiliates/programs` — active + public programs only. Supports `limit`
  (1–500) and opaque `cursor`, returning the paged envelope below.
- `GET /api/affiliates/programs/{id}/catalog` — `v2` DTO: base rate,
  per-subject `effective` rate (deterministic product/category/program rules
  folded in), plus `variable_extras` (volume tiers, promotions) listed
  separately and never folded into the flat rate, and program creatives.
  Supports `limit` and `cursor`; the response carries `next_cursor`, `has_more`,
  `complete`, `subjects_total`, `subjects_complete`, and `revision`.

> **warning**
> The catalog routes live inside the existing API auth group (bearer token
> + `NeedsOwner` when `affiliates.owner.enabled`). Remote pulls therefore
> assume the merchant site runs with owner scoping **disabled** (the normal
> single-merchant case). If the merchant has owner mode on, the network
> caller must also present a resolvable owner context, otherwise it gets
> `400 Owner context required` — same as the existing affiliate endpoints.

## Imported-offer policy

- Imported offers land as `draft`: the operator reviews the mirrored rate,
  then publishes. Re-syncs update rates/landing/checksum/metadata but never
  touch `status`, `visibility`, or `slug`.
- `currency` resolves per subject → per program (`currency` column) →
  `affiliates.currency.default`.

## Contribute promotables

Register a `PromotableProviderInterface` with `PromotableRegistry`. There is no
container tag for this — the registry is the only registration path. Without a
provider, subjects fall back to active product/category rule `in` lists with
`/` placeholder URLs.

```php
use AIArmada\Affiliates\Contracts\PromotableProviderInterface;
use AIArmada\Affiliates\Support\Catalog\PromotableRegistry;

class ProductPromotables implements PromotableProviderInterface
{
    public function type(): string { return 'product'; }

    public function manifest(?string $programId = null): array
    {
        return ['revision' => hash('sha256', 'product-catalog-v1'), 'total' => 1];
    }

    public function page(?string $programId = null, ?string $afterSubjectKey = null, int $limit = 100): array
    {
        if ($afterSubjectKey !== null) {
            return [];
        }

        return [[
            'subject_key' => 'SKU-1', 'title' => 'Widget', 'url' => 'https://site/x/sku-1',
            'amount_minor' => 9900, 'context' => ['product_id' => 'SKU-1', 'category' => 'tools'],
        ]];
    }
}

app(PromotableRegistry::class)->register(new ProductPromotables);
```

Provider types are unique. `manifest()` attests the full-set `revision` and
`total`; return null values only when the source cannot attest them. `page()`
is a bounded keyset ordered by `subject_key` strictly after `$afterSubjectKey`
and returns at most `$limit` rows; malformed, unordered, duplicate-type or
over-limit pages fail closed. When any provider cannot attest its manifest, the
producer serves one bounded safe-partial page with `complete=false`,
`has_more=false`, and no continuation cursor. Without a provider, fallback
subjects derive from at most 500 active product/category rules and 5,000
subjects; exceeding either bound also marks the catalog as safe-partial rather
than silently truncating. `CallbackPromotableProvider` accepts manifest and
page callbacks for either contract.

> **warning**
> Snapshot uses `getApplicableRules()` + base math only. It never calls
> `CommissionRuleCalculation::calculate()`, which would increment promotion usage.

## Creative snapshot contract

Catalog version `v2` requires a `creatives` list, including `[]` when the
program has no creatives. Each entry contains `id`, `type`, `name`,
`description`, `asset_url`, `destination_url`, `width`, `height`,
`tracking_code`, and `metadata`. Optional values are explicitly null.
Assets use absolute public Media Library URLs; text links may have no file.
Programless creatives are excluded. Media is eager-loaded, and snapshots
never contain affiliate-personalized embed HTML.

Both local and HTTP catalog reads require an active, public program and
respect its owner boundary. The network mirrors each program creative
onto every imported subject offer. Merchant asset bytes remain on the
merchant's public disk; replacement/deletion takes effect on the next sync.

> **warning**
> Breaking contract: network readers require `v2` and the creative list.
> Upgrade producer and consumer together. There is no `v1` fallback,
> compatibility layer, or data backfill. Schema changes live in the original
> package migrations.

## Paged catalog reads

`MerchantCatalog::availableProgramsPage(?string $cursor, int $limit)` returns keyset-paged
programs ordered by program id (limit clamped to 1..500) with `next_cursor`, `has_more`,
`complete` (true only on the final page), `total`, and a `revision` digest covering the
listed program terms. `MerchantCatalog::subjectsPage($programId, ?string $cursor, int $limit)`
pages program subjects ordered by (`subject_type`, `subject_key`) with the same envelope.
Both reads are owner-scoped through the program owner boundary.

Snapshot and subject-page envelopes share one canonical `revision` covering the program
terms, subject identity/content (including provider revisions), active rule definitions
and resolved effective quotes, volume tiers, active promotions, creatives/media assets,
and program policy version terms. `total` is the authoritative subject count when the
source is attested. `complete` is true only on the final page of an exhaustively attested
source. An unattestable or bounded-partial source returns `complete=false`, `has_more=false`,
`next_cursor=null`, with `total`/`revision` describing only the bounded safe-partial sample;
consumers must treat that response as incomplete and never archive missing offers from it.
Snapshots carry `revision`, `subjects_total`, `subjects_complete`, `next_cursor`, `has_more`,
and `complete`; when `subjects_complete` is false, page subjects with `subjectsPage` instead
of treating the snapshot list as exhaustive. Mirrors must page until `complete` is true and
verify `total`/`revision` stability across pages instead of slicing a capped list locally.
