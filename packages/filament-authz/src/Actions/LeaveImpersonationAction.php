<?php

declare(strict_types=1);

namespace AIArmada\FilamentAuthz\Actions;

use AIArmada\Authz\Features\Impersonation\Api\ImpersonationApi;
use AIArmada\Authz\Features\Impersonation\Support\BackToUrlSanitizer;
use Filament\Actions\Action;
use Filament\Navigation\MenuItem;
use Filament\Notifications\Notification;

final readonly class LeaveImpersonationAction
{
    public static function getDefaultName(): string
    {
        return 'leave-impersonation';
    }

    public static function make(?string $name = null): Action
    {
        return Action::make($name ?? self::getDefaultName())
            ->label(__('filament-authz::filament-authz.impersonate.leave'))
            ->icon('heroicon-o-arrow-left-on-rectangle')
            ->color('danger')
            ->visible(static fn (ImpersonationApi $manager): bool => $manager->isImpersonating())
            ->action(static function (Action $action, ImpersonationApi $manager): void {
                $backTo = $manager->getBackTo();

                if (! $manager->leave()) {
                    Notification::make()
                        ->danger()
                        ->title(__('filament-authz::filament-authz.impersonate.failed_title'))
                        ->send();

                    return;
                }

                $action->redirect(BackToUrlSanitizer::sanitize($backTo), navigate: false);
            });
    }

    public static function asMenuItem(): MenuItem
    {
        return MenuItem::make()
            ->label(__('filament-authz::filament-authz.impersonate.leave'))
            ->icon('heroicon-o-arrow-left-on-rectangle')
            ->color('danger')
            ->visible(static fn (ImpersonationApi $manager): bool => $manager->isImpersonating())
            ->postAction(route('filament-authz.impersonate.leave'));
    }
}
