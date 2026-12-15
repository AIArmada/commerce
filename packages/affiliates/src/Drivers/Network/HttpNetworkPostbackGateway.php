<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Drivers\Network;

use AIArmada\Affiliates\Contracts\NetworkPostbackGateway;
use AIArmada\Affiliates\Data\NetworkPostbackResult;
use AIArmada\Affiliates\Features\Attribution\Api\AttributionDecision;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Remote-merchant client for the network conversion endpoints.
 *
 * Call {@see report()} when a network-attributed order is paid,
 * {@see adjustConversion()} when a previously reported order changes, and
 * {@see voidConversion()} when it is refunded or voided. Connection
 * details come from `affiliates.merchant` config.
 */
final class HttpNetworkPostbackGateway implements NetworkPostbackGateway
{
    /**
     * @param  array<string, string>  $subIds
     */
    public function report(
        string $linkCode,
        string $externalReference,
        int $revenueMinor,
        CarbonImmutable $networkClickedAt,
        CarbonImmutable $occurredAt,
        ?CarbonImmutable $engineTouchAt = null,
        ?string $currency = null,
        ?string $couponCode = null,
        string $eventType = 'purchase',
        array $subIds = [],
        ?string $country = null,
        ?string $channel = null,
        ?string $device = null,
        ?int $commissionMinor = null,
        ?string $commissionCurrency = null,
        ?string $commissionEvidenceReference = null,
        ?string $networkClickId = null,
        ?string $redemptionReference = null,
    ): NetworkPostbackResult {
        if (! $this->hasAttribution($linkCode, $couponCode)) {
            return new NetworkPostbackResult(false, error: 'no network attribution');
        }

        $base = mb_rtrim((string) config('affiliates.merchant.network_url'), '/');
        $site = (string) config('affiliates.merchant.site');
        $token = (string) config('affiliates.merchant.token');

        if (! $this->validBase($base) || $site === '' || $token === '') {
            return new NetworkPostbackResult(false, error: 'network merchant not configured');
        }

        $prefix = mb_trim((string) config('affiliates.merchant.prefix', 'api/affiliate-network'), '/');

        $attribution = AttributionDecision::resolve($engineTouchAt, $networkClickedAt, true);

        $payload = [
            'site' => $site,
            'link_code' => $linkCode !== '' ? $linkCode : null,
            'coupon_code' => $couponCode,
            'event_type' => $eventType,
            'external_reference' => $externalReference,
            'revenue_minor' => $revenueMinor,
            'currency' => $currency,
            'engine_touch_at' => $engineTouchAt?->toIso8601String(),
            'network_clicked_at' => $networkClickedAt->toIso8601String(),
            'occurred_at' => $occurredAt->toIso8601String(),
            'attribution_winner' => $attribution->winner,
            'attribution_decision_reason' => $attribution->reason,
        ];

        if ($networkClickId !== null) {
            $payload['network_click_id'] = $networkClickId;
        }

        if ($redemptionReference !== null) {
            $payload['redemption_reference'] = $redemptionReference;
        }

        if ($commissionMinor !== null || $commissionCurrency !== null || $commissionEvidenceReference !== null) {
            $payload['commission_minor'] = $commissionMinor;
            $payload['commission_currency'] = $commissionCurrency;
            $payload['commission_evidence_reference'] = $commissionEvidenceReference;
        }

        foreach (['country' => $country, 'channel' => $channel, 'device' => $device] as $key => $value) {
            if ($value !== null && $value !== '') {
                $payload[$key] = $value;
            }
        }

        foreach (['sub1' => 'sub_id', 'sub2' => 'sub_id_2', 'sub3' => 'sub_id_3'] as $key => $target) {
            $value = $subIds[$key] ?? null;

            if (is_string($value) && $value !== '') {
                $payload[$target] = $value;
            }
        }

        try {
            $response = Http::connectTimeout(max(1, (int) config('affiliates.merchant.connect_timeout_seconds', 3)))
                ->timeout(max(1, (int) config('affiliates.merchant.timeout_seconds', 8)))
                ->withOptions(['allow_redirects' => false])
                ->withToken($token)
                ->acceptJson()
                ->post($base . '/' . $prefix . '/conversions', $payload);

            $body = $response->json();
            $decision = is_array($body) && is_array($body['decision'] ?? null)
                && is_string($body['decision']['attribution_winner'] ?? null)
                && is_string($body['decision']['attribution_decision_reason'] ?? null)
                ? ['winner' => $body['decision']['attribution_winner'], 'reason' => $body['decision']['attribution_decision_reason']]
                : null;

            $ok = $response->successful() && is_array($body) && ($body['ok'] ?? false) === true;

            return $this->result($ok, $response->status(), $body, $decision);
        } catch (Throwable) {
            return new NetworkPostbackResult(false, error: 'network transport failed');
        }
    }

