<?php

declare(strict_types=1);

use AIArmada\Ticketing\Features\Passes\Actions\TransferPassToHolderAction;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;

it('preserves pass_no, qr_code, and barcode after transfer', function (): void {
    $pass = Pass::factory()->forHost(ticketingHost())->create();
    $originalPassNo = $pass->pass_no;
    $originalQr = $pass->qr_code;
    $originalBarcode = $pass->barcode;

    $pass->refresh();

    app(TransferPassToHolderAction::class)->handle(
        $pass,
        PassHolder::factory()->make()
    );

    $pass->refresh();

    expect($pass->pass_no)->toBe($originalPassNo)
        ->and($pass->qr_code)->toBe($originalQr)
        ->and($pass->barcode)->toBe($originalBarcode);
});
