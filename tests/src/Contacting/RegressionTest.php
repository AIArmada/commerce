<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Persistence\DeletesAtomically;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Contacting\Data\SocialProfileData;
use AIArmada\Contacting\Features\ContactMethods\Actions\BuildContactLinksAction;
use AIArmada\Contacting\Features\ContactMethods\Actions\MoveContactMethodAction;
use AIArmada\Contacting\Features\ContactMethods\Actions\ReplaceGeneralContactMethods;
use AIArmada\Contacting\Features\ContactMethods\Actions\UpdateContactMethodAction;
use AIArmada\Contacting\Features\ContactMethods\Concerns\HasContactMethods;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Contacting\Features\Snapshots\Actions\CreateContactSnapshotAction;
use AIArmada\Contacting\Features\Snapshots\Models\ContactSnapshot;
use AIArmada\Contacting\Features\SocialProfiles\Actions\MoveSocialProfileAction;
use AIArmada\Contacting\Features\SocialProfiles\Actions\UpdateSocialProfileAction;
use AIArmada\Contacting\Features\SocialProfiles\Concerns\HasSocialProfiles;
use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;
use AIArmada\Contacting\Support\ContactingModelReferenceGuard;
use AIArmada\Contacting\Support\NormalizesUrl;
use AIArmada\Contacting\Support\SocialProfileConfig;
use AIArmada\Customers\Models\Customer;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class RepairCascadeParent extends Model
{
    use DeletesAtomically;
    use HasContactMethods;
    use HasSocialProfiles;
    use HasUuids;

    protected $table = 'contacting_repair_parents';

    protected $guarded = [];
}

beforeEach(function (): void {
    Schema::dropIfExists('contacting_repair_parents');

    Schema::create('contacting_repair_parents', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->timestamps();
    });
});

function regressionCustomer(string $prefix): Customer
{
    return Customer::create([
        'first_name' => 'Repair',
        'last_name' => $prefix,
        'email' => 'repair-' . $prefix . '-' . uniqid() . '@example.com',
        'status' => 'active',
    ]);
}

it('keeps flags and metadata on partial contact method updates', function (): void {
    $customer = regressionCustomer('flags');
    $method = $customer->addContactMethod(new ContactMethodData(
        type: 'email',
        purpose: 'general',
        value: 'partial-' . uniqid() . '@example.com',
        isPrimary: true,
        isVerified: true,
        metadata: ['k' => 'v'],
    ));

    $updated = app(UpdateContactMethodAction::class)->execute($method, new ContactMethodData(
        type: 'email',
        purpose: 'general',
        value: 'partial2-' . uniqid() . '@example.com',
    ));

    expect($updated->is_primary)->toBeTrue()
        ->and($updated->is_verified)->toBeFalse()
        ->and($updated->verified_at)->toBeNull()
        ->and($updated->metadata)->toBe(['k' => 'v'])
        ->and($updated->value)->toStartWith('partial2-');

    $demoted = app(UpdateContactMethodAction::class)->execute($updated, new ContactMethodData(
        type: 'email',
        purpose: 'general',
        value: $updated->value,
        isPrimary: false,
        metadata: [],
    ));

    expect($demoted->is_primary)->toBeFalse()
        ->and($demoted->metadata)->toBe([]);
});

it('keeps flags and metadata on partial social profile updates', function (): void {
    $customer = regressionCustomer('social-flags');
    $profile = $customer->addSocialProfile(new SocialProfileData(
        platform: 'facebook',
        purpose: 'general',
        handle: 'keep-' . uniqid(),
        isPrimary: true,
        metadata: ['k' => 'v'],
        sortOrder: 3,
    ));

    $updated = app(UpdateSocialProfileAction::class)->execute($profile, new SocialProfileData(
        platform: 'facebook',
    ));

    expect($updated->is_primary)->toBeTrue()
        ->and($updated->metadata)->toBe(['k' => 'v'])
        ->and($updated->handle)->toBe($profile->handle)
        ->and($updated->sort_order)->toBe(3);
});

