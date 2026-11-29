@if (\Composer\InstalledVersions::getRootPackage()['name'] !== 'aiarmada/commerce')
## Filament Docs

@verbatim
- Use the Docs service and named actions for payment recording and document updates.
- Use the canonical `Data\DocData` and `Data\ShareLinkData` DTOs.
- Dispatch bulk PDF generation through `EntryPoints\Jobs\GenerateDocPdfsJob` and revalidate owner scope before rendering.
- The document view/download middleware performs the route-local owner lookup and enforces a registered record policy when present; the coarse `document.view` ability is only the fallback.
- Filter pending approvals through the related `doc.doc_type`, not a `doc_type` column on the approval row.

```php
use AIArmada\Docs\Data\DocData;

$data = DocData::from(['doc_type' => 'invoice']);
```
@endverbatim
@endif
