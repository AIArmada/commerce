<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\Concerns;

use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\FilamentSignals\Platform\SignalsUiConfig;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Filament\Support\Facades\FilamentTimezone;

trait FormatsSignalsReportValues
{
    public function formatMoney(int $minor, ?string $currency = null): string
    {
        $code = $currency !== null && mb_trim($currency) !== ''
            ? mb_strtoupper($currency)
            : mb_strtoupper((string) config('signals.defaults.currency', 'MYR'));

        return $code . ' ' . MoneyFormatter::decimalFromMinor($minor, $code);
    }

    /**
     * @param  int|array<string, int>|null  $revenue
     */
    public function formatRevenue(int | array | null $revenue, ?string $currency = null): string
    {
        if (is_array($revenue)) {
            $formatted = [];

            foreach ($revenue as $code => $minor) {
                $formatted[] = $this->formatMoney((int) $minor, (string) $code);
            }

            return $formatted === [] ? $this->formatMoney(0, $currency) : implode(' + ', $formatted);
        }

        return $this->formatMoney((int) ($revenue ?? 0), $currency);
    }

    protected function formatAggregateTimestamp(mixed $state): ?string
    {
        if ($state instanceof DateTimeInterface) {
            return CarbonImmutable::instance($state)
                ->timezone(FilamentTimezone::get())
                ->format('M j, Y g:i A');
        }

        if (! is_string($state) || $state === '') {
            return null;
        }

        return CarbonImmutable::parse($state, 'UTC')
            ->timezone(FilamentTimezone::get())
            ->format('M j, Y g:i A');
    }

    protected function safeReportUrl(mixed $value): ?string
    {
        if (! is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = parse_url($value, PHP_URL_SCHEME);

        return is_string($scheme) && in_array(mb_strtolower($scheme), ['http', 'https'], true)
            ? $value
            : null;
    }

    public function formatAggregateNumber(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        if (! is_numeric($value)) {
            return (string) $value;
        }

        $formatted = mb_rtrim(mb_rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');

        return $formatted === '' || $formatted === '-0' ? '0' : $formatted;
    }

    public function formatDurationMs(int $milliseconds): string
    {
        $totalSeconds = max(0, (int) round($milliseconds / 1000));

        if ($totalSeconds < 60) {
            return $totalSeconds . 's';
        }

        $minutes = intdiv($totalSeconds, 60);
        $seconds = $totalSeconds % 60;

        if ($minutes < 60) {
            return $seconds === 0 ? $minutes . 'm' : $minutes . 'm ' . $seconds . 's';
        }

        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        return $remainingMinutes === 0 ? $hours . 'h' : $hours . 'h ' . $remainingMinutes . 'm';
    }

    public function outcomesLabel(): string
    {
        return SignalsUiConfig::outcomesLabel();
    }

    public function monetaryValueLabel(): string
    {
        return SignalsUiConfig::monetaryValueLabel();
    }
}
