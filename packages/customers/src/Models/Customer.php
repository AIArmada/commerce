<?php

declare(strict_types=1);

namespace AIArmada\Customers\Models;

use AIArmada\Addressing\Contracts\AddressAttachmentWriter;
use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressAdminApi;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Persistence\DeletesAtomically;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Contacting\Contracts\ContactMethodNormalizer;
use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Contacting\Data\MissingValue;
use AIArmada\Contacting\Data\SocialProfileData;
use AIArmada\Contacting\Features\ContactMethods\Api\ContactMethodsApi;
use AIArmada\Contacting\Features\SocialProfiles\Api\SocialProfilesApi;
use AIArmada\Customers\Concerns\HasCustomerLifecycle;
use AIArmada\Customers\Concerns\HasCustomerSegmentation;
use AIArmada\Customers\Enums\CustomerStatus;
use AIArmada\Customers\Events\CustomerCreated;
use AIArmada\Customers\Events\CustomerUpdated;
use AIArmada\Customers\Features\Identity\Api\CustomerDependentsCleaner;
use AIArmada\Customers\Features\Identity\Api\IdentityApi;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Validation\ValidationException;
use LogicException;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\File;
use Spatie\Tags\HasTags;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string|null $user_id
 * @property string|null $person_id
 * @property string $first_name
 * @property string $last_name
 * @property string|null $company
 * @property bool $is_guest
 * @property CustomerStatus $status
 * @property bool $accepts_marketing
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable|null $registered_at
 * @property CarbonImmutable|null $activated_at
 * @property CarbonImmutable|null $deactivated_at
 * @property CarbonImmutable|null $suspended_at
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $marketing_consented_at
 * @property CarbonImmutable|null $marketing_revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read string $full_name
 * @property-read Model|null $user
 * @property-read Model|null $person
 * @property-read Model|null $owner
 * @property-read Collection<int, Model> $addresses
 * @property-read Collection<int, Model> $contactMethods
 * @property-read Collection<int, Model> $socialProfiles
 * @property-read Collection<int, Model> $segments
 * @property-read Collection<int, Model> $notes
 * @property-read Collection<int, Model> $groups
 */
final class Customer extends Model implements Auditable, HasMedia
{
    use DeletesAtomically;
    use HasCommerceAudit;
    use HasCustomerLifecycle;
    use HasCustomerSegmentation;
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasTags;
    use HasUuids;
    use InteractsWithMedia;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'customers.owner';

    protected $table = 'customers';

    protected $fillable = [
        'first_name',
        'last_name',
        'company',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'status' => CustomerStatus::class,
        'accepts_marketing' => 'boolean',
        'is_guest' => 'boolean',
        'metadata' => 'array',
        'registered_at' => 'immutable_datetime',
        'activated_at' => 'immutable_datetime',
        'deactivated_at' => 'immutable_datetime',
        'suspended_at' => 'immutable_datetime',
        'verified_at' => 'immutable_datetime',
        'marketing_consented_at' => 'immutable_datetime',
        'marketing_revoked_at' => 'immutable_datetime',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'active',
        'accepts_marketing' => false,
        'is_guest' => false,
    ];

    /**
     * @var array<string, class-string>
     */
    protected $dispatchesEvents = [
        'created' => CustomerCreated::class,
        'updated' => CustomerUpdated::class,
    ];

    public static function normalizeEmail(mixed $email): ?string
    {
        if ($email === null || ! is_scalar($email)) {
            return null;
        }

        return mb_strtolower(mb_trim((string) $email));
    }

