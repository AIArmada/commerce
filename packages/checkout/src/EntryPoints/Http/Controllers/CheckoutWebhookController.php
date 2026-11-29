<?php

declare(strict_types=1);

namespace AIArmada\Checkout\EntryPoints\Http\Controllers;

use AIArmada\Checkout\Support\CheckoutWebhookRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Spatie\WebhookClient\WebhookConfig;
use Spatie\WebhookClient\WebhookProcessor;

final class CheckoutWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $name = $request->route()?->getName();

        if ($name === 'checkout.webhook.gateway') {
            $gateway = $request->route('gateway');
            $definitions = app(CheckoutWebhookRegistry::class)->definitions();
            $name = is_string($gateway) ? ($definitions[$gateway]['config'] ?? null) : null;
        }

        abort_unless(is_string($name), 404);

        $definition = null;
        $configs = config('webhook-client.configs', []);

        foreach (is_array($configs) ? $configs : [] as $candidate) {
            if (is_array($candidate) && ($candidate['name'] ?? null) === $name) {
                $definition = $candidate;

                break;
            }
        }

        abort_unless(is_array($definition), 404);

        $config = new WebhookConfig($definition);

        // Provider payloads do not establish a trusted checkout owner.
        // Keep query parameters intact so the signature validator rejects them.
        $request->request->remove('__owner_type');
        $request->request->remove('__owner_id');
        $request->json()->remove('__owner_type');
        $request->json()->remove('__owner_id');

        $response = (new WebhookProcessor($request, $config))->process();

        /** @var JsonResponse $response */
        return $response;
    }
}
