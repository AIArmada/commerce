<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionQualification;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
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

            if ($conversion === null) {
                return false;
            }

            $expectedEvent = $this->expectedQualificationEvent($conversion);

            if ($expectedEvent !== null && $expectedEvent !== mb_trim($event)) {
                throw new InvalidArgumentException("Qualification event [{$event}] does not satisfy policy event [{$expectedEvent}].");
            }

            if ($conversion->qualified_at !== null) {
                return false;
            }

            return $conversion->forceFill([
                'qualified_at' => $occurredAt ?? CarbonImmutable::now(),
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

    private function expectedQualificationEvent(AffiliateConversion $conversion): ?string
    {
        $versionId = $conversion->program_policy_version_id;

        if (! is_string($versionId) || $versionId === '') {
            return null;
        }

        return app(ProgramPolicyReader::class)->snapshotById($versionId)?->qualificationEvent;
    }
}
