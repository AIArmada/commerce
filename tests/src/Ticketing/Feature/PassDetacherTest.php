<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Persistence\PassDetacher;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

it('detaches passes from a ticket type inside the matching owner scope', function (): void {
    $owner = User::factory()->create();

    [$ticketType, $pass] = OwnerContext::withOwner($owner, function (): array {
        $ticketType = TicketType::factory()->forHost(ticketingHost())->create();
        $pass = Pass::factory()->forHost(ticketingHost())->create(['ticket_type_id' => $ticketType->getKey()]);

        return [$ticketType, $pass];
    });

    OwnerContext::withOwner($owner, fn () => app(PassDetacher::class)->detachFromTicketType(
        ticketTypeId: (string) $ticketType->getKey(),
        ownerType: $ticketType->owner_type,
        ownerId: $ticketType->owner_id,
    ));

    expect($pass->fresh()->ticket_type_id)->toBeNull();
});

it('refuses to detach when the ambient owner does not match the ticket type owner', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $ticketType = OwnerContext::withOwner($owner, fn (): TicketType => TicketType::factory()->forHost(ticketingHost())->create());
    $pass = OwnerContext::withOwner($owner, fn (): Pass => Pass::factory()->forHost(ticketingHost())->create([
        'ticket_type_id' => $ticketType->getKey(),
    ]));

    expect(fn () => OwnerContext::withOwner($other, fn () => app(PassDetacher::class)->detachFromTicketType(
        ticketTypeId: (string) $ticketType->getKey(),
        ownerType: $ticketType->owner_type,
        ownerId: $ticketType->owner_id,
    )))->toThrow(AuthorizationException::class);

    expect($pass->fresh()?->ticket_type_id)->toBe($ticketType->getKey());
});

it('rejects a cross-owner pass without detaching any row', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $ticketType = OwnerContext::withOwner($owner, fn (): TicketType => TicketType::factory()->forHost(ticketingHost())->create());
    $pass = OwnerContext::withOwner($owner, fn (): Pass => Pass::factory()->forHost(ticketingHost())->create([
        'ticket_type_id' => $ticketType->getKey(),
    ]));

    Pass::query()->withoutOwnerScope()->whereKey($pass->getKey())->update([
        'owner_type' => $other->getMorphClass(),
        'owner_id' => $other->getKey(),
    ]);

    expect(fn () => OwnerContext::withOwner($owner, fn () => app(PassDetacher::class)->detachFromTicketType(
        ticketTypeId: (string) $ticketType->getKey(),
        ownerType: $ticketType->owner_type,
        ownerId: $ticketType->owner_id,
    )))->toThrow(AuthorizationException::class);

    expect($pass->fresh()?->ticket_type_id)->toBe($ticketType->getKey());
});

it('detaches global passes when owner scoping is disabled without a resolver', function (): void {
    config()->set('ticketing.owner.enabled', false);
    Model::clearBootedModels();
    app()->forgetInstance(OwnerResolverInterface::class);

    $ticketType = TicketType::factory()->forHost(ticketingHost())->create();
    $pass = Pass::factory()->forHost(ticketingHost())->create(['ticket_type_id' => $ticketType->getKey()]);

    app(PassDetacher::class)->detachFromTicketType(
        ticketTypeId: (string) $ticketType->getKey(),
        ownerType: null,
        ownerId: null,
    );

    expect($pass->fresh()->ticket_type_id)->toBeNull();
});
