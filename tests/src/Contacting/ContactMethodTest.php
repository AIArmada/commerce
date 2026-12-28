<?php

declare(strict_types=1);

use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Contacting\Features\ContactMethods\Actions\NormalizeContactMethodAction;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Contacting\Support\NormalizesEmailAddress;
use AIArmada\Contacting\Support\NormalizesPhoneNumber;
use AIArmada\Contacting\Support\NormalizesUrl;
use AIArmada\Customers\Models\Customer;
use Carbon\CarbonImmutable;

test('primary contact methods remain unique per contactable type and purpose', function (): void {
    $customer = Customer::create([
        'first_name' => 'Primary',
        'last_name' => 'Contact',
        'email' => 'primary-contact-' . uniqid() . '@example.com',
    ]);
    $customer->forceFill(['status' => 'active'])->save();

    $first = $customer->addContactMethod(new ContactMethodData(
        type: 'email',
        purpose: 'general',
        value: 'first-' . uniqid() . '@example.com',
        isPrimary: true,
    ));

    $second = $customer->addContactMethod(new ContactMethodData(
        type: 'email',
        purpose: 'general',
        value: 'second-' . uniqid() . '@example.com',
        isPrimary: true,
    ));

    expect($first->fresh()?->is_primary)->toBeFalse()
        ->and($second->fresh()?->is_primary)->toBeTrue()
        ->and($customer->contactMethods()->where('type', 'email')->where('purpose', 'general')->count())->toBe(2);

    $phone = $customer->addContactMethod(new ContactMethodData(
        type: 'phone',
        purpose: 'general',
        value: '+60123456789',
        isPrimary: true,
    ));

    expect($phone->fresh()?->is_primary)->toBeTrue()
        ->and($second->fresh()?->is_primary)->toBeTrue();
});

test('ContactMethodData factory helpers', function (): void {
    $email = ContactMethodData::email('admin@example.com');
    expect($email->type)->toBe('email');
    expect($email->value)->toBe('admin@example.com');

    $phone = ContactMethodData::phone('+60123456789', 'MY', 'admin');
    expect($phone->type)->toBe('phone');
    expect($phone->countryCode)->toBe('MY');
    expect($phone->purpose)->toBe('admin');

    $wa = ContactMethodData::whatsapp('+60123456789', 'MY', 'support');
    expect($wa->type)->toBe('whatsapp');
    expect($wa->value)->toBe('+60123456789');

    $web = ContactMethodData::website('https://example.com');
    expect($web->type)->toBe('website');
});

test('ContactMethodData preserves explicit constructor flags', function (): void {
    $data = new ContactMethodData(
        type: 'email',
        value: 'test@example.com',
        isPrimary: true,
        isPublic: false,
    );

    expect($data->type)->toBe('email');
    expect($data->value)->toBe('test@example.com');
    expect($data->isPrimary)->toBeTrue();
    expect($data->isPublic)->toBeFalse();
});

test('ContactMethod uses only the canonical sort order attribute', function (): void {
    $contactMethod = new ContactMethod;
    $contactMethod->fill([
        'sort_order' => 2,
        'order_column' => 4,
    ]);

    expect($contactMethod->sort_order)->toBe(2)
        ->and($contactMethod->getAttribute('order_column'))->toBeNull()
        ->and($contactMethod->getFillable())->not->toContain('order_column');
});

test('ContactMethod preserves an explicitly supplied display value while normalizing search value', function (): void {
    $customer = Customer::create([
        'first_name' => 'Display',
        'last_name' => 'Value',
        'email' => 'display-value-' . uniqid() . '@example.com',
    ]);
    $customer->forceFill(['status' => 'active'])->save();

    $contactMethod = ContactMethod::query()->create([
        'contactable_type' => $customer->getMorphClass(),
        'contactable_id' => $customer->getKey(),
        'type' => 'phone',
        'purpose' => 'general',
        'value' => '+60123456789',
        'display_value' => '+60 12-345 6789 ext. 5',
    ]);

    $contactMethod->label = 'Primary phone';
    $contactMethod->save();

    expect($contactMethod->fresh())
        ->display_value->toBe('+60 12-345 6789 ext. 5')
        ->normalized_value->toBe('+60123456789');
});

