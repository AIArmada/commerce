<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\Support;

use Carbon\CarbonImmutable;

final readonly class DashboardScope
{
    private function __construct(
        public ?string $property,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public bool $compare,
    ) {}

    /** @param array<string, mixed>|null $filters */
    public static function fromFilters(?array $filters): self
    {
        $sanitizer = app(SignalsReportStateSanitizer::class);
        $property = $filters['property'] ?? null;
        abort_unless($property === null || is_string($property), 403);
        $selected = $sanitizer->sanitizeTrackedPropertyId($property);
        abort_if(is_string($property) && $property !== '' && $selected === '', 403);

        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $range = $sanitizer->sanitizeDateRange(is_string($from) ? $from : null, is_string($to) ? $to : null);

        return new self(
            $selected === '' ? null : $selected,
            CarbonImmutable::parse($range['from'], 'UTC')->startOfDay(),
            CarbonImmutable::parse($range['to'], 'UTC')->endOfDay(),
            ($filters['compare'] ?? false) === true,
        );
    }

    public function previous(): self
    {
        $days = (int) $this->from->startOfDay()->diffInDays($this->to->startOfDay()) + 1;

        return new self(
            $this->property,
            $this->from->subDays($days),
            $this->from->subDay()->endOfDay(),
            false,
        );
    }

    public function label(): string
    {
        return $this->from->toDateString() . ' – ' . $this->to->toDateString();
    }
}
