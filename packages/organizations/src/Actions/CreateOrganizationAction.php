<?php

declare(strict_types=1);

namespace AIArmada\Organizations\Actions;

use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Enums\OrganizationStatus;
use AIArmada\Organizations\Enums\OrganizationVisibility;
use AIArmada\Organizations\Extensions\OrganizationLifecycleHook;
use AIArmada\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class CreateOrganizationAction
{
    use AsAction;

    public function __construct(
        private readonly AddMemberAction $addMember,
        private readonly OrganizationLifecycleHook $lifecycleHook,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(Model $creator, array $attributes = []): Organization
    {
        if (! $creator->exists || $creator->getKey() === null) {
            throw new InvalidArgumentException('The creator must use the organization member model and be persisted.');
        }

        $member = (new Organization)->members()->getRelated()->newQuery()->whereKey($creator->getKey())->first();

        if ($member === null || ! $member->is($creator) || ! is_a($creator, $member::class)) {
            throw new InvalidArgumentException('The creator must use the organization member model and be persisted.');
        }

        $name = $attributes['name'] ?? null;

        if (! is_string($name) || mb_trim($name) === '') {
            throw new InvalidArgumentException('An organization name is required.');
        }

        $name = mb_trim($name);

        if (mb_strlen($name) > 255) {
            throw new InvalidArgumentException('The organization name may not be longer than 255 characters.');
        }

        $slug = $attributes['slug'] ?? null;

        if ($slug !== null && ! is_string($slug)) {
            throw new InvalidArgumentException('The organization slug must be a string.');
        }

        if (is_string($slug) && mb_strlen($slug) > 255) {
            throw new InvalidArgumentException('The organization slug may not be longer than 255 characters.');
        }

        $description = $attributes['description'] ?? null;

        if ($description !== null && ! is_string($description)) {
            throw new InvalidArgumentException('The organization description must be a string.');
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return (new Organization)->getConnection()->transaction(function () use ($creator, $description, $name, $slug): Organization {
                    $slug = $this->uniqueSlug($slug ?? Str::slug($name));
                    $now = CarbonImmutable::now();

                    $organization = new Organization([
                        'name' => $name,
                        'slug' => $slug,
                        'description' => $description,
                    ]);
                    $organization->forceFill([
                        'status' => OrganizationStatus::Active,
                        'visibility' => OrganizationVisibility::Private,
                        'created_by' => (string) $creator->getKey(),
                        'last_state_change_at' => $now,
                    ]);
                    if (! $organization->save()) {
                        throw new RuntimeException('Organization save was cancelled.');
                    }

                    $this->addMember->handle($organization, $creator, MemberRole::Owner);
                    $organization->getConnection()->afterCommit(fn () => $this->lifecycleHook->created($organization, $creator));

                    return $organization;
                });
            } catch (QueryException $exception) {
                if (! $this->isSlugUniquenessViolation($exception) || $attempt === 2) {
                    throw $exception;
                }
            }
        }

        throw new LogicException('Organization creation failed after retrying slug uniqueness.');
    }

    private function uniqueSlug(string $slug): string
    {
        $base = Str::slug($slug);
        $base = $base !== '' ? $base : Str::lower((string) Str::uuid());
        $candidate = $this->truncateSlug($base);

        $candidates = [$candidate];

        for ($suffix = 2; $suffix <= 101; $suffix++) {
            $candidates[] = $this->truncateSlug($base, '-' . $suffix);
        }

        $occupied = Organization::query()->whereIn('slug', $candidates)->pluck('slug')->flip();

        foreach ($candidates as $candidate) {
            if (! $occupied->has($candidate)) {
                return $candidate;
            }
        }

        throw new LogicException('Organization slug generation exhausted its collision budget.');
    }

    private function truncateSlug(string $base, string $suffix = ''): string
    {
        return mb_substr($base, 0, 255 - mb_strlen($suffix)) . $suffix;
    }

    private function isSlugUniquenessViolation(QueryException $exception): bool
    {
        $message = Str::lower($exception->getMessage());

        return (string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23505'
            && Str::contains($message, 'slug');
    }
}