test('ContactMethod uses channel-aware visibility defaults and filters invalid contacts', function (): void {
    $customer = Customer::create([
        'first_name' => 'Visibility',
        'last_name' => 'Contact',
        'email' => 'visibility-contact-' . uniqid() . '@example.com',
        'status' => 'active',
    ]);

    $primary = $customer->addContactMethod(new ContactMethodData(
        type: 'email',
        purpose: 'general',
        value: 'private-primary-' . uniqid() . '@example.com',
        isPrimary: true,
    ));
    $public = $customer->addContactMethod(new ContactMethodData(
        type: 'email',
        purpose: 'general',
        value: 'public-secondary-' . uniqid() . '@example.com',
        isPublic: true,
    ));

    ContactMethod::query()->create([
        'contactable_type' => $customer->getMorphClass(),
        'contactable_id' => $customer->getKey(),
        'type' => 'email',
        'purpose' => 'general',
        'value' => 'expired-' . uniqid() . '@example.com',
        'is_public' => true,
        'valid_until' => CarbonImmutable::now()->subMinute(),
    ]);
    ContactMethod::query()->create([
        'contactable_type' => $customer->getMorphClass(),
        'contactable_id' => $customer->getKey(),
        'type' => 'email',
        'purpose' => 'general',
        'value' => 'future-' . uniqid() . '@example.com',
        'is_public' => true,
        'valid_from' => CarbonImmutable::now()->addMinute(),
    ]);

    expect($primary->fresh()?->is_public)->toBeFalse()
        ->and($customer->resolveEmail())->toBe($primary->normalized_value)
        ->and($customer->resolveEmails())->toEqual([$primary->normalized_value, $public->normalized_value])
        ->and($customer->resolveEmails(publicOnly: true))->toEqual([$public->normalized_value]);
});

test('NormalizeContactMethodAction dispatches to channel-specific normalizers', function (): void {
    $action = new NormalizeContactMethodAction(
        new NormalizesEmailAddress,
        new NormalizesPhoneNumber,
        new NormalizesUrl,
    );

    expect($action->normalize('email', '  User@Example.COM  ')['normalized_value'])->toBe('user@example.com')
        ->and($action->normalize('email', 'valid@email.com')['normalized_value'])->toBe('valid@email.com')
        ->and($action->normalize('website', 'example.com')['normalized_value'])->toBe('https://example.com')
        ->and($action->normalize('website', 'https://example.com')['normalized_value'])->toBe('https://example.com')
        ->and($action->normalize('other', 'some-value')['normalized_value'])->toBe('some-value');

    $result = $action->normalize('phone', '+60123456789');

    expect($result['normalized_value'])->toBe('+60123456789')
        ->and($result['display_value'])->not->toBeNull();

    $invalid = $action->normalize('phone', 'n/a', 'MY');

    expect($invalid['normalized_value'])->toBeNull()
        ->and($invalid['display_value'])->toBe('n/a');
});

test('ContactMethod updates skip the parent lookup when the parent is unchanged', function (): void {
    $customer = Customer::create([
        'first_name' => 'Query',
        'last_name' => 'Guard',
        'email' => 'query-guard-' . uniqid() . '@example.com',
        'status' => 'active',
    ]);

    $method = $customer->addContactMethod(new ContactMethodData(
        type: 'email',
        purpose: 'general',
        value: 'query-guard-' . uniqid() . '@example.com',
    ));

    $connection = (new ContactMethod)->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $method->label = 'Renamed';
        $method->save();
        $queries = array_column($connection->getQueryLog(), 'query');
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    expect(collect($queries)->filter(static fn (string $sql): bool => str_contains($sql, 'from "customers"'))->all())
        ->toBeEmpty();
});
