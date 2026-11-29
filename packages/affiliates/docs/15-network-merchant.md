---
title: Network Merchant SDK
---

# Network Merchant SDK

Merchant stores that sell through an affiliate-network marketplace use two
small pieces instead of hand-rolled HTTP:

```php
use AIArmada\Affiliates\Features\Merchant\EntryPoints\Middleware\CaptureNetworkReferral;
use AIArmada\Affiliates\Contracts\NetworkPostbackGateway;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use Carbon\CarbonImmutable;

// 1. Capture the ?anl= code in the web group (AppServiceProvider::boot)
$router->pushMiddlewareToGroup('web', CaptureNetworkReferral::class);

// 2. Read both touch instants when the paid order is reported
$sessionKey = (string) config('affiliates.merchant.session_key');
$linkCode = $request->session()->get($sessionKey);
$networkClickedAt = $request->session()->get($sessionKey . '_clicked_at');

if (is_string($linkCode) && is_string($networkClickedAt)) {
    $engineTouchAt = app(CartConversionRecording::class)->attributionTouchFor($cart);

    $result = app(NetworkPostbackGateway::class)->report(
        $linkCode,
        (string) $order->number,
        (int) $order->total_minor,
        CarbonImmutable::parse($networkClickedAt),
        $engineTouchAt,
        (string) $order->currency,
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
Configure `connect_timeout_seconds` and `timeout_seconds` to bound network
requests. Reporting is idempotent on (network link or coupon, order reference, event type) —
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