it('rejects empty and invalid contact data at the action boundary', function (): void {
    $customer = regressionCustomer('validation');

    expect(fn () => $customer->addContactMethod([]))->toThrow(ValidationException::class);
    expect(fn () => $customer->addContactMethod(ContactMethodData::email('not-an-email')))
        ->toThrow(ValidationException::class);
    expect(fn () => $customer->addContactMethod(new ContactMethodData(
        type: 'email',
        purpose: 'nope',
        value: 'a@example.com',
    )))->toThrow(ValidationException::class);

    expect(ContactMethod::query()->where('contactable_id', $customer->getKey())->count())->toBe(0);

    $padded = $customer->addContactMethod(ContactMethodData::email('  padded-' . uniqid() . '@example.com  '));

    expect($padded->normalized_value)->toBe(mb_strtolower(mb_trim($padded->value)));
});

it('skips rows with null normalized values in resolvers', function (): void {
    $customer = regressionCustomer('resolvers');

    ContactMethod::query()->create([
        'contactable_type' => $customer->getMorphClass(),
        'contactable_id' => $customer->getKey(),
        'type' => 'email',
        'purpose' => 'general',
        'value' => 'not-an-email',
        'is_primary' => true,
    ]);

    expect($customer->resolveEmail())->toBeNull()
        ->and($customer->resolveEmails())->toBe([])
        ->and($customer->primaryContactMethod('email'))->toBeNull();

    $good = $customer->addContactMethod(ContactMethodData::email('good-' . uniqid() . '@example.com'));

    expect($customer->resolveEmail())->toBe($good->normalized_value);
});

it('still creates contact methods from documented array shapes', function (): void {
    $customer = regressionCustomer('array-shape');

    $method = $customer->addContactMethod([
        'type' => 'email',
        'purpose' => 'admin',
        'label' => 'Admin',
        'value' => 'array-' . uniqid() . '@example.com',
        'is_primary' => true,
        'is_public' => true,
    ]);

    expect($method->is_primary)->toBeTrue()
        ->and($method->label)->toBe('Admin')
        ->and($method->is_verified)->toBeFalse()
        ->and($method->metadata)->toBe([]);
});

it('deletes mixed-owner children through model events when the parent is deleted', function (): void {
    $parent = RepairCascadeParent::query()->create([]);
    $ownerA = User::query()->create([
        'name' => 'Repair A',
        'email' => 'repair-a-' . uniqid() . '@example.com',
        'password' => bcrypt('password'),
    ]);
    $ownerB = User::query()->create([
        'name' => 'Repair B',
        'email' => 'repair-b-' . uniqid() . '@example.com',
        'password' => bcrypt('password'),
    ]);

    $methodA = OwnerContext::withOwner($ownerA, fn () => $parent->addContactMethod(
        ContactMethodData::email('cascade-a-' . uniqid() . '@example.com')
    ));
    $methodB = OwnerContext::withOwner($ownerB, fn () => $parent->addContactMethod(
        ContactMethodData::email('cascade-b-' . uniqid() . '@example.com')
    ));
    $methodGlobal = OwnerContext::withOwner(null, fn () => $parent->addContactMethod(
        ContactMethodData::email('cascade-g-' . uniqid() . '@example.com')
    ));
    $profileA = OwnerContext::withOwner($ownerA, fn () => $parent->addSocialProfile(
        new SocialProfileData(platform: 'facebook', handle: 'cascade-a-' . uniqid())
    ));

    $deletedMethods = [];
    ContactMethod::deleting(function (ContactMethod $method) use (&$deletedMethods): void {
        $deletedMethods[] = $method->id;
    });

    $parent->delete();

    expect(ContactMethod::query()->withoutOwnerScope()->whereKey([$methodA->id, $methodB->id, $methodGlobal->id])->count())
        ->toBe(0)
        ->and(SocialProfile::query()->withoutOwnerScope()->whereKey($profileA->id)->exists())->toBeFalse()
        ->and($deletedMethods)->toContain($methodA->id, $methodB->id, $methodGlobal->id);
});

