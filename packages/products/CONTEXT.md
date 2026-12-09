---
title: Products Context
package: products
status: current
surface: domain
family: catalog-and-identity
keywords:
  - product
  - variant
  - category
  - collection
  - attribute
---

# Products Context

## Snapshot
- Composer: `aiarmada/products`
- Role: Catalog/PIM source of truth: products, variants, taxonomy, attributes.
- Triggers: product, variant, category, collection, attribute
- Search first: `src/Models, src/Actions, config, docs`
- Related: `filament-products`, `pricing`, `inventory`
- Paired: `filament-products` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-products/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-products`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Variant and composite contracts
- Default matrix SKU generation derives a deterministic identity suffix from the canonical combination key, preventing ambiguous option-code boundaries from collapsing combinations. The complete SKU must fit varchar(255); preserve the identity suffix while shortening the readable prefix and reserving 33 characters for collision disambiguation.
- Only the default pattern disambiguates a collision with another variant of the same product. Custom patterns are used verbatim and fail on collisions or oversized output. Sibling-product collisions fail the owner-level uniqueness guard rather than silently inventing a SKU.
- Concurrent generation uses a nested savepoint so a failed PostgreSQL statement does not abort the enclosing transaction. Combination-key repair reconciles stored keys with actual option membership; if the true key belongs to a sibling, the repaired row becomes keyless. Identical membership yields the same suffix across regeneration and concurrency.
- Composite shipping is the union of physical leaf components, never a parent allocation. Half-up basket discount arithmetic must avoid overflowing 64-bit integers by multiplying an entire basket by 10000.
- Variant display images and effective price fall back to the parent product when variant-specific values are absent. Option summaries and full names remain human-readable. Category counts including descendants count distinct products; category paths represent ancestors and slugs in tree order.
- Aggregate children (options, option values, attribute values, variants) may only be created when their owner tuple matches the aggregate parent's, including the global-only (`null`/`null`) tuple; otherwise the parent cascade can never see the child again.
- Composite creation writes the parent and its initial components in one transaction, and component replacement is transactional: empty component lists are allowed while the parent is not active, but an active package must remain non-empty and publishable after every replacement.
- Automatic-collection conditions may address only direct product columns; cost, metadata and owner columns are deliberately excluded so rule authors cannot probe them.

## Decide fast
- Use when: Catalog modeling or variant generation.
- Skip when: Pricing — see pricing; stock — see inventory.
- Owner/security: Owner-scoped (all 10).

## Key surfaces
- Models: `Attribute`, `AttributeGroup`, `AttributeSet`, `AttributeValue`, `Category`, `Collection`, `Option`, `OptionValue`, `Product`, `ProductComponent`, `Variant`
- Actions/Services: `Actions/ApplyAttributeChanges`, `Actions/CreateCompositeProduct`, `Actions/CreateProduct`, `Actions/GenerateVariants`, `Actions/PublishCompositeProduct`, `Actions/ReplaceProductComponents`, `Actions/UpdateProduct`, `Actions/UpdateProductStatus`, `Services/CompositePackageService`, `Services/CompositePackageValidator`
- Config `products.php`: `database` (→ `table_prefix`, `tables.*` including `product_components`), `defaults` (→ `currency`), `features` (→ `owner.*`, `variants.sku_pattern`, `variants.max_generated`, `variants.queue_threshold`), `media` (→ `collections.*`, `conversions.*`), `seo` (→ `slug_max_length`)

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-models-reference.md`
