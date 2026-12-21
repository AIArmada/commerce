<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Contracts\UserAgentParser;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

uses(SignalsTestCase::class);

beforeEach(function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
});

afterEach(function (): void {
    TrustProxies::flushState();
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
});

function createMetadataProperty(string $slug): array
{
    $property = TrackedProperty::query()->create([
        'name' => 'Metadata ' . $slug,
        'slug' => $slug,
        'currency' => 'MYR',
    ]);
    $token = app(ManageSignalConsent::class)->grant($property->id, 'subject-' . $slug, ['analytics'], CarbonImmutable::now()->addDay());

    return [$property, $token];
}

it('captures trusted server metadata, anonymizes IP, detects bots, and strips spoofed client fields in browser batches', function (): void {
    [$property, $token] = createMetadataProperty('batch-meta');
    TrustProxies::at(['127.0.0.1']);

    app()->bind(UserAgentParser::class, static fn (): UserAgentParser => new class implements UserAgentParser
    {
        public function parse(string $userAgent): array
        {
            if (str_contains($userAgent, 'BotCrawler')) {
                return [
                    'device_type' => null,
                    'device_brand' => null,
                    'device_model' => null,
                    'browser' => null,
                    'browser_version' => null,
                    'os' => null,
                    'os_version' => null,
                    'is_bot' => true,
                ];
            }

            return [
                'device_type' => 'mobile',
                'device_brand' => 'Apple',
                'device_model' => 'iPhone',
                'browser' => 'Mobile Safari',
                'browser_version' => '18.2',
                'os' => 'iOS',
                'os_version' => '18.2',
                'is_bot' => false,
            ];
        }
    });

    $this->withServerVariables([
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X)',
        'HTTP_CF_IPCOUNTRY' => 'my',
        'HTTP_CF_CONNECTING_IP' => '198.51.100.42',
    ])->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'idempotency_key' => 'meta-1',
            'consent_token' => $token,
            'session_identifier' => 'session-meta-1',
            'path' => '/home',
            'device_type' => 'desktop',
            'device_brand' => 'SpoofBrand',
            'device_model' => 'SpoofModel',
            'browser' => 'SpoofBrowser',
            'browser_version' => '9.9',
            'os' => 'SpoofOS',
            'os_version' => '9.9',
            'is_bot' => true,
            'country_code' => 'US',
            'country_source' => 'payload',
            'ip_address' => '1.1.1.1',
        ]],
    ])->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    $this->withServerVariables([
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_USER_AGENT' => 'BotCrawler/1.0',
        'HTTP_CF_IPCOUNTRY' => 'XX',
        'HTTP_CF_CONNECTING_IP' => '203.0.113.77',
    ])->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[
            'event_name' => 'page_view',
            'event_category' => 'page_view',
            'idempotency_key' => 'meta-bot-1',
            'consent_token' => $token,
            'session_identifier' => 'session-bot-1',
            'path' => '/robots',
            'is_bot' => false,
            'country_code' => 'SG',
            'os' => 'ios',
            'device_type' => 'mobile',
            'properties' => [
                'client_origin' => 'mobile',
                'client_platform' => 'ios',
                'client_family' => 'mobile',
                'client_transport' => 'api',
                'app_version' => '1.0.0',
                'app_build' => '100',
            ],
        ]],
    ])->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2);

    $human = SignalSession::query()->where('session_identifier', 'session-meta-1')->sole();
    expect($human->device_type)->toBe('mobile')
        ->and($human->device_brand)->toBe('Apple')
        ->and($human->device_model)->toBe('iPhone')
        ->and($human->browser)->toBe('Mobile Safari')
        ->and($human->browser_version)->toBe('18.2')
        ->and($human->os)->toBe('iOS')
        ->and($human->os_version)->toBe('18.2')
        ->and($human->identified_as_bot_at)->toBeNull()
        ->and($human->country_code)->toBe('MY')
        ->and($human->country_source)->toBe('cloudflare')
        ->and($human->ip_address)->toBe('198.51.100.0');

    $bot = SignalSession::query()->where('session_identifier', 'session-bot-1')->sole();
    expect($bot->identified_as_bot_at)->not->toBeNull()
        ->and($bot->country_code)->toBeNull()
        ->and($bot->country_source)->toBeNull()
        ->and($bot->os)->toBeNull()
        ->and($bot->device_type)->toBeNull()
        ->and($bot->ip_address)->toBe('203.0.113.0');
});

