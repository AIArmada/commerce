<?php

declare(strict_types=1);

namespace AIArmada\FilamentAuthz\Support;

use Illuminate\Contracts\Auth\Authenticatable;

final class ImpersonationActorAuth
{
    /** @var array<string, bool> */
    private array $verdicts = [];

    /**
     * @param  callable():bool  $resolver
     */
    public function isAuthorized(Authenticatable $actor, callable $resolver): bool
    {
        $key = $actor::class . '|' . $actor->getAuthIdentifier() . '|' . $this->teamKey();

        return $this->verdicts[$key] ??= (bool) $resolver();
    }

    public function clear(): void
    {
        $this->verdicts = [];
    }

    private function teamKey(): string
    {
        $teamId = getPermissionsTeamId();

        if ($teamId === null) {
            return 'null';
        }

        return (string) $teamId;
    }
}
