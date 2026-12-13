<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentSignals\Fixtures;

use AIArmada\FilamentSignals\FilamentSignalsPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

final class SignalsTestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        if (getenv('SIGNALS_PANEL_BROWSER') === '1') {
            $panel->theme('/signals-panel.css');
        }

        return $panel->default()->id('signals-test')->path('signals-test')->login()
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class])
            ->plugin(FilamentSignalsPlugin::make());
    }
}
