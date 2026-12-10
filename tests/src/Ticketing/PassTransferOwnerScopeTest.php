<?php

declare(strict_types=1);

use AIArmada\Ticketing\Features\Passes\Actions\PassTransferWriter;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use Illuminate\Auth\Access\AuthorizationException;

it('does not compare owner columns when owner scoping is disabled', function (): void {
    config()->set('ticketing.owner.enabled', false);

    $pass = new Pass;
    $pass->setRawAttributes(['id' => 'pass', 'owner_type' => 'tenant', 'owner_id' => 'one']);

    $holder = new PassHolder;
    $holder->setRawAttributes(['pass_id' => 'pass', 'owner_type' => 'tenant', 'owner_id' => 'two']);
    $holder->exists = true;

    $method = new ReflectionMethod(PassTransferWriter::class, 'assertHolderBelongsToPass');

    expect($method->invoke(app(PassTransferWriter::class), $pass, $holder))->toBeNull();
});

it('compares existing holders with the configured custom owner columns', function (): void {
    config()->set('ticketing.owner.enabled', true);
    config()->set('ticketing.owner.owner_type_column', 'host_owner_type');
    config()->set('ticketing.owner.owner_id_column', 'host_owner_id');

    $pass = new Pass;
    $pass->setRawAttributes(['id' => 'pass', 'host_owner_type' => 'tenant', 'host_owner_id' => 'one']);

    $holder = new PassHolder;
    $holder->setRawAttributes(['pass_id' => 'pass', 'host_owner_type' => 'tenant', 'host_owner_id' => 'one']);
    $holder->exists = true;

    $writer = app(PassTransferWriter::class);
    $method = new ReflectionMethod(PassTransferWriter::class, 'assertHolderBelongsToPass');

    expect($method->invoke($writer, $pass, $holder))->toBeNull();

    $holder->setAttribute('host_owner_id', 'two');

    expect(fn () => $method->invoke($writer, $pass, $holder))->toThrow(AuthorizationException::class);
});