it('honors explicit display, validity, ordering, and verification inputs', function (): void {
    $customer = regressionCustomer('honor-fields');

    $method = $customer->addContactMethod(new ContactMethodData(
        type: 'phone',
        purpose: 'general',
        value: '+60123456789',
        countryCode: 'MY',
        displayValue: '+60 12-345 6789 ext. 5',
        isVerified: true,
        verifiedAt: '2026-01-02 03:04:05',
        validFrom: '2026-01-01',
        validUntil: '2026-12-31',
        sortOrder: 7,
    ));

    expect($method->display_value)->toBe('+60 12-345 6789 ext. 5')
        ->and($method->valid_from->toDateString())->toBe('2026-01-01')
        ->and($method->valid_until->toDateString())->toBe('2026-12-31')
        ->and($method->sort_order)->toBe(7)
        ->and($method->verified_at->toDateTimeString())->toBe('2026-01-02 03:04:05');

    $updated = app(UpdateContactMethodAction::class)->execute($method, new ContactMethodData(
        type: 'phone',
        purpose: 'general',
        value: '+60123456789',
        countryCode: 'MY',
        displayValue: 'Custom display',
    ));

    expect($updated->display_value)->toBe('Custom display');

    $kept = app(UpdateContactMethodAction::class)->execute($updated, new ContactMethodData(
        type: 'phone',
        purpose: 'general',
        value: '+60123456789',
        countryCode: 'MY',
        label: 'Desk',
    ));

    expect($kept->display_value)->toBe('Custom display');
});

it('treats omitted country codes as null on create', function (): void {
    $customer = regressionCustomer('country');

    $method = $customer->addContactMethod(ContactMethodData::from([
        'type' => 'phone',
        'purpose' => 'general',
        'value' => '+60123456789',
    ]));

    expect($method->country_code)->toBeNull()
        ->and($method->normalized_value)->toBe('+60123456789');
});

it('builds only safe contact links', function (): void {
    $action = new BuildContactLinksAction;

    $make = function (string $type, ?string $normalized): ContactMethod {
        $method = new ContactMethod;
        $method->type = $type;
        $method->normalized_value = $normalized;
        $method->value = $normalized ?? '';

        return $method;
    };

    $links = $action->execute([
        $make('email', 'not-an-email'),
        $make('phone', "123\r\nBcc: x"),
        $make('whatsapp', '+60 (12) 345-6789'),
        $make('telegram', 'https://evil.example/x'),
        $make('telegram', 'my channel'),
        $make('telegram', 'https://t.me/mychannel'),
    ]);

    expect($links->mailtoUrl)->toBeNull()
        ->and($links->telUrl)->toBeNull()
        ->and($links->whatsappUrl)->toBe('https://wa.me/60123456789')
        ->and($links->links['telegram'] ?? [])->toBe([
            'https://t.me/my%20channel',
            'https://t.me/mychannel',
        ]);
});

it('encode handles and strip queries from social URLs', function (): void {
    $config = new SocialProfileConfig;

    expect($config->extractHandle('facebook', 'https://www.facebook.com/somehandle?ref=abc&x=1'))
        ->toBe('somehandle')
        ->and($config->extractHandle('facebook', 'https://www.facebook.com/somehandle#about'))
        ->toBe('somehandle')
        ->and($config->buildUrl('facebook', 'han dle/x?y=1'))
        ->toBe('https://www.facebook.com/han%20dle%2Fx%3Fy%3D1')
        ->and((new NormalizesUrl)->normalize('HTTP://EXAMPLE.COM/Path'))
        ->toBe('http://example.com/Path');
});

it('syncs verification timestamps with the flag', function (): void {
    $customer = regressionCustomer('verify');

    $method = $customer->addContactMethod(ContactMethodData::email('verify-' . uniqid() . '@example.com'));
    expect($method->verified_at)->toBeNull();

    $method->is_verified = true;
    $method->save();
    expect($method->fresh()?->verified_at)->not->toBeNull();

    $method->is_verified = false;
    $method->save();
    expect($method->fresh()?->verified_at)->toBeNull();

    $profile = $customer->addSocialProfile(new SocialProfileData(
        platform: 'facebook',
        handle: 'verify-' . uniqid(),
    ));
    $profile->is_verified = true;
    $profile->save();
    expect($profile->fresh()?->verified_at)->not->toBeNull();
});