    /** @param ContactMethodData|array<array-key, mixed> $data */
    public function addContactMethod(ContactMethodData | array $data): Model
    {
        if (static::ownerScopeConfig()->enabled) {
            OwnerWriteGuard::findOrFailForOwner(static::class, $this->getKey());
        }

        $data = app(ContactMethodsApi::class)->validateContactMethodData($data);

        if ($data->type === 'email') {
            $existingContact = $this->findExistingContactEmail($data->value);

            if ($existingContact !== null) {
                return $existingContact;
            }

            $this->assertContactEmailIsUnique($data->value);

            try {
                return $this->createCanonicalContactMethod($data);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages([
                    'email' => 'The email has already been taken within the current owner scope.',
                ]);
            }
        }

        if (in_array($data->type, ['phone', 'mobile', 'whatsapp'], true)) {
            $existingPhone = $this->findExistingContactPhone($data);

            if ($existingPhone !== null) {
                return $existingPhone;
            }
        }

        return $this->createCanonicalContactMethod($data);
    }

    private function createCanonicalContactMethod(ContactMethodData $data): Model
    {
        $created = app(ContactMethodsApi::class)->createContactMethod(
            $this->getMorphClass(),
            (string) $this->getKey(),
            $data->toArray(),
        );

        $modelClass = ModelClassGuard::assertModelClass(app(ContactMethodsApi::class)->contactMethodModelClass());

        return $modelClass::query()->findOrFail($created->id);
    }

    private function findExistingContactEmail(string $email): ?Model
    {
        if (! $this->exists) {
            return null;
        }

        $normalizedEmail = static::normalizeEmail($email);

        if ($normalizedEmail === null) {
            return null;
        }

        $query = $this->contactMethodQuery()
            ->where('contactable_type', $this->getMorphClass())
            ->where('contactable_id', $this->getKey())
            ->where('type', 'email');

        $this->constrainContactEmailMatch($query, $normalizedEmail);
        $this->constrainContactQueryToCustomerOwner($query);

        return $query->first();
    }

    private function findExistingContactPhone(ContactMethodData $data): ?Model
    {
        if (! $this->exists) {
            return null;
        }

        $countryCode = $data->countryCode instanceof MissingValue ? null : $data->countryCode;

        $normalized = app(ContactMethodNormalizer::class)->normalize(
            $data->type,
            $data->value,
            $countryCode ?? config('contacting.defaults.country_code'),
        );

        $query = $this->contactMethodQuery()
            ->where('contactable_type', $this->getMorphClass())
            ->where('contactable_id', $this->getKey())
            ->where('type', $data->type);

        $normalizedPhone = $normalized['normalized_value'];

        if ($normalizedPhone !== null && $normalizedPhone !== '') {
            $query->where('normalized_value', $normalizedPhone);
        } else {
            $query->where('value', $data->value);
        }

        $this->constrainContactQueryToCustomerOwner($query);

        return $query->first();
    }

