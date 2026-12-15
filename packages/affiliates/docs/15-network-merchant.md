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

## Independently verified invoice allocations

For itemized paid invoices, deposits, installments and milestones, the merchant's independent event verifier must supply canonical merchant-scoped invoice, line and payment-allocation references, the actual paid minor-unit amount, the eligible minor-unit allocation and the immutable eligible total for that line. The verified event revenue is the eligible allocation, not an unfiltered invoice total. The `invoice_line_paid`, `deposit_paid`, `installment_paid` and `milestone_paid` event types fail closed without this evidence.

Affiliates owns the durable allocation registry. A retry of the same verified provider event does not consume the basis twice; another provider event claiming the same line/payment allocation is rejected. Different payment allocations are permitted only within the verified line's cumulative eligible amount and currency. A provider must correlate aliases across its source systems to the same canonical merchant scope and references; the registry cannot infer economic identity from similar invoice numbers. Native whole-order checkout cannot supply invoice allocations through the remote event path. Corrections do not reopen previously claimed gross basis: verified reversal/adjustment remains a separate workflow. This is an evidence identity and cap guard, not approval of a commission, cash payment, or a standalone customer dispute workflow.

### Customer and merchant conversion evidence

The standalone Affiliates attribution feature exposes `ConversionEvidenceClaims` for missing-sale, service and receipt evidence review. The host must bind `ConversionEvidenceClaimAccess` to return an authenticated, stable opaque actor reference only for the permitted merchant scope, claimant and operation. No binding means no access. Establish an explicit owner context (including explicit global for standalone operation). Submit only opaque receipt and evidence references; the host owns source storage, access, notification and approved retention policies.

Submission and action references are idempotency keys. Each review action appends an immutable version; stale versions cannot overwrite newer decisions. Customers can submit evidence and appeal; merchant confirmations and disputes are assertions, not independent verification. A reviewer must be distinct from the claimant and merchant respondent. Corroboration requires matching independent `MerchantEventEvidenceVerifier` evidence and records the verified amount separately from the reported amount. Host-approved response and appeal deadlines are explicit. Corroboration does not allocate invoice capacity, create a conversion, authorize a commission, or release a payout. Economic posting remains subject to the canonical verified conversion path.

### Verified standalone service posting

Use `VerifiedServicePosting::postVerifiedService(scope, externalReference, eventType)` with an explicit owner context and host-bound independent merchant event verifier. The verifier must identify the persisted engine attribution and its exact touch time, scope, event identity, paid amount and currency. Invoice lines, deposits, installments and milestones also require verified allocation. Native orders remain in their native order pipeline. Competing Network click/redemption evidence requires a pre-existing canonical engine-winner route bound by the managed Network after independently verifying its promotion touch; the standalone API does not infer a competing winner. Network winners cannot post through the standalone engine route. It accepts no caller-supplied affiliate, commission, or winning decision.

The existing Affiliates commission engine resolves active program rules, membership, tiers and promotions. The existing ledger performs accounting and fraud review, retaining the immutable accepted schedule. Replay is checked before consuming promotions. The shared source identity and commercial posting route are bound within the financial transaction, preventing a second managed Network obligation for the same verified event. Customer claim corroboration is not a posting authorization. The generic external posting API rejects the reserved verified-service origin.

Verified service refunds use `correctVerifiedService(scope, externalReference, eventType, correctionReference)` and a host-bound independent correction verifier. Corrections are decrease-only; the original paid allocation remains sealed, and additional payments require new verified allocations. Each refund matches the original provider event, current net revenue and currency, reuses the original commission schedule, and posts a signed adjustment in the canonical ledger. Full refunds reduce net revenue and commission to zero. Exact retries return the original correction; conflicting or reused provider correction identities fail. Generic external adjustment/void APIs cannot bypass this path.

The independent correction verifier claims a globally unique correction identity and original commercial reference in the Affiliates authority. Both engine and managed Network corrections require the exact original winning route. A caller-supplied correction DTO cannot authorize a new managed adjustment or reversal without the matching independent claim.

Customer account and merchant review interfaces can page through `listOwn(scope, afterId, limit)` and `listForScope(scope, afterId, limit)`. The host access binding must explicitly authorize `list_own` or `list_scope` (the latter is a merchant/reviewer-wide scope permission); each returned claim also requires `read` authorization. Use the last returned claim ID as the next cursor. The page limit is 1–100, and owner and merchant scope always remain exact. Claim submission and new transitions dispatch `AIArmada\\Affiliates\\Events\\ConversionEvidenceClaimChanged` after commit, with only owner, scope, claim ID, version, action and status. Exact retries do not dispatch another event. Hosts can subscribe for authenticated merchant/customer notification and use `(claimId, version)` as their delivery idempotency key. The immutable history supports reconciliation; this event alone is not a durable notification outbox. No address or receipt content is inferred or sent by the package.

