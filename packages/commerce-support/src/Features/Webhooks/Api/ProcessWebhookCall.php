<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

use Closure;
use Throwable;

interface ProcessWebhookCall
{
    /**
     * @param  Closure(string, array<string, mixed>): void  $processEvent
     * @param  (Closure(array<string, mixed>): string)|null  $extractEventType
     * @param  (Closure(array<string, mixed>): (string|null))|null  $extractEventId
     * @param  (Closure(array<string, mixed>): array{0: string|null, 1: string|null})|null  $extractOwner
     * @param  (Closure(WebhookCallRecord, string, array<string, mixed>): array<string, mixed>)|null  $claimAttributes
     * @param  (Closure(?Throwable, float): array<string, mixed>)|null  $outcomeAttributes
     */
    public function process(
        int $webhookCallId,
        Closure $processEvent,
        ?Closure $extractEventType = null,
        ?Closure $extractEventId = null,
        ?Closure $extractOwner = null,
        ?Closure $claimAttributes = null,
        ?Closure $outcomeAttributes = null,
    ): void;
}
