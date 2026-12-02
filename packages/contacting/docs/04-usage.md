---
title: Contacting Usage
---

# Usage

## Canonical contact values

`ContactMethod` and `SocialProfile` rows are the canonical multi-value contact
surface. Models that use Contacting must not expose duplicate native
email/phone columns or use them as fallbacks. Read and write contact values
through the Contacting relations and actions.

Save-time normalization always refreshes `normalized_value`. An explicitly
provided `display_value`, social handle, or social URL is preserved on later
unrelated saves; changing the underlying contact value regenerates only values
that were not explicitly supplied.

Primary status is scoped to the contactable/socialable, channel (`type` or
`platform`), `purpose`, and owner. The save path locks the parent and demotes
matching siblings in a transaction. Invalid polymorphic references are rejected
before that demotion path runs. Identity comparisons are byte-exact across
supported databases: case and trailing spaces are significant in owner,
contactable/socialable, channel, and purpose identity values.

Parentless (`null` contactable/socialable) primaries never demote each other:
without a parent scope there is nothing to partition by, so each parentless
primary persists as-is. Treat parentless rows as orphans to fix, not as a
second primary scheme.

## Add Traits to Your Model

```php
use AIArmada\CommerceSupport\Persistence\DeletesAtomically;
use AIArmada\Contacting\Features\ContactMethods\Concerns\HasContactMethods;
use AIArmada\Contacting\Features\SocialProfiles\Concerns\HasSocialProfiles;

class Institution extends Model
{
    use DeletesAtomically;
    use HasContactMethods;
    use HasSocialProfiles;
}
```

Use `DeletesAtomically` on host models (or an equivalent owning transaction that rolls back cancelled deletes) to keep the parent and both contact cascades atomic. The parent and its contact records must share a database connection. A cancelled child deletion aborts the cascade rather than leaving an orphan.

## Create Email Contact

Email, phone, mobile, WhatsApp, and fax contacts default to private. Websites
and social profiles use `contacting.defaults.public_by_default`; set
`is_public` explicitly for directory or publication flows.

```php
use AIArmada\Contacting\Features\ContactMethods\Actions\CreateContactMethodAction;

app(CreateContactMethodAction::class)->execute($institution, [
    'type' => 'email',
    'purpose' => 'admin',
    'label' => 'Admin Email',
    'value' => 'admin@masjidcontoh.my',
    'is_primary' => true,
    'is_public' => true,
]);
```

## Create WhatsApp Contact

```php
app(CreateContactMethodAction::class)->execute($institution, [
    'type' => 'whatsapp',
    'purpose' => 'admin',
    'label' => 'Admin WhatsApp',
    'value' => '012-345 6789',
    'country_code' => 'MY',
    'is_primary' => true,
    'is_public' => true,
]);
```

## Create Website Contact

```php
app(CreateContactMethodAction::class)->execute($institution, [
    'type' => 'website',
    'label' => 'Official Website',
    'value' => 'https://example.com',
    'is_public' => true,
]);
```

## Create Social Profile (Facebook)

```php
use AIArmada\Contacting\Features\SocialProfiles\Actions\CreateSocialProfileAction;

app(CreateSocialProfileAction::class)->execute($institution, [
    'platform' => 'facebook',
    'label' => 'Official Facebook Page',
    'handle' => '@masjidcontoh',
    'url' => 'https://facebook.com/masjidcontoh',
    'is_primary' => true,
    'is_public' => true,
]);
```

## Create Social Profile (Instagram/TikTok)

```php
// Instagram
app(CreateSocialProfileAction::class)->execute($institution, [
    'platform' => 'instagram',
    'handle' => '@masjidcontoh',
    'url' => 'https://instagram.com/masjidcontoh',
    'is_primary' => true,
]);

// TikTok
app(CreateSocialProfileAction::class)->execute($institution, [
    'platform' => 'tiktok',
    'handle' => '@masjidcontoh',
    'url' => 'https://tiktok.com/@masjidcontoh',
]);
```

## Load Contacts for Lists

Eager-load `resolvableContactMethods` when a list displays email or phone. This relation uses the same validity, normalization, and priority rules as `resolveEmail()` and `resolvePhone()`. In the loaded collection, take the first row of each type and read its `normalized_value`.

## Set Primary Contact

