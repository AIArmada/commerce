<?php

declare(strict_types=1);

namespace AIArmada\Chip;

use AIArmada\Chip\Actions\DispatchChipWebhookAction;
use AIArmada\Chip\Contracts\ChipCollectTransport;
use AIArmada\Chip\Contracts\ChipCustomerDirectoryInterface;
use AIArmada\Chip\Contracts\ChipSendTransport;
use AIArmada\Chip\Drivers\ChipCollectClient;
use AIArmada\Chip\Drivers\ChipSendClient;
use AIArmada\Chip\EntryPoints\Commands\ChipHealthCheckCommand;
use AIArmada\Chip\EntryPoints\Http\Middleware\VerifyWebhookSignature;
use AIArmada\Chip\EntryPoints\Listeners\StoreWebhookData;
use AIArmada\Chip\Events\WebhookReceived;
use AIArmada\Chip\Features\Collect\EntryPoints\Commands\PruneIdempotencyStubsCommand;
use AIArmada\Chip\Features\Collect\EntryPoints\Commands\SyncChipRecordsFromApiCommand;
use AIArmada\Chip\Features\Collect\Persistence\ChipCustomerDirectory;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Commands\CleanWebhooksCommand;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Commands\RetryWebhooksCommand;
use AIArmada\Chip\Features\WebhookDelivery\Models\Webhook;
use AIArmada\Chip\Features\WebhookDelivery\Support\WebhookOwnerBatchRunner;
use AIArmada\Chip\Gateways\ChipGateway;
use AIArmada\Chip\Platform\ExtensionRegistry;
use AIArmada\Chip\Platform\FeatureCatalog;
use AIArmada\Chip\Platform\FeatureModule;
use AIArmada\Chip\Services\ChipCollectService;
use AIArmada\Chip\Services\ChipSendService;
use AIArmada\Chip\Services\WebhookEventDispatcher;
use AIArmada\Chip\Services\WebhookService;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentGatewayInterface;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\ValidatesConfiguration;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Spatie\WebhookClient\Models\WebhookCall;
use Spatie\WebhookClient\WebhookClientServiceProvider;

final class ChipServiceProvider extends PackageServiceProvider
{
    use ValidatesConfiguration;

    /** @var list<FeatureModule> */
    private array $modules = [];

    public function configurePackage(Package $package): void
    {
        $package
            ->name('chip')
            ->hasConfigFile()
            ->runsMigrations()
            ->discoversMigrations()
            ->hasCommands([
                ChipHealthCheckCommand::class,
                RetryWebhooksCommand::class,
                CleanWebhooksCommand::class,
                SyncChipRecordsFromApiCommand::class,
                PruneIdempotencyStubsCommand::class,
            ]);
    }

    public function configureWebhookRoutes(): void
    {
        if (! config('chip.webhooks.enabled', true)) {
            return;
        }

        Route::middleware(config('chip.webhooks.middleware', ['api']))
            ->group(function (): void {
                $this->loadRoutesFrom(__DIR__ . '/../routes/webhooks.php');
                $this->loadRoutesFrom(__DIR__ . '/../routes/send-webhooks.php');
            });
    }

    public function packageRegistered(): void
    {
        $this->configureSpatieWebhookClient();
        $this->registerSpatieWebhookClient();
        $this->registerServices();
        $this->registerClients();
        $this->registerGateway();
        $this->registerMiddleware();
        $this->registerActions();
        $this->registerSupport();
        $this->registerFeatureModules();
    }

    private function registerFeatureModules(): void
    {
        $catalog = FeatureCatalog::load(dirname(__DIR__), __NAMESPACE__);
        $this->app->singleton(ExtensionRegistry::class, fn ($app): ExtensionRegistry => new ExtensionRegistry($app, $catalog['extensions']));

        foreach (array_keys($catalog['features']) as $feature) {
            $module = $this->app->make(__NAMESPACE__ . '\\Features\\' . $feature . '\\FeatureModule');

            if (! $module instanceof FeatureModule) {
                throw new InvalidArgumentException('Invalid CHIP feature module: ' . $feature);
            }

            $module->register($this->app);
            $this->modules[] = $module;
        }
    }

