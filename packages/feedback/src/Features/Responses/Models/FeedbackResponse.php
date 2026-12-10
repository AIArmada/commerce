<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Responses\Models;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Contacting\Data\SocialProfileData;
use AIArmada\Contacting\Features\ContactMethods\Api\ContactMethodsApi;
use AIArmada\Contacting\Features\SocialProfiles\Api\SocialProfilesApi;
use AIArmada\Feedback\Enums\FeedbackResponseStatus;
use AIArmada\Feedback\Features\Responses\Actions\DeleteFeedbackResponseDependentsAction;
use Carbon\CarbonImmutable;
use Eloquent;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use RuntimeException;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $feedback_form_id
 * @property string|null $feedback_invitation_id
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string|null $respondent_type
 * @property string|null $respondent_id
 * @property FeedbackResponseStatus $status
 * @property bool $enforce_respondent_uniqueness
 * @property bool $is_anonymous
 * @property bool $is_editable
 * @property float|null $score
 * @property float|null $max_score
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $reviewed_at
 * @property CarbonImmutable|null $rejected_at
 * @property CarbonImmutable|null $marked_spam_at
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Collection<int, FeedbackAnswer> $answers
 * @property-read Model|Eloquent $subject
 * @property-read Model|Eloquent $respondent
 */
final class FeedbackResponse extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'feedback.owner';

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
        static::deleting(function (self $response): void {
            app(DeleteFeedbackResponseDependentsAction::class)->execute($response);
            app(ContactMethodsApi::class)->deleteContactMethodsForEntity($response->getMorphClass(), (string) $response->getKey());
            app(SocialProfilesApi::class)->deleteSocialProfilesForEntity($response->getMorphClass(), (string) $response->getKey());
        });
    }

    protected $table = 'feedback_responses';

    protected $fillable = [
        'feedback_form_id', 'feedback_invitation_id',
        'subject_type', 'subject_id',
        'respondent_type', 'respondent_id',
        'status', 'enforce_respondent_uniqueness', 'is_anonymous', 'is_editable',
        'score', 'max_score',
        'started_at', 'submitted_at', 'reviewed_at', 'rejected_at', 'marked_spam_at',
        'ip_address', 'user_agent',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'status' => FeedbackResponseStatus::class,
            'enforce_respondent_uniqueness' => 'boolean',
            'is_anonymous' => 'boolean',
            'is_editable' => 'boolean',
            'score' => 'decimal:2',
            'max_score' => 'decimal:2',
            'metadata' => 'array',
            'started_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'rejected_at' => 'immutable_datetime',
            'marked_spam_at' => 'immutable_datetime',
        ];
    }

    public function answers(): HasMany
    {
        return $this->hasMany(FeedbackAnswer::class, 'feedback_response_id');
    }

    public function subject(): MorphTo
    {
        return $this->morphTo('subject');
    }

    public function respondent(): MorphTo
    {
        return $this->morphTo('respondent');
    }

    /** @return MorphMany<Model, $this> */
    public function contactMethods(): MorphMany
    {
        $modelClass = ModelClassGuard::assertModelClass(app(ContactMethodsApi::class)->contactMethodModelClass());

        return $this->morphMany($modelClass, 'contactable');
    }

    /** @return MorphMany<Model, $this> */
    public function socialProfiles(): MorphMany
    {
        $modelClass = ModelClassGuard::assertModelClass(app(SocialProfilesApi::class)->socialProfileModelClass());

        return $this->morphMany($modelClass, 'socialable');
    }

    /** @param ContactMethodData|array<array-key, mixed> $data */
    public function addContactMethod(ContactMethodData | array $data): Model
    {
        $created = app(ContactMethodsApi::class)->createContactMethod(
            $this->getMorphClass(),
            (string) $this->getKey(),
            $data instanceof ContactMethodData ? $data->toArray() : $data,
        );

        $modelClass = ModelClassGuard::assertModelClass(app(ContactMethodsApi::class)->contactMethodModelClass());

        return $modelClass::query()->findOrFail($created->id);
    }

    /** @param SocialProfileData|array<array-key, mixed> $data */
    public function addSocialProfile(SocialProfileData | array $data): Model
    {
        $created = app(SocialProfilesApi::class)->createSocialProfile(
            $this->getMorphClass(),
            (string) $this->getKey(),
            $data instanceof SocialProfileData ? $data->toArray() : $data,
        );

        $modelClass = ModelClassGuard::assertModelClass(app(SocialProfilesApi::class)->socialProfileModelClass());

        return $modelClass::query()->findOrFail($created->id);
    }
}
