---
title: Network Merchant SDK
---

# Network Merchant SDK

Merchant stores that sell through an affiliate-network marketplace use two
small pieces instead of hand-rolled HTTP:

```php
use AIArmada\Affiliates\Features\Merchant\Api\MerchantReferralReader;
use AIArmada\Affiliates\Contracts\NetworkPostbackGateway;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;

// 1. Register the affiliates.network_referral middleware on session-enabled routes.
// 2. Read both touch instants when the paid order is reported.
$referral = app(MerchantReferralReader::class)->read($request->session());

if ($referral !== null) {
    $engineTouchAt = app(CartConversionRecording::class)->attributionTouchFor($cart);

    $result = app(NetworkPostbackGateway::class)->report(
        $referral->linkCode,
        (string) $order->number,
        (int) $order->total_minor,
        $referral->clickedAt,
        $occurredAt,
        $engineTouchAt,
        (string) $order->currency,
        subIds: $referral->subIds,
        networkClickId: $referral->clickId,
    );

    $decision = $result->decision;

    if ($result->ok && ($decision['winner'] ?? null) === 'network') {
        $engineConversion = AffiliateConversion::query()
            ->where('external_reference', (string) $order->number)
            ->first();

        if ($engineConversion instanceof AffiliateConversion) {
            app(ConversionAdministration::class)->voidConversion((string) $engineConversion->getKey(), 'network_attribution_won');
        }
    }
}
```

```env
AFFILIATE_NETWORK_URL=https://network.example
AFFILIATE_NETWORK_SITE=merchant.example
AFFILIATE_NETWORK_TOKEN=<site catalog token>
AFFILIATE_NETWORK_AUTO_REGISTER_MIDDLEWARE=false
AFFILIATE_NETWORK_MIDDLEWARE_GROUP=web
```

`CaptureNetworkReferral` stores the code at the configured session key
(`affiliate_network.link_code` by default) and the server-observed instant at
`{session_key}_clicked_at`. `report()` requires that click instant and accepts
the optional engine touch as a `CarbonImmutable`; pass `null` when the engine
has no attribution. It returns a `NetworkPostbackResult` with `ok`, `status`, `decision`, `legStatus`,
`duplicate`, `body`, and `error` properties. `decision` is `{winner, reason}`
on a successful decision. Optional named `country`, `channel`, and `device`
arguments send restriction context to the network. The client fails closed
when unconfigured. The referral query parameter (`anl`) and session
key are configurable under the `merchant` key, as is the endpoint prefix
(`prefix`, default `api/affiliate-network`) when the network customized
`affiliate-network.postbacks.prefix`.
The `affiliates.network_referral` alias is always registered when a router is available.
Opt into automatic registration after the session middleware using
`merchant.auto_register_middleware` and `merchant.middleware_group`.
`MerchantReferralReader::read()` returns the typed click context and its
`clear()` removes all referral session keys; clear only after the host
has safely recorded the attribution.

Managed referral redirects include `an_click`, the identifier of a persisted human click. The SDK retains it in the typed referral context and transports it as `networkClickId`. The Network verifies the canonical link, click identity and attribution window; it uses the Network-recorded click time rather than the merchant's observed time. Keep the same click identifier on retries. Managed coupon-only reports require independently verified canonical redemption evidence. Every new managed remote event additionally requires the network host's independent `MerchantEventEvidenceVerifier` binding; the SDK submission itself is not that verification. It must resolve transaction terms, promotion evidence and competing direct-engine attribution from an authoritative source. No verifier is configured by default.

Use the actual paid transaction instant as `$occurredAt`, retaining it unchanged on retries.

For background delivery, dispatch
`AIArmada\\Affiliates\\Features\\Merchant\\EntryPoints\\Jobs\\ReportNetworkConversionJob`
with the same report parameters after the order commits. It retries transport
failures and HTTP 5xx with bounded backoff, fails permanently on 4xx and other
non-retryable responses, and never embeds the configured merchant token in the
job. Use synchronous reporting when the host needs to act on the immediate
attribution decision; the queued job is delivery-only.

Configure `connect_timeout_seconds` and `timeout_seconds` to bound network
requests. Reporting is idempotent on (merchant site, order reference, event type) —
redeliveries are safe. Persist failed reports in the host application and
retry them with the same order reference; this client does not provide an
outbox.

The host engine and network are separate decision-makers for remote reports.
If the response says `winner: network`, do not keep the local engine conversion
payable: skip `RecordAffiliateConversion` if it has not run yet, or settle an
existing conversion with `app(ConversionAdministration::class)->voidConversion($conversionId,
'network_attribution_won')`. The SDK does not suppress engine conversion
recording for the host.

When a reported order is later refunded, retract it on both sides: void the
local conversion as above and call
`voidConversion($linkCode, $orderReference, $reason)`, which posts to the
network's void endpoint and returns the same DTO, with `legStatus` and
`duplicate` populated from the response. A null reason is sent explicitly.
`adjustConversion()` also returns the DTO, with the adjustment's `legStatus`. It is idempotent — retries after a timeout are safe, and a `404`
means the network never recorded that reference.

Pair this with a public program and a catalog provider (see
[Catalog](14-catalog.md)) so the marketplace can sync your offers, and read
the network-side contract in
[Merchant postbacks](../../affiliate-network/docs/10-merchant-postbacks.md).