it('snapshots bundles in bulk with per-source owners', function (): void {
    $customer = regressionCustomer('bundle');

    $method = $customer->addContactMethod(ContactMethodData::email('bundle-' . uniqid() . '@example.com'));
    $phone = $customer->addContactMethod(ContactMethodData::phone('+60123456789'));
    $profile = $customer->addSocialProfile(new SocialProfileData(
        platform: 'facebook',
        handle: 'bundle-' . uniqid(),
    ));

    $snapshots = app(CreateContactSnapshotAction::class)->fromBundle(
        $customer,
        [$method->id, $phone->id],
        [$profile->id],
        'bundle-test',
    );

    expect($snapshots)->toHaveCount(3)
        ->and(ContactSnapshot::query()->where('reason', 'bundle-test')->count())->toBe(3);

    foreach ($snapshots as $snapshot) {
        expect($snapshot->exists)->toBeTrue()
            ->and($snapshot->snapshotable_id)->toBe($customer->getKey())
            ->and($snapshot->owner_type)->toBe($method->owner_type)
            ->and($snapshot->owner_id)->toBe($method->owner_id);
    }

    expect($snapshots->where('snapshot_type', 'contact_method')->first()?->source_id)->toBe($method->id)
        ->and($snapshots->where('snapshot_type', 'social_profile')->first()?->source_id)->toBe($profile->id)
        ->and(app(CreateContactSnapshotAction::class)->fromBundle($customer, [], [], 'bundle-empty'))->toHaveCount(0);
});

it('limits contact link building when asked', function (): void {
    $customer = regressionCustomer('link-limit');

    $customer->addContactMethod(ContactMethodData::email('limit1-' . uniqid() . '@example.com'));
    $customer->addContactMethod(ContactMethodData::email('limit2-' . uniqid() . '@example.com'));

    expect((new BuildContactLinksAction)->forContactable($customer, 1)->links['email'] ?? [])->toHaveCount(1)
        ->and((new BuildContactLinksAction)->forContactable($customer)->links['email'] ?? [])->toHaveCount(2);
});

it('treats snapshots as append-only with action-owned lineage', function (): void {
    $customer = regressionCustomer('immutable');

    $method = $customer->addContactMethod(ContactMethodData::email('locked-' . uniqid() . '@example.com'));
    $snapshot = app(CreateContactSnapshotAction::class)->fromContactMethod($customer, $method->id, 'locked');

    expect($snapshot->source_id)->toBe($method->id)
        ->and(fn () => $snapshot->update(['label' => 'changed']))->toThrow(LogicException::class)
        ->and(fn () => $snapshot->delete())->toThrow(LogicException::class);

    $filled = new ContactSnapshot(['source_id' => 'spoofed', 'source_type' => 'spoofed']);

    expect($filled->source_id)->toBeNull()
        ->and($filled->source_type)->toBeNull()
        ->and($filled->getFillable())->not->toContain('source_id', 'source_type');
});

it('leaves parentless primaries undemoted by design', function (): void {
    $first = ContactMethod::query()->create([
        'type' => 'email',
        'purpose' => 'general',
        'value' => 'orphan1-' . uniqid() . '@example.com',
        'is_primary' => true,
    ]);
    $second = ContactMethod::query()->create([
        'type' => 'email',
        'purpose' => 'general',
        'value' => 'orphan2-' . uniqid() . '@example.com',
        'is_primary' => true,
    ]);

    expect($first->fresh()?->is_primary)->toBeTrue()
        ->and($second->fresh()?->is_primary)->toBeTrue();
});

it('rolls back primary demotion when a saving listener cancels the replacement', function (): void {
    $customer = regressionCustomer('cancel-primary');
    $first = $customer->addContactMethod(new ContactMethodData(
        type: 'email',
        value: 'first-' . uniqid() . '@example.com',
        isPrimary: true,
    ));

    ContactMethod::saving(static function (ContactMethod $record): ?bool {
        return str_starts_with($record->value, 'cancel-primary-') ? false : null;
    });

    try {
        expect(fn () => $customer->addContactMethod(new ContactMethodData(
            type: 'email',
            value: 'cancel-primary-' . uniqid() . '@example.com',
            isPrimary: true,
        )))->toThrow(RuntimeException::class);

        expect($first->fresh()->is_primary)->toBeTrue();
    } finally {
        ContactMethod::flushEventListeners();
        ContactMethod::clearBootedModels();
    }
});

