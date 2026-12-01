<?php

declare(strict_types=1);

namespace AIArmada\Chip\EntryPoints\Http\Controllers;

use AIArmada\Chip\Support\ChipWebhookOwnerResolver;
use AIArmada\Chip\Webhooks\ChipWebhookPayload;
use AIArmada\Chip\Webhooks\VerifiedChipWebhookSignature;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use LogicException;
use Spatie\WebhookClient\Exceptions\InvalidConfig;
use Spatie\WebhookClient\WebhookConfigRepository;
use Spatie\WebhookClient\WebhookProcessor;
use Symfony\Component\HttpFoundation\InputBag;

class WebhookController extends Controller
{
    /**
     * Handle incoming CHIP webhook.
     */
    public function handle(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = ChipWebhookPayload::read($request);
        $eventType = $payload['event_type'] ?? 'unknown';

        $routeName = $request->route()?->getName() ?: 'chip.webhook';
        /** @var WebhookConfigRepository $configRepository */
        $configRepository = app(WebhookConfigRepository::class);
        $config = $configRepository->getConfig($routeName);

        if ($config === null) {
            throw InvalidConfig::couldNotFindConfig($routeName);
        }

        // Verify the signature before touching owner resolution so unknown
        // brand ids cannot be probed: unauthenticated callers always see 401.
        $verifiedSignature = VerifiedChipWebhookSignature::verify($request, $config);

        if ($verifiedSignature === null) {
            Log::channel(config('chip.logging.channel', 'stack'))
                ->warning('CHIP webhook signature verification failed', [
                    'event_type' => $eventType,
                ]);

            return response()->json([
                'error' => 'Invalid signature',
            ], 401);
        }

        unset($payload['__owner_type'], $payload['__owner_id']);
        $owner = null;

        if (OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled) {
            $owner = ChipWebhookOwnerResolver::resolveFromPayload($payload);

            if ($owner === null && config('chip.owner.webhook_brand_id_map', []) === []) {
                $owner = OwnerContext::resolve();
            }

            if ($owner === null) {
                Log::channel(config('chip.logging.channel', 'stack'))
                    ->warning('CHIP webhook received but no owner could be resolved for brand_id', [
                        'event_type' => $eventType,
                        'brand_id' => $payload['brand_id'] ?? null,
                    ]);

                return response()->json([
                    'error' => 'Owner resolution failed',
                ], 500);
            }

            $payload['__owner_type'] = $owner->getMorphClass();
            $payload['__owner_id'] = (string) $owner->getKey();
        }

        $request->query->replace([]);
        $request->setJson(new InputBag($payload));
        $request->replace($payload);

        $verifiedConfig = clone $config;
        $verifiedConfig->signatureValidator = $verifiedSignature;

        $processor = function () use ($request, $verifiedConfig): JsonResponse {
            $response = (new WebhookProcessor($request, $verifiedConfig))->process();

            if (! $response instanceof JsonResponse) {
                throw new LogicException('CHIP webhook response must be a JSON response.');
            }

            return $response;
        };

        if ($owner instanceof Model) {
            return OwnerContext::withOwner($owner, $processor);
        }

        $response = $processor();

        /** @var JsonResponse $response */
        return $response;
    }
}