    /**
     * Correct a previously reported conversion (partial refund, price fix).
     * Idempotent on the adjustment reference.
     */
    public function adjustConversion(
        string $linkCode,
        string $externalReference,
        string $adjustmentReference,
        ?int $deltaRevenueMinor = null,
        ?int $newRevenueMinor = null,
        ?string $reason = null,
        ?string $couponCode = null,
        string $eventType = 'purchase',
        ?int $newCommissionMinor = null,
        ?string $commissionEvidenceReference = null,
    ): NetworkPostbackResult {
        if (! $this->hasAttribution($linkCode, $couponCode)) {
            return new NetworkPostbackResult(false, error: 'no network attribution');
        }

        $base = mb_rtrim((string) config('affiliates.merchant.network_url'), '/');
        $site = (string) config('affiliates.merchant.site');
        $token = (string) config('affiliates.merchant.token');

        if (! $this->validBase($base) || $site === '' || $token === '') {
            return new NetworkPostbackResult(false, error: 'network merchant not configured');
        }

        $prefix = mb_trim((string) config('affiliates.merchant.prefix', 'api/affiliate-network'), '/');

        try {
            $response = Http::connectTimeout(max(1, (int) config('affiliates.merchant.connect_timeout_seconds', 3)))
                ->timeout(max(1, (int) config('affiliates.merchant.timeout_seconds', 8)))
                ->withOptions(['allow_redirects' => false])
                ->withToken($token)
                ->acceptJson()
                ->post($base . '/' . $prefix . '/conversions/adjust', array_filter([
                    'site' => $site,
                    'link_code' => $linkCode !== '' ? $linkCode : null,
                    'coupon_code' => $couponCode,
                    'external_reference' => $externalReference,
                    'event_type' => $eventType,
                    'adjustment_reference' => $adjustmentReference,
                    'delta_revenue_minor' => $deltaRevenueMinor,
                    'new_revenue_minor' => $newRevenueMinor,
                    'new_commission_minor' => $newCommissionMinor,
                    'commission_evidence_reference' => $commissionEvidenceReference,
                    'reason' => $reason,
                ], static fn (mixed $value): bool => $value !== null));

            $body = $response->json();
            $ok = $response->successful() && is_array($body) && ($body['ok'] ?? false) === true;

            return $this->result($ok, $response->status(), $body);
        } catch (Throwable) {
            return new NetworkPostbackResult(false, error: 'network transport failed');
        }
    }

    /**
     * Retract a previously reported conversion (refund/void). Idempotent:
     * repeat calls return the already-reversed state. A 404 means the
     * network has no conversion for that link and reference.
     */
    public function voidConversion(
        string $linkCode,
        string $externalReference,
        ?string $reason = null,
        ?string $couponCode = null,
        string $eventType = 'purchase',
    ): NetworkPostbackResult {
        if (! $this->hasAttribution($linkCode, $couponCode)) {
            return new NetworkPostbackResult(false, error: 'no network attribution');
        }

        $base = mb_rtrim((string) config('affiliates.merchant.network_url'), '/');
        $site = (string) config('affiliates.merchant.site');
        $token = (string) config('affiliates.merchant.token');

        if (! $this->validBase($base) || $site === '' || $token === '') {
            return new NetworkPostbackResult(false, error: 'network merchant not configured');
        }

        $prefix = mb_trim((string) config('affiliates.merchant.prefix', 'api/affiliate-network'), '/');

        try {
            $response = Http::connectTimeout(max(1, (int) config('affiliates.merchant.connect_timeout_seconds', 3)))
                ->timeout(max(1, (int) config('affiliates.merchant.timeout_seconds', 8)))
                ->withOptions(['allow_redirects' => false])
                ->withToken($token)
                ->acceptJson()
                ->post($base . '/' . $prefix . '/conversions/void', array_filter([
                    'site' => $site,
                    'link_code' => $linkCode !== '' ? $linkCode : null,
                    'coupon_code' => $couponCode,
                    'event_type' => $eventType,
                    'external_reference' => $externalReference,
                ], static fn (mixed $value): bool => $value !== null) + ['reason' => $reason]);

            $body = $response->json();
            $ok = $response->successful() && is_array($body) && ($body['ok'] ?? false) === true;

            return $this->result($ok, $response->status(), $body);
        } catch (Throwable) {
            return new NetworkPostbackResult(false, error: 'network transport failed');
        }
    }

    /**
     * @param  array{winner: string, reason: string}|null  $decision
     */
    private function result(bool $ok, int $status, mixed $body, ?array $decision = null): NetworkPostbackResult
    {
        $body = is_array($body) ? $body : null;
        $conversion = is_array($body['conversion'] ?? null) ? $body['conversion'] : [];
        $legStatus = $conversion['status'] ?? null;
        $duplicate = $body['duplicate'] ?? null;

        return new NetworkPostbackResult(
            ok: $ok,
            status: $status,
            decision: $ok ? $decision : null,
            legStatus: $ok && is_string($legStatus) ? $legStatus : null,
            duplicate: is_bool($duplicate) ? $duplicate : null,
            body: $body,
            error: $ok ? null : 'network responded ' . $status,
        );
    }

    private function validBase(string $base): bool
    {
        $parts = parse_url($base);

        return is_array($parts) && mb_strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && isset($parts['host']) && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment']);
    }

    private function hasAttribution(string $linkCode, ?string $couponCode): bool
    {
        return mb_trim($linkCode) !== '' || ($couponCode !== null && mb_trim($couponCode) !== '');
    }
}