it('rejects unsafe website links and credential-bearing URLs', function (): void {
    $normalizer = new NormalizesUrl;

    expect($normalizer->normalize('javascript:alert(1).example.com'))->toBeNull()
        ->and($normalizer->normalize('https://example.com@evil.example'))->toBeNull()
        ->and($normalizer->normalize('https://EXAMPLE.COM/path?A=1'))->toBe('https://example.com/path?A=1');
});

it('preserves global contact methods during an owner-specific replacement', function (): void {
    config(['contacting.owner.include_global' => true]);

    $parent = RepairCascadeParent::query()->create([]);
    $owner = User::factory()->create();
    $global = OwnerContext::withOwner(null, fn () => $parent->addContactMethod(
        ContactMethodData::email('global@example.com'),
    ));
    $local = OwnerContext::withOwner($owner, fn () => $parent->addContactMethod(
        ContactMethodData::email('local@example.com'),
    ));

    OwnerContext::withOwner($owner, fn () => app(ReplaceGeneralContactMethods::class)->execute($parent, ['email' => null]));

    expect(ContactMethod::withoutOwnerScope()->whereKey($global->id)->exists())->toBeTrue()
        ->and(ContactMethod::withoutOwnerScope()->whereKey($local->id)->exists())->toBeFalse();
});

it('keeps owner-specific primaries when moving contacts to a parent with global primaries', function (): void {
    config(['contacting.owner.include_global' => true]);

    $source = RepairCascadeParent::query()->create([]);
    $target = RepairCascadeParent::query()->create([]);
    $owner = User::factory()->create();

    [$globalMethod, $globalProfile] = OwnerContext::withOwner(null, fn () => [
        $target->addContactMethod(new ContactMethodData(type: 'email', value: 'global@example.com', isPrimary: true)),
        $target->addSocialProfile(new SocialProfileData(platform: 'facebook', handle: 'global-primary', isPrimary: true)),
    ]);

    [$movedMethod, $movedProfile] = OwnerContext::withOwner($owner, function () use ($source, $target): array {
        $method = $source->addContactMethod(new ContactMethodData(type: 'email', value: 'local@example.com', isPrimary: true));
        $profile = $source->addSocialProfile(new SocialProfileData(platform: 'facebook', handle: 'local-primary', isPrimary: true));

        return [
            app(MoveContactMethodAction::class)->execute($method, $target),
            app(MoveSocialProfileAction::class)->execute($profile, $target),
        ];
    });

    expect($movedMethod->is_primary)->toBeTrue()
        ->and($movedProfile->is_primary)->toBeTrue()
        ->and($movedMethod->contactable_id)->toBe($target->id)
        ->and($movedProfile->socialable_id)->toBe($target->id)
        ->and(ContactMethod::withoutOwnerScope()->findOrFail($globalMethod->id)->is_primary)->toBeTrue()
        ->and(SocialProfile::withoutOwnerScope()->findOrFail($globalProfile->id)->is_primary)->toBeTrue();
});

it('recomputes the contact display when its type changes without changing its raw value', function (): void {
    $customer = regressionCustomer('contact-type');
    $method = $customer->addContactMethod(new ContactMethodData(
        type: 'other',
        value: 'example.com',
        displayValue: 'Old custom display',
    ));

    $updated = app(UpdateContactMethodAction::class)->execute($method, new ContactMethodData(
        type: 'website',
        value: 'example.com',
    ));

    expect($updated->normalized_value)->toBe('https://example.com')
        ->and($updated->display_value)->toBe('https://example.com');
});

it('uses the configured phone country consistently when the explicit country is cleared', function (): void {
    config()->set('contacting.defaults.country_code', 'MY');
    $customer = regressionCustomer('phone-country');
    $method = $customer->addContactMethod(ContactMethodData::phone('0123456789', 'GB'));

    $updated = app(UpdateContactMethodAction::class)->execute($method, ContactMethodData::phone('0123456789'));

    expect($updated->country_code)->toBeNull()
        ->and($updated->normalized_value)->toBe('+60123456789');
});

