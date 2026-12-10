<?php

declare(strict_types=1);

namespace AIArmada\Inventory\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\ModelStates\State;
use Spatie\ModelStates\StateConfig;

trait HasStates
{
    public static function bootHasStates(): void
    {
        self::creating(function (Model $model): void {
            if ($model instanceof self) {
                $model->setStateDefaults();
            }
        });
    }

    public function initializeHasStates(): void
    {
        // On PHP 8.5 this trait can initialize before HasAttributes, so the
        // casts() method hasn't been merged into $this->casts yet. Merge it
        // ourselves so setAttribute() can locate the StateCaster below and
        // store the morph alias instead of the raw state FQN.
        $this->mergeCasts($this->casts());

        $this->setStateDefaults();
    }

    /** @return Collection<string, Collection<int, int|string>> */
    public static function getStates(): Collection
    {
        $model = new static;

        return collect($model->getStateConfigs())
            ->map(function (StateConfig $stateConfig) {
                return $stateConfig->baseStateClass::getStateMapping()->keys();
            });
    }

    /** @return Collection<string, string|null> */
    public static function getDefaultStates(): Collection
    {
        $model = new static;

        return collect($model->getStateConfigs())
            ->map(function (StateConfig $stateConfig) {
                $defaultStateClass = $stateConfig->defaultStateClass;

                if ($defaultStateClass === null) {
                    return null;
                }

                return $defaultStateClass::getMorphClass();
            });
    }

    public static function getDefaultStateFor(string $fieldName): ?string
    {
        return static::getDefaultStates()[$fieldName] ?? null;
    }

    /** @return Collection<int|string, mixed> */
    public static function getStatesFor(string $fieldName): Collection
    {
        return collect(static::getStates()[$fieldName] ?? []);
    }

    public function scopeWhereState(Builder $builder, string $column, mixed $states): Builder
    {
        $states = Arr::wrap($states);

        $field = Str::afterLast($column, '.');

        return $builder->whereIn($column, $this->getStateNamesForQuery($field, $states));
    }

    public function scopeWhereNotState(Builder $builder, string $column, mixed $states): Builder
    {
        $states = Arr::wrap($states);

        $field = Str::afterLast($column, '.');

        return $builder->whereNotIn($column, $this->getStateNamesForQuery($field, $states));
    }

    public function scopeOrWhereState(Builder $builder, string $column, mixed $states): Builder
    {
        $states = Arr::wrap($states);

        $field = Str::afterLast($column, '.');

        return $builder->orWhereIn($column, $this->getStateNamesForQuery($field, $states));
    }

    public function scopeOrWhereNotState(Builder $builder, string $column, mixed $states): Builder
    {
        $states = Arr::wrap($states);

        $field = Str::afterLast($column, '.');

        return $builder->orWhereNotIn($column, $this->getStateNamesForQuery($field, $states));
    }

    /**
     * @return array<string, StateConfig>
     */
    private function getStateConfigs(): array
    {
        $casts = array_merge($this->casts, $this->casts());

        $states = [];

        foreach ($casts as $field => $state) {
            if (is_string($state)) {
                if (in_array($this->parseCasterClass($state), static::$primitiveCastTypes, true)) {
                    continue;
                }
            }

            if (! is_subclass_of($state, State::class)) {
                continue;
            }

            $states[$field] = $state::config();
        }

        return $states;
    }

    /** @param array<int|string, mixed> $states */
    private function getStateNamesForQuery(string $field, array $states): Collection
    {
        $stateConfig = $this->getStateConfigs()[$field] ?? null;

        if ($stateConfig === null) {
            return new Collection;
        }

        return $stateConfig->baseStateClass::getStateMapping()
            ->filter(function (string $className, string $morphName) use ($states) {
                return in_array($className, $states)
                    || in_array($morphName, $states);
            })
            ->keys();
    }

    private function setStateDefaults(): void
    {
        foreach ($this->getStateConfigs() as $field => $stateConfig) {
            if ($this->{$field} !== null) {
                continue;
            }

            if ($stateConfig->defaultStateClass === null) {
                continue;
            }

            $this->setAttribute($field, $stateConfig->defaultStateClass);
        }
    }
}