it('ignores untrusted proxy headers and T1 country codes while keeping mobile SDK fallback when UA is generic', function (): void {
    [$property, $token] = createMetadataProperty('batch-mobile-fallback');

    app()->bind(UserAgentParser::class, static fn (): UserAgentParser => new class implements UserAgentParser
    {
        public function parse(string $userAgent): array
        {
            return [
                'device_type' => null,
                'device_brand' => null,
                'device_model' => null,
                'browser' => null,
                'browser_version' => null,
                'os' => null,
                'os_version' => null,
                'is_bot' => false,
            ];
        }
    });

    $this->withServerVariables([
        'REMOTE_ADDR' => '203.0.113.19',
        'HTTP_USER_AGENT' => 'GenericApp/1.0',
        'HTTP_CF_IPCOUNTRY' => 'DE',
        'HTTP_CF_CONNECTING_IP' => '9.9.9.9',
    ])->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[
            'event_name' => 'custom.mobile.launch',
            'event_category' => 'engagement',
            'idempotency_key' => 'mobile-fallback-1',
            'consent_token' => $token,
            'session_identifier' => 'session-mobile-1',
            'os' => 'ipados',
            'device_type' => 'tablet',
            'browser' => 'SpoofBrowser',
            'country_code' => 'MY',
            'properties' => [
                'client_origin' => 'mobile',
                'client_platform' => 'ipados',
                'client_family' => 'mobile',
                'client_transport' => 'api',
                'app_version' => '1.0.0',
                'app_build' => '100',
            ],
        ]],
    ])->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    TrustProxies::at(['127.0.0.1']);
    $this->withServerVariables([
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_CF_IPCOUNTRY' => 'T1',
    ])->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[
            'event_name' => 'page_view',
            'idempotency_key' => 'tor-1',
            'consent_token' => $token,
            'session_identifier' => 'session-tor-1',
        ]],
    ])->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2);

    $mobile = SignalSession::query()->where('session_identifier', 'session-mobile-1')->sole();
    expect($mobile->os)->toBe('ipados')
        ->and($mobile->device_type)->toBe('tablet')
        ->and($mobile->browser)->toBeNull()
        ->and($mobile->country_code)->toBeNull()
        ->and($mobile->country_source)->toBeNull()
        ->and($mobile->ip_address)->toBe('203.0.113.0');

    $tor = SignalSession::query()->where('session_identifier', 'session-tor-1')->sole();
    expect($tor->country_code)->toBeNull()
        ->and($tor->country_source)->toBeNull();

    config()->set('signals.features.ip_tracking.enabled', false);
    $this->withServerVariables([
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_CF_CONNECTING_IP' => '198.51.100.99',
    ])->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[
            'event_name' => 'page_view',
            'idempotency_key' => 'no-ip-1',
            'consent_token' => $token,
            'session_identifier' => 'session-no-ip-1',
        ]],
    ])->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1);
    expect(SignalSession::query()->where('session_identifier', 'session-no-ip-1')->sole()->ip_address)->toBeNull();
});

