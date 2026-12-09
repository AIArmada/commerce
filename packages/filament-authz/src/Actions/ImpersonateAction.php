<?php

declare(strict_types=1);

namespace AIArmada\FilamentAuthz\Actions;

use AIArmada\Authz\Features\Impersonation\Api\ImpersonationApi;
use AIArmada\Authz\Features\Impersonation\Support\BackToUrlSanitizer;
use AIArmada\Authz\Support\UserRoleChecker;
use AIArmada\FilamentAuthz\Support\ImpersonationActorAuth;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

final readonly class ImpersonateAction
{
    public static function getDefaultName(): string
    {
        return 'impersonate';
    }

    public static function make(?string $name = null, ?Authenticatable $target = null): Action
    {
        $action = Action::make($name ?? self::getDefaultName());

        if ($target instanceof Model) {
            $action->record($target);
            $target = null;
        }

        return $action->label('')
            ->tooltip(__('filament-authz::filament-authz.impersonate.action'))
            ->icon('heroicon-o-identification')
            ->color('warning')
            ->iconButton()
            ->requiresConfirmation()
            ->modalHeading(__('filament-authz::filament-authz.impersonate.modal_heading'))
            ->modalDescription(__('filament-authz::filament-authz.impersonate.modal_description'))
            ->modalSubmitActionLabel(__('filament-authz::filament-authz.impersonate.confirm'))
            ->visible(static fn (Action $action, ImpersonationApi $manager, ImpersonationActorAuth $actorAuth): bool => self::canImpersonate(self::targetUser($action, $target), $manager, $actorAuth))
            ->action(static fn (Action $action, ImpersonationApi $manager, ImpersonationActorAuth $actorAuth): bool => self::impersonate($action, self::targetUser($action, $target), $manager, $actorAuth));
    }

    private static function targetUser(Action $action, ?Authenticatable $target): ?Authenticatable
    {
        $record = $target ?? $action->getRecord();

        return $record instanceof Authenticatable ? $record : null;
    }

    private static function canImpersonate(?Authenticatable $targetUser, ImpersonationApi $manager, ImpersonationActorAuth $actorAuth): bool
    {
        if (! config('filament-authz.impersonate.enabled', true)) {
            return false;
        }

        $currentUser = Filament::auth()->user();

        if ($currentUser === null || $targetUser === null) {
            return false;
        }

        if ($currentUser::class === $targetUser::class && (string) $currentUser->getAuthIdentifier() === (string) $targetUser->getAuthIdentifier()) {
            return false;
        }

        if ($manager->isImpersonating()) {
            return false;
        }

        if (method_exists($targetUser, 'canBeImpersonated') && ! $targetUser->canBeImpersonated()) {
            return false;
        }

        if (! self::isActorAuthorizedToImpersonate($currentUser, $actorAuth)) {
            return false;
        }

        $targetId = $targetUser->getAuthIdentifier();

        return (is_string($targetId) || is_int($targetId)) && $manager->canAccessTarget($targetId);
    }

    private static function isActorAuthorizedToImpersonate(Authenticatable $actor, ImpersonationActorAuth $actorAuth): bool
    {
        return $actorAuth->isAuthorized($actor, function () use ($actor): bool {
            if (method_exists($actor, 'canImpersonate')) {
                return (bool) $actor->canImpersonate();
            }

            $superAdminRole = config('authz.super_admin_role');

            if ($superAdminRole) {
                return UserRoleChecker::hasGlobalRole($actor, $superAdminRole);
            }

            return false;
        });
    }

    private static function impersonate(Action $action, ?Authenticatable $targetUser, ImpersonationApi $manager, ImpersonationActorAuth $actorAuth): bool
    {
        $currentUser = Filament::auth()->user();
        $guard = config('authz.impersonate.guard', 'web');

        if ($currentUser === null || $targetUser === null) {
            return false;
        }

        if (method_exists($targetUser, 'canBeImpersonated') && ! $targetUser->canBeImpersonated()) {
            return false;
        }

        $impersonateTargetId = $targetUser->getAuthIdentifier();

        if (! ((is_string($impersonateTargetId) || is_int($impersonateTargetId)) && $manager->canAccessTarget($impersonateTargetId))) {
            return false;
        }

        if (! self::isActorAuthorizedToImpersonate($currentUser, $actorAuth)) {
            return false;
        }

        if ($manager->isImpersonating()) {
            return false;
        }

        $backTo = request()->header('referer') ?? Filament::getUrl();

        $fromId = $currentUser->getAuthIdentifier();
        $toId = $targetUser->getAuthIdentifier();

        if (! ((is_string($fromId) || is_int($fromId)) && (is_string($toId) || is_int($toId)) && $manager->take($fromId, $toId, $guard, $backTo))) {
            self::notifyImpersonationFailed();

            return false;
        }

        $action->redirect(BackToUrlSanitizer::sanitize($backTo), navigate: false);

        return true;
    }

    private static function notifyImpersonationFailed(): void
    {
        Notification::make()
            ->danger()
            ->title(__('filament-authz::filament-authz.impersonate.failed_title'))
            ->body(__('filament-authz::filament-authz.impersonate.failed_message'))
            ->send();
    }
}
