<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Search\EntryPoints\Observers;

use AIArmada\Events\Contracts\EventSearchIndexer;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Database\Eloquent\Model;

final class EventObserver
{
    public function __construct(
        private readonly ?EventSearchIndexer $indexer = null,
    ) {}

    public function saved(Model $event): void
    {
        if (! config('events.sync.build_search_documents') || $this->indexer === null) {
            return;
        }

        $this->indexer->index($event);

        if ($event->wasChanged('visibility')
            && $event->getOriginal('visibility') === 'hidden'
            && $event->getAttribute('visibility') !== 'hidden') {
            $eventId = (string) $event->getKey();

            foreach (ModelResolver::occurrenceClass()::query()->where('event_id', $eventId)->get() as $occurrence) {
                $this->indexer->index($occurrence);
            }

            foreach (ModelResolver::sessionClass()::query()->where('event_id', $eventId)->get() as $session) {
                $this->indexer->index($session);
            }
        }
    }

    public function deleted(Model $event): void
    {
        if (! config('events.sync.build_search_documents') || $this->indexer === null) {
            return;
        }

        $this->indexer->remove($event);
    }
}
