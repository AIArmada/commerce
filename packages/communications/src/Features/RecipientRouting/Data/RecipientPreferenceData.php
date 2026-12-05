<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Data;

use Carbon\CarbonInterface;

final readonly class RecipientPreferenceData
{
    /** @param array<string, mixed>|PreferenceField|null $metadata */
    public function __construct(
        public string | PreferenceField | null $locale = PreferenceField::Unchanged,
        public string | PreferenceField | null $timezone = PreferenceField::Unchanged,
        public string | PreferenceField | null $quietHoursStart = PreferenceField::Unchanged,
        public string | PreferenceField | null $quietHoursEnd = PreferenceField::Unchanged,
        public string | PreferenceField | null $quietHoursTimezone = PreferenceField::Unchanged,
        public CarbonInterface | PreferenceField | null $enabledAt = PreferenceField::Unchanged,
        public CarbonInterface | PreferenceField | null $disabledAt = PreferenceField::Unchanged,
        public CarbonInterface | PreferenceField | null $optedInAt = PreferenceField::Unchanged,
        public CarbonInterface | PreferenceField | null $optedOutAt = PreferenceField::Unchanged,
        public CarbonInterface | PreferenceField | null $verifiedAt = PreferenceField::Unchanged,
        public string | PreferenceField | null $source = PreferenceField::Unchanged,
        public array | PreferenceField | null $metadata = PreferenceField::Unchanged,
    ) {}

    /** @return array<string, mixed> */
    public function attributes(): array
    {
        return array_filter([
            'locale' => $this->locale,
            'timezone' => $this->timezone,
            'quiet_hours_start' => $this->quietHoursStart,
            'quiet_hours_end' => $this->quietHoursEnd,
            'quiet_hours_timezone' => $this->quietHoursTimezone,
            'enabled_at' => $this->enabledAt,
            'disabled_at' => $this->disabledAt,
            'opted_in_at' => $this->optedInAt,
            'opted_out_at' => $this->optedOutAt,
            'verified_at' => $this->verifiedAt,
            'source' => $this->source,
            'metadata' => $this->metadata,
        ], static fn (mixed $value): bool => $value !== PreferenceField::Unchanged);
    }
}
