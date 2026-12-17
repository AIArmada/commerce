<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Commerce\Actions\RecordTicketAffiliateCommissionsAction;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationItem;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('events.owner.enabled', true);
    config()->set('checkout.owner.enabled', false);
    config()->set('orders.owner.enabled', true);
    config()->set('affiliates.owner.enabled', false);
});

/**
 * @return array{session: CheckoutSession, order: Order, affiliate: Affiliate, program_id: string, version_id: string, registration_ids: list<string>}
 */
function ticketPolicyCommissionFixture(): array
{
    $affiliate = Affiliate::create([
        'code' => 'TKT-POLICY-' . mb_strtoupper(Str::random(8)),
        'name' => 'Ticket Policy Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $program = AffiliateProgram::create([
        'name' => 'Ticket Policy Program',
        'slug' => 'ticket-policy-' . mb_strtolower(Str::random(8)),
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'MYR',
    ]);
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(30),
        'approved_at' => CarbonImmutable::now()->subDays(29),
    ]);

    $cart = app('cart')->getCurrentCart();
    $cart->clear();
    $cart->add('paid-event-ticket', 'Paid Event Ticket', 5000, 2);
    $cartId = $cart->getId();

    expect($cartId)->not->toBeNull();

    $attribution = AffiliateAttribution::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'affiliate_program_id' => $program->getKey(),
        'cart_identifier' => $cart->getIdentifier(),
        'cart_instance' => $cart->instance(),
        'first_seen_at' => CarbonImmutable::now(),
        'last_seen_at' => CarbonImmutable::now(),
    ]);

    $paymentData = [
        'type' => 'card',
        'affiliate_commission' => [
            'strategy' => 'registration_lines',
            'attribution_id' => $attribution->getKey(),
            'affiliate_id' => $affiliate->getKey(),
            'affiliate_program_id' => $program->getKey(),
            'owner_type' => null,
            'owner_id' => null,
            'commercial_purpose' => true,
        ],
        'checkout_actor' => [
            'type' => 'user',
            'id' => (string) Str::uuid(),
        ],
    ];

    $session = CheckoutSession::unguarded(fn (): CheckoutSession => CheckoutSession::query()->create([
        'cart_id' => $cartId,
        'cart_snapshot' => ['items' => []],
        'payment_data' => $paymentData,
        'subtotal' => 10000,
        'grand_total' => 9901,
        'currency' => 'MYR',
    ]));

    $order = Order::factory()->paid()->create([
        'paid_at' => CarbonImmutable::now(),
        'subtotal' => 10000,
        'discount_total' => 999,
        'tax_total' => 900,
        'grand_total' => 9901,
        'currency' => 'MYR',
        'metadata' => [
            'checkout_session_id' => $session->getKey(),
            'cart_id' => $cartId,
            'payment_data' => $paymentData,
        ],
    ]);
    $session->forceFill(['order_id' => $order->getKey()])->save();

    $orderItem = OrderItem::query()->create([
        'id' => (string) Str::uuid(),
        'order_id' => $order->getKey(),
        'name' => 'Paid Event Ticket',
        'sku' => 'TICKET-POLICY-ITEM',
        'quantity' => 2,
        'unit_price' => 5000,
        'discount_amount' => 999,
        'tax_amount' => 900,
        'total' => 9901,
        'currency' => 'MYR',
    ]);

    $event = Event::factory()->published()->create();
    $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $ticketType = createEventTicketType($occurrence, ['price' => 5000]);

    $registrations = [];
    $registrationIds = [];

    foreach ([1, 2] as $index) {
        $registration = EventRegistration::factory()->create([
            'event_id' => $event->id,
            'event_occurrence_id' => $occurrence->id,
            'external_order_id' => $order->getKey(),
            'external_order_type' => Order::class,
            'status' => 'confirmed',
            'total_amount' => 5000,
            'currency' => 'MYR',
            'registration_no' => 'TICKET-POLICY-' . $index . '-' . Str::upper(Str::random(6)),
        ]);
        $registrations[] = $registration;
        $registrationIds[] = (string) $registration->getKey();

        EventRegistrationItem::factory()->create([
            'event_id' => $event->id,
            'event_occurrence_id' => $occurrence->id,
            'event_registration_id' => $registration->getKey(),
            'ticket_type_id' => $ticketType->getKey(),
            'quantity' => 1,
            'unit_price' => 5000,
            'total_price' => 5000,
            'currency' => 'MYR',
            'external_order_item_id' => $orderItem->getKey(),
            'external_order_item_type' => OrderItem::class,
            'status' => 'confirmed',
        ]);
    }

    $policies = app(ProgramPolicyAdministration::class);
    $versionId = $policies->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2000,
        'require_acceptance' => true,
    ]);
    $policies->activate($versionId, CarbonImmutable::now()->subDay());

    return [
        'session' => $session->fresh(),
        'order' => $order,
        'affiliate' => $affiliate,
        'event_id' => (string) $event->getKey(),
        'program_id' => (string) $program->getKey(),
        'version_id' => $versionId,
        'registration_ids' => $registrationIds,
    ];
}

