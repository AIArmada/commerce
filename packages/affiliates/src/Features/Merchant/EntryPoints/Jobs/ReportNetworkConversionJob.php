<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Merchant\EntryPoints\Jobs;

use AIArmada\Affiliates\Contracts\NetworkPostbackGateway;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

final class ReportNetworkConversionJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    /** @param array<string, string> $subIds */
    public function __construct(
        public readonly string $linkCode,
        public readonly string $externalReference,
        public readonly int $revenueMinor,
        public readonly CarbonImmutable $networkClickedAt,
        public readonly CarbonImmutable $occurredAt,
        public readonly ?CarbonImmutable $engineTouchAt = null,
        public readonly ?string $currency = null,
        public readonly ?string $couponCode = null,
        public readonly string $eventType = 'purchase',
        public readonly array $subIds = [],
        public readonly ?string $country = null,
        public readonly ?string $channel = null,
        public readonly ?string $device = null,
        public readonly ?int $commissionMinor = null,
        public readonly ?string $commissionCurrency = null,
        public readonly ?string $commissionEvidenceReference = null,
        public readonly ?string $networkClickId = null,
        public readonly ?string $redemptionReference = null,
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(NetworkPostbackGateway $gateway): void
    {
        $result = $gateway->report(
            linkCode: $this->linkCode,
            externalReference: $this->externalReference,
            revenueMinor: $this->revenueMinor,
            networkClickedAt: $this->networkClickedAt,
            occurredAt: $this->occurredAt,
            engineTouchAt: $this->engineTouchAt,
            currency: $this->currency,
            couponCode: $this->couponCode,
            eventType: $this->eventType,
            subIds: $this->subIds,
            country: $this->country,
            channel: $this->channel,
            device: $this->device,
            commissionMinor: $this->commissionMinor,
            commissionCurrency: $this->commissionCurrency,
            commissionEvidenceReference: $this->commissionEvidenceReference,
            networkClickId: $this->networkClickId,
            redemptionReference: $this->redemptionReference,
        );

        if ($result->ok) {
            return;
        }

        $exception = new RuntimeException($result->error ?? 'Network postback failed.');

        if (($result->status !== null && $result->status >= 500 && $result->status < 600)
            || in_array($result->status, [408, 425, 429], true)
            || ($result->status === null && $result->error === 'network transport failed')) {
            throw $exception;
        }

        $this->fail($exception);
    }
}
