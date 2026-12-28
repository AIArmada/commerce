<?php

declare(strict_types=1);

namespace AIArmada\Organizations\Actions;

use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\Organizations\Authorization\OrganizationAuthorization;
use AIArmada\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

final readonly class UpdateOrganizationAction
{
    public function __construct(private OrganizationAuthorization $authorization) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(Organization $organization, Model $actor, array $attributes): Organization
    {
        return $organization->getConnection()->transaction(function () use ($organization, $actor, $attributes): Organization {
            $locked = $organization->newQuery()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $this->authorization->authorize($actor, $locked, PermissionKey::forModel(Organization::class, 'update'));

            $attributes = Arr::only($attributes, ['name', 'slug', 'description']);

            if (array_key_exists('name', $attributes)) {
                $name = $attributes['name'];

                if (! is_string($name) || mb_trim($name) === '' || mb_strlen(mb_trim($name)) > 255) {
                    throw new InvalidArgumentException('An organization name of at most 255 characters is required.');
                }

                $attributes['name'] = mb_trim($name);
            }

            if (array_key_exists('slug', $attributes)) {
                $slug = $attributes['slug'];
                $canonical = is_string($slug) ? Str::slug(mb_trim($slug)) : '';

                if ($canonical === '' || mb_strlen($canonical) > 255) {
                    throw new InvalidArgumentException('An organization slug of at most 255 characters is required.');
                }

                if ($locked->newQuery()
                    ->where('slug', $canonical)
                    ->whereKeyNot($locked->getKey())
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'slug' => 'The organization slug has already been taken.',
                    ]);
                }

                $attributes['slug'] = $canonical;
            }

            if (array_key_exists('description', $attributes) && $attributes['description'] !== null && ! is_string($attributes['description'])) {
                throw new InvalidArgumentException('The organization description must be a string.');
            }

            $locked->fill($attributes);

            try {
                if (! $locked->save()) {
                    throw new RuntimeException('Organization save was cancelled.');
                }
            } catch (UniqueConstraintViolationException $exception) {
                if ($exception->index !== 'organizations_slug_unique') {
                    throw $exception;
                }

                throw ValidationException::withMessages([
                    'slug' => 'The organization slug has already been taken.',
                ]);
            }

            return $locked;
        });
    }
}
