<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Data\RegistrationMode;
use AIArmada\Events\Data\ScheduleKind;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\States\EventStatus\PendingReview;
use AIArmada\Events\Features\Catalog\States\EventStatus\Scheduled;
use AIArmada\Events\Platform\EventContentNormalizer;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Ticketing\Enums\PricingMode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class ManageEventAction
{
    private const array PROTECTED_ATTRIBUTES = [
        'id',
        'owner_type',
        'owner_id',
        'created_by_type',
        'created_by_id',
        'status',
        'status_reason',
        'published_at',
        'cancelled_at',
        'postponed_at',
        'archived_at',
        'completed_at',
        'last_state_change_at',
        'created_at',
        'updated_at',
    ];

    public function __construct(private EventContentNormalizer $normalizer) {}

    /** @param array<string, mixed> $data */
    public function save(?string $eventId, array $data, mixed $actor): Event
    {
        if (! $actor instanceof Authenticatable) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($eventId, $data, $actor): Event {
            $class = ModelResolver::eventClass();

            if ($eventId !== null) {
                EventWriteGuard::findOrFail($eventId);
            }

            $event = $eventId === null ? new $class : $class::query()->whereKey($eventId)->lockForUpdate()->firstOrFail();

            if (! $event instanceof Event) {
                throw new LogicException('Configured event model must extend Event.');
            }

            Gate::forUser($actor)->authorize($eventId === null ? 'create' : 'update', $eventId === null ? $class : $event);

            $scope = $event::ownerScopeConfig();
            $fillable = array_values(array_diff($event->getFillable(), [
                ...self::PROTECTED_ATTRIBUTES,
                $scope->ownerTypeColumn,
                $scope->ownerIdColumn,
            ]));
            $attributes = Arr::only($data, $fillable);
            $venueClass = ModelResolver::venueClass();

            Validator::make($attributes, [
                'title' => [$eventId === null ? 'required' : 'sometimes', 'string', 'max:255'],
                'slug' => [$eventId === null ? 'required' : 'sometimes', 'string', 'max:255', $this->slugRule($event, $eventId === null)],
                'summary' => ['sometimes', 'nullable', 'string'],
                'description' => ['sometimes', 'nullable', 'string'],
                'type' => ['sometimes', 'nullable', 'string', 'max:255'],
                'visibility' => ['sometimes', 'string', Rule::in(array_keys(EventVisibility::options()))],
                'delivery_mode' => ['sometimes', 'nullable', Rule::in([Event::DELIVERY_PHYSICAL, Event::DELIVERY_ONLINE, Event::DELIVERY_HYBRID])],
                'schedule_kind' => ['sometimes', Rule::enum(ScheduleKind::class)],
                'pricing_mode' => ['sometimes', 'nullable', Rule::enum(PricingMode::class)],
                'registration_mode' => ['sometimes', 'nullable', Rule::enum(RegistrationMode::class)],
                'issue_passes_for_free' => ['sometimes', 'nullable', 'boolean'],
                'timezone' => ['sometimes', 'nullable', 'timezone'],
                'default_venue_id' => ['sometimes', 'nullable', 'uuid', Rule::exists((new $venueClass)->getTable(), 'id')],
                'metadata' => ['sometimes', 'nullable', 'array'],
            ])->validate();

            $attributes = $this->normalizer->normalize($attributes);

            if ($eventId === null) {
                $event->visibility = Event::PUBLIC;
                $event->delivery_mode = Event::DELIVERY_PHYSICAL;
            }

            $event->fill($attributes);

            if (blank($event->title) || blank($event->slug)) {
                throw ValidationException::withMessages(['title' => 'An event title and slug are required.']);
            }

            $status = $data['status'] ?? 'draft';

            if ($eventId === null && ! in_array($status, ['draft', 'pending_review', 'scheduled'], true)) {
                throw ValidationException::withMessages(['status' => 'New events must begin in draft, pending review or scheduled status.']);
            }

            if ($eventId === null) {
                $event->setAttribute('status', Event::DRAFT);
                $event->last_state_change_at = CarbonImmutable::now();
            }

            $event->save();

            if ($eventId === null && $status !== 'draft') {
                $event->status->transitionTo($status === 'scheduled' ? Scheduled::class : PendingReview::class);
            }

            return $event;
        });
    }

    public function delete(string $eventId, mixed $actor): bool
    {
        if (! $actor instanceof Authenticatable) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($eventId, $actor): bool {
            EventWriteGuard::findOrFail($eventId);
            $event = ModelResolver::eventClass()::query()->whereKey($eventId)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('delete', $event);

            return (bool) $event->delete();
        });
    }

    private function slugRule(Event $event, bool $creating): Unique
    {
        $rule = Rule::unique($event->getTable(), 'slug');

        if (! $creating) {
            $rule->ignore((string) $event->getKey());
        }

        $scope = $event::ownerScopeConfig();

        if (! $scope->enabled) {
            return $rule;
        }

        if (! $creating) {
            return $rule
                ->where($scope->ownerTypeColumn, $event->getAttribute($scope->ownerTypeColumn))
                ->where($scope->ownerIdColumn, $event->getAttribute($scope->ownerIdColumn));
        }

        $owner = $scope->autoAssignOnCreate ? OwnerContext::resolve() : null;

        return $rule
            ->where($scope->ownerTypeColumn, $owner instanceof Model ? $owner->getMorphClass() : null)
            ->where($scope->ownerIdColumn, $owner instanceof Model ? $owner->getKey() : null);
    }
}