    protected function configureSpatieWebhookClient(): void
    {
        if (! config('chip.webhooks.enabled', true)) {
            return;
        }

        if (! class_exists(WebhookCall::class)) {
            return;
        }

        $configName = 'chip.webhook';
        $configs = config('webhook-client.configs', []);

        if (! is_array($configs)) {
            $configs = [];
        }

        foreach ($configs as $existingConfig) {
            if (is_array($existingConfig) && ($existingConfig['name'] ?? null) === $configName) {
                return;
            }
        }

        $configs[] = [
            'name' => $configName,
            'signing_secret' => '',
            'signature_header_name' => 'x-signature',
            'signature_validator' => Webhooks\ChipSpatieSignatureValidator::class,
            'webhook_profile' => Webhooks\ChipWebhookProfile::class,
            'webhook_response' => Webhooks\ChipWebhookResponse::class,
            'webhook_model' => Webhook::class,
            'store_headers' => [
                'x-signature',
            ],
            'process_webhook_job' => Features\WebhookDelivery\EntryPoints\Jobs\ProcessChipWebhook::class,
        ];

        config([
            'webhook-client.configs' => $configs,
        ]);
    }

    protected function registerSpatieWebhookClient(): void
    {
        if (! class_exists(WebhookClientServiceProvider::class)) {
            return;
        }

        if (method_exists($this->app, 'getProvider') && $this->app->getProvider(WebhookClientServiceProvider::class) instanceof WebhookClientServiceProvider) {
            return;
        }

        $this->app->register(WebhookClientServiceProvider::class);
    }

    public function packageBooted(): void
    {
        $this->validateConfiguration('chip', [
            'collect.api_key',
            'collect.brand_id',
        ]);

        $this->validateWebhookBrandIdMap();
        $this->validateSendWebhookOwner();
        $this->configureWebhookRoutes();
        $this->registerEventListeners();

        foreach ($this->modules as $module) {
            $module->boot($this->app);
        }
    }

    /**
     * @return array<string>
     */
    public function provides(): array
    {
        return [
            ChipCollectService::class,
            ChipCustomerDirectory::class,
            ChipCustomerDirectoryInterface::class,
            ChipSendService::class,
            WebhookService::class,
            ChipCollectTransport::class,
            ChipSendTransport::class,
            ChipCollectClient::class,
            ChipSendClient::class,
            ChipGateway::class,
            PaymentGatewayInterface::class,
            'chip.collect',
            'chip.send',
            'chip.gateway',
        ];
    }

    protected function registerMiddleware(): void
    {
        $this->app->singleton(VerifyWebhookSignature::class, function ($app): VerifyWebhookSignature {
            return new VerifyWebhookSignature(
                $app->make(WebhookService::class)
            );
        });

        // The package webhook route relies on the Spatie signature validator;
        // hosts with custom webhook routes can opt into this middleware via
        // the alias instead of duplicating verification logic.
        $this->app->make(Router::class)->aliasMiddleware('chip.verify-webhook', VerifyWebhookSignature::class);
    }

    protected function registerEventListeners(): void
    {
        Event::listen(WebhookReceived::class, StoreWebhookData::class);
    }

    protected function registerServices(): void
    {
        $this->app->singleton(ChipCollectService::class, function ($app): ChipCollectService {
            return new ChipCollectService(
                $app->make(ChipCollectTransport::class),
                $app->make(CacheRepository::class)
            );
        });

        $this->app->singleton(ChipCustomerDirectory::class, function ($app): ChipCustomerDirectory {
            return new ChipCustomerDirectory(
                $app->make(ChipCollectService::class)
            );
        });

        $this->app->alias(ChipCustomerDirectory::class, ChipCustomerDirectoryInterface::class);

        $this->app->singleton(ChipSendService::class, function ($app): ChipSendService {
            return new ChipSendService(
                $app->make(ChipSendTransport::class)
            );
        });

        $this->app->singleton(WebhookService::class, function ($app): WebhookService {
            return new WebhookService;
        });

        $this->app->singleton(WebhookEventDispatcher::class);

        $this->app->alias(ChipCollectService::class, 'chip.collect');
        $this->app->alias(ChipSendService::class, 'chip.send');
        $this->app->alias(WebhookService::class, 'chip.webhook');
    }

    protected function registerActions(): void
    {
        $this->app->singleton(DispatchChipWebhookAction::class);
    }

    protected function registerSupport(): void
    {
        $this->app->singleton(WebhookOwnerBatchRunner::class);
    }

