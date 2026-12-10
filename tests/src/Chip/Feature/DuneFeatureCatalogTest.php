<?php

declare(strict_types=1);

use AIArmada\Chip\Features\Payouts\Actions\CreateSendInstruction;
use AIArmada\Chip\Platform\FeatureCatalog;

it('registers feature ownership of payout and mirrored collect resources', function (): void {
    $root = dirname(__DIR__, 4) . '/packages/chip';
    $catalog = FeatureCatalog::scan($root, 'AIArmada\\Chip');

    expect($catalog['features'])->toHaveKey('Payouts')
        ->and($catalog['owners']['table:chip_send_instructions'])->toBe('Payouts')
        ->and($catalog['writes'][CreateSendInstruction::class])->toContain('table:chip_send_instructions');

    expect($catalog['owners']['table:chip_purchases'])->toBe('Collect')
        ->and($catalog['owners']['table:chip_clients'])->toBe('Collect')
        ->and($catalog['owners']['table:chip_payments'])->toBe('Collect')
        ->and($catalog['owners']['store:chip-purchase-cache'])->toBe('Collect');
});
