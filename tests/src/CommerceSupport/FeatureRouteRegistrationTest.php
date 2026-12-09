<?php

declare(strict_types=1);

use AIArmada\Affiliates\EntryPoints\Http\Middleware\EnsureApiAuthorized;
use AIArmada\CommerceSupport\Middleware\NeedsOwner;
use AIArmada\Signals\Features\Ingestion\EntryPoints\Http\Middleware\VerifyTrustedSignalSignature;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;

it('preserves feature route registration contracts', function (bool $ownerEnabled): void {
    config([
        'affiliate-network.postbacks.enabled' => true,
        'affiliate-network.postbacks.prefix' => 'custom/network',
        'affiliate-network.postbacks.middleware' => ['api', 'throttle:60,1'],
        'affiliates.api.enabled' => true,
        'affiliates.api.prefix' => 'custom/affiliates',
        'affiliates.api.middleware' => ['api'],
        'affiliates.owner.enabled' => $ownerEnabled,
        'jnt.webhooks.enabled' => true,
        'jnt.webhooks.route' => 'custom/hooks/{channel}',
        'jnt.webhooks.middleware' => ['api'],
        'signals.http.prefix' => 'custom/signals',
        'signals.http.middleware' => ['api'],
        'signals.http.tracker_script' => 'custom.js',
    ]);

    $original = Route::getFacadeRoot();
    $router = new Router(app('events'), app());
    Route::swap($router);

    try {
        $files = [
            'affiliate-network/src/Features/Ledger/Routes/api.php',
            'affiliates/src/Features/Identity/Routes/api.php',
            'affiliates/src/Features/Programs/Routes/api.php',
            'authz/src/Features/Impersonation/Routes/web.php',
            'docs/src/Features/Delivery/Routes/web.php',
            'jnt/src/Features/Tracking/Routes/webhooks.php',
            'jnt/src/Features/Waybills/Routes/web.php',
            'shipping/src/Features/Shipments/Routes/web.php',
            'signals/src/Features/Browser/Routes/api.php',
            'signals/src/Features/Ingestion/Routes/api.php',
        ];

        foreach ($files as $file) {
            require dirname(__DIR__, 3) . '/packages/' . $file;
        }

        $affiliateMiddleware = ['api', EnsureApiAuthorized::class];

        if ($ownerEnabled) {
            $affiliateMiddleware[] = NeedsOwner::class;
        }

        $expected = [
            'affiliate-network.conversions.report' => ['POST', 'custom/network/conversions', ['api', 'throttle:60,1']],
            'affiliate-network.conversions.void' => ['POST', 'custom/network/conversions/void', ['api', 'throttle:60,1']],
            'affiliate-network.conversions.adjust' => ['POST', 'custom/network/conversions/adjust', ['api', 'throttle:60,1']],
            'affiliates.api.summary' => ['GET', 'custom/affiliates/{code}/summary', $affiliateMiddleware],
            'affiliates.api.links' => ['POST', 'custom/affiliates/{code}/links', $affiliateMiddleware],
            'affiliates.api.creatives' => ['GET', 'custom/affiliates/{code}/creatives', $affiliateMiddleware],
            'affiliates.api.programs.index' => ['GET', 'custom/affiliates/programs', $affiliateMiddleware],
            'affiliates.api.programs.catalog' => ['GET', 'custom/affiliates/programs/{id}/catalog', $affiliateMiddleware],
            'affiliates.api.programs.join' => ['POST', 'custom/affiliates/{code}/programs/{id}/join', $affiliateMiddleware],
            'affiliates.api.programs.membership' => ['GET', 'custom/affiliates/{code}/programs/{id}/membership', $affiliateMiddleware],
            'authz.leave-impersonation' => ['POST', 'authz/leave-impersonation', ['web', 'auth']],
            'docs.track.open' => ['GET', 'docs/track/open/{token}', ['web', 'throttle:60,1,docs-track']],
            'docs.track.click' => ['GET', 'docs/track/click/{token}', ['web', 'throttle:60,1,docs-track']],
            'docs.share.show' => ['GET', 'docs/share/{token}', ['web', 'throttle:60,1,docs-share-show']],
            'docs.share.pdf' => ['GET', 'docs/share/{token}/pdf', ['web', 'throttle:10,1,docs-share-pdf']],
            'jnt.webhooks.status' => ['POST', 'custom/hooks/{channel}', ['api']],
            'jnt.awb.show' => ['GET', 'jnt/awb/{orderId}', ['web']],
            'shipping.labels.show' => ['GET', 'shipping/labels/{trackingNumber}', ['web', 'auth', 'signed']],
            'signals.tracker.script' => ['GET', 'custom/signals/custom.js', ['api']],
            'signals.collect.identify' => ['POST', 'custom/signals/collect/identify', ['api', 'throttle:signals-collect']],
            'signals.collect.browser-event' => ['POST', 'custom/signals/collect/browser-event', ['api', 'throttle:signals-collect']],
            'signals.collect.pageview' => ['POST', 'custom/signals/collect/pageview', ['api', 'throttle:signals-collect']],
            'signals.collect.geo' => ['POST', 'custom/signals/collect/geo', ['api', 'throttle:signals-collect']],
            'signals.collect.server-outcome' => ['POST', 'custom/signals/collect/server-outcome', ['api', VerifyTrustedSignalSignature::class]],
        ];

        $actual = [];

        foreach ($router->getRoutes()->getRoutes() as $route) {
            expect($route->methods())->toBe($route->methods()[0] === 'GET' ? ['GET', 'HEAD'] : ['POST']);
            $actual[$route->getName()] = [$route->methods()[0], $route->uri(), $route->middleware()];
        }

        expect($actual)->toBe($expected);
    } finally {
        Route::swap($original);
    }
})->with([false, true]);