    protected function registerClients(): void
    {
        $this->app->singleton(ChipCollectClient::class, function (): ChipCollectClient {
            $apiKey = config('chip.collect.api_key');
            $brandId = config('chip.collect.brand_id');

            $baseUrlConfig = config('chip.collect.base_url', 'https://gate.chip-in.asia/api/v1/');
            $environment = config('chip.environment', 'sandbox');

            if (is_array($baseUrlConfig)) {
                if (! array_key_exists($environment, $baseUrlConfig)) {
                    throw new InvalidArgumentException(sprintf(
                        'CHIP Collect environment [%s] has no configured base URL.',
                        $environment,
                    ));
                }

                $baseUrl = $baseUrlConfig[$environment];
            } else {
                $baseUrl = $baseUrlConfig;
            }

            return new ChipCollectClient(
                $apiKey,
                $brandId,
                (string) $baseUrl,
                config('chip.http.timeout', 30),
                config('chip.http.retry', [
                    'attempts' => 3,
                    'delay' => 1000,
                ])
            );
        });

        $this->app->singleton(ChipSendClient::class, function (): ChipSendClient {
            $apiKey = config('chip.send.api_key');
            $apiSecret = config('chip.send.api_secret');

            $environment = config('chip.environment', 'sandbox');

            return new ChipSendClient(
                apiKey: $apiKey,
                apiSecret: $apiSecret,
                environment: $environment,
                baseUrl: $this->resolveSendBaseUrl($environment),
                timeout: config('chip.http.timeout', 30),
                retryConfig: config('chip.http.retry', [
                    'attempts' => 3,
                    'delay' => 1000,
                ])
            );
        });

        $this->app->alias(ChipCollectClient::class, ChipCollectTransport::class);
        $this->app->alias(ChipSendClient::class, ChipSendTransport::class);
    }

    private function resolveSendBaseUrl(string $environment): string
    {
        $baseUrls = config('chip.send.base_url', []);

        if (! is_array($baseUrls) || ! array_key_exists($environment, $baseUrls)) {
            throw new InvalidArgumentException(sprintf(
                'CHIP Send environment [%s] has no configured base URL.',
                $environment,
            ));
        }

        return (string) $baseUrls[$environment];
    }

    protected function registerGateway(): void
    {
        $this->app->singleton(ChipGateway::class, function ($app): ChipGateway {
            return new ChipGateway(
                $app->make(ChipCollectService::class),
                $app->make(WebhookService::class)
            );
        });

        if (! $this->app->bound(PaymentGatewayInterface::class)) {
            $this->app->bind(PaymentGatewayInterface::class, ChipGateway::class);
        }

        $this->app->alias(ChipGateway::class, 'chip.gateway');
    }

    protected function validateWebhookBrandIdMap(): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled) {
            return;
        }

        $map = config('chip.owner.webhook_brand_id_map', []);

        if (! is_array($map)) {
            throw new InvalidArgumentException(
                'Configuration error: "chip.owner.webhook_brand_id_map" must be an array.'
            );
        }

        foreach ($map as $brandId => $entry) {
            if (! is_array($entry)) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Configuration error: "chip.owner.webhook_brand_id_map[%s]" must be an array with "owner_type" and "owner_id" keys.',
                        $brandId
                    )
                );
            }

            $ownerType = $entry['owner_type'] ?? null;
            $ownerId = $entry['owner_id'] ?? null;

            if (empty($ownerType)) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Configuration error: "chip.owner.webhook_brand_id_map[%s]" must include "owner_type".',
                        $brandId
                    )
                );
            }

            if (empty($ownerId)) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Configuration error: "chip.owner.webhook_brand_id_map[%s]" must include "owner_id".',
                        $brandId
                    )
                );
            }

            if (! is_string($ownerType)) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Configuration error: "chip.owner.webhook_brand_id_map[%s][owner_type]" must be a string.',
                        $brandId
                    )
                );
            }

            if (! is_string($ownerId) && ! is_int($ownerId)) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Configuration error: "chip.owner.webhook_brand_id_map[%s][owner_id]" must be a string or integer.',
                        $brandId
                    )
                );
            }
        }
    }

    protected function validateSendWebhookOwner(): void
    {
        if (! OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled) {
            return;
        }

        $entry = config('chip.owner.send_webhook_owner', []);

        if ($entry === []) {
            return;
        }

        if (! is_array($entry)) {
            throw new InvalidArgumentException(
                'Configuration error: "chip.owner.send_webhook_owner" must be an array with "owner_type" and "owner_id" keys.'
            );
        }

        $ownerType = $entry['owner_type'] ?? null;
        $ownerId = $entry['owner_id'] ?? null;

        if (! is_string($ownerType) || $ownerType === '') {
            throw new InvalidArgumentException(
                'Configuration error: "chip.owner.send_webhook_owner" must include a non-empty "owner_type" string.'
            );
        }

        if (! is_string($ownerId) && ! is_int($ownerId)) {
            throw new InvalidArgumentException(
                'Configuration error: "chip.owner.send_webhook_owner" must include an "owner_id" string or integer.'
            );
        }
    }
}
