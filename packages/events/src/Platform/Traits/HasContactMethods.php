<?php

declare(strict_types=1);

namespace AIArmada\Events\Platform\Traits;

use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Contacting\Features\ContactMethods\Api\ContactMethodsApi;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

trait HasContactMethods
{
    protected static function bootHasContactMethods(): void
    {
        static::deleting(static function (Model $model): void {
            app(ContactMethodsApi::class)->deleteContactMethodsForEntity(
                $model->getMorphClass(),
                (string) $model->getKey(),
            );
        });
    }

    /**
     * @return MorphMany<Model, $this>
     */
    public function contactMethods(): MorphMany
    {
        return $this->morphMany($this->contactMethodModelClass(), 'contactable');
    }

    /**
     * @return MorphMany<Model, $this>
     */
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

    /**
     * @return MorphMany<Model, $this>
     */
    public function contactMethodsOfType(string $type): MorphMany
    {
        return $this->contactMethods()->where('type', $type);
    }

    /**
     * @return MorphMany<Model, $this>
     */
    public function contactMethodsForPurpose(string $purpose): MorphMany
    {
        return $this->contactMethods()->where('purpose', $purpose);
    }

    public function resolveEmail(bool $publicOnly = false): ?string
    {
        return $this->resolveContact('email', $publicOnly);
    }

    /**
     * @return array<int, string>
     */
    public function resolveEmails(bool $publicOnly = false): array
    {
        return $this->resolveContacts('email', $publicOnly);
    }

    public function resolvePhone(bool $publicOnly = false): ?string
    {
        return $this->resolveContact('phone', $publicOnly);
    }

    /**
     * @return array<int, string>
     */
    public function resolvePhones(bool $publicOnly = false): array
    {
        return $this->resolveContacts('phone', $publicOnly);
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

    private function resolveContact(string $type, bool $publicOnly = false): ?string
    {
        $query = $this->resolvableContactMethods()->where('type', $type);

        if ($publicOnly) {
            $query->where('is_public', true);
        }

        $contact = $query->first();

        return $contact !== null ? $this->normalizeContactValue($contact) : null;
    }

    /**
     * @return array<int, string>
     */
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

    /** @param ContactMethodData|array<array-key, mixed> $data */
    public function addContactMethod(ContactMethodData | array $data): Model
    {
        $attributes = $data instanceof ContactMethodData ? $data->toArray() : $data;

        $created = app(ContactMethodsApi::class)->createContactMethod(
            $this->getMorphClass(),
            (string) $this->getKey(),
            $attributes,
        );

        $contactMethodClass = $this->contactMethodModelClass();

        return $contactMethodClass::query()->findOrFail($created->id);
    }

    /** @return class-string<Model> */
    private function contactMethodModelClass(): string
    {
        $class = app(ContactMethodsApi::class)->contactMethodModelClass();

        if (! is_a($class, Model::class, true)) {
            throw new LogicException('The contact methods Api must return an Eloquent model class.');
        }

        return $class;
    }
}
