<?php

declare(strict_types=1);

namespace AIArmada\Chip\Actions;

use AIArmada\Chip\Data\WebhookResult;
use AIArmada\Chip\Support\ChipOwnerTuple;
use AIArmada\Chip\Support\ChipWebhookOwnerResolver;
use AIArmada\Chip\Webhooks\WebhookEnricher;
use AIArmada\Chip\Webhooks\WebhookRouter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Database\Eloquent\Model;

class DispatchChipWebhookAction
{
    public function __construct(
        private readonly WebhookEnricher $enricher,
        private readonly WebhookRouter $router,
    ) {}

    /** @param array<string, mixed> $payload */
    public function execute(string $event, array $payload, ?Model $owner = null): WebhookResult
    {
        $resolvedOwner = $owner ?? OwnerContext::resolve();

        if ($resolvedOwner === null) {
            $resolvedOwner = ChipOwnerTuple::resolveFromPayload($payload)
                ?? ChipWebhookOwnerResolver::resolveFromPayload($payload);
        }

        if (OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled && $resolvedOwner === null && ! OwnerContext::isExplicitGlobal()) {
            return WebhookResult::failed('Webhook dispatch requires an explicit owner context.');
        }

        $executor = fn (): WebhookResult => $this->router->route($event, $this->enricher->enrich($event, $payload));

        if ($resolvedOwner instanceof Model) {
            return OwnerContext::withOwner($resolvedOwner, $executor);
        }

        return $executor();
    }
}
