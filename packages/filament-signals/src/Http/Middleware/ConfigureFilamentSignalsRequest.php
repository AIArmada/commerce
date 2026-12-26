<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Http\Middleware;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Signals\Support\Http\SignalsBrowserContextManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ConfigureFilamentSignalsRequest
{
    public function __construct(
        private SignalsBrowserContextManager $browserContextManager,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ((bool) config('filament-signals.features.exclude_panel_from_browser_tracking', true)) {
            $this->browserContextManager->suppress($request);

            // Livewire replays persistent panel middleware against a duplicated
            // route request during component updates. Suppress the live request
            // as well so the browser-bootstrap middleware that already ran on it
            // does not queue Signals cookies or inject tracker markup.
            if (app()->bound('request')) {
                $currentRequest = app('request');

                if ($currentRequest !== $request) {
                    $this->browserContextManager->suppress($currentRequest);
                }
            }
        }

        if (! OwnerScopeConfigFactory::fromGlobal()->enabled
            && ! OwnerScopeConfigFactory::fromConfig('signals.owner')->enabled
            && ! OwnerContext::hasOverride()
            && OwnerContext::resolve() === null) {
            OwnerContext::setForRequest(null);
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
