<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Browser\EntryPoints\Http\Middleware;

use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Support\Http\SignalsBrowserContextManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class BootstrapSignalsBrowserContext
{
    public function __construct(
        private readonly SignalsBrowserContextManager $browserContextManager,
        private readonly BrowserPropertyResolver $properties,
        private readonly ConsentRead $consent,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('signals.integrations.browser.enabled', false)) {
            /** @var Response $response */
            $response = $next($request);

            return $response;
        }

        $property = $this->properties->resolve();

        if ($property === null || ! $this->consent->allows($property->id)) {
            return $next($request);
        }

        $context = $this->browserContextManager->resolveOrCreate($request);

        /** @var Response $response */
        $response = $next($request);

        // The host may withdraw consent during request handling.
        if (app(ConsentRead::class)->allows($property->id)) {
            $this->browserContextManager->queueCookies($response, $context);
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
