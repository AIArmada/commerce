<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentRewards\Support\RewardAdminPresenter;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final readonly class RewardProgramOwnerQuery
{
    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        $options = $this->platformProgramsAllowed() ? ['platform' => 'Platform'] : [];

        foreach (config('filament-rewards.owners.types', []) as $alias => $type) {
            if (is_string($alias) && $alias !== 'platform' && is_array($type) && $this->modelFor($alias) !== null) {
                $options[$alias] = (string) ($type['label'] ?? ucfirst($alias));
            }
        }

        return $options;
    }

    public function platformProgramsAllowed(): bool
    {
        $config = RewardProgram::ownerScopeConfig();

        if (! $config->enabled || OwnerContext::isExplicitGlobal()) {
            return true;
        }

        if (OwnerContext::resolveConfigured($config) !== null) {
            return false;
        }

        $actor = RewardAdminPresenter::staffActor();

        return $actor instanceof Authorizable
            && Gate::forUser($actor)->allows((string) config('filament-rewards.platform_program_ability', 'reward-platform'));
    }

    /**
     * @return array<string, string>
     */
    public function search(string $ownerType, ?string $search): array
    {
        $query = $this->query($ownerType);

        if ($query === null) {
            return [];
        }

        $search = mb_trim((string) $search);
        $column = $this->labelColumn($ownerType);

        return $query
            ->when($search !== '', static fn ($builder) => $builder->where($column, 'like', '%' . $search . '%'))
            ->orderBy($column)
            ->limit(25)
            ->pluck($column, $query->getModel()->getKeyName())
            ->all();
    }

    public function label(string $ownerType, mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $name = $this->query($ownerType)?->whereKey($value)->value($this->labelColumn($ownerType));

        return is_string($name) ? $name : null;
    }

    public function find(string $ownerType, string $id): ?Model
    {
        return $id === '' ? null : $this->query($ownerType)?->whereKey($id)->first();
    }

    /**
     * @return Builder<Model>|null
     */
    private function query(string $ownerType): ?Builder
    {
        $model = $this->modelFor($ownerType);

        if ($model === null) {
            return null;
        }

        $query = $model::query();
        $config = RewardProgram::ownerScopeConfig();

        if (! $config->enabled) {
            return $query;
        }

        $owner = OwnerContext::resolveConfigured($config);

        if (! $owner instanceof $model || $owner->getMorphClass() !== $query->getModel()->getMorphClass()) {
            return null;
        }

        return $query->whereKey($owner->getKey());
    }

    /**
     * @return class-string<Model>|null
     */
    private function modelFor(string $ownerType): ?string
    {
        if ($ownerType === 'platform') {
            return null;
        }

        $types = config('filament-rewards.owners.types', []);
        $model = is_array($types) && is_array($types[$ownerType] ?? null) ? ($types[$ownerType]['model'] ?? null) : null;

        return is_string($model) && class_exists($model) && is_subclass_of($model, Model::class) ? $model : null;
    }

    private function labelColumn(string $ownerType): string
    {
        $types = config('filament-rewards.owners.types', []);
        $column = is_array($types) && is_array($types[$ownerType] ?? null) ? ($types[$ownerType]['name_column'] ?? null) : null;

        return is_string($column) && $column !== '' ? $column : 'name';
    }
}