it('regenerates the social URL when the handle changes and extracts the handle when the URL changes', function (): void {
    $customer = regressionCustomer('social-identity');
    $profile = $customer->addSocialProfile(new SocialProfileData(platform: 'instagram', handle: 'initial'));

    $action = app(UpdateSocialProfileAction::class);
    $updated = $action->execute($profile, new SocialProfileData(platform: 'instagram', handle: 'replacement'));

    expect($updated->handle)->toBe('replacement')
        ->and($updated->url)->toBe((new SocialProfileConfig)->buildUrl('instagram', 'replacement'));

    $updated = $action->execute($updated, new SocialProfileData(platform: 'instagram', url: 'https://instagram.com/another'));

    expect($updated->handle)->toBe('another')
        ->and($updated->url)->toBe('https://instagram.com/another');
});

it('does not retain a stale social URL when both identity fields are explicitly cleared', function (): void {
    $customer = regressionCustomer('clear-social');
    $profile = $customer->addSocialProfile(new SocialProfileData(platform: 'instagram', handle: 'initial'));

    $updated = app(UpdateSocialProfileAction::class)->execute($profile, new SocialProfileData(
        platform: 'instagram',
        handle: null,
        url: null,
    ));

    expect($updated->handle)->toBeNull()
        ->and($updated->url)->toBeNull()
        ->and($updated->normalized_url)->toBeNull();
});

it('encodes mailto local parts without creating header or fragment delimiters', function (): void {
    $method = new ContactMethod;
    $method->type = 'email';
    $method->value = 'person?subject=test@example.com';
    $method->normalized_value = $method->value;

    $ordinary = new ContactMethod;
    $ordinary->type = 'email';
    $ordinary->value = 'admin@example.com';
    $ordinary->normalized_value = $ordinary->value;

    $links = (new BuildContactLinksAction)->execute([$method, $ordinary]);

    expect($links->mailtoUrl)->toBe('mailto:person%3Fsubject%3Dtest@example.com')
        ->and($links->links['email'])->toBe([
            'mailto:person%3Fsubject%3Dtest@example.com',
            'mailto:admin@example.com',
        ]);

    expect((new BuildContactLinksAction)->execute([$ordinary])->mailtoUrl)->toBe('mailto:admin@example.com');
});

it('rolls back a parent cascade when a contact or social profile refuses deletion', function (string $target): void {
    $parent = RepairCascadeParent::query()->create([]);
    $method = $parent->addContactMethod(ContactMethodData::email('cascade-veto@example.com'));
    $profile = $parent->addSocialProfile(new SocialProfileData(platform: 'facebook', handle: 'cascade-veto'));

    if ($target === 'contact') {
        ContactMethod::deleting(static fn (): bool => false);
    } else {
        SocialProfile::deleting(static fn (): bool => false);
    }

    expect(fn () => $parent->delete())->toThrow(RuntimeException::class, 'Contact cascade deletion was cancelled.')
        ->and($parent->fresh())->not->toBeNull()
        ->and($method->fresh())->not->toBeNull()
        ->and($profile->fresh())->not->toBeNull();
})->with(['contact', 'social']);

it('preserves contact children when the parent deletion itself is cancelled', function (): void {
    $parent = RepairCascadeParent::query()->create([]);
    $method = $parent->addContactMethod(ContactMethodData::email('parent-veto@example.com'));
    $profile = $parent->addSocialProfile(new SocialProfileData(platform: 'facebook', handle: 'parent-veto'));

    RepairCascadeParent::deleting(static fn (): bool => false);

    expect($parent->delete())->toBeFalse()
        ->and($parent->fresh())->not->toBeNull()
        ->and($method->fresh())->not->toBeNull()
        ->and($profile->fresh())->not->toBeNull();
});

