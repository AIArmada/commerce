<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionQualification;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\QualifiedConversion;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicySnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class RecordConversionQualification implements ConversionQualification
{
    public function recordQualificationEvent(string $conversionId, string $event, ?CarbonImmutable $occurredAt = null): bool
    {
        if (! Str::isUuid($conversionId) || mb_trim($event) === '') {
            return false;
        }

        $connection = (new AffiliateConversion)->getConnection();

        return $connection->transaction(function () use ($conversionId, $event, $occurredAt): bool {
            $conversion = AffiliateConversion::forOwner()->whereKey($conversionId)->lockForUpdate()->first();

            if ($conversion === null || $conversion->parent_conversion_id !== null
                || (! $conversion->status->equals(PendingConversion::class) && ! $conversion->status->equals(QualifiedConversion::class))) {
                return false;
            }

            $snapshot = $this->snapshotFor($conversion);

            if ($conversion->program_policy_version_id !== null && $snapshot === null) {
                return false;
            }

            $expectedEvent = $snapshot?->qualificationEvent;

            if ($expectedEvent !== null && $expectedEvent !== mb_trim($event)) {
                throw new InvalidArgumentException("Qualification event [{$event}] does not satisfy policy event [{$expectedEvent}].");
            }

            if ($expectedEvent === null && $snapshot !== null) {
                return false;
            }

            if ($conversion->qualified_at !== null) {
                return false;
            }

            $now = CarbonImmutable::now();
            $qualifiedAt = $occurredAt ?? $now;

            if ($conversion->occurred_at === null || $qualifiedAt->lessThan($conversion->occurred_at) || $qualifiedAt->greaterThan($now)) {
                throw new InvalidArgumentException('Qualification must occur between conversion occurrence and the present.');
            }

            return $conversion->forceFill([
                'status' => QualifiedConversion::class,
                'qualified_at' => $qualifiedAt,
                'mature_at' => $snapshot !== null ? $qualifiedAt->addDays($snapshot->maturityDays ?? 0) : $conversion->mature_at,
                'metadata' => array_merge($conversion->metadata ?? [], [
                    'qualification_event' => mb_trim($event),
                ]),
            ])->save();
        }, attempts: 3);
    }

    public function placeHold(string $conversionId, string $reason): bool
    {
        if (! Str::isUuid($conversionId) || mb_trim($reason) === '') {
            throw new InvalidArgumentException('Maturity holds require a conversion and a reason.');
        }

        $connection = (new AffiliateConversion)->getConnection();

        return $connection->transaction(function () use ($conversionId, $reason): bool {
            $conversion = AffiliateConversion::forOwner()->whereKey($conversionId)->lockForUpdate()->firstOrFail();

            if ($conversion->conversion_type === 'adjustment') {
                throw new InvalidArgumentException('Manage maturity holds through the original conversion.');
            }

            $conversion->assertNotReservedByOpenPayout();

            foreach ($conversion->children()->where('conversion_type', 'adjustment')->get() as $adjustment) {
                $adjustment->assertNotReservedByOpenPayout();
            }

            return $conversion->forceFill([
                'metadata' => array_merge($conversion->metadata ?? [], [
                    'maturity_hold_reason' => mb_trim($reason),
                    'maturity_hold_placed_at' => CarbonImmutable::now()->toIso8601String(),
                ]),
            ])->save();
        }, attempts: 3);
    }

    public function releaseHold(string $conversionId): bool
    {
        if (! Str::isUuid($conversionId)) {
            return false;
        }

        $connection = (new AffiliateConversion)->getConnection();

        return $connection->transaction(function () use ($conversionId): bool {
            $conversion = AffiliateConversion::forOwner()->whereKey($conversionId)->lockForUpdate()->first();

            if ($conversion === null) {
                return false;
            }

            $metadata = $conversion->metadata ?? [];
            unset($metadata['maturity_hold_reason'], $metadata['maturity_hold_placed_at']);

            return $conversion->forceFill(['metadata' => $metadata])->save();
        }, attempts: 3);
    }

    private function snapshotFor(AffiliateConversion $conversion): ?ProgramPolicySnapshot
    {
        $versionId = $conversion->program_policy_version_id;

        if (! is_string($versionId) || $versionId === '') {
            return null;
        }

        return app(ProgramPolicyReader::class)->snapshotById($versionId);
    }
}
