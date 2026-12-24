<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Api\IpTreatmentMode;
use AIArmada\Signals\Features\Ingestion\Api\PrivacyPostureRead;
use AIArmada\Signals\Features\Ingestion\Support\HttpRequestSessionMetadata;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cache as CacheFacade;

uses(SignalsTestCase::class);

it('drops IP addresses in drop mode and on invalid mode config', function (): void {
    $metadata = app(HttpRequestSessionMetadata::class);

    config()->set('signals.features.ip_tracking.mode', IpTreatmentMode::Drop->value);
    expect($metadata->processIpAddress('203.0.113.42', 'prop-1'))->toBeNull()
        ->and($metadata->normalizePayloadIpAddress('203.0.113.42', 'prop-1'))->toBeNull();

    config()->set('signals.features.ip_tracking.mode', 'invalid');
    expect($metadata->ipMode())->toBe(IpTreatmentMode::Drop)
        ->and($metadata->processIpAddress('203.0.113.42', 'prop-1'))->toBeNull()
        ->and(app(PrivacyPostureRead::class)->current()->errors)->not->toBeEmpty();
});

it('truncates IPv4 and IPv6 addresses using configured CIDR prefix bits', function (): void {
    $metadata = app(HttpRequestSessionMetadata::class);
    config()->set('signals.features.ip_tracking.mode', IpTreatmentMode::Truncate->value);

    config()->set('signals.features.ip_tracking.ipv4_prefix_bits', 24);
    expect($metadata->processIpAddress('203.0.113.42'))->toBe('203.0.113.0');

    config()->set('signals.features.ip_tracking.ipv4_prefix_bits', 16);
    expect($metadata->processIpAddress('203.0.113.42'))->toBe('203.0.0.0');

    config()->set('signals.features.ip_tracking.ipv6_prefix_bits', 48);
    expect($metadata->processIpAddress('2001:db8:abcd:1234:5678:9abc:def0:1'))->toBe('2001:db8:abcd::');

    config()->set('signals.features.ip_tracking.ipv6_prefix_bits', 64);
    expect($metadata->processIpAddress('2001:db8:abcd:1234:5678:9abc:def0:1'))->toBe('2001:db8:abcd:1234::');

    config()->set('signals.features.ip_tracking.ipv4_prefix_bits', 4);
    expect($metadata->processIpAddress('203.0.113.42'))->toBeNull()
        ->and(app(PrivacyPostureRead::class)->current()->errors)->not->toBeEmpty();
});

it('produces property-isolated rotating keyed hashes that fit varchar(64) and never double-hash', function (): void {
    $metadata = app(HttpRequestSessionMetadata::class);
    Cache::flush();
    config()->set('signals.features.ip_tracking.mode', IpTreatmentMode::KeyedHash->value);
    config()->set('signals.features.ip_tracking.hash_rotation_days', 1);

    $hashA1 = $metadata->processIpAddress('203.0.113.42', 'prop-a');
    $hashA2 = $metadata->processIpAddress('203.0.113.42', 'prop-a');
    $hashB = $metadata->processIpAddress('203.0.113.42', 'prop-b');

    expect($hashA1)->toStartWith('h:')
        ->and(mb_strlen($hashA1))->toBe(34)
        ->and($hashA2)->toBe($hashA1)
        ->and($hashB)->not->toBe($hashA1)
        ->and($metadata->normalizePayloadIpAddress($hashA1, 'prop-a'))->toBe($hashA1);

    $this->travel(2)->days();
    $rotated = $metadata->processIpAddress('203.0.113.42', 'prop-a');
    expect($rotated)->not->toBe($hashA1);
});

it('fails closed to null in keyed_hash mode when cache is unavailable', function (): void {
    $metadata = app(HttpRequestSessionMetadata::class);
    config()->set('signals.features.ip_tracking.mode', IpTreatmentMode::KeyedHash->value);

    CacheFacade::shouldReceive('get')->andThrow(new RuntimeException('Cache down'));

    expect($metadata->processIpAddress('203.0.113.42', 'prop-a'))->toBeNull();
});

it('stores validated raw IPs in raw mode and emits a posture warning', function (): void {
    $metadata = app(HttpRequestSessionMetadata::class);
    config()->set('signals.features.ip_tracking.mode', IpTreatmentMode::Raw->value);

    expect($metadata->processIpAddress('203.0.113.42', 'prop-a'))->toBe('203.0.113.42')
        ->and($metadata->processIpAddress('not-an-ip', 'prop-a'))->toBeNull();

    $posture = app(PrivacyPostureRead::class)->current();
    expect($posture->ipMode)->toBe('raw')
        ->and(implode(' ', $posture->warnings))->toContain('Raw IP tracking');
});