it('honors configured public defaults for websites and social profiles while keeping email private', function (bool $public): void {
    config(['contacting.defaults.public_by_default' => $public]);
    $parent = RepairCascadeParent::query()->create([]);

    expect($parent->addContactMethod(ContactMethodData::website('https://example.com'))->is_public)->toBe($public)
        ->and($parent->addSocialProfile(new SocialProfileData(platform: 'facebook', handle: 'public-default'))->is_public)->toBe($public)
        ->and($parent->addContactMethod(ContactMethodData::email('private@example.com'))->is_public)->toBeFalse();
})->with([true, false]);

it('rejects unsaved contact targets even when their keys identify persisted records', function (): void {
    $parent = RepairCascadeParent::query()->create([]);
    $unsaved = new RepairCascadeParent(['id' => $parent->id]);

    expect(fn () => $unsaved->addContactMethod(ContactMethodData::email('unsaved@example.com')))
        ->toThrow(InvalidArgumentException::class, 'contact target must be persisted')
        ->and(fn () => $unsaved->addSocialProfile(new SocialProfileData(platform: 'facebook', handle: 'unsaved')))
        ->toThrow(InvalidArgumentException::class, 'contact target must be persisted')
        ->and(ContactMethod::query()->where('contactable_id', $parent->id)->count())->toBe(0)
        ->and(SocialProfile::query()->where('socialable_id', $parent->id)->count())->toBe(0);
});

it('invalidates contact verification when the normalized identity changes but preserves unrelated edits', function (): void {
    $parent = RepairCascadeParent::query()->create([]);
    $method = $parent->addContactMethod(new ContactMethodData(
        type: 'email',
        value: 'verified@example.com',
        isVerified: true,
    ));

    expect($method->is_verified)->toBeTrue()
        ->and($method->verified_at)->not->toBeNull();

    $updated = app(UpdateContactMethodAction::class)->execute($method, new ContactMethodData(
        type: 'email',
        value: 'verified@example.com',
        label: 'Work',
    ));

    expect($updated->is_verified)->toBeTrue()
        ->and($updated->verified_at)->not->toBeNull();

    $updated = app(UpdateContactMethodAction::class)->execute($updated, new ContactMethodData(
        type: 'email',
        value: 'different@example.com',
        isVerified: true,
    ));

    expect($updated->is_verified)->toBeFalse()
        ->and($updated->verified_at)->toBeNull();

    $verified = app(UpdateContactMethodAction::class)->execute($updated, new ContactMethodData(
        type: 'email',
        value: 'different@example.com',
        isVerified: true,
    ));

    expect($verified->is_verified)->toBeTrue()
        ->and($verified->verified_at)->not->toBeNull();
});

it('invalidates social verification when the account identity changes', function (): void {
    $parent = RepairCascadeParent::query()->create([]);
    $profile = $parent->addSocialProfile(new SocialProfileData(
        platform: 'facebook',
        handle: 'verified-account',
        isVerified: true,
    ));

    expect($profile->is_verified)->toBeTrue()
        ->and($profile->verified_at)->not->toBeNull();

    $profile = app(UpdateSocialProfileAction::class)->execute($profile, new SocialProfileData(
        platform: 'facebook',
        handle: 'other-account',
    ));

    expect($profile->is_verified)->toBeFalse()
        ->and($profile->verified_at)->toBeNull();

    $profile = app(UpdateSocialProfileAction::class)->execute($profile, new SocialProfileData(
        platform: 'facebook',
        isVerified: true,
    ));

    expect($profile->is_verified)->toBeTrue()
        ->and($profile->verified_at)->not->toBeNull();
});

it('applies verification defaults consistently to action and direct model creation', function (bool $verified): void {
    config(['contacting.defaults.verified_by_default' => $verified]);
    $parent = RepairCascadeParent::query()->create([]);
    $method = $parent->addContactMethod(ContactMethodData::email('default-verified@example.com'));
    $profile = $parent->addSocialProfile(new SocialProfileData(platform: 'facebook', handle: 'default-verified'));
    $directMethod = ContactMethod::query()->create([
        'type' => 'email',
        'purpose' => 'general',
        'value' => 'direct-verified@example.com',
    ]);
    $directProfile = SocialProfile::query()->create([
        'platform' => 'facebook',
        'purpose' => 'general',
        'handle' => 'direct-verified',
    ]);

    foreach ([$method, $profile, $directMethod, $directProfile] as $record) {
        expect($record->is_verified)->toBe($verified)
            ->and($record->verified_at !== null)->toBe($verified);
    }
})->with([true, false]);

