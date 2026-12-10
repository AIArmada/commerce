<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Inbox\Actions;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\Communications\Contracts\PayloadRedactor;
use AIArmada\Communications\Enums\NotificationFamily;
use AIArmada\Communications\Enums\NotificationPriority;
use AIArmada\Communications\Enums\NotificationTrigger;
use AIArmada\Communications\Features\Inbox\Models\NotificationInbox;
use AIArmada\Communications\Models\Communication;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;

final readonly class ManageInboxEntries
{
    public function __construct(
        private PayloadRedactor $redactor,
    ) {}

    /** @param array<string, mixed>|null $data */
    public function create(
        MorphMany | Model $recipient,
        Communication $communication,
        NotificationFamily $family,
        NotificationPriority $priority,
        NotificationTrigger $trigger,
        string $title,
        ?string $body = null,
        ?array $data = null,
        ?CarbonInterface $scheduledAt = null,
    ): NotificationInbox {
        $recipientModel = $recipient instanceof Model ? $recipient : $recipient->getParent();

        return (new NotificationInbox)->getConnection()->transaction(function () use ($recipientModel, $communication, $family, $priority, $trigger, $title, $body, $data, $scheduledAt): NotificationInbox {
            $this->validateOwnedModels(collect([$recipientModel]), lock: true);
            $this->validateOwnedModels(collect([$communication]));

            return $this->persist(
                $recipientModel,
                $communication,
                $family,
                $priority,
                $trigger,
                $title,
                $body,
                $data,
                $scheduledAt,
            );
        });
    }

    /**
     * Create inbox entries for multiple recipients in one transaction while
     * retaining model events and observers for every entry.
     *
     * @param  iterable<int, MorphMany|Model>  $recipients
     * @param  array<string, mixed>|null  $data
     * @return Collection<int, NotificationInbox>
     */
    public function createMany(
        iterable $recipients,
        Communication $communication,
        NotificationFamily $family,
        NotificationPriority $priority,
        NotificationTrigger $trigger,
        string $title,
        ?string $body = null,
        ?array $data = null,
        ?CarbonInterface $scheduledAt = null,
    ): Collection {
        $recipientModels = collect($recipients)
            ->map(fn (MorphMany | Model $recipient): Model => $recipient instanceof Model ? $recipient : $recipient->getParent())
            ->values();

        return (new NotificationInbox)->getConnection()->transaction(function () use ($recipientModels, $communication, $family, $priority, $trigger, $title, $body, $data, $scheduledAt): Collection {
            $this->validateOwnedModels($recipientModels, lock: true);
            $this->validateOwnedModels(collect([$communication]));

            return $recipientModels->unique(fn (Model $recipient): string => $recipient->getMorphClass() . ':' . $recipient->getKey())->values()->map(fn (Model $recipient): NotificationInbox => $this->persist(
                $recipient,
                $communication,
                $family,
                $priority,
                $trigger,
                $title,
                $body,
                $data,
                $scheduledAt,
            ));
        });
    }

    public function countPrunable(?CarbonInterface $before = null): int
    {
        return $this->prunableQuery($before)->count();
    }

    public function markAsRead(MorphMany | Model $recipient, string $id): void
    {
        $this->recipientQuery($recipient)
            ->where('id', $id)
            ->whereNull('read_at')
            ->update(['read_at' => CarbonImmutable::now()]);
    }

    public function markAllAsRead(MorphMany | Model $recipient): void
    {
        $this->recipientQuery($recipient)->whereNull('read_at')->update(['read_at' => CarbonImmutable::now()]);
    }

    public function archive(MorphMany | Model $recipient, string $id): void
    {
        $this->recipientQuery($recipient)
            ->where('id', $id)
            ->whereNull('archived_at')
            ->update(['archived_at' => CarbonImmutable::now()]);
    }

    public function archiveRead(MorphMany | Model $recipient): void
    {
        $this->recipientQuery($recipient)
            ->whereNotNull('read_at')
            ->whereNull('archived_at')
            ->where('created_at', '<', CarbonImmutable::now()->subDays(30))
            ->update(['archived_at' => CarbonImmutable::now()]);
    }

    public function prune(?CarbonInterface $before = null): int
    {
        $pruned = 0;

        $this->prunableQuery($before)->select('id')->chunkById(500, function (Collection $records) use (&$pruned, $before): void {
            $ids = $records->modelKeys();

            if ($ids === []) {
                return;
            }

            $pruned += (new NotificationInbox)->getConnection()->transaction(function () use ($ids, $before): int {
                $lockedIds = $this->prunableQuery($before)
                    ->whereKey($ids)
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();

                if ($lockedIds === []) {
                    return 0;
                }

                return $this->prunableQuery($before)->whereKey($lockedIds)->delete();
            });
        });

        return $pruned;
    }

    /**
     * @return Builder<NotificationInbox>
     */
    private function prunableQuery(?CarbonInterface $before = null): Builder
    {
        $before ??= CarbonImmutable::now()->subDays(90);

        /** @var OwnerScopeConfig $config */
        $config = NotificationInbox::ownerScopeConfig();

        if (! $config->enabled) {
            return NotificationInbox::query()
                ->whereNotNull('archived_at')
                ->where('archived_at', '<', $before);
        }

        $owner = OwnerContext::resolveConfigured($config);

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            'Pruning inbox entries requires an owner context or explicit global context.',
        );

        return NotificationInbox::query()
            ->forOwner($owner, includeGlobal: false)
            ->whereNotNull('archived_at')
            ->where('archived_at', '<', $before);
    }

    /** @return Builder<NotificationInbox> */
    private function recipientQuery(MorphMany | Model $recipient): Builder
    {
        $recipientModel = $recipient instanceof Model ? $recipient : $recipient->getParent();
        $this->validateOwnedModels(collect([$recipientModel]));

        return NotificationInbox::query()
            ->where('recipient_type', $recipientModel->getMorphClass())
            ->where('recipient_id', $recipientModel->getKey());
    }

    /** @param array<string, mixed>|null $data */
    private function persist(
        Model $recipient,
        Communication $communication,
        NotificationFamily $family,
        NotificationPriority $priority,
        NotificationTrigger $trigger,
        string $title,
        ?string $body,
        ?array $data,
        ?CarbonInterface $scheduledAt,
    ): NotificationInbox {
        $inbox = new NotificationInbox;
        $inbox->recipient_type = $recipient->getMorphClass();
        $inbox->recipient_id = $recipient->getKey();
        $inbox->communication_id = $communication->id;
        $inbox->family = $family;
        $inbox->priority = $priority;
        $inbox->trigger = $trigger;
        $inbox->title = $title;
        $inbox->body = $body;
        $inbox->data = $data !== null ? $this->redactor->redact($data) : null;
        $inbox->scheduled_at = $scheduledAt !== null ? CarbonImmutable::instance($scheduledAt) : null;
        if (! $inbox->save()) {
            throw new RuntimeException('Recipient inbox save was cancelled.');
        }

        return $inbox;
    }

    /**
     * @template TModel of Model
     *
     * @param  Collection<int, TModel>  $models
     */
    private function validateOwnedModels(Collection $models, bool $lock = false): void
    {
        $connection = (new NotificationInbox)->getConnection();

        foreach ($models as $model) {
            if (! $model->exists || $model->getKey() === null) {
                throw new InvalidArgumentException('Inbox references must be persisted.');
            }

            if ($model->getConnection() !== $connection) {
                throw new InvalidArgumentException('Inbox references must share a database connection.');
            }
        }

        $models->groupBy(static fn (Model $model): string => $model::class)
            ->sortKeys()
            ->each(function (Collection $group) use ($lock, $connection): void {
                $first = $group->first();
                if (! $first instanceof Model) {
                    return;
                }

                $modelClass = $first::class;
                $canonical = new $modelClass;
                if ($canonical->getConnection() !== $connection) {
                    throw new InvalidArgumentException('Canonical inbox references must share a database connection.');
                }

                $query = $canonical->newQuery();
                if (method_exists($modelClass, 'ownerScopeConfig')) {
                    /** @var OwnerScopeConfig $config */
                    $config = $modelClass::ownerScopeConfig();

                    if ($config->enabled) {
                        $owner = OwnerContext::resolveConfigured($config);

                        OwnerContext::assertResolvedOrExplicitGlobal(
                            $owner,
                            sprintf('%s requires an owner context or explicit global context.', $modelClass),
                        );

                        $query = OwnerQuery::applyToEloquentBuilder(
                            $query->withoutGlobalScope(OwnerScope::class),
                            $owner,
                            false,
                            $config->ownerTypeColumn,
                            $config->ownerIdColumn,
                        );
                    } elseif (! $lock) {
                        return;
                    }
                } elseif (! $lock) {
                    return;
                }

                $ids = $group
                    ->map(static fn (Model $model): string => (string) $model->getKey())
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                foreach (array_chunk($ids, 100) as $batch) {
                    $selected = (clone $query)->whereKey($batch);
                    $found = $lock
                        ? $selected->orderBy($canonical->getKeyName())->lockForUpdate()->pluck($canonical->getKeyName())->all()
                        : $selected->count();

                    if ((is_array($found) ? count($found) : $found) !== count($batch)) {
                        throw new AuthorizationException('Inbox references must belong to the current owner scope.');
                    }
                }
            });
    }
}
