<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Actions;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherAvailability;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\States\Active;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

final class PauseVoucherAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->authorize(static fn (Voucher $record): bool => FilamentGate::allows('update', $record));

        $this->label('Pause');
        $this->icon(Heroicon::OutlinedPause);
        $this->color('warning');
        $this->requiresConfirmation();
        $this->modalHeading('Pause Voucher');
        $this->modalDescription('This will temporarily disable the voucher.');

        $this->visible(fn (Voucher $record): bool => $record->status instanceof Active && ! $record->isExpired());

        $this->action(function (Voucher $record): void {
            app(VoucherAvailability::class)->handle((string) $record->getKey(), false);
            $record->refresh();

            Notification::make()
                ->title('Voucher paused')
                ->warning()
                ->send();
        });
    }

    public static function getDefaultName(): string
    {
        return 'pause';
    }
}
