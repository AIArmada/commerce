<?php

declare(strict_types=1);

namespace AIArmada\Chip\Gateways;

use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Enums\WebhookEventType;
use AIArmada\Chip\Services\ChipCollectService;
use AIArmada\Chip\Services\WebhookService;
use AIArmada\Chip\Support\ChipPaymentStatusMapper;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentIntentInterface;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookHandlerInterface;
use AIArmada\CommerceSupport\Contracts\Payment\WebhookPayload;
use AIArmada\CommerceSupport\Data\WebhookRequestData;
use AIArmada\CommerceSupport\Exceptions\WebhookVerificationException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

/**
 * CHIP webhook handler implementing the universal WebhookHandlerInterface.
 */
final class ChipWebhookHandler implements WebhookHandlerInterface
{
    public function __construct(
        private WebhookService $webhookService,
        private ChipCollectService $collectService,
    ) {}

    public function verifyWebhook(WebhookRequestData $request): bool
    {
        try {
            $transportRequest = Request::create('/webhook', 'POST', [], [], [], [], $request->body);
            $transportRequest->headers->replace($request->headers);
            $transportRequest->headers->remove('X-Signature');
            $signature = $request->header('X-Signature');

            if ($signature !== null) {
                $transportRequest->headers->set('X-Signature', $signature);
            }

            return $this->webhookService->verifySignature($transportRequest);
        } catch (\AIArmada\Chip\Exceptions\WebhookVerificationException $e) {
            throw new WebhookVerificationException(
                message: $e->getMessage(),
                gatewayName: 'chip'
            );
        }
    }

    public function parseWebhook(WebhookRequestData $request): WebhookPayload
    {
        $data = $this->webhookService->parsePayload($request->body);
        $eventType = $this->eventTypeFromPayload($data);

        if (WebhookEventType::tryFrom($eventType) === null) {
            throw new InvalidArgumentException('CHIP webhook payload contains an unsupported event_type.');
        }

        $status = ChipPaymentStatusMapper::mapWebhook(
            is_string($data['status'] ?? null) ? $data['status'] : null,
            $eventType,
        );
        $paymentId = $this->resolvePurchaseIdFromWebhook($data) ?? (is_string($data['id'] ?? null) ? $data['id'] : '');
        $amount = data_get($data, 'purchase.total') ?? data_get($data, 'payment.amount');
        $currency = data_get($data, 'purchase.currency') ?? data_get($data, 'payment.currency');
        $metadata = data_get($data, 'purchase.metadata');
        $eventId = $data['event_id'] ?? $data['id'] ?? null;

        return new WebhookPayload(
            eventType: $eventType,
            paymentId: $paymentId,
            status: $status,
            reference: is_string($data['reference'] ?? null) ? $data['reference'] : null,
            gatewayName: 'chip',
            occurredAt: isset($data['updated_on'])
                ? CarbonImmutable::createFromTimestamp($data['updated_on'])
                : CarbonImmutable::now(),
            rawData: $data,
            amount: is_int($amount) ? $amount : (is_numeric($amount) ? (int) $amount : null),
            currency: is_string($currency) && $currency !== '' ? mb_strtoupper(mb_trim($currency)) : null,
            eventId: is_scalar($eventId) && (string) $eventId !== '' ? (string) $eventId : null,
            metadata: is_array($metadata) ? $metadata : [],
        );
    }

    public function getEventType(WebhookRequestData $request): string
    {
        $payload = json_decode($request->body, true);

        if (! is_array($payload)) {
            return 'unknown';
        }

        return $this->eventTypeFromPayload($payload);
    }

    /**
     * @return array<int, string>
     */
    public function getSignatureHeaders(): array
    {
        return ['x-signature'];
    }

    /** @param  array<string, mixed>  $payload */
    private function eventTypeFromPayload(array $payload): string
    {
        $eventType = $payload['event_type'] ?? null;

        if (is_string($eventType) && $eventType !== '') {
            return $eventType;
        }

        return 'unknown';
    }

    public function isPaymentEvent(WebhookRequestData $request): bool
    {
        $eventType = WebhookEventType::tryFrom($this->getEventType($request));

        return $eventType?->isPurchaseEvent() === true || $eventType?->isPaymentEvent() === true;
    }

    public function getPaymentFromWebhook(WebhookRequestData $request): ?PaymentIntentInterface
    {
        $payload = json_decode($request->body, true);

        if (! is_array($payload) || ! isset($payload['id'])) {
            return null;
        }

        $eventType = WebhookEventType::tryFrom($this->eventTypeFromPayload($payload));
        $type = $payload['type'] ?? null;

        if ($eventType === null || ! in_array($type, ['purchase', 'payment'], true)) {
            return null;
        }

        if ($eventType->isPurchaseEvent() && $type !== 'purchase') {
            return null;
        }

        if ($eventType->isPaymentEvent() && $type !== 'payment') {
            return null;
        }

        if (! $eventType->isPurchaseEvent() && ! $eventType->isPaymentEvent()) {
            return null;
        }

        try {
            $purchaseId = $this->resolvePurchaseIdFromWebhook($payload);

            if ($purchaseId !== null) {
                $purchase = $this->collectService->getPurchase($purchaseId);

                return new ChipPaymentIntent($purchase);
            }

            if ($eventType->isPurchaseEvent()) {
                return new ChipPaymentIntent(PurchaseData::from($payload));
            }

            return null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolvePurchaseIdFromWebhook(array $payload): ?string
    {
        if (($payload['type'] ?? null) === 'payment' && data_get($payload, 'related_to.type') === 'purchase') {
            $purchaseId = data_get($payload, 'related_to.id');

            return is_string($purchaseId) && $purchaseId !== '' ? $purchaseId : null;
        }

        return null;
    }
}
