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

final readonly class ActivateVoucherAction
{
    public static function make(?string $name = null): Action
    {
        $action = Action::make($name ?? self::getDefaultName());

        $action->authorize(static fn (): bool => FilamentPermission::hasAbility('voucher.update'));

        $action->label('Activate');
        $action->icon(Heroicon::OutlinedPlay);
        $action->color('success');
        $action->requiresConfirmation();
        $action->modalHeading('Activate Voucher');
        $action->modalDescription('This will make the voucher available for use.');

        $action->visible(fn (Model $record, LifecycleApi $lifecycle): bool => $lifecycle->canActivateVoucher((string) $record->getKey()));

        $action->action(static function (Model $record, VoucherAvailability $availability): void {
            $availability->handle((string) $record->getKey(), true);
            $record->refresh();

            Notification::make()
                ->title('Voucher activated')
                ->success()
                ->send();
        });

        return $action;
    }

    public static function getDefaultName(): string
    {
        return 'activate';
    }
}
