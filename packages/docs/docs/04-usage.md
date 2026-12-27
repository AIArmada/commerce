---
title: Usage
---

# Usage

## Creating Documents

Use the `DocumentRecords` to create documents:

```php
use AIArmada\Docs\Runtime\DocumentRecords;
use AIArmada\Docs\Data\DocData;
use AIArmada\CommerceSupport\Support\OwnerContext;

$docService = app(DocumentRecords::class);

$document = $docService->create(DocData::from([
    'doc_type' => 'invoice',
    'items' => [
        [
            'name' => 'Web Development Service',
            'description' => 'Custom website development',
            'quantity' => 1,
            'unit_price_minor' => 250_000,
        ],
    ],
    'customer_data' => [
        'name' => 'John Doe',
        'email' => 'john@example.com',
        'address' => '123 Main St',
        'city' => 'Kuala Lumpur',
        'postcode' => '50000',
        'country' => 'Malaysia',
    ],
    'notes' => 'Thank you for your business!',
    'generate_pdf' => true,
]));
```

## Document Types

`DocType` ships six document types:

- `invoice` — full invoice with line items, tax, and discounts
- `quotation` — pre-sales quote
- `receipt` — payment receipt
- `credit_note` — credit note against a prior invoice
- `delivery_note` — delivery/shipping note
- `proforma_invoice` — proforma invoice

Anything not in the enum throws — a document is never silently coerced into a different type.
Configure numbering per type in `config/docs.php`:

```php
'types' => [
    'invoice' => [
        'numbering' => [
            'strategy' => DefaultNumberStrategy::class,
            'prefix' => 'INV',
        ],
    ],
    'receipt' => [
        'numbering' => [
            'strategy' => DefaultNumberStrategy::class,
            'prefix' => 'RCP',
        ],
    ],
],
```

Default template selection no longer lives in config. `DocumentRecords` resolves the default template from `DocTemplate` records for the current `doc_type`, or you can pass `doc_template_id` / `template_slug` when you want a specific layout.

## Selecting a Template Explicitly

```php
$document = $docService->create(DocData::from([
    'doc_type' => 'invoice',
    'template_slug' => 'modern-invoice',
    'items' => [
        ['name' => 'Web Development Service', 'quantity' => 1, 'unit_price_minor' => 250_000],
    ],
    'customer_data' => [
        'name' => 'John Doe',
    ],
]));
```

If the selected template contains a `rich_body` block, you can also pass Tiptap JSON in `body`. `DocumentRendering::validateDocPayload()` rejects bodies when the template has no rich-body block, and rejects templates with a `line_items` block when you submit an empty `items` array.

## Automatic Calculations

The package automatically calculates totals:

```php
$document = $docService->create(DocData::from([
    'doc_type' => 'invoice',
    'currency' => 'MYR',
    'items' => [
        ['name' => 'Item 1', 'quantity' => 2, 'unit_price_minor' => 10_000], // 2 x 100.00 = 200.00
        ['name' => 'Item 2', 'quantity' => 1, 'unit_price_minor' => 15_000], // 150.00
    ],
    'tax_rate_basis_points' => 600,           // 6% tax
    'discount_amount_minor' => 2_500,         // 25.00 discount
]));

// Derived in MYR minor units (minor_units are sen for MYR):
// subtotal_minor:           35_000   (350.00)
// tax_amount_minor:           2_100   ( 21.00)
// discount_amount_minor:      2_500   ( 25.00)
// total_minor:               34_600   (346.00)
```

Amounts are always integer minor units plus an explicit ISO currency code (`currency` here, or
`docs.defaults.currency` = `MYR`). `tax_rate_basis_points` is integer basis points, not a
decimal fraction.

When items are present, any explicitly supplied `subtotal_minor`, `tax_amount_minor`, or `total_minor` must match the items-derived values; mismatches throw `InvalidArgumentException` instead of persisting contradictory totals. Document types must be members of the `DocType` enum, and unknown status strings throw instead of silently becoming drafts.

## Linking to Models

Link documents to orders, tickets, or any model:

```php
use App\Models\Order;

$order = Order::find($orderId);

$document = $docService->create(DocData::from([
    'doc_type' => 'invoice',
    'docable_type' => Order::class,
    'docable_id' => $order->id,
    'items' => [...],
    'customer_data' => [...],
]));

// Access linked model
$order = $document->docable;
```

## Querying Documents

```php
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Paid;

// Get paid invoices
$paidInvoices = Doc::where('doc_type', 'invoice')
    ->where('status', Paid::class)
    ->get();

// Get docs with a generated PDF
$docsWithPdf = Doc::whereNotNull('pdf_path')->get();

// Eager load relationships
$docs = Doc::with(['template', 'statusHistories', 'docable'])
    ->get();
```

