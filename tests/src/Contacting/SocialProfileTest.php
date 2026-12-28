<?php

declare(strict_types=1);

use AIArmada\Contacting\Data\SocialProfileData;
use AIArmada\Contacting\Features\SocialProfiles\Actions\NormalizeSocialProfileAction;
use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;
use AIArmada\Contacting\Support\NormalizesSocialHandle;
use AIArmada\Contacting\Support\NormalizesUrl;
use AIArmada\Contacting\Support\SocialProfileConfig;
use AIArmada\Customers\Models\Customer;
use Carbon\CarbonImmutable;

test('SocialProfileData constructor', function (): void {
    $data = new SocialProfileData(
        platform: 'facebook',
        handle: 'testpage',
        url: 'https://facebook.com/testpage',
        isPrimary: true,
    );

    expect($data->platform)->toBe('facebook');
    expect($data->handle)->toBe('testpage');
    expect($data->url)->toBe('https://facebook.com/testpage');
    expect($data->isPrimary)->toBeTrue();
});

test('SocialProfileData preserves a raw handle before normalization', function (): void {
    $data = new SocialProfileData(
        platform: 'instagram',
        handle: '@user',
        url: 'https://instagram.com/user',
    );

    expect($data->platform)->toBe('instagram')
        ->and($data->handle)->toBe('@user')
        ->and($data->url)->toBe('https://instagram.com/user');
});

test('SocialProfile uses only the canonical sort order attribute', function (): void {
    $profile = new SocialProfile;
    $profile->fill([
        'sort_order' => 2,
        'order_column' => 4,
    ]);

    expect($profile->sort_order)->toBe(2)
        ->and($profile->getAttribute('order_column'))->toBeNull()
        ->and($profile->getFillable())->not->toContain('order_column');
});

test('primary social profiles remain unique per socialable type and purpose', function (): void {
    $customer = Customer::create([
        'first_name' => 'Primary',
        'last_name' => 'Profile',
        'email' => 'primary-profile-' . uniqid() . '@example.com',
        'status' => 'active',
    ]);

    $first = $customer->addSocialProfile(new SocialProfileData(
        platform: 'facebook',
        purpose: 'general',
        handle: 'first-' . uniqid(),
        isPrimary: true,
    ));

    $second = $customer->addSocialProfile(new SocialProfileData(
        platform: 'facebook',
        purpose: 'general',
        handle: 'second-' . uniqid(),
        isPrimary: true,
    ));

    expect($first->fresh()?->is_primary)->toBeFalse()
        ->and($second->fresh()?->is_primary)->toBeTrue()
        ->and($customer->socialProfiles()->where('platform', 'facebook')->where('purpose', 'general')->count())->toBe(2);

    $instagram = $customer->addSocialProfile(new SocialProfileData(
        platform: 'instagram',
        purpose: 'general',
        handle: 'instagram-' . uniqid(),
        isPrimary: true,
    ));

    expect($instagram->fresh()?->is_primary)->toBeTrue()
        ->and($second->fresh()?->is_primary)->toBeTrue();
});

test('SocialProfile preserves explicitly supplied handle and URL values on later saves', function (): void {
    $customer = Customer::create([
        'first_name' => 'Display',
        'last_name' => 'Profile',
        'email' => 'display-profile-' . uniqid() . '@example.com',
        'status' => 'active',
    ]);

    $profile = SocialProfile::query()->create([
        'socialable_type' => $customer->getMorphClass(),
        'socialable_id' => $customer->getKey(),
        'platform' => 'facebook',
        'purpose' => 'general',
        'handle' => 'InitialHandle',
        'url' => 'https://example.com/operator-profile',
    ]);

    $profile->handle = '@OperatorHandle';
    $profile->url = 'https://example.com/operator-profile?view=custom';
    $profile->save();
    $profile->label = 'Operator profile';
    $profile->save();

    expect($profile->fresh())
        ->handle->toBe('@OperatorHandle')
        ->url->toBe('https://example.com/operator-profile?view=custom');
});

