<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsBrowserFixtureServiceProvider;
use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsPanelUser;
use AIArmada\Commerce\Tests\FilamentSignals\Fixtures\SignalsTestPanelProvider;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\SupportServiceProvider;
use AIArmada\FilamentSignals\FilamentSignalsServiceProvider;
use AIArmada\Signals\Features\Ingestion\Actions\IngestSignalEvent;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Reporting\Actions\ProcessSignalProjections;
use AIArmada\Signals\SignalsServiceProvider;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Carbon\CarbonImmutable;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider as FilamentSupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\Foundation\Application;

$root = dirname(__DIR__, 3);

if (getenv('SIGNALS_PANEL_BROWSER') !== '1' || getenv('DB_DATABASE') !== 'signals_panel_ci') {
    throw new RuntimeException('Run this fixture only with its isolated test database.');
}

if (PHP_SAPI === 'cli-server') {
    $public = realpath($_SERVER['DOCUMENT_ROOT']);
    $requested = realpath($public . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

    if ($requested !== false && str_starts_with($requested, $public . DIRECTORY_SEPARATOR) && is_file($requested)) {
        return false;
    }
}

require $root . '/vendor/autoload.php';

$app = Application::create(options: ['extra' => [
    'dont-discover' => ['*'],
    'providers' => [
        BladeIconsServiceProvider::class,
        BladeHeroiconsServiceProvider::class,
        LivewireServiceProvider::class,
        FilamentSupportServiceProvider::class,
        ActionsServiceProvider::class,
        SchemasServiceProvider::class,
        FormsServiceProvider::class,
        InfolistsServiceProvider::class,
        NotificationsServiceProvider::class,
        TablesServiceProvider::class,
        WidgetsServiceProvider::class,
        FilamentServiceProvider::class,
        SupportServiceProvider::class,
        SignalsServiceProvider::class,
        FilamentSignalsServiceProvider::class,
        SignalsBrowserFixtureServiceProvider::class,
        SignalsTestPanelProvider::class,
    ],
]]);

if (PHP_SAPI === 'cli-server') {
    $app->handleRequest(Request::capture());

    return;
}

try {
    $password = getenv('SIGNALS_PANEL_PASSWORD');
    if (! is_string($password) || mb_strlen($password) < 16) {
        throw new RuntimeException('A generated fixture password is required.');
    }

    $status = Artisan::call('migrate', [
        '--path' => [$root . '/tests/database/migrations/fixtures/users', $root . '/packages/signals/database/migrations'],
        '--realpath' => true,
        '--force' => true,
    ]);
    if ($status !== 0) {
        throw new RuntimeException(Artisan::output());
    }

    $operator = SignalsPanelUser::query()->create(['name' => 'Reporting operator', 'email' => 'reporting-operator@example.test', 'password' => Hash::make($password)]);
    OwnerContext::withOwner($operator, function (): void {
        $property = TrackedProperty::query()->create(['name' => 'Decision property', 'slug' => 'decision-property', 'currency' => 'MYR']);
        $token = app(ManageSignalConsent::class)->grant($property->id, 'panel-subject', ['analytics'], CarbonImmutable::now()->addDay());

        foreach (['/decision-evidence', '/pricing', '/checkout'] as $path) {
            app(IngestSignalEvent::class)->handle($property, [
                'consent_token' => $token,
                'event_name' => 'page_view',
                'event_category' => 'page_view',
                'session_identifier' => 'panel-session',
                'anonymous_id' => 'panel-subject',
                'path' => $path,
            ], false);
        }

        app(ProcessSignalProjections::class)->run();
    });

    if (Artisan::call('filament:assets') !== 0) {
        throw new RuntimeException(Artisan::output());
    }
} catch (Throwable $exception) {
    fwrite(STDERR, (string) $exception . PHP_EOL);

    exit(1);
}
