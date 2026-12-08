<?php

declare(strict_types=1);

namespace AIArmada\Links\Actions;

use AIArmada\Links\Events\LinkReactivated;
use AIArmada\Links\Models\Link;
use AIArmada\Links\Persistence\LockOwnedLink;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class ReactivateLink
{
    use AsAction;

    public function __construct(private LockOwnedLink $lockOwnedLink) {}

    public function handle(Link $link): Link
    {
        [$resolved, $changed] = $link->getConnection()->transaction(function () use ($link): array {
            $resolved = $this->lockOwnedLink->handle($link);

            if ($resolved->deactivated_at === null) {
                return [$resolved, false];
            }

            if (! $resolved->update(['deactivated_at' => null])) {
                throw new RuntimeException('The tracked link reactivation was cancelled.');
            }

            return [$resolved, true];
        });

        $link->setRawAttributes($resolved->getAttributes(), true);

        if ($changed) {
            event(new LinkReactivated($resolved));
        }

        return $resolved;
    }
}
