<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\Ticketing\Features\Passes\Actions\TransferPassToHolderAction;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use Illuminate\Database\Eloquent\Model;

it('transfers a pass to a new holder', function (): void {
    $pass = Pass::factory()->forHost(ticketingHost())->create();
    $newHolder = PassHolder::factory()->make(['name' => 'Bob']);

    $result = app(TransferPassToHolderAction::class)->handle($pass, $newHolder);

    expect($result->name)->toBe('Bob');
});

it('blocks transfer on used pass', function (): void {
    $pass = Pass::factory()->forHost(ticketingHost())->create(['status' => 'used']);
    $newHolder = PassHolder::factory()->make();

    expect(fn () => app(TransferPassToHolderAction::class)->handle($pass, $newHolder))
        ->toThrow(RuntimeException::class);
});

it('transfers global passes when owner scoping is disabled without a resolver', function (): void {
    config()->set('ticketing.owner.enabled', false);
    Model::clearBootedModels();
    app()->forgetInstance(OwnerResolverInterface::class);

    $pass = Pass::factory()->forHost(ticketingHost())->create();
    $newHolder = PassHolder::factory()->make(['name' => 'Disabled Owner Holder']);

    $result = app(TransferPassToHolderAction::class)->handle($pass, $newHolder);

    expect($result->name)->toBe('Disabled Owner Holder')
        ->and($result->owner_type)->toBeNull()
        ->and($result->owner_id)->toBeNull();
});
