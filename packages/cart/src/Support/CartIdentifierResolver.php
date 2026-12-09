<?php

declare(strict_types=1);

namespace AIArmada\Cart\Support;

use Illuminate\Contracts\Auth\Factory;
use Illuminate\Session\SessionManager;
use RuntimeException;
use Throwable;

final class CartIdentifierResolver
{
    public function resolve(?string $customIdentifier = null): string
    {
        if ($customIdentifier !== null) {
            return $customIdentifier;
        }

        $authenticatedId = $this->resolveAuthenticatedUserId();

        if ($authenticatedId !== null) {
            return $authenticatedId;
        }

        $sessionId = $this->resolveSessionId();

        if ($sessionId !== null && $sessionId !== '') {
            return $sessionId;
        }

        throw new RuntimeException(
            'Cart identifier cannot be determined: neither auth nor session services are available'
        );
    }

    public function resolveAuthenticatedUserId(): ?string
    {
        if (! $this->isAuthenticated()) {
            return null;
        }

        $identifier = $this->guardId();

        if ($identifier === null || $identifier === '') {
            throw new RuntimeException(
                'Cart identifier cannot be determined: the authenticated user has no ID'
            );
        }

        return $identifier;
    }

    public function resolveSessionId(): ?string
    {
        try {
            if (! app()->bound('session')) {
                return null;
            }

            return app(SessionManager::class)->getId();
        } catch (Throwable) {
            return null;
        }
    }

    private function isAuthenticated(): bool
    {
        try {
            return app()->bound('auth') && app(Factory::class)->guard()->check();
        } catch (Throwable) {
            return false;
        }
    }

    private function guardId(): ?string
    {
        try {
            $id = app(Factory::class)->guard()->id();
        } catch (Throwable) {
            return null;
        }

        return is_string($id) || is_int($id) ? (string) $id : null;
    }
}
