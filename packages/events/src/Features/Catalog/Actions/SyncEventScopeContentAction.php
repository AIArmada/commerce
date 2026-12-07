<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventAudience;
use AIArmada\Events\Features\Catalog\Models\EventAudienceProfile;
use AIArmada\Events\Features\Catalog\Models\EventLink;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Platform\EventScopeWriteLock;
use InvalidArgumentException;
use RuntimeException;

final readonly class SyncEventScopeContentAction
{
    public function __construct(private EventScopeWriteLock $lock) {}

    /**
     * @param  array<string, string|null>  $links
     * @param  array<string, list<string>>  $audiences
     */
    public function handle(
        Event | EventOccurrence | EventSession $scope,
        array $links = [],
        array $audiences = [],
        bool $writeChildFriendly = false,
        ?bool $childFriendly = null,
    ): void {
        if (count($links) > 100 || count($audiences) > 100) {
            throw new InvalidArgumentException('Event content exceeds the supported number of groups.');
        }

        foreach ($links as $type => $url) {
            $this->validateText($type);

            if ($url !== null) {
                $this->validateText($url);
            }
        }

        foreach ($audiences as $type => $values) {
            $this->validateText($type);

            if (count($values) > 100 || count(array_unique($values)) !== count($values)) {
                throw new InvalidArgumentException('Audience values must be unique and bounded.');
            }

            foreach ($values as $value) {
                $this->validateText($value);
            }
        }

        if ($links === [] && $audiences === [] && ! $writeChildFriendly) {
            return;
        }

        $connection = $scope->getConnection();

        foreach ([EventLink::class, EventAudience::class, EventAudienceProfile::class] as $class) {
            if ((new $class)->getConnection() !== $connection) {
                throw new RuntimeException('Event content and its scope must share a database connection.');
            }
        }

        $connection->transaction(function () use ($scope, $links, $audiences, $writeChildFriendly, $childFriendly): void {
            $resolved = $this->lock->handle($scope);
            $key = [
                'event_id' => $resolved['event_id'],
                'event_occurrence_id' => $resolved['occurrence_id'],
                'event_session_id' => $resolved['session_id'],
            ];

            if ($links !== []) {
                $existing = EventLink::query()->where($key)->where('visibility', 'public')->whereIn('link_type', array_keys($links))->orderBy('id')->lockForUpdate()->get()->groupBy('link_type');

                foreach ($links as $type => $url) {
                    $rows = $existing->get($type, collect());
                    $row = $rows->first();

                    if ($url !== null) {
                        $row ??= new EventLink($key + ['link_type' => $type, 'visibility' => 'public']);
                        $row->fill(['url' => $url]);

                        if ($row->isDirty() && ! $row->save()) {
                            throw new RuntimeException('Event link persistence was cancelled.');
                        }
                    }

                    foreach ($rows as $candidate) {
                        if (($url === null || $candidate !== $row) && ! $candidate->delete()) {
                            throw new RuntimeException('Event link deletion was cancelled.');
                        }
                    }
                }
            }

            if ($audiences !== []) {
                $existing = EventAudience::query()->where($key)->whereIn('audience_type', array_keys($audiences))->orderBy('id')->lockForUpdate()->get()->groupBy('audience_type');

                foreach ($audiences as $type => $values) {
                    $rows = $existing->get($type, collect());
                    $retained = [];

                    foreach ($values as $position => $value) {
                        $row = $rows->firstWhere('value', $value) ?? new EventAudience($key + ['audience_type' => $type, 'value' => $value]);
                        $row->sort_order = $position;

                        if ($row->isDirty() && ! $row->save()) {
                            throw new RuntimeException('Event audience persistence was cancelled.');
                        }

                        $retained[] = $row->id;
                    }

                    foreach ($rows as $row) {
                        if (! in_array($row->id, $retained, true) && ! $row->delete()) {
                            throw new RuntimeException('Event audience deletion was cancelled.');
                        }
                    }
                }
            }

            if ($writeChildFriendly) {
                $rows = EventAudienceProfile::query()->where($key)->orderBy('id')->lockForUpdate()->limit(2)->get();

                if ($rows->count() > 1) {
                    throw new RuntimeException('Multiple audience profiles match the same scope.');
                }

                $profile = $rows->first() ?? new EventAudienceProfile($key);
                $profile->is_child_friendly = $childFriendly;

                if ($profile->isDirty() && ! $profile->save()) {
                    throw new RuntimeException('Event audience profile persistence was cancelled.');
                }
            }
        });
    }

    private function validateText(string $value): void
    {
        if (mb_trim($value) === '' || mb_strlen($value) > 255) {
            throw new InvalidArgumentException('Event content values must contain between 1 and 255 characters.');
        }
    }
}
