<?php

declare(strict_types=1);

namespace AIArmada\FilamentAuthz\Tables\Actions;

use AIArmada\Authz\Features\Impersonation\Api\ImpersonationApi;
use AIArmada\Authz\Support\UserRoleChecker;
use AIArmada\FilamentAuthz\Support\ImpersonationActorAuth;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

class ImpersonateTableAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'impersonate';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('')
            ->tooltip(__('filament-authz::filament-authz.impersonate.action'))
            ->icon('heroicon-o-identification')
            ->color('warning')
            ->iconButton()
            ->modalHeading(__('filament-authz::filament-authz.impersonate.modal_heading'))
            ->modalDescription(__('filament-authz::filament-authz.impersonate.modal_description'))
            ->modalSubmitActionLabel(__('filament-authz::filament-authz.impersonate.confirm'))
            ->form([
                Select::make('redirect_to')
                    ->label(__('filament-authz::filament-authz.impersonate.redirect_label'))
                    ->options(fn (): array => $this->getRedirectOptions())
                    ->default('/')
                    ->required()
                    ->native(true)
                    ->helperText(__('filament-authz::filament-authz.impersonate.redirect_helper')),
            ])
            ->visible(fn (Model $record): bool => $this->canImpersonate($record))
            ->action(fn (Model $record, array $data) => $this->impersonate($record, $data['redirect_to'] ?? '/'));
    }

    /**
     * @return array<string, string>
     */
    protected function getRedirectOptions(): array
    {
        $options = [
            '/' => __('filament-authz::filament-authz.impersonate.redirect_frontpage'),
        ];

        foreach (Filament::getPanels() as $panel) {
            /** @var Panel $panel */
            $panelId = $panel->getId();
            $panelPath = $panel->getPath();
            $panelName = str($panelId)->title()->replace('-', ' ')->toString();

            $options['/' . mb_ltrim($panelPath, '/')] = $panelName . ' ' . __('filament-authz::filament-authz.impersonate.redirect_panel_suffix');
        }

        return $options;
    }

    protected function canImpersonate(Model $record): bool
    {
        if (! config('filament-authz.impersonate.enabled', true)) {
            return false;
        }

        $currentUser = Filament::auth()->user();
        $manager = app(ImpersonationApi::class);

        if ($currentUser === null || ! $record instanceof Authenticatable) {
            return false;
        }

        if ($currentUser::class === $record::class && (string) $currentUser->getAuthIdentifier() === (string) $record->getAuthIdentifier()) {
            return false;
        }

        if ($manager->isImpersonating()) {
            return false;
        }

        if (method_exists($record, 'canBeImpersonated') && ! $record->canBeImpersonated()) {
            return false;
        }

        if (! $this->isActorAuthorizedToImpersonate($currentUser)) {
            return false;
        }

        $recordId = $record->getAuthIdentifier();

        return (is_string($recordId) || is_int($recordId)) && $manager->canAccessTarget($recordId);
    }

    private function isActorAuthorizedToImpersonate(Authenticatable $actor): bool
    {
        return app(ImpersonationActorAuth::class)->isAuthorized($actor, function () use ($actor): bool {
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

    protected function impersonate(Model $record, string $redirectTo = '/'): bool
    {
        if (! $record instanceof Authenticatable) {
            return false;
        }

        $manager = app(ImpersonationApi::class);

        if (method_exists($record, 'canBeImpersonated') && ! $record->canBeImpersonated()) {
            return false;
        }

        $targetId = $record->getAuthIdentifier();

        if (! ((is_string($targetId) || is_int($targetId)) && $manager->canAccessTarget($targetId))) {
            return false;
        }

        $currentUser = Filament::auth()->user();
        $guard = config('authz.impersonate.guard', 'web');

        if ($currentUser === null) {
            return false;
        }

        if (! $this->isActorAuthorizedToImpersonate($currentUser)) {
            return false;
        }

        if ($manager->isImpersonating()) {
            return false;
        }

        $backTo = request()->header('referer') ?? Filament::getUrl();

        $fromId = $currentUser->getAuthIdentifier();
        $toId = $record->getAuthIdentifier();

        $success = (is_string($fromId) || is_int($fromId)) && (is_string($toId) || is_int($toId))
            ? $manager->take($fromId, $toId, $guard, $backTo)
            : false;

        if ($success) {
            $sanitizedRedirectTo = $this->sanitizeRedirectPath($redirectTo);

            $this->redirect($sanitizedRedirectTo, navigate: false);

            return true;
        }

        return false;
    }

    private function sanitizeRedirectPath(string $path): string
    {
        if ($path === '' || preg_match('/^[a-zA-Z][a-zA-Z0-9+\-.]*:\/\//', $path) === 1 || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return '/';
        }

        $normalizedPath = '/' . mb_ltrim($path, '/');
        $allowedPaths = ['/'];

        foreach (Filament::getPanels() as $panel) {
            $allowedPaths[] = '/' . mb_ltrim((string) $panel->getPath(), '/');
        }

        return in_array($normalizedPath, array_unique($allowedPaths), true) ? $normalizedPath : '/';
    }
}