test('SocialProfile rebuilds the URL when handle or platform changes', function (): void {
    $customer = Customer::create([
        'first_name' => 'Rebuild',
        'last_name' => 'Profile',
        'email' => 'rebuild-profile-' . uniqid() . '@example.com',
        'status' => 'active',
    ]);

    $profile = SocialProfile::query()->create([
        'socialable_type' => $customer->getMorphClass(),
        'socialable_id' => $customer->getKey(),
        'platform' => 'instagram',
        'purpose' => 'general',
        'handle' => 'alice',
    ]);

    expect($profile->fresh()?->url)->toBe('https://www.instagram.com/alice')
        ->and($profile->fresh()?->normalized_url)->toBe('https://www.instagram.com/alice');

    $profile->handle = 'bob';
    $profile->save();

    expect($profile->fresh()?->url)->toBe('https://www.instagram.com/bob')
        ->and($profile->fresh()?->normalized_url)->toBe('https://www.instagram.com/bob');

    $profile->platform = 'facebook';
    $profile->save();

    expect($profile->fresh()?->url)->toBe('https://www.facebook.com/bob')
        ->and($profile->fresh()?->normalized_url)->toBe('https://www.facebook.com/bob');
});

test('SocialProfile uses public defaults and filters invalid primary profiles', function (): void {
    $customer = Customer::create([
        'first_name' => 'Visibility',
        'last_name' => 'Profile',
        'email' => 'visibility-profile-' . uniqid() . '@example.com',
        'status' => 'active',
    ]);

    $privatePrimary = $customer->addSocialProfile(new SocialProfileData(
        platform: 'facebook',
        purpose: 'general',
        handle: 'private-' . uniqid(),
        isPrimary: true,
        isPublic: false,
    ));
    $publicPrimary = $customer->addSocialProfile(new SocialProfileData(
        platform: 'instagram',
        purpose: 'general',
        handle: 'public-' . uniqid(),
        isPrimary: true,
    ));

    SocialProfile::query()->create([
        'socialable_type' => $customer->getMorphClass(),
        'socialable_id' => $customer->getKey(),
        'platform' => 'linkedin',
        'purpose' => 'general',
        'handle' => 'expired-' . uniqid(),
        'is_primary' => true,
        'is_public' => true,
        'valid_until' => CarbonImmutable::now()->subMinute(),
    ]);

    expect($privatePrimary->fresh()?->is_public)->toBeFalse()
        ->and($publicPrimary->fresh()?->is_public)->toBeTrue()
        ->and($customer->primarySocialProfile('facebook')?->id)->toBe($privatePrimary->id)
        ->and($customer->primarySocialProfile('facebook', publicOnly: true))->toBeNull()
        ->and($customer->primarySocialProfile('instagram', publicOnly: true)?->id)->toBe($publicPrimary->id)
        ->and($customer->primarySocialProfile('linkedin'))->toBeNull();
});

test('NormalizeSocialProfileAction normalizes @handle', function (): void {
    $action = new NormalizeSocialProfileAction(
        new SocialProfileConfig,
        new NormalizesSocialHandle,
        new NormalizesUrl,
    );

    expect($action->normalize('facebook', '@TestUser', null)['handle'])->toBe('TestUser');
    expect($action->normalize('facebook', '  @spaced  ', null)['handle'])->toBe('spaced');
});

test('NormalizeSocialProfileAction extracts handle from URL', function (): void {
    $action = new NormalizeSocialProfileAction(
        new SocialProfileConfig,
        new NormalizesSocialHandle,
        new NormalizesUrl,
    );

    $r = $action->normalize('instagram', null, 'https://instagram.com/user123');
    expect($r['handle'])->toBe('user123');
    expect($r['normalized_url'])->toBe('https://instagram.com/user123');
});

test('NormalizeSocialProfileAction handles null handle and URL', function (): void {
    $action = new NormalizeSocialProfileAction(
        new SocialProfileConfig,
        new NormalizesSocialHandle,
        new NormalizesUrl,
    );

    $r = $action->normalize('other', null, null);
    expect($r['handle'])->toBeNull();
    expect($r['normalized_url'])->toBeNull();
});