    private function assertContactEmailIsUnique(string $email): void
    {
        $normalizedEmail = static::normalizeEmail($email);

        if ($normalizedEmail === null) {
            return;
        }

        $query = $this->contactMethodQuery()
            ->where('contactable_type', $this->getMorphClass())
            ->where('type', 'email');

        $this->constrainContactEmailMatch($query, $normalizedEmail);
        $this->constrainContactQueryToCustomerOwner($query);

        if ($this->exists) {
            $query->where('contactable_id', '!=', $this->getKey());
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'email' => 'The email has already been taken within the current owner scope.',
            ]);
        }
    }

    /** @return Builder<Model> */
    private function contactMethodQuery(): Builder
    {
        $contactMethodClass = ModelClassGuard::assertModelClass(app(ContactMethodsApi::class)->contactMethodModelClass());

        return $contactMethodClass::query()->withoutGlobalScope(OwnerScope::class);
    }

    /** @param Builder<Model> $query */
    private function constrainContactEmailMatch(Builder $query, string $normalizedEmail): void
    {
        $query->where('normalized_value', $normalizedEmail);
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function constrainContactQueryToCustomerOwner(Builder $query): void
    {
        if ($this->owner_type === null && $this->owner_id === null) {
            $query->whereNull('owner_type')->whereNull('owner_id');
        } else {
            $query->where('owner_type', $this->owner_type)
                ->where('owner_id', $this->owner_id);
        }
    }

    /** @return MorphMany<Model, $this> */
    public function contactMethods(): MorphMany
    {
        $modelClass = ModelClassGuard::assertModelClass(app(ContactMethodsApi::class)->contactMethodModelClass());

        return $this->morphMany($modelClass, 'contactable');
    }

    /** @return MorphMany<Model, $this> */
    public function publicContactMethods(): MorphMany
    {
        return $this->contactMethods()->where('is_public', true);
    }

    public function primaryContactMethod(?string $type = null, ?string $purpose = null, bool $publicOnly = false): ?Model
    {
        $now = CarbonImmutable::now();
        $query = $this->contactMethods()
            ->when($type !== null, fn ($query) => $query->where('type', $type))
            ->when($purpose !== null, fn ($query) => $query->where('purpose', $purpose))
            ->whereNotNull('normalized_value')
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

    /** @return MorphMany<Model, $this> */
    public function contactMethodsOfType(string $type): MorphMany
    {
        return $this->contactMethods()->where('type', $type);
    }

    /** @return MorphMany<Model, $this> */
    public function contactMethodsForPurpose(string $purpose): MorphMany
    {
        return $this->contactMethods()->where('purpose', $purpose);
    }

    /** @return MorphMany<Model, $this> */
    public function resolvableContactMethods(): MorphMany
    {
        $now = CarbonImmutable::now();

        return $this->contactMethods()
            ->whereNotNull('normalized_value')
            ->orderByDesc('is_primary')
            ->orderBy('sort_order')
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('valid_from')->orWhere('valid_from', '<=', $now);
            })
            ->where(function (Builder $query) use ($now): void {
                $query->whereNull('valid_until')->orWhere('valid_until', '>=', $now);
            });
    }

    public function resolveEmail(bool $publicOnly = false): ?string
    {
        return $this->resolveContact('email', $publicOnly);
    }

    /** @return array<int, string> */
    public function resolveEmails(bool $publicOnly = false): array
    {
        return $this->resolveContacts('email', $publicOnly);
    }

    public function resolvePhone(bool $publicOnly = false): ?string
    {
        return $this->resolveContact('phone', $publicOnly);
    }

    /** @return array<int, string> */
    public function resolvePhones(bool $publicOnly = false): array
    {
        return $this->resolveContacts('phone', $publicOnly);
    }

    private function resolveContact(string $type, bool $publicOnly = false): ?string
    {
        $query = $this->resolvableContactMethods()->where('type', $type);

        if ($publicOnly) {
            $query->where('is_public', true);
        }

        $contact = $query->first();

        return $contact !== null ? $this->normalizeContactValue($contact) : null;
    }

    /** @return array<int, string> */
    private function resolveContacts(string $type, bool $publicOnly = false): array
    {
        $query = $this->resolvableContactMethods()->where('type', $type);

        if ($publicOnly) {
            $query->where('is_public', true);
        }

        return $query->get()
            ->map(fn (Model $contact): ?string => $this->normalizeContactValue($contact))
            ->filter(static fn (?string $value): bool => $value !== null)
            ->values()
            ->toArray();
    }

    private function normalizeContactValue(Model $contact): ?string
    {
        $value = $contact->getAttribute('normalized_value')
            ?? $contact->getAttribute('value');

        if (! is_string($value)) {
            return null;
        }

        $value = mb_trim($value);

        return $value === '' ? null : $value;
    }

    /** @return MorphMany<Model, $this> */
    public function socialProfiles(): MorphMany
    {
        $modelClass = ModelClassGuard::assertModelClass(app(SocialProfilesApi::class)->socialProfileModelClass());

        return $this->morphMany($modelClass, 'socialable');
    }

    /** @return MorphMany<Model, $this> */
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

    /** @return MorphMany<Model, $this> */
    public function socialProfilesForPlatform(string $platform): MorphMany
    {
        return $this->socialProfiles()->where('platform', $platform);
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

    /** @return MorphMany<Model, $this> */
    public function addressAttachments(): MorphMany
    {
        $addressableClass = ModelClassGuard::assertModelClass(app(AddressAdminApi::class)->addressableModelClass());

        return $this->morphMany($addressableClass, 'addressable')
            ->whereHas('address');
    }

    /** @return MorphToMany<Model, $this> */
    public function addresses(): MorphToMany
    {
        $addressAdmin = app(AddressAdminApi::class);
        $pivotTable = 'addressables';
        $addressableClass = ModelClassGuard::assertModelClass($addressAdmin->addressableModelClass());

        if (! is_a($addressableClass, Pivot::class, true)) {
            throw new LogicException('Api addressable model class must be an Eloquent pivot class-string.');
        }

        $relation = $this->morphToMany(
            ModelClassGuard::assertModelClass($addressAdmin->addressModelClass()),
            'addressable',
            'addressables',
        )
            ->using($addressableClass)
            ->withPivot(['id', 'type', 'label', 'is_primary', 'valid_from', 'valid_until', 'owner_type', 'owner_id'])
            ->withTimestamps()
            ->orderBy("{$pivotTable}.is_primary", 'desc')
            ->orderBy("{$pivotTable}.created_at", 'desc');

        return $this->constrainAddressableOwner($relation);
    }

    public function primaryAddress(?string $type = null): ?Model
    {
        $pivotTable = 'addressables';
        $query = $this->validAddressQuery(
            $this->addresses()->where("{$pivotTable}.is_primary", true),
        );

        if ($type !== null) {
            $query->where("{$pivotTable}.type", $type);
        }

        return $query->first();
    }

    /** @return Collection<int, Model> */
    public function addressesOfType(string $type): Collection
    {
        return $this->validAddressQuery(
            $this->addresses()->where(
                'addressables' . '.type',
                $type,
            ),
        )->get();
    }

    public function attachAddress(Model $address, string $type = 'primary', bool $isPrimary = false, ?string $label = null): Model
    {
        $id = app(AddressAttachmentWriter::class)->attach(
            (string) $address->getKey(),
            $this->getMorphClass(),
            (string) $this->getKey(),
            $type,
            $isPrimary,
            $label,
        );

        $this->unsetRelation('addresses');
        $this->unsetRelation('addressAttachments');

        $addressableClass = ModelClassGuard::assertModelClass(app(AddressAdminApi::class)->addressableModelClass());

        return $addressableClass::query()->findOrFail($id);
    }

    public function setPrimaryAddress(Model $address, string $type = 'primary'): Model
    {
        $id = app(AddressAttachmentWriter::class)->setPrimary(
            (string) $address->getKey(),
            $this->getMorphClass(),
            (string) $this->getKey(),
            $type,
        );

        $this->unsetRelation('addresses');
        $this->unsetRelation('addressAttachments');

        $addressableClass = ModelClassGuard::assertModelClass(app(AddressAdminApi::class)->addressableModelClass());

        return $addressableClass::query()->findOrFail($id);
    }

    /** @return MorphToMany<Model, $this> */
    private function constrainAddressableOwner(MorphToMany $relation): MorphToMany
    {
        $addressAdmin = app(AddressAdminApi::class);
        $config = OwnerScopeConfigFactory::forModelClass(ModelClassGuard::assertModelClass($addressAdmin->addressableModelClass()));

        if (! $config->enabled) {
            return $relation;
        }

        $owner = OwnerContext::resolve();

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            sprintf('%s requires an owner context or explicit global context.', $addressAdmin->addressModelClass()),
        );

        $ownerTypeColumn = $relation->getTable() . '.' . $config->ownerTypeColumn;
        $ownerIdColumn = $relation->getTable() . '.' . $config->ownerIdColumn;

        if ($owner === null) {
            $relation->whereNull($ownerTypeColumn)->whereNull($ownerIdColumn);

            return $relation;
        }

        $includeGlobal = $config->includeGlobal && ! OwnerScopeOverride::suppressIncludeGlobal();

        $relation->where(function (Builder $query) use ($owner, $includeGlobal, $ownerIdColumn, $ownerTypeColumn): void {
            $query->where($ownerTypeColumn, $owner->getMorphClass())
                ->where($ownerIdColumn, $owner->getKey());

            if ($includeGlobal) {
                $query->orWhere(function (Builder $inner) use ($ownerIdColumn, $ownerTypeColumn): void {
                    $inner->whereNull($ownerTypeColumn)->whereNull($ownerIdColumn);
                });
            }
        });

        return $relation;
    }

    /**
     * @template TQuery of Builder<Model>|MorphToMany<Model, *>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function validAddressQuery(Builder | MorphToMany $query): Builder | MorphToMany
    {
        $now = CarbonImmutable::now();

        $query
            ->where(function (Builder $q) use ($now): void {
                $pivotTable = 'addressables';
                $q->whereNull("{$pivotTable}.valid_from")
                    ->orWhere("{$pivotTable}.valid_from", '<=', $now);
            })
            ->where(function (Builder $q) use ($now): void {
                $pivotTable = 'addressables';
                $q->whereNull("{$pivotTable}.valid_until")
                    ->orWhere("{$pivotTable}.valid_until", '>=', $now);
            });

        return $query;
    }

    /**
     * Get the associated user.
     *
     * @return BelongsTo<Model, $this>
     */
    public function user(): BelongsTo
    {
        /** @var class-string<Model>|null $userModel */
        $userModel = config('customers.integrations.user_model');

        /** @var class-string<Model>|null $fallbackUserModel */
        $fallbackUserModel = config('auth.providers.users.model');

        return $this->belongsTo($userModel ?? $fallbackUserModel ?? User::class, 'user_id');
    }

    /**
     * Resolve the shared human identity linked to this owner-scoped profile.
     * The persons package remains optional until the relation is used.
     *
     * @return BelongsTo<Model, $this>
     */
    public function person(): BelongsTo
    {
        $personClass = config('persons.models.person');

        if (
            ! is_string($personClass)
            || ! class_exists($personClass)
            || ! is_a($personClass, Model::class, true)
        ) {
            throw new LogicException('Configure persons.models.person before resolving a customer person.');
        }

        /** @var class-string<Model> $personClass */
        return $this->belongsTo($personClass, 'person_id');
    }

    /**
     * Get the customer's notes.
     *
     * @return HasMany<Model, $this>
     */
    public function notes(): HasMany
    {
        return $this->hasMany(ModelClassGuard::assertModelClass(app(IdentityApi::class)->customerNoteModelClass()), 'customer_id')->latest();
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('avatar')
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);

        $this->addMediaCollection('documents')
            ->acceptsMimeTypes([
                'application/pdf',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'text/csv',
                'text/plain',
                'image/jpeg',
                'image/png',
                'image/webp',
            ])
            ->acceptsFile(fn (File $file): bool => $file->size <= 10 * 1024 * 1024);
    }

    public function getAvatarUrl(?string $conversion = ''): ?string
    {
        $media = $this->getFirstMedia('avatar');

        return $media?->getUrl($conversion ?? '');
    }

    protected static function booted(): void
    {
        static::deleting(function (Customer $customer): void {
            app(ContactMethodsApi::class)->deleteContactMethodsForEntity($customer->getMorphClass(), (string) $customer->getKey());
            app(SocialProfilesApi::class)->deleteSocialProfilesForEntity($customer->getMorphClass(), (string) $customer->getKey());
            app(CustomerDependentsCleaner::class)->cleanup((string) $customer->getKey());
        });
    }

    /**
     * Get the attributes to log for activity tracking.
     *
     * @return array<int, string>
     */
    protected function getLoggableAttributes(): array
    {
        return [
            'first_name',
            'last_name',
            'status',
            'accepts_marketing',
        ];
    }

    protected function getActivityLogName(): string
    {
        return 'customers';
    }
}
