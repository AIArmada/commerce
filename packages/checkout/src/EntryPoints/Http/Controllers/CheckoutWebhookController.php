<?php

declare(strict_types=1);

namespace AIArmada\Checkout\EntryPoints\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Spatie\WebhookClient\WebhookConfig;
use Spatie\WebhookClient\WebhookProcessor;

final class CheckoutWebhookController extends Controller
{
    public function __invoke(Request $request, WebhookConfig $config): JsonResponse
    {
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
