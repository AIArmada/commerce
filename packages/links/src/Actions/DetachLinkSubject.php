<?php

declare(strict_types=1);

namespace AIArmada\Links\Actions;

use AIArmada\Links\Events\LinkUpdated;
use AIArmada\Links\Models\Link;
use AIArmada\Links\Persistence\LockOwnedLink;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class DetachLinkSubject
{
    use AsAction;

    public function __construct(private LockOwnedLink $lockOwnedLink) {}

    public function handle(Link $link, string $subjectType, string $subjectId): Link
    {
        $detached = $link->getConnection()->transaction(function () use ($link, $subjectType, $subjectId): Link {
            $resolved = $this->lockOwnedLink->handle($link);

            if ($subjectType === '' || $subjectId === '' || $resolved->subject_type !== $subjectType || $resolved->subject_id !== $subjectId) {
                throw ValidationException::withMessages(['subject_id' => 'The tracked link does not belong to the expected subject.']);
            }

            if (! $resolved->update([
                'subject_id' => null,
                'name' => 'Detached link redirect',
                'parameters' => [],
                'utm_defaults' => [],
            ])) {
                throw new RuntimeException('The tracked link could not be detached.');
            }

            return $resolved;
        });

        $link->setRawAttributes($detached->getAttributes(), true);
        event(new LinkUpdated($detached));

        return $detached;
    }
}
