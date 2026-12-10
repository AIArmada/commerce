<?php

declare(strict_types=1);

use AIArmada\Chip\ChipServiceProvider;
use AIArmada\Chip\Contracts\ChipCollectTransport;
use AIArmada\Chip\Contracts\ChipSendTransport;
use AIArmada\Chip\Drivers\ChipCollectClient;
use AIArmada\Chip\Drivers\ChipSendClient;
use AIArmada\Chip\EntryPoints\Http\Middleware\VerifyWebhookSignature;
use AIArmada\Chip\Exceptions\ChipApiException;
use AIArmada\Chip\Gateways\ChipWebhookHandler;
use AIArmada\Chip\Services\ChipCollectService;
use AIArmada\Chip\Services\ChipSendService;
use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookProviderRegistry;
use AIArmada\CommerceSupport\Features\Webhooks\Queries\InMemoryWebhookProviderRegistry;
use AIArmada\CommerceSupport\Features\Webhooks\Queries\WebhookCallQueries;
use Illuminate\Support\Facades\Route;

describe('Package bootstrap', function (): void {
    it('resolves the CHIP transport contracts to the registered drivers', function (): void {
        config([
            'chip.collect.api_key' => 'test',
            'chip.collect.brand_id' => 'test',
            'chip.send.api_key' => 'test',
            'chip.send.api_secret' => 'test',
        ]);

        expect(app(ChipCollectTransport::class))->toBeInstanceOf(ChipCollectClient::class)
            ->and(app(ChipSendTransport::class))->toBeInstanceOf(ChipSendClient::class);
    });

    it('boots the CHIP provider and resolves webhook handlers without configured credentials', function (bool $console): void {
        config([
            'chip.collect.api_key' => null,
            'chip.collect.brand_id' => null,
            'chip.send.api_key' => null,
            'chip.send.api_secret' => null,
        ]);

        $application = app();
        $originalEnvironment = $application->environment();
        $consoleProperty = new ReflectionProperty($application, 'isRunningInConsole');
        $originalConsole = $consoleProperty->getValue($application);

        try {
            $application->instance('env', 'production');
            $consoleProperty->setValue($application, $console);

            foreach ([ChipCollectClient::class, ChipSendClient::class, ChipCollectService::class, ChipSendService::class] as $service) {
                $application->forgetInstance($service);
            }

            $provider = $application->getProvider(ChipServiceProvider::class);
            expect($provider)->toBeInstanceOf(ChipServiceProvider::class);
            $provider->packageBooted();

            $collect = app(ChipCollectTransport::class);
            $send = app(ChipSendTransport::class);

            expect($collect)->toBeInstanceOf(ChipCollectClient::class)
                ->and($send)->toBeInstanceOf(ChipSendClient::class)
                ->and(app(ChipWebhookHandler::class))->toBeInstanceOf(ChipWebhookHandler::class);

            expect(fn () => $collect->assertConfigured())->toThrow(ChipApiException::class);
            expect(fn () => $send->assertConfigured())->toThrow(ChipApiException::class);
        } finally {
            $application->instance('env', $originalEnvironment);
            $consoleProperty->setValue($application, $originalConsole);
        }
    })->with([true, false]);

    it('allows either transport to be configured independently', function (?string $collectKey, ?string $sendKey, ?string $sendSecret): void {
        config([
            'chip.collect.api_key' => $collectKey,
            'chip.collect.brand_id' => null,
            'chip.send.api_key' => $sendKey,
            'chip.send.api_secret' => $sendSecret,
        ]);

        app()->forgetInstance(ChipCollectClient::class);
        app()->forgetInstance(ChipSendClient::class);

        $collect = app(ChipCollectTransport::class);
        $send = app(ChipSendTransport::class);

        if ($collectKey === null) {
            expect(fn () => $collect->assertConfigured())->toThrow(ChipApiException::class);
            expect(fn () => $send->assertConfigured())->not->toThrow(ChipApiException::class);
        } else {
            expect(fn () => $collect->assertConfigured())->not->toThrow(ChipApiException::class);
            expect(fn () => $send->assertConfigured())->toThrow(ChipApiException::class);
        }
    })->with([
        ['collect-key', null, null],
        [null, 'send-key', 'send-secret'],
    ]);

    it('configures the CHIP webhook row through the shared webhook model', function (): void {
        $this->app->singletonIf(WebhookProviderRegistry::class, InMemoryWebhookProviderRegistry::class);
        $this->app->bind(ReadWebhookCalls::class, WebhookCallQueries::class);
        config(['webhook-client.configs' => []]);

        $provider = new ChipServiceProvider(app());

        $method = new ReflectionMethod($provider, 'configureSpatieWebhookClient');
        $method->setAccessible(true);
        $method->invoke($provider);

        $chipConfig = collect(config('webhook-client.configs'))
            ->firstWhere('name', 'chip.webhook');

        expect($chipConfig)->toBeArray()
            ->and($chipConfig['webhook_model'])->toBe(app(ReadWebhookCalls::class)->modelClass());
    });

    it('registers the package webhook route without signature middleware', function (): void {
        $route = Route::getRoutes()->getByName('chip.webhook');

        expect($route)->not->toBeNull();
        expect($route?->uri())->toBe(mb_ltrim((string) config('chip.webhooks.route'), '/'));
        expect($route?->gatherMiddleware())->not->toContain(VerifyWebhookSignature::class);
    });

    it('preserves unrelated webhook-client configs when registering chip webhook config', function (): void {
        config()->set('webhook-client.configs', [
            [
                'name' => 'existing.webhook',
                'signature_header_name' => 'x-existing-signature',
            ],
        ]);

        $provider = new ChipServiceProvider(app());

        $method = new ReflectionMethod($provider, 'configureSpatieWebhookClient');
        $method->setAccessible(true);
        $method->invoke($provider);

        $configs = config('webhook-client.configs');

        expect($configs)->toBeArray()
            ->and(collect($configs)->pluck('name')->all())
            ->toContain('existing.webhook', 'chip.webhook');
    });
});
