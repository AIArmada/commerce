<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Models;

use AIArmada\Events\Data\EventRegistrationQuestionStatus;
use AIArmada\Events\Data\EventRegistrationQuestionType;
use AIArmada\Events\Database\Factories\EventRegistrationQuestionFactory;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Events\Platform\ScopesByEventOwner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * A reusable participant question definition.
 *
 * Questions are scoped to an event, occurrence, or session. Answers retain a
 * snapshot of the question text, so editing or archiving a question never
 * changes historical registration records.
 *
 * @property string $id
 * @property string $event_id
 * @property string|null $event_occurrence_id
 * @property string|null $event_session_id
 * @property string $field_key
 * @property string $question
 * @property string|null $description
 * @property EventRegistrationQuestionType $type
 * @property array<int, string>|null $options
 * @property bool $is_required
 * @property EventRegistrationQuestionStatus $status
 * @property Carbon|null $archived_at
 * @property int|null $order_column
 * @property array<string, mixed>|null $metadata
 */
final class EventRegistrationQuestion extends Model
{
    use HasFactory;
    use HasUuids;
    use ScopesByEventOwner;

    /** @var array<string, mixed> */
    public array $sortable = [
        'order_column_name' => 'order_column',
        'sort_when_creating' => true,
    ];

    protected $fillable = [
        'event_id',
        'event_occurrence_id',
        'event_session_id',
        'field_key',
        'question',
        'description',
        'type',
        'options',
        'is_required',
        'status',
        'archived_at',
        'order_column',
        'metadata',
    ];

    protected $table = 'event_registration_questions';

    protected function casts(): array
    {
        return [
            'type' => EventRegistrationQuestionType::class,
            'options' => 'array',
            'is_required' => 'boolean',
            'status' => EventRegistrationQuestionStatus::class,
            'archived_at' => 'immutable_datetime',
            'order_column' => 'integer',
            'metadata' => 'array',
        ];
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', EventRegistrationQuestionStatus::Active->value);
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function event(): BelongsTo
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = ModelResolver::eventClass();

        return $this->belongsTo($modelClass, 'event_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function occurrence(): BelongsTo
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = ModelResolver::occurrenceClass();

        return $this->belongsTo($modelClass, 'event_occurrence_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function session(): BelongsTo
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = ModelResolver::sessionClass();

        return $this->belongsTo($modelClass, 'event_session_id');
    }

    public function delete(): ?bool
    {
        $rejected = new RuntimeException('Model deletion was rejected.');

        try {
            return $this->getConnection()->transaction(function () use ($rejected): ?bool {
                $deleted = parent::delete();

                if ($deleted === false) {
                    throw $rejected;
                }

                return $deleted;
            });
        } catch (RuntimeException $exception) {
            if ($exception === $rejected) {
                return false;
            }

            throw $exception;
        }
    }

    protected static function booted(): void
    {
        static::creating(function (EventRegistrationQuestion $model): void {
            if ($model->shouldSortWhenCreating()) {
                $model->setHighestOrderNumber();
            }
        });
    }

    public function setHighestOrderNumber(): void
    {
        $this->order_column = $this->getHighestOrderNumber() + 1;
    }

    public function getHighestOrderNumber(): int
    {
        return (int) $this->buildSortQuery()->max('order_column');
    }

    public function getLowestOrderNumber(): int
    {
        return (int) $this->buildSortQuery()->min('order_column');
    }

    public function scopeOrdered(Builder $query, string $direction = 'asc'): Builder
    {
        return $query->orderBy('order_column', $direction === 'desc' ? 'desc' : 'asc');
    }

    public function determineOrderColumnName(): string
    {
        return $this->sortable['order_column_name'] ?? config('eloquent-sortable.order_column_name', 'order_column');
    }

    public function shouldSortWhenCreating(): bool
    {
        return $this->sortable['sort_when_creating'] ?? config('eloquent-sortable.sort_when_creating', true);
    }

    public function isLastInOrder(): bool
    {
        return (int) $this->order_column === $this->getHighestOrderNumber();
    }

    public function isFirstInOrder(): bool
    {
        return (int) $this->order_column === $this->getLowestOrderNumber();
    }

    public function buildSortQuery(): Builder
    {
        return static::query()
            ->where('event_id', $this->event_id)
            ->where(function (Builder $scope): void {
                $scope->where('event_occurrence_id', $this->event_occurrence_id)
                    ->where('event_session_id', $this->event_session_id);
            });
    }

    protected static function newFactory(): Factory
    {
        return EventRegistrationQuestionFactory::new();
    }
}
