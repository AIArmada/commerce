<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Concerns;

use AIArmada\CommerceSupport\Support\SensitiveAttributes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

trait LogsCommerceActivity
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly($this->getLoggableAttributes())
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName($this->getActivityLogName());
    }

    public function getDescriptionForEvent(string $eventName): string
    {
        $modelName = class_basename($this);

        return match ($eventName) {
            'created' => "{$modelName} was created",
            'updated' => "{$modelName} was updated",
            'deleted' => "{$modelName} was deleted",
            default => "{$modelName} {$eventName}",
        };
    }

    /**
     * Get the attributes that should be logged.
     *
     * Override this method with an explicit per-model allowlist to specify
     * which attributes to track. The default is the fillable list minus
     * sensitive attributes (credentials and PII), which are never logged
     * unless a model explicitly allowlists them.
     *
     * @return array<int, string>
     */
    protected function getLoggableAttributes(): array
    {
        return SensitiveAttributes::exclude($this->fillable);
    }

    protected function getActivityLogName(): string
    {
        return 'commerce';
    }
}
