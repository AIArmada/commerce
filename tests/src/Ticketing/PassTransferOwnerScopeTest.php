<?php

declare(strict_types=1);

use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use AIArmada\Ticketing\Features\Passes\Persistence\PassTransferWriter;
use Illuminate\Auth\Access\AuthorizationException;

final class TransferOwnerScopeDisabledPass extends Pass
{
    protected static bool $ownerScopeEnabled = false;
}

final class TransferOwnerScopeCustomColumnsPass extends Pass
{
    protected static string $ownerScopeOwnerTypeColumn = 'host_owner_type';

    protected static string $ownerScopeOwnerIdColumn = 'host_owner_id';
}

it('does not compare owner columns when the pass disables owner scoping', function (): void {
    config()->set('ticketing.owner.enabled', true);

    $pass = new TransferOwnerScopeDisabledPass;
    $pass->setRawAttributes(['id' => 'pass', 'owner_type' => 'tenant', 'owner_id' => 'one']);

    $holder = new PassHolder;
    $holder->setRawAttributes(['pass_id' => 'pass', 'owner_type' => 'tenant', 'owner_id' => 'two']);
    $holder->exists = true;

    $method = new ReflectionMethod(PassTransferWriter::class, 'assertHolderBelongsToPass');

    expect($method->invoke(app(PassTransferWriter::class), $pass, $holder))->toBeNull();
});

it('compares existing holders with the pass model custom owner columns', function (): void {
    config()->set('ticketing.owner.enabled', true);

    $pass = new TransferOwnerScopeCustomColumnsPass;
    $pass->setRawAttributes(['id' => 'pass', 'host_owner_type' => 'tenant', 'host_owner_id' => 'one']);

    $holder = new PassHolder;
    $holder->setRawAttributes(['pass_id' => 'pass', 'owner_type' => 'tenant', 'owner_id' => 'one']);
    $holder->exists = true;

    $writer = app(PassTransferWriter::class);
    $method = new ReflectionMethod(PassTransferWriter::class, 'assertHolderBelongsToPass');

    expect($method->invoke($writer, $pass, $holder))->toBeNull();

    $holder->setAttribute('owner_id', 'two');

    expect(fn () => $method->invoke($writer, $pass, $holder))->toThrow(AuthorizationException::class);
});
