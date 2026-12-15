<?php

declare(strict_types=1);

use AIArmada\Affiliates\AffiliatesServiceProvider;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaims;
use AIArmada\Commerce\Tests\FilamentAffiliates\Fixtures\AffiliateEvidenceBrowserFixtureServiceProvider;
use AIArmada\Commerce\Tests\FilamentAffiliates\Fixtures\AffiliateEvidencePanelUser;
use AIArmada\Commerce\Tests\FilamentAffiliates\Fixtures\AffiliateEvidenceTestPanelProvider;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\SupportServiceProvider;
use AIArmada\FilamentAffiliates\FilamentAffiliatesServiceProvider;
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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\Foundation\Application;

$root = dirname(__DIR__, 3);

if (getenv('AFFILIATE_EVIDENCE_BROWSER') !== '1' || getenv('DB_DATABASE') !== 'affiliate_evidence_ci') {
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
        AffiliatesServiceProvider::class,
        FilamentAffiliatesServiceProvider::class,
        AffiliateEvidenceBrowserFixtureServiceProvider::class,
        AffiliateEvidenceTestPanelProvider::class,
    ],
]]);

if (PHP_SAPI === 'cli-server') {
    $app->handleRequest(Request::capture());

    return;
}

try {
    $password = getenv('AFFILIATE_EVIDENCE_PASSWORD');
    if (! is_string($password) || mb_strlen($password) < 16) {
        throw new RuntimeException('A generated fixture password is required.');
    }

    $status = Artisan::call('migrate', [
        '--path' => [
            $root . '/tests/database/migrations/fixtures/users',
            $root . '/packages/affiliates/database/migrations/2002_06_01_000036_create_affiliate_conversion_evidence_claims_table.php',
            $root . '/packages/affiliates/database/migrations/2002_06_01_000037_create_affiliate_conversion_evidence_claim_events_table.php',
            $root . '/packages/affiliates/database/migrations/2002_06_01_000040_create_affiliate_conversion_evidence_claim_notifications_table.php',
        ],
        '--realpath' => true,
        '--force' => true,
    ]);
    if ($status !== 0) {
        throw new RuntimeException(Artisan::output());
    }

    foreach (['reviewer@example.test' => 'own-invoice', 'other-reviewer@example.test' => 'foreign-invoice', 'denied@example.test' => null] as $email => $invoice) {
        $operator = AffiliateEvidencePanelUser::query()->create(['name' => $email, 'email' => $email, 'password' => Hash::make($password)]);

        if ($invoice === null) {
            continue;
        }

        Auth::setUser($operator);
        OwnerContext::withOwner($operator, function () use ($invoice): void {
            app(ConversionEvidenceClaims::class)->submit('merchant-1', $invoice, 'service_paid', 5000, 'MYR', 'opaque-receipt', 'browser-fixture', CarbonImmutable::now()->addDay());
        });
    }

    if (Artisan::call('filament:assets') !== 0) {
        throw new RuntimeException(Artisan::output());
    }
} catch (Throwable $exception) {
    fwrite(STDERR, (string) $exception . PHP_EOL);

    exit(1);
}
