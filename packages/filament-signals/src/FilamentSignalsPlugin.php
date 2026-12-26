<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals;

use AIArmada\FilamentSignals\Contracts\AdminPanelContribution;
use AIArmada\FilamentSignals\Contracts\WorkspaceNavigation;
use AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Http\HeatmapSnapshotController;
use AIArmada\FilamentSignals\Http\Middleware\ConfigureFilamentSignalsRequest;
use Filament\Contracts\Plugin;
use Filament\Panel;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;

final class FilamentSignalsPlugin implements Plugin
{
    public static function make(): static
    {
        return app(self::class);
    }

    public static function get(): static
    {
        /** @var static $plugin */
        $plugin = filament(app(self::class)->getId());

        return $plugin;
    }

    public function getId(): string
    {
        return 'filament-signals';
    }

    public function register(Panel $panel): void
    {
        $pages = [];
        $resources = [];

        foreach (app()->tagged(AdminPanelContribution::class) as $contribution) {
            if ($contribution instanceof AdminPanelContribution) {
                $pages += $contribution->pages();
                $resources += $contribution->resources();
            }
        }

        ksort($pages);
        ksort($resources);

        $registered = [...$pages, ...$resources];

        $panel
            ->renderHook(PanelsRenderHook::PAGE_START, static fn (): View => view('filament-signals::partials.navigation', app(WorkspaceNavigation::class)->items($pages, $resources)), scopes: $registered)
            ->middleware([ConfigureFilamentSignalsRequest::class], isPersistent: true)
            ->authenticatedTenantRoutes(static function (): void {
                Route::get('filament-signals/heatmap-snapshots/{snapshot}', HeatmapSnapshotController::class)
                    ->middleware('signed')
                    ->name('filament-signals.heatmap-snapshot');
            })
            ->pages(array_values($pages))
            ->resources(array_values($resources));
    }

    public function boot(Panel $panel): void {}
}
