<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Support;

final class SignalEventMap
{
    /**
     * @return array{method: string, arguments: list<array{property: string|null, type: string}>}|null
     */
    public static function for(string $eventClass): ?array
    {
        if (isset(self::lifecycle()[$eventClass])) {
            return ['method' => 'recordDomainLifecycle', 'arguments' => [['property' => null, 'type' => 'event']]];
        }

        return [
            'AIArmada\\Affiliates\\Events\\AffiliateAttributed' => [
                'method' => 'recordAffiliateAttributed',
                'arguments' => [['property' => 'attribution', 'type' => 'object']],
            ],
            'AIArmada\\Affiliates\\Events\\AffiliateConversionRecorded' => [
                'method' => 'recordAffiliateConversionRecorded',
                'arguments' => [['property' => 'conversion', 'type' => 'object']],
            ],
            'AIArmada\\Affiliates\\Events\\AffiliateCreated' => [
                'method' => 'recordAffiliateCreated',
                'arguments' => [['property' => 'affiliate', 'type' => 'object']],
            ],
            'AIArmada\\Affiliates\\Events\\AffiliateProgramJoined' => [
                'method' => 'recordAffiliateProgramJoined',
                'arguments' => [['property' => 'reference', 'type' => 'object']],
            ],
            'AIArmada\\Affiliates\\Events\\FraudSignalDetected' => [
                'method' => 'recordAffiliateFraudSignalDetected',
                'arguments' => [['property' => 'signal', 'type' => 'object']],
            ],
            'AIArmada\\AffiliateNetwork\\Events\\OfferCreated' => [
                'method' => 'recordOfferCreated',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\AffiliateNetwork\\Events\\OfferUpdated' => [
                'method' => 'recordOfferUpdated',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\AffiliateNetwork\\Events\\ApplicationSubmitted' => [
                'method' => 'recordApplicationSubmitted',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\AffiliateNetwork\\Events\\ApplicationApproved' => [
                'method' => 'recordApplicationApproved',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\AffiliateNetwork\\Events\\NetworkConversionRecorded' => [
                'method' => 'recordNetworkConversionRecorded',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\Cart\\Events\\ItemAdded' => [
                'method' => 'recordCartItemAdded',
                'arguments' => [
                    ['property' => 'cart', 'type' => 'object'],
                    ['property' => 'item', 'type' => 'object'],
                    ['property' => null, 'type' => 'event'],
                ],
            ],
            'AIArmada\\Cart\\Events\\ItemRemoved' => [
                'method' => 'recordCartItemRemoved',
                'arguments' => [
                    ['property' => 'cart', 'type' => 'object'],
                    ['property' => 'item', 'type' => 'object'],
                    ['property' => null, 'type' => 'event'],
                ],
            ],
            'AIArmada\\Cart\\Events\\CartCleared' => [
                'method' => 'recordCartCleared',
                'arguments' => [['property' => 'cart', 'type' => 'object'], ['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\Cart\\Events\\CartSnapshotSynced' => [
                'method' => 'recordCartSnapshotSynced',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\Cart\\Events\\CartCheckoutStarted' => [
                'method' => 'recordCartCheckoutStarted',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\Cart\\Events\\CartAbandoned' => [
                'method' => 'recordCartAbandoned',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\Cart\\Events\\HighValueCartDetected' => [
                'method' => 'recordHighValueCartDetected',
                'arguments' => [['property' => null, 'type' => 'event']],
            ],
            'AIArmada\\Checkout\\Events\\CheckoutStarted' => [
                'method' => 'recordCheckoutStarted',
                'arguments' => [['property' => 'session', 'type' => 'model']],
            ],
            'AIArmada\\Checkout\\Events\\CheckoutCompleted' => [
                'method' => 'recordCheckoutCompleted',
                'arguments' => [['property' => 'session', 'type' => 'model']],
            ],
            'AIArmada\\Orders\\Events\\OrderPaid' => [
                'method' => 'recordOrderPaid',
                'arguments' => [
                    ['property' => 'order', 'type' => 'model'],
                    ['property' => 'transactionId', 'type' => 'required_scalar'],
                    ['property' => 'gateway', 'type' => 'required_scalar'],
                    ['property' => 'amount', 'type' => 'required_numeric_int'],
                ],
            ],
            'AIArmada\\Orders\\Events\\OrderRefunded' => [
                'method' => 'recordOrderRefunded',
                'arguments' => [
                    ['property' => 'order', 'type' => 'model'],
                    ['property' => 'refundId', 'type' => 'required_scalar'],
                    ['property' => 'amount', 'type' => 'required_numeric_int'],
                    ['property' => 'reason', 'type' => 'scalar'],
                ],
            ],
            'AIArmada\\Vouchers\\Events\\VoucherApplied' => [
                'method' => 'recordVoucherApplied',
                'arguments' => [
                    ['property' => 'cart', 'type' => 'object'],
                    ['property' => 'voucher', 'type' => 'object'],
                    ['property' => null, 'type' => 'event'],
                ],
            ],
            'AIArmada\\Vouchers\\Events\\VoucherRemoved' => [
                'method' => 'recordVoucherRemoved',
                'arguments' => [
                    ['property' => 'cart', 'type' => 'object'],
                    ['property' => 'voucher', 'type' => 'object'],
                    ['property' => null, 'type' => 'event'],
                ],
            ],
            'AIArmada\\Links\\Events\\LinkClicked' => [
                'method' => 'recordLinkClicked',
                'arguments' => [
                    ['property' => 'link', 'type' => 'model'],
                    ['property' => 'click', 'type' => 'model'],
                ],
            ],
        ][$eventClass] ?? null;
    }

    /** @return array<string, array{integration: string, name: string, kind: string, subject: string, timestamp: string|null}> */
    public static function lifecycle(): array
    {
        return [
            'AIArmada\\Customers\\Events\\CustomerCreated' => ['integration' => 'customers', 'name' => 'customer.created', 'kind' => 'model', 'subject' => 'customer', 'timestamp' => 'created_at'],
            'AIArmada\\Membership\\Events\\MembershipApplicationApproved' => ['integration' => 'membership', 'name' => 'membership.application.approved', 'kind' => 'model', 'subject' => 'application', 'timestamp' => 'reviewed_at'],
            'AIArmada\\Products\\Events\\ProductCreated' => ['integration' => 'products', 'name' => 'product.created', 'kind' => 'model', 'subject' => 'product', 'timestamp' => 'created_at'],
            'AIArmada\\Promotions\\Events\\PromotionCreated' => ['integration' => 'promotions', 'name' => 'promotion.created', 'kind' => 'model', 'subject' => 'promotion', 'timestamp' => 'created_at'],
            'AIArmada\\Inventory\\Features\\Stock\\Events\\InventoryReceived' => ['integration' => 'inventory', 'name' => 'inventory.received', 'kind' => 'model', 'subject' => 'movement', 'timestamp' => 'occurred_at'],
            'AIArmada\\Shipping\\Features\\Shipments\\Events\\ShipmentDelivered' => ['integration' => 'shipping', 'name' => 'shipment.delivered', 'kind' => 'model', 'subject' => 'shipment', 'timestamp' => 'delivered_at'],
            'AIArmada\\Referrals\\Events\\ReferralQualified' => ['integration' => 'referrals', 'name' => 'referral.qualified', 'kind' => 'referral', 'subject' => 'invite', 'timestamp' => 'qualified_at'],
            'AIArmada\\Communications\\Events\\DeliveryDelivered' => ['integration' => 'communications', 'name' => 'communication.delivery.delivered', 'kind' => 'reference', 'subject' => 'deliveryId', 'timestamp' => null],
            'AIArmada\\Engagement\\Events\\BookmarkCreated' => ['integration' => 'engagement', 'name' => 'engagement.bookmark.created', 'kind' => 'reference', 'subject' => 'bookmarkId', 'timestamp' => null],
            'AIArmada\\Feedback\\Events\\FeedbackResponseSubmitted' => ['integration' => 'feedback', 'name' => 'feedback.response.submitted', 'kind' => 'reference', 'subject' => 'responseId', 'timestamp' => null],
            'AIArmada\\Events\\Events\\EventRegistrationCreated' => ['integration' => 'events', 'name' => 'event.registration.created', 'kind' => 'reference', 'subject' => 'registrationId', 'timestamp' => 'occurredAt'],
            'AIArmada\\Ticketing\\Events\\PassIssued' => ['integration' => 'ticketing', 'name' => 'ticket.pass.issued', 'kind' => 'pass', 'subject' => 'pass', 'timestamp' => 'issuedAt'],
            'AIArmada\\Cashier\\Events\\PaymentSucceeded' => ['integration' => 'cashier', 'name' => 'cashier.payment.succeeded', 'kind' => 'payment', 'subject' => 'payment', 'timestamp' => null],
            'AIArmada\\Cashier\\Events\\PaymentFailed' => ['integration' => 'cashier', 'name' => 'cashier.payment.failed', 'kind' => 'payment', 'subject' => 'payment', 'timestamp' => null],
            'AIArmada\\Rewards\\Events\\RewardProgramVersionPublished' => ['integration' => 'rewards', 'name' => 'reward.program.version.published', 'kind' => 'reference', 'subject' => 'versionId', 'timestamp' => 'occurredAt'],
            'AIArmada\\Growth\\Events\\ExperimentCreated' => ['integration' => 'growth', 'name' => 'growth.experiment.created', 'kind' => 'reference', 'subject' => 'experimentId', 'timestamp' => 'occurredAt'],
        ];
    }
}
