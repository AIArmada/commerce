<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\Ticketing\Events\PassTransferred;
use AIArmada\Ticketing\Features\Passes\Actions\TransferPassToHolderAction;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

it('transfers a pass to a new holder without changing its codes', function (): void {
    $pass = Pass::factory()->forHost(ticketingHost())->create();
    $originalPassNo = $pass->pass_no;
    $originalQr = $pass->qr_code;
    $originalBarcode = $pass->barcode;
    $newHolder = PassHolder::factory()->make(['name' => 'Bob']);

    $result = app(TransferPassToHolderAction::class)->handle($pass, $newHolder);

    $pass->refresh();

    expect($result->name)->toBe('Bob')
        ->and($pass->pass_no)->toBe($originalPassNo)
        ->and($pass->qr_code)->toBe($originalQr)
        ->and($pass->barcode)->toBe($originalBarcode);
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

it('defers PassTransferred until outer commit and skips dispatch on rollback', function (): void {
    Notification::fake();

    expect(PassTransferred::class)->toImplement(ShouldDispatchAfterCommit::class);

    $rolledBackPass = Pass::factory()->forHost(ticketingHost())->create();
    $rollbackHolder = PassHolder::factory()->make(['name' => 'Rollback Holder']);
    $committedPass = Pass::factory()->forHost(ticketingHost())->create();
    $commitHolder = PassHolder::factory()->make(['name' => 'Commit Holder']);
    $received = [];

    Event::listen(PassTransferred::class, function (PassTransferred $event) use (&$received): void {
        $received[] = $event->transfer->pass->id;
    });

    expect(fn () => $rolledBackPass->getConnection()->transaction(function () use ($rolledBackPass, $rollbackHolder): void {
        app(TransferPassToHolderAction::class)->handle($rolledBackPass, $rollbackHolder);

        throw new RuntimeException('outer rollback');
    }))->toThrow(RuntimeException::class, 'outer rollback');

    expect($received)->toBe([]);

    $committedPass->getConnection()->transaction(function () use ($committedPass, $commitHolder, &$received): void {
        app(TransferPassToHolderAction::class)->handle($committedPass, $commitHolder);

        expect($received)->toBe([]);
    });

    expect($received)->toBe([(string) $committedPass->getKey()]);
});
