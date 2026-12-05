<?php

declare(strict_types=1);

use AIArmada\Communications\Contracts\SuppressionResolver;
use AIArmada\Communications\Enums\SuppressionReason;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use AIArmada\Communications\Features\Suppressions\Models\CommunicationSuppression;
use Carbon\CarbonImmutable;

test('persists suppression details and lifts the record', function (): void {
    $suppression = CommunicationSuppression::create([
        'destination_hash' => hash('sha256', 'bounced@example.com'),
        'channel' => 'mail',
        'reason' => SuppressionReason::Bounced,
        'starts_at' => CarbonImmutable::now(),
        'metadata' => ['bounce_code' => 550, 'diagnostic' => 'user unknown'],
    ])->refresh();

    expect($suppression->id)->toBeUuid();
    expect($suppression->channel)->toBe('mail');
    expect($suppression->reason)->toBeInstanceOf(SuppressionReason::class);
    expect($suppression->reason->value)->toBe('bounced');
    expect($suppression->starts_at)->not->toBeNull();
    expect($suppression->metadata['bounce_code'])->toBe(550);
    expect($suppression->metadata['diagnostic'])->toBe('user unknown');

    $suppression->update([
        'lifted_at' => CarbonImmutable::now(),
        'source' => 'manual',
    ]);

    $suppression->refresh();

    expect($suppression->lifted_at)->not->toBeNull();
    expect($suppression->source)->toBe('manual');
});

test('creates communication preference', function (): void {
    $preference = (new CommunicationPreference)->forceFill([
        'recipient_type' => 'user',
        'recipient_id' => 'usr-123',
        'channel' => 'mail',
        'category' => 'notification',
        'metadata' => ['source' => 'registration', 'version' => 2],
    ]);
    $preference->save();
    $preference->refresh();

    expect($preference->id)->toBeUuid();
    expect($preference->recipient_type)->toBe('user');
    expect($preference->channel)->toBe('mail');
    expect($preference->category)->toBe('notification');
    expect($preference->metadata['source'])->toBe('registration');
    expect($preference->metadata['version'])->toBe(2);
});

test('preference mass assigns documented scope columns', function (): void {
    $preference = new CommunicationPreference([
        'recipient_id' => 'usr-789',
        'channel' => 'mail',
        'category' => 'marketing',
        'scope_type' => 'event',
        'scope_key' => 'evt-1',
    ]);
    $preference->forceFill(['recipient_type' => 'user'])->save();

    expect($preference->scope_type)->toBe('event')
        ->and($preference->scope_key)->toBe('evt-1');
});

test('default suppression resolver honors active category and destination restrictions', function (): void {
    $hash = hash('sha256', 'suppressed@example.com');
    $suppression = CommunicationSuppression::create([
        'destination_hash' => $hash,
        'channel' => 'mail',
        'category' => 'marketing',
        'reason' => SuppressionReason::Bounced,
        'starts_at' => CarbonImmutable::now()->subMinute(),
        'expires_at' => CarbonImmutable::now()->addHour(),
    ]);

    $resolver = app(SuppressionResolver::class);

    expect($resolver->resolveSuppression(null, null, $hash, 'mail', 'marketing')->suppressed)->toBeTrue()
        ->and($resolver->resolveSuppression(null, null, $hash, 'mail', 'notification')->suppressed)->toBeFalse()
        ->and($resolver->resolveSuppression(null, null, $hash, 'sms', 'marketing')->suppressed)->toBeFalse();

    $suppression->update(['lifted_at' => CarbonImmutable::now()]);

    expect($resolver->resolveSuppression(null, null, $hash, 'mail', 'marketing')->suppressed)->toBeFalse();
});
