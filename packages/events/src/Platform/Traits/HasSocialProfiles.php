<?php

declare(strict_types=1);

namespace AIArmada\Events\Platform\Traits;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Contacting\Data\SocialProfileData;
use AIArmada\Contacting\Features\SocialProfiles\Api\SocialProfilesApi;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

trait HasSocialProfiles
{
    protected static function bootHasSocialProfiles(): void
    {
        static::deleting(static function (Model $model): void {
            app(SocialProfilesApi::class)->deleteSocialProfilesForEntity(
                $model->getMorphClass(),
                (string) $model->getKey(),
            );
        });
    }

    /**
     * @return MorphMany<Model, $this>
     */
    public function socialProfiles(): MorphMany
    {
        return $this->morphMany(ModelClassGuard::assertModelClass(app(SocialProfilesApi::class)->socialProfileModelClass()), 'socialable');
    }

    /**
     * @return MorphMany<Model, $this>
     */
    public function publicSocialProfiles(): MorphMany
    {
        return $this->socialProfiles()->where('is_public', true);
    }

    public function primarySocialProfile(?string $platform = null, ?string $purpose = null, bool $publicOnly = false): ?Model
    {
        $now = CarbonImmutable::now();
        $query = $this->socialProfiles()
            ->when($platform !== null, fn ($query) => $query->where('platform', $platform))
            ->when($purpose !== null, fn ($query) => $query->where('purpose', $purpose))
            ->where('is_primary', true)
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('valid_from')->orWhere('valid_from', '<=', $now);
            })
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('valid_until')->orWhere('valid_until', '>=', $now);
            });

        if ($publicOnly) {
            $query->where('is_public', true);
        }

        return $query->orderBy('sort_order')->first();
    }

    /**
     * @return MorphMany<Model, $this>
     */
    public function socialProfilesForPlatform(string $platform): MorphMany
    {
        return $this->socialProfiles()->where('platform', $platform);
    }

    /** @param SocialProfileData|array<array-key, mixed> $data */
    public function addSocialProfile(SocialProfileData | array $data): Model
    {
        $attributes = $data instanceof SocialProfileData ? $data->toArray() : $data;

        $created = app(SocialProfilesApi::class)->createSocialProfile(
            $this->getMorphClass(),
            (string) $this->getKey(),
            $attributes,
        );

        $socialProfileClass = ModelClassGuard::assertModelClass(app(SocialProfilesApi::class)->socialProfileModelClass());

        return $socialProfileClass::query()->findOrFail($created->id);
    }
}