it('locks duplicate unscoped cascade references and still rejects missing records', function (): void {
    $parent = RepairCascadeParent::query()->create(['id' => '018f0000-0000-7000-8000-abcdef123456']);
    $id = (string) $parent->getKey();
    $upper = mb_strtoupper($id);
    $connection = $parent->getConnection();
    $guard = app(ContactingModelReferenceGuard::class);

    $connection->transaction(function () use ($guard, $connection, $id, $upper): void {
        $guard->lockForCascade(RepairCascadeParent::class, [$id, $id], $connection);
        $guard->lockForCascade(RepairCascadeParent::class, [$upper, $id], $connection);
        $guard->lockForCascade(RepairCascadeParent::class, [...array_fill(0, 201, $upper), $id], $connection);

        expect(fn () => $guard->lockForCascade(RepairCascadeParent::class, [$upper, $id, (string) Str::uuid()], $connection))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $guard->lockForCascade(RepairCascadeParent::class, [$id, ' ' . $id], $connection))
            ->toThrow(InvalidArgumentException::class);
    });

    expect($parent->refresh()->exists)->toBeTrue();
});

final class RepairCascadeIntegerParent extends Model
{
    use HasUuids;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'contacting_repair_integer_parents';
    }

    public function uniqueIds(): array
    {
        return [];
    }
}

it('rejects malformed cascade lock elements and integer key coercion', function (): void {
    Schema::dropIfExists('contacting_repair_integer_parents');
    Schema::create('contacting_repair_integer_parents', function (Blueprint $table): void {
        $table->id();
        $table->timestamps();
    });

    $parent = RepairCascadeIntegerParent::query()->create(['id' => 7]);
    $connection = $parent->getConnection();
    $guard = app(ContactingModelReferenceGuard::class);

    $connection->transaction(function () use ($guard, $connection): void {
        $guard->lockForCascade(RepairCascadeIntegerParent::class, ['7'], $connection);

        foreach ([7, null, false, [], '7garbage', '7.0', '7e0', '9223372036854775808', ' 7', (string) Str::uuid()] as $invalid) {
            expect(fn () => $guard->lockForCascade(RepairCascadeIntegerParent::class, [$invalid], $connection))
                ->toThrow(InvalidArgumentException::class);
        }

        $guard->lockForCascade(RepairCascadeIntegerParent::class, ['7', '+007'], $connection);
    });
});

it('rejects non-string cascade lock elements before UUID validation', function (): void {
    $parent = RepairCascadeParent::query()->create();
    $guard = app(ContactingModelReferenceGuard::class);

    expect(fn () => $guard->lockForCascade(RepairCascadeParent::class, [7], $parent->getConnection()))
        ->toThrow(InvalidArgumentException::class);
});

final class RepairCascadeStringParent extends Model
{
    protected $guarded = [];

    public function getTable(): string
    {
        return 'contacting_repair_string_parents';
    }

    public function getKeyType(): string
    {
        return 'string';
    }

    public function getIncrementing(): bool
    {
        return false;
    }
}

it('preserves case-sensitive non-UUID keys during cascade locking', function (): void {
    Schema::dropIfExists('contacting_repair_string_parents');
    Schema::create('contacting_repair_string_parents', function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->timestamps();
    });

    $parent = RepairCascadeStringParent::query()->create(['id' => 'ABC']);
    RepairCascadeStringParent::query()->create(['id' => 'abc']);
    $connection = $parent->getConnection();
    $guard = app(ContactingModelReferenceGuard::class);

    $connection->transaction(function () use ($guard, $connection): void {
        $guard->lockForCascade(RepairCascadeStringParent::class, ['ABC', 'abc'], $connection);

        expect(fn () => $guard->lockForCascade(RepairCascadeStringParent::class, ['AbC'], $connection))
            ->toThrow(InvalidArgumentException::class);
    });
});