When owner mode is enabled, the package models use `HasOwner` and follow the configured owner-scoping rules from `commerce-support`.

Use `OwnerContext::withOwner($owner, ...)` around background or explicit tenant work. Do not assign `owner_type` or `owner_id` yourself; new rows inherit the current owner and inbound document/template IDs are checked against the same owner scope.

## Updating Documents

`DocumentRecords::update()` persists an explicit allowlist only: template selection, docable link, dates, body, notes, terms, customer/company data, items, metadata, currency, discount, and pdf options. `doc_number`, `doc_type`, `pdf_path`, lifecycle timestamps, and derived totals are immutable here and silently ignored when passed.

```php
$document = app(DocumentRecords::class)->update($document, [
    'notes' => 'Updated payment terms',
    'items' => [
        ['name' => 'Item 1', 'quantity' => 2, 'unit_price_minor' => 10_000],
    ],
    'status' => \AIArmada\Docs\States\Sent::class,
]);
```

Documents retain the header tax rate resolved at creation. Replacing items uses that rate even if the configured default changes. An explicit `tax_amount_minor` on any line, including zero, makes the sum of line taxes authoritative for that update.

**Schema change** — Existing installations must add the integer column `tax_rate_basis_points` with a default of zero to the documents table before deploying. Verify rates on existing taxable documents before editing their items. Historical rates cannot be recovered reliably from rounded tax amounts.

Totals are always re-derived from items (or from the stored subtotal/tax when only the discount changes). A `status` key goes through the state machine: unchanged values are a no-op, unreachable transitions throw, and every update records a new version snapshot.

Restore an earlier snapshot through the same path; immutable snapshot keys are ignored and the restore itself is versioned:

```php
$version->restore(); // or $version->restore('Rollback to signed copy');
```

## Recording Payments

Use `DocumentPaymentRecorder::record()` for document payments. Recorded payments are always stored with status `paid` and a server-set `paid_at`; the method must exist in `docs.payment_methods`.

```php
use AIArmada\Docs\Contracts\DocumentPaymentRecorder;

$paymentId = app(DocumentPaymentRecorder::class)->record((string) $document->getKey(), [
    'amount_minor' => 10_000,
    'currency' => 'MYR',
    'payment_method' => 'bank_transfer',
    'reference' => 'PAY-123',
]);
```

Payment recording is transactional, locks the document inside its owner scope, rejects non-positive amounts and overpayments, and transitions the document to `partially_paid` or `paid` through the canonical document state machine. Outstanding balances count `paid` payments only, so refunded, failed, or voided rows never reduce what is owed.

## Rendering and Share Links

HTML/PDF rendering uses `DocumentRendering`; share-link issuance and revocation use `DocumentSharing`.

```php
use AIArmada\Docs\Contracts\DocumentSharing;
use AIArmada\Docs\Data\ShareLinkData;
use AIArmada\Docs\Enums\RenderAudience;
use AIArmada\Docs\Data\ShareLinkAction;
use AIArmada\Docs\Runtime\DocumentRendering;

$renderer = app(DocumentRendering::class);

$html = $renderer->renderHtml($document, RenderAudience::CustomerView);
$pdf = $renderer->renderPdf($document);

$shareLink = app(DocumentSharing::class)->issue((string) $document->getKey(), new ShareLinkData(
    allowedActions: [ShareLinkAction::View, ShareLinkAction::Pdf],
));

$plainToken = $shareLink->plainToken();
```

Share links resolve the document back inside its owner or explicit-global context, then serve either the HTML customer view or inline PDF with hardened response headers.

Email open and click tracking are approximate engagement signals: they are GET endpoints and may be triggered by mail clients, prefetchers, or crawlers. Tracking destinations are encrypted in the token and redirects accept only relative paths or `http`/`https` URLs. Tracking tokens expire after `docs.email.tracking.ttl_days` days. Public tracking and share-view routes are throttled to 60 requests per minute, while the share PDF route has an independent 10 requests per minute limit and serves the current content-addressed artifact instead of re-rendering inline. Mailed PDFs reuse the stored file when it is fresh instead of re-rendering on every send.

Document deletion uses the canonical Docs database connection for the document and its dependents. A separately selected connection or mismatched dependent connection is rejected before cleanup; a veto rolls back dependent changes.

## Numbering and manual reminders

The first preview uses the same configured prefix, format and padding as the first issued number. Previewing leaves the sequence uncreated.

**Breaking change** — With owner scoping enabled, construct a single-document `SendDocReminderJob` in the document owner's context or pass both `ownerType` and `ownerId`. For global documents construct the job inside `OwnerContext::withOwner(null, ...)`. A missing context now fails at dispatch. Batch reminders retain their existing fan-out behavior.