it('fails open when the UA parser throws and accepts valid payloads near max_keys and max_bytes', function (): void {
    [$property, $token] = createMetadataProperty('batch-limits');
    config()->set('signals.ingestion.browser.max_keys', 10);
    config()->set('signals.ingestion.browser.max_bytes', 2048);

    app()->bind(UserAgentParser::class, static fn (): UserAgentParser => new class implements UserAgentParser
    {
        public function parse(string $userAgent): array
        {
            throw new RuntimeException('UA parser boom');
        }
    });

    TrustProxies::at(['127.0.0.1']);
    $this->withServerVariables([
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_USER_AGENT' => 'BrokenUA/1.0',
        'HTTP_CF_IPCOUNTRY' => 'SG',
        'HTTP_CF_CONNECTING_IP' => '192.0.2.55',
    ])->postJson('/api/signals/collect/browser-batch', [
        'write_key' => $property->write_key,
        'events' => [[
            'event_name' => 'custom.near_limit',
            'idempotency_key' => 'limit-1',
            'consent_token' => $token,
            'session_identifier' => 'session-limit-1',
            'path' => '/near-limit',
            'properties' => ['a' => '1', 'b' => '2', 'c' => '3'],
        ]],
    ])->assertAccepted()->assertJsonPath('receipts.0.status', 'pending');

    expect(app(ProcessSignalInbox::class)->run()['processed'])->toBe(1);

    $session = SignalSession::query()->where('session_identifier', 'session-limit-1')->sole();
    expect($session->country_code)->toBe('SG')
        ->and($session->country_source)->toBe('cloudflare')
        ->and($session->ip_address)->toBe('192.0.2.0')
        ->and($session->browser)->toBeNull()
        ->and($session->identified_as_bot_at)->toBeNull();
});

it('strips spoofed metadata and persists server metadata on browser-event and pageview endpoints', function (): void {
    [$property, $token] = createMetadataProperty('direct-endpoints');
    TrustProxies::at(['127.0.0.1']);

    app()->bind(UserAgentParser::class, static fn (): UserAgentParser => new class implements UserAgentParser
    {
        public function parse(string $userAgent): array
        {
            return [
                'device_type' => 'desktop',
                'device_brand' => null,
                'device_model' => null,
                'browser' => 'Firefox',
                'browser_version' => '133.0',
                'os' => 'Linux',
                'os_version' => null,
                'is_bot' => false,
            ];
        }
    });

    $this->withServerVariables([
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0',
        'HTTP_CF_IPCOUNTRY' => 'JP',
        'HTTP_CF_CONNECTING_IP' => '198.51.100.88',
    ])->postJson('/api/signals/collect/browser-event?device_type=tv&country_code=ZZ&is_bot=1', [
        'write_key' => $property->write_key,
        'consent_token' => $token,
        'event_name' => 'custom.direct',
        'session_identifier' => 'session-direct-event',
        'device_type' => 'mobile',
        'browser' => 'Spoof',
        'os' => 'SpoofOS',
        'country_code' => 'US',
        'is_bot' => true,
    ])->assertAccepted();

    $eventSession = SignalSession::query()->where('session_identifier', 'session-direct-event')->sole();
    expect($eventSession->device_type)->toBe('desktop')
        ->and($eventSession->browser)->toBe('Firefox')
        ->and($eventSession->os)->toBe('Linux')
        ->and($eventSession->country_code)->toBe('JP')
        ->and($eventSession->country_source)->toBe('cloudflare')
        ->and($eventSession->ip_address)->toBe('198.51.100.0')
        ->and($eventSession->identified_as_bot_at)->toBeNull();

    $this->withServerVariables([
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0',
        'HTTP_CF_IPCOUNTRY' => 'GB',
        'HTTP_CF_CONNECTING_IP' => '203.0.113.123',
    ])->post('/api/signals/collect/pageview?country_code=AU&browser=QuerySpoof', [
        'write_key' => $property->write_key,
        'consent_token' => $token,
        'session_identifier' => 'session-direct-pv',
        'path' => '/about',
        'url' => 'https://example.com/about',
        'device_type' => 'mobile',
        'browser' => 'FormSpoof',
        'country_code' => 'US',
        'is_bot' => '1',
    ])->assertAccepted();

    $pvSession = SignalSession::query()->where('session_identifier', 'session-direct-pv')->sole();
    expect($pvSession->device_type)->toBe('desktop')
        ->and($pvSession->browser)->toBe('Firefox')
        ->and($pvSession->os)->toBe('Linux')
        ->and($pvSession->country_code)->toBe('GB')
        ->and($pvSession->country_source)->toBe('cloudflare')
        ->and($pvSession->ip_address)->toBe('203.0.113.0')
        ->and($pvSession->identified_as_bot_at)->toBeNull();
});
