---
title: Affiliate Routing Across Packages
status: current
---

# Affiliate routing across package boundaries

This map describes the responsibilities of Affiliates, Affiliate Network,
the explicit native integration, and their host applications. The package
documentation and public feature contracts define the detailed APIs.

## Independent installations and responsibilities

- **Affiliates** owns participant identity, program membership, canonical
  promotions, verified attribution and transaction evidence, commission
  calculation, fraud and maturity, payer/currency balances, and native payouts.
  It supports merchant-local commerce without Affiliate Network.
- **Affiliate Network** owns the multi-merchant marketplace: sites, offers,
  commercial enrollment, external attribution reports, accepted commercial
  obligations, fees, merchant funding and receivables, settlement, and creator
  postbacks. It supports independent external/manual operation without Affiliates.
- **Official integration** is selected explicitly with
  `affiliate-network.integrations.affiliates.enabled`. Installing both
  packages does not activate it. Managed programs delegate execution to
  Affiliates; missing required integration contracts fail closed.
- **Host applications** own authenticated actor mapping, legal payer and
  commercial scope authorization, evidence providers, customer and merchant
  interfaces, privacy/retention, and payment provider configuration. RIZQ's
  native marketplace requires both packages and explicitly enables integration.
  Merchants participating in a managed program need neither package themselves.

## Attribution and financial routing

1. Affiliate tracking links, scoped codes and one-time passes identify a
   promotion. Managed Network promotions delegate canonical issuance and
   redemption to Affiliates. A click, QR scan or coupon is not proof of payment.
2. Native checkout records authoritative paid-order evidence. The explicit
   integration arbitrates direct and Network touches before finalizing the
   winning obligation. Native registration-line attribution cannot also
   create a whole-order Network obligation.
3. Remote managed reports require an independently verified source event,
   canonical promotion evidence and authoritative direct attribution (or its
   verified absence). Affiliates claims immutable provider identity and
   commercial posting authority. Native-order aliases can acknowledge the
   finalized decision, not create another obligation.
4. External programs supply an authorized external attribution decision and
   commission outcome. Network records the commercial outcome rather than
   running a duplicate commission engine. Site-token authentication alone
   does not prove a paid event.
5. Independently verified service invoices and payments use the same canonical
   identity, item-allocation, and winning-route controls. Standalone
   `VerifiedServicePosting` calculates native commission from verified
   evidence; the claim-review workflow cannot create a financial obligation.

Replays retain the accepted route and terms. Conflicts fail closed. Managed
corrections require independently verified correction identity, original
winning route and accepted commission terms; native and Network postings do
not blindly mirror each other's reversals. External programs supply the
authorized corrected outcome. A correction is not proof of a cash payment.

## Funding, settlement and payouts

- Merchant funding and spend caps use gross commission obligations in the
  configured funding currency. Creator payout and Network fee are distinct
  commercial components.
- Pending commercial legs respect their locking window before maturity.
- Merchant statements carry signed commercial obligations and immutable
  independently verified cash receipts. Partial receipts do not by themselves
  release a pay-when-paid creator obligation. Explicit authorized credit
  allocation is a separate noncash settlement path.
- A financial leg retains its accepted payout operator and commercial
  provenance. Native Affiliate payouts partition balances and reservations by
  approved payer and currency. Standalone Network host-manual creator payments
  require independent evidence. A ledger handoff, provider submission or
  status label is not by itself proof of independent cash settlement.

## Evidence review and notifications

Affiliates owns customer claim submission, merchant assertions, independent
corroboration, appeals, immutable history and durable notification handoff.
Host-authorized HTTP actions and the Filament review page use the same
scoped domain API. Notification delivery requires explicit host transport
and consent policy. A verified claim is not an approved commission or payout.
Rewards and Vouchers remain the owners of separately authorized customer
incentives; neither is an alternative to regulated-program approval.

## Administration and verification

`filament-affiliates` administers native participants, programs, conversions,
payouts, fraud and evidence review. `filament-affiliate-network` administers
commercial sites, offers, enrollment, obligations, merchant statements and
creator settlement. Both use their owning domain APIs; financial mutations
must not bypass owner or evidence checks.

Use `vendor/bin/dune architecture`, the root static analysis and the
standalone/integrated consumer CI proofs to verify package boundaries.
Runtime checks do not establish legal, provider, custody, retention or
deployed-data approval.

## Read next

- [Affiliates API](../packages/affiliates/docs/13-api.md)
- [Verified merchant event and service posting](../packages/affiliates/docs/15-network-merchant.md)
- [Affiliate Network installation](../packages/affiliate-network/docs/02-installation.md)
- [Merchant postbacks](../packages/affiliate-network/docs/10-merchant-postbacks.md)
- [Merchant settlement](../packages/affiliate-network/docs/11-merchant-self-service.md)
