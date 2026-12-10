<?php

declare(strict_types=1);

namespace AIArmada\Authz\Features\Impersonation\Api;

use Closure;

interface ImpersonationApi
{
    public function isImpersonating(): bool;

    public function getImpersonatorId(): mixed;

    public function getImpersonatorGuardName(): ?string;

    public function getImpersonatedGuardName(): ?string;

    public function getBackTo(): ?string;

    public function getImpersonator(): ?string;

    public function take(string | int $fromId, string | int $toId, ?string $guardName = null, ?string $backTo = null): bool;

    public function leave(): bool;

    public function clear(): void;

    public function getCurrentAuthGuardName(): ?string;

    public function canAccessTarget(string | int $targetId): bool;

    public function sanitizeBackToUrl(?string $url): string;

    /** @return Closure(\Illuminate\Database\Eloquent\Builder): \Illuminate\Database\Eloquent\Builder */
    public function userQueryScope(): Closure;
}
