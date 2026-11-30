<?php

declare(strict_types=1);

namespace AIArmada\Events\Drivers;

use AIArmada\Events\Contracts\EventEngagementManager;

final class NullEventEngagementDriver implements EventEngagementManager
{
    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|null
     */
    public function follow(mixed $actor, mixed $eventTarget, array $options = []): ?array
    {
        return null;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|null
     */
    public function bookmark(mixed $actor, mixed $eventTarget, array $options = []): ?array
    {
        return null;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|null
     */
    public function respond(mixed $actor, mixed $eventTarget, string $responseType, array $options = []): ?array
    {
        return null;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|null
     */
    public function subscribe(mixed $actor, mixed $eventTarget = null, array $options = []): ?array
    {
        return null;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|null
     */
    public function remind(mixed $actor, mixed $eventTarget, array $options = []): ?array
    {
        return null;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>|null
     */
    public function share(mixed $actor, mixed $eventTarget, array $options = []): ?array
    {
        return null;
    }

    /** @return array<string, mixed> */
    public function stateFor(mixed $actor, mixed $eventTarget): array
    {
        return [];
    }
}
