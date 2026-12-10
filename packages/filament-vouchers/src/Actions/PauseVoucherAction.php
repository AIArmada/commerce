<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Actions;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherAvailability;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

final readonly class PauseVoucherAction
{
    public static function make(?string $name = null): Action
    {
        $action = Action::make($name ?? self::getDefaultName());

        $action->authorize(static fn (): bool => FilamentPermission::hasAbility('voucher.update'));

        $action->label('Pause');
        $action->icon(Heroicon::OutlinedPause);
        $action->color('warning');
        $action->requiresConfirmation();
        $action->modalHeading('Pause Voucher');
        $action->modalDescription('This will temporarily disable the voucher.');

        $action->visible(fn (Model $record, LifecycleApi $lifecycle): bool => $lifecycle->canPauseVoucher((string) $record->getKey()));

        $action->action(static function (Model $record, VoucherAvailability $availability): void {
            $availability->handle((string) $record->getKey(), false);
            $record->refresh();

            Notification::make()
                ->title('Voucher paused')
                ->warning()
                ->send();
        });

        return $action;
    }

    public static function getDefaultName(): string
    {
        return 'pause';
    }
}