### Service and regulated-program eligibility

Before a new verified service or invoice-allocation event binds a financial
route, the canonical Affiliates authority requires a host-bound
VerifiedServiceAuthorization approvalReference for the exact independently
verified event and selected route. Missing, denied or invalid approvals fail
closed; verifying a payment or corroborating a customer claim does not
satisfy this requirement. The host must resolve the program, merchant scope,
industry, jurisdiction, licensing, permitted compensation and disclosure
from trusted records, default-deny unknown or regulated programs (including
patient and legal-client referrals) and return an opaque, durable approval
reference only after qualified approval. The policy must use local approved
records, not external I/O in the acceptance transaction. The accepted route
stores a hash bound to event terms, route and approval. Exact historical
replays and refunds retain original authority; they do not create new
eligibility. No reward or voucher workaround, real legal approval, or
provider configuration is supplied by the package.

An appeal requires a reviewer distinct from the reviewer who issued its
previous resolution, including when additional evidence is requested and
provided during the appeal. Merchant respondents and claimants remain
excluded from independent review. This is a human separation-of-duties
control, not a fraud score or a substitute for provider evidence.

Recognized paid-service event types cannot be posted through the generic
MerchantLedger with an arbitrary source alias. They require the canonical
independently verified service API or an accepted external commercial
obligation whose authority validates the exact posting. The Network-only
commercial ledger remains independent and does not implicitly create an
Affiliates obligation. Generic externally computed non-service outcomes
remain subject to their existing posting authority.

### Host eligibility policy and offline replay

Hosts may explicitly bind `VerifiedServiceAuthorization` to
`EvaluateVerifiedServiceEligibility` and supply a trusted
`VerifiedServiceEligibilityReader`. This optional policy denies unknown
industry or jurisdiction, missing funding/disclosure/program/risk approval,
unresolved or unclassified risk, high-risk reviews without distinct maker and
checker references, unapproved privacy, mismatched event terms or route, and
regulated medical/legal/other programs without a separately recorded legal
approval. It also recognizes a separate noncash incentive route; a cash
approval is not incentive authorization. Approval references must come from
authorized host records, not merchant request fields. A legal reference is
not itself evidence of qualified legal clearance supplied by this package.

Queued remote reports retry HTTP 408, 425, 429 and 5xx responses and transport
failures with the original commercial reference, occurrence, attribution and
payload. Validation/authorization failures still fail permanently. Use a
persistent queue and failed-job reconciliation in production; this does not
verify a physical POS vendor or guarantee recovery of unsubmitted events.


### Physical-service evidence and durable retry

For physical merchants, `ResolvePhysicalServiceEvidence` implements
`MerchantEventEvidenceVerifier` from two separately bound host readers:
`PhysicalServicePaymentEvidenceReader` and
`PhysicalServiceAttributionEvidenceReader`. The payment reader obtains
settled canonical payment and invoice-allocation data from independent
provider/accounting records. The attribution reader resolves the matching
POS, invoice, manual review or QR/customer-confirmation evidence. A reported
customer amount, QR code or merchant confirmation alone cannot establish
payment. QR requires a recorded customer confirmation; both readers must
match scope, event and reference, and the payment must match its allocation.
The host must implement actual provider authentication, allocation
reconciliation, independent verification and current correction discovery.
References are opaque; do not transmit diagnosis, treatment or privileged
service details.

Explicitly bind the verifier and both readers only after configuring their
trusted sources. For a standalone engine merchant, enqueue
`dispatch(ReconcileVerifiedServicePayment::forCurrentOwner($scope, $reference, $eventType))`
after recording the durable source event; pass a verified correction reference
as the fourth argument for refund reconciliation. The job captures the
resolved owner identity, dispatches after commit, and re-resolves the
persisted owner on each attempt. It sends only references, not caller amounts
or commission, and retries the canonical posting/correction API with bounded
backoff. A persistent queue and failed-job recovery are host responsibilities.
The same event identity and eligibility gate apply on retries; a failed
verification does not create an obligation. Integrated mixed-authority
merchants must use the Network's accepted routing rather than forcing the
standalone engine route. This adapter is provider-neutral; actual device/POS
acceptance is not implied.