it('skips ticket commissions without throwing when policy acceptance is missing or late', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $fixture = ticketPolicyCommissionFixture();
        $action = app(RecordTicketAffiliateCommissionsAction::class);

        expect($action->recordForCheckout((string) $fixture['session']->getKey(), $fixture['registration_ids']))->toBe([])
            ->and($fixture['order']->fresh()->isPaid())->toBeTrue()
            ->and(AffiliateConversion::query()->where('affiliate_id', $fixture['affiliate']->getKey())->count())->toBe(0);

        CarbonImmutable::setTestNow($fixture['order']->paid_at->addHour());

        try {
            app(ProgramPolicyAdministration::class)->accept(
                $fixture['program_id'],
                $fixture['version_id'],
                (string) $fixture['affiliate']->getKey(),
                (string) $fixture['affiliate']->getKey(),
                'portal',
            );
        } finally {
            CarbonImmutable::setTestNow(null);
        }

        expect($action->recordForCheckout((string) $fixture['session']->getKey(), $fixture['registration_ids']))->toBe([])
            ->and($fixture['order']->fresh()->isPaid())->toBeTrue()
            ->and(AffiliateConversion::query()->where('affiliate_id', $fixture['affiliate']->getKey())->count())->toBe(0);
    });
});

it('records ticket commissions at policy terms when acceptance precedes the purchase', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $fixture = ticketPolicyCommissionFixture();

        CarbonImmutable::setTestNow($fixture['order']->paid_at->subHour());

        try {
            app(ProgramPolicyAdministration::class)->accept(
                $fixture['program_id'],
                $fixture['version_id'],
                (string) $fixture['affiliate']->getKey(),
                (string) $fixture['affiliate']->getKey(),
                'portal',
            );
        } finally {
            CarbonImmutable::setTestNow(null);
        }

        $action = app(RecordTicketAffiliateCommissionsAction::class);
        $recorded = $action->recordForCheckout((string) $fixture['session']->getKey(), $fixture['registration_ids']);
        $replayed = $action->recordForCheckout((string) $fixture['session']->getKey(), $fixture['registration_ids']);

        $conversions = AffiliateConversion::query()
            ->where('affiliate_id', $fixture['affiliate']->getKey())
            ->get();

        expect($recorded)->toHaveCount(2)
            ->and($replayed)->toBe($recorded)
            ->and($conversions)->toHaveCount(2);

        foreach ($conversions as $conversion) {
            expect($conversion->program_policy_version_id)->toBe($fixture['version_id'])
                ->and($conversion->commission_minor)->toBe((int) round($conversion->subtotal_minor * 0.2));
        }
    });
});

it('propagates genuine operational failures instead of skipping commissions', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $fixture = ticketPolicyCommissionFixture();

        $otherEvent = Event::factory()->published()->create();

        DB::table(config('events.database.tables.event_registration_items', 'event_registration_items'))
            ->where('event_registration_id', $fixture['registration_ids'][0])
            ->update(['event_id' => $otherEvent->getKey()]);

        expect(fn () => app(RecordTicketAffiliateCommissionsAction::class)
            ->recordForCheckout((string) $fixture['session']->getKey(), $fixture['registration_ids']))
            ->toThrow(RuntimeException::class)
            ->and(AffiliateConversion::query()->where('affiliate_id', $fixture['affiliate']->getKey())->count())->toBe(0);
    });
});