```php
use AIArmada\Contacting\Features\ContactMethods\Actions\SetPrimaryContactMethodAction;

$email = $institution->contactMethods()->where('type', 'email')->first();
app(SetPrimaryContactMethodAction::class)->execute($email);
```

## Build Contact Links

```php
use AIArmada\Contacting\Features\ContactMethods\Actions\BuildContactLinksAction;

$links = app(BuildContactLinksAction::class)->forContactable($institution);

echo $links->mailtoUrl;    // mailto:admin@masjidcontoh.my
echo $links->telUrl;       // tel:+60123456789
echo $links->whatsappUrl;  // https://wa.me/60123456789
echo $links->websiteUrl;   // https://example.com
```

## Using Data Objects

```php
use AIArmada\Contacting\Data\ContactMethodData;

// Factory helpers
$email = ContactMethodData::email('admin@example.com');
$phone = ContactMethodData::phone('+60123456789', 'MY', 'admin');
$whatsapp = ContactMethodData::whatsapp('+60123456789', 'MY', 'support');
$website = ContactMethodData::website('https://example.com');

// Using the trait
$institution->addContactMethod(ContactMethodData::email('admin@example.com', 'admin'));
$institution->addSocialProfile(new SocialProfileData(
    platform: 'facebook',
    handle: 'myPage',
    url: 'https://facebook.com/myPage',
    isPrimary: true,
));
```

Create and update actions validate the data object: `type`/`platform` and
`value` are required, lengths match the columns, `purpose` must be a
configured purpose, and `email`-type values must be valid email addresses.
Resolvers skip rows whose `normalized_value` is null, so invalid rows written
directly to the model are never served. Updates are partial: omitted flags,
metadata, and validity fields keep their existing values, while an explicitly
supplied `display_value` wins over the normalized output.

## Using Helper Methods on Model

```php
// Get all contact methods
$institution->contactMethods;

// Get only public contact methods
$institution->publicContactMethods;

// Get primary email
$institution->primaryContactMethod('email');

// Get contacts for a specific purpose
$institution->contactMethodsForPurpose('admin');

// Get contacts of a specific type
$institution->contactMethodsOfType('whatsapp');

// Get all social profiles
$institution->socialProfiles;

// Get public social profiles
$institution->publicSocialProfiles;

// Get primary Facebook profile
$institution->primarySocialProfile('facebook');
```

## Create Event Contact Snapshot

```php
use AIArmada\Contacting\Features\Snapshots\Actions\CreateContactSnapshotAction;

// When event is published, snapshot the organizer's public contacts
app(CreateContactSnapshotAction::class)->fromBundle(
    snapshotable: $event,
    contactMethodIds: $event->organizer->publicContactMethods()->pluck('id'),
    socialProfileIds: $event->organizer->publicSocialProfiles()->pluck('id'),
    reason: 'event_public_contact',
);
```

If the organizer changes their WhatsApp later, the event snapshot remains unchanged.

Snapshot creation is transactional for bundles. Source and snapshotable owner
tuples must match, and a disabled snapshot feature throws
`ContactSnapshotsDisabledException`. The stable snapshot reason is a
non-empty string such as `event_public_contact`.

Snapshots are append-only history: updating or deleting a `ContactSnapshot`
row throws, and `source_id`/`source_type` lineage is assigned by the snapshot
action only. Setting `is_verified` on a contact method or social profile
stamps `verified_at` automatically; clearing the flag clears the timestamp. Both direct model creation and the create actions honor `contacting.defaults.verified_by_default`. Changing the normalized contact identity (type or normalized value) or social account identity (platform, handle, normalized URL or external ID) invalidates existing verification, even if the update also requests a verified flag. Reverify the new identity in a separate write. Unrelated edits preserve verification.

`sort_order` is the canonical ordering column. The removed `order_column`
compatibility alias is not accepted.

## Imports and owner isolation

Contact and social CSV importers resolve the row's polymorphic target through
`ContactingModelReferenceGuard` before validation and persistence. Owner-scoped
targets must be visible in the current `OwnerContext`; a forged cross-owner
ID is rejected and creates no contact row.

Filament exports are also owner-scoped and exclude global rows by default.
Enable `filament-contacting.tables.show_owner_columns` when owner diagnostics
are needed in the admin UI.
