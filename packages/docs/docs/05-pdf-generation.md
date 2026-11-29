---
title: PDF Generation
---

# PDF Generation

Use this page when you need rendering, storage, or download behavior rather than general document creation.

## Generating PDFs

```php
$docService = app(DocumentRecords::class);

// Generate and save to disk
$pdfPath = $docService->generatePdf($document, save: true);
// Returns the disk-relative content-addressed path, e.g.
// "docs/<document-uuid>/<render-fingerprint>.pdf"
// (path prefix comes from docs.storage.path or docs.types.{type}.storage.path)

// Generate without saving (returns PDF content)
$pdfContent = $docService->generatePdf($document, save: false);
```

## Stream to Browser

```php
$pdfContent = $docService->generatePdf($document, save: false);

return response($pdfContent)
    ->header('Content-Type', 'application/pdf')
    ->header('Content-Disposition', 'inline; filename="'.$document->doc_number.'.pdf"');
```

## Download PDF

```php
// Reuses the PDF only when its rendered input fingerprint matches.
$pdfPath = $docService->downloadPdf($document);
```

PDF publication renders and uploads outside the database transaction, then takes a short row lock to compare the current render fingerprint and publish the stored path. A document edit produces a new content-addressed path instead of overwriting an artifact another request may still be serving. Generate PDFs after any surrounding transaction commits; the publisher always rejects in-transaction calls, including in tests.

Authenticated share-link creation with the `pdf` action publishes the current artifact after its database transaction commits. The public PDF route never renders or uploads: it resolves the stored path, verifies the render fingerprint still matches the document, and returns `404` when the artifact is missing, stale, or was never published (for example, a link created before publication was required). The PDF route has its own tighter throttle.

## PDF Configuration

Configure in `config/docs.php`:

```php
'pdf' => [
    'format' => 'a4',              // a4, letter, legal, a3, a5
    'orientation' => 'portrait',   // portrait or landscape
    'margin' => [
        'top' => 10,               // Margin in mm
        'right' => 10,
        'bottom' => 10,
        'left' => 10,
    ],
    'full_bleed' => false,
    'print_background' => true,
],
```

## Per-Document Options

Override PDF settings when creating documents:

```php
$document = $docService->create(DocData::from([
    'doc_type' => 'invoice',
    'pdf_options' => [
        'format' => 'letter',
        'orientation' => 'landscape',
        'margin' => [
            'top' => 5,
            'right' => 5,
            'bottom' => 5,
            'left' => 5,
        ],
    ],
    // ... other data
]));
```

## Storage Configuration

Stored PDF keys use the immutable document UUID plus the render fingerprint, not the invoice number, so equal numbers across owners cannot overwrite one another and a render change never replaces an artifact still being served. Customer download filenames still use the document number.

Configure global defaults in `config/docs.php`:

```php
'storage' => [
    'disk' => 'local',     // Default disk
    'path' => 'docs',      // Default path
],
```

You can override storage per document type under `docs.types.{type}.storage`:

```php
'types' => [
    'invoice' => [
        'storage' => [
            'disk' => 's3',
            'path' => 'documents/invoices',
        ],
    ],
],
```

Access stored PDFs:

```php
use AIArmada\Docs\Runtime\DocumentRecords;
use Illuminate\Support\Facades\Storage;

$disk = app(DocumentRecords::class)->resolveStorageDiskForDocType($document->doc_type);
$path = $document->pdf_path;

// Get URL (if disk supports it)
$url = Storage::disk($disk)->url($path);

// Download
return Storage::disk($disk)->download($path);
```

> **warning**
> `config('docs.storage.disk')` is only the fallback. Reading the disk straight from config skips any `docs.types.{type}.storage.disk` override, so a per-type disk would be bypassed.
