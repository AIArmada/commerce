<?php

declare(strict_types=1);

use AIArmada\Checkout\Actions\FreezeCheckoutIntentAction;
use AIArmada\Checkout\Data\CheckoutIntentData;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\States\Pending;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Support\Str;

it('freezes checkout intent once and rejects a changed replay', function (): void {
    config()->set('checkout.owner.enabled', false);

    $session = CheckoutSession::forceCreate([
        'cart_id' => (string) Str::uuid(),
        'status' => Pending::class,
        'currency' => 'MYR',
    ]);
    $actor = (string) Str::uuid();
    $data = new CheckoutIntentData('user', $actor, 'MYR', ['name' => 'Buyer', 'email' => 'buyer@example.com'], 'chip', ['event_checkout' => ['event_id' => 'event', 'quantity' => 2]]);
    $action = app(FreezeCheckoutIntentAction::class);
    $action->handle($session, $data);
    $action->handle($session, new CheckoutIntentData('user', $actor, 'MYR', ['email' => 'buyer@example.com', 'name' => 'Buyer'], 'chip', ['event_checkout' => ['quantity' => 2, 'event_id' => 'event']]));

    expect(fn () => $action->handle($session, new CheckoutIntentData('user', $actor, 'MYR', $data->billing, 'other', $data->context)))
        ->toThrow(RuntimeException::class)
        ->and(fn () => $action->handle($session, new CheckoutIntentData('user', $actor, 'MYR', $data->billing, 'chip', ['event_checkout' => ['event_id' => 'event', 'quantity' => 3]])))
        ->toThrow(RuntimeException::class)
        ->and($session->refresh()->selected_payment_gateway)->toBe('chip')
        ->and($session->payment_data['event_checkout']['quantity'])->toBe(2);
});

it('uses the PostgreSQL event checkout intent index for the exact actor and key lookup', function (bool $ownerEnabled): void {
    config()->set('checkout.owner.enabled', $ownerEnabled);
    config()->set('checkout.owner.include_global', false);
    config()->set('checkout.owner.auto_assign_on_create', true);

    $owner = User::factory()->create();
    $otherOwner = User::factory()->create();
    $key = (string) Str::uuid();
    $actor = (string) Str::uuid();

    OwnerContext::withOwner($owner, function () use ($ownerEnabled, $owner, $otherOwner, $key, $actor): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => (string) Str::uuid(),
            'status' => Pending::class,
            'payment_data' => [
                'event_checkout' => ['idempotency_key' => $key],
                'checkout_actor' => ['type' => 'user', 'id' => $actor],
            ],
        ]);

        $connection = $session->getConnection();
        $table = $session->getTable();
        $rows = [];

        for ($i = 0; $i < 1024; $i++) {
            $distractorOwner = $i % 8 === 0 ? $otherOwner : $owner;
            $rows[] = [
                'id' => (string) Str::uuid(),
                'cart_id' => (string) Str::uuid(),
                'owner_type' => $distractorOwner->getMorphClass(),
                'owner_id' => $distractorOwner->getKey(),
                'payment_data' => json_encode([
                    'event_checkout' => ['idempotency_key' => $i % 4 === 0 ? $key : (string) Str::uuid()],
                    'checkout_actor' => ['type' => 'user', 'id' => (string) Str::uuid()],
                ], JSON_THROW_ON_ERROR),
            ];
        }

        if ($ownerEnabled) {
            $rows[] = [
                'id' => (string) Str::uuid(),
                'cart_id' => (string) Str::uuid(),
                'owner_type' => $otherOwner->getMorphClass(),
                'owner_id' => $otherOwner->getKey(),
                'payment_data' => json_encode($session->payment_data, JSON_THROW_ON_ERROR),
            ];
        }

        $connection->table($table)->insert($rows);
        $connection->statement('ANALYZE ' . $connection->getQueryGrammar()->wrapTable($table));

        $query = CheckoutSession::query();

        if ($ownerEnabled) {
            $query->forOwner();
        }

        $query->where('payment_data->event_checkout->idempotency_key', $key)
            ->where('payment_data->checkout_actor->type', 'user')
            ->where('payment_data->checkout_actor->id', $actor)
            ->orderBy('id')->lockForUpdate()->limit(2);

        $connection->transaction(function () use ($connection, $query, $session): void {
            $plan = $connection->select('EXPLAIN ' . $query->toSql(), $query->getBindings());

            expect(json_encode($plan, JSON_THROW_ON_ERROR))->toContain('checkout_sessions_event_intent_idx')
                ->and($query->get()->sole()->id)->toBe($session->id);
        });
    });
})->with([
    'owner disabled' => false,
    'owner enabled' => true,
]);
