<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionMaturity;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Queries\CommercialAffiliateCandidates;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\QualifiedConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateProfileReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

final readonly class ProcessConversionMaturity implements ConversionMaturity
{
    public function __construct(private ApplyConversionAccounting $accounting) {}

    public function mature(string $conversionId): bool
    {
        if (! Str::isUuid($conversionId)) {
            return false;
        }

        $connection = (new AffiliateConversion)->getConnection();
        app(AffiliateAccessGuard::class)->assertConnection(spl_object_id($connection));

        return $connection->transaction(function () use ($conversionId, $connection): bool {
            $conversion = AffiliateConversion::query()->lockForUpdate()->find($conversionId);

            if ($conversion === null || $conversion->conversion_type === 'adjustment' || ! $conversion->status->equals(QualifiedConversion::class)) {
                return false;
            }

            if ($this->holdReason($conversion) !== null) {
                return false;
            }

            if ($this->requiresQualificationEvent($conversion) && $conversion->qualified_at === null) {
                return false;
            }

            $readyAt = $this->readyAt($conversion);

            if ($readyAt === null || $readyAt->isFuture()) {
                return false;
            }

            $affiliate = app(AffiliateProfileReader::class)->lock($conversion->affiliate_id, spl_object_id($connection));

            if ($affiliate === null || ! $affiliate->commercial || ! $affiliate->canReceivePayout) {
                return false;
            }

            $previous = $conversion->status;
            if (! $conversion->update([
                'status' => ApprovedConversion::class,
                'metadata' => array_merge($conversion->metadata ?? [], [
                    'matured_at' => CarbonImmutable::now()->toIso8601String(),
                ]),
            ])) {
                throw new LogicException('Conversion maturity transition was cancelled.');
            }

            $this->accounting->handle($conversion, $previous);

            return true;
        }, attempts: 3);
    }

    public function process(bool $dryRun = false): int
    {
        $model = new AffiliateConversion;
        $now = CarbonImmutable::now();
        $query = AffiliateConversion::query()
            ->where('status', QualifiedConversion::value())
            ->whereNull('parent_conversion_id')
            ->where(function ($ready) use ($now): void {
                $ready->where(function ($persisted) use ($now): void {
                    $persisted->whereNotNull('mature_at')->where('mature_at', '<=', $now);
                })->orWhere(function ($legacy) use ($now): void {
                    $legacy->whereNull('mature_at')->where('occurred_at', '<=', $now->subDays($this->maturityDays()));
                });
            })
            ->whereIn($model->qualifyColumn('affiliate_id'), CommercialAffiliateCandidates::query($model->getConnection(), requirePayoutEligibility: true));

        if ($dryRun) {
            return $query->count();
        }

        $matured = 0;
        foreach ($query->select('id')->lazyById(200) as $conversion) {
            $matured += (int) $this->mature((string) $conversion->getKey());
        }

        return $matured;
    }

    private function maturityDays(): int
    {
        return max(0, (int) config('affiliates.payouts.maturity_days', 30));
    }

    private function readyAt(AffiliateConversion $conversion): ?CarbonImmutable
    {
        if ($conversion->mature_at !== null) {
            return CarbonImmutable::instance($conversion->mature_at);
        }

        if ($conversion->occurred_at === null) {
            return null;
        }

        return CarbonImmutable::instance($conversion->occurred_at)->addDays($this->maturityDays());
    }

    private function holdReason(AffiliateConversion $conversion): ?string
    {
        $reason = $conversion->metadata['maturity_hold_reason'] ?? null;

        return is_string($reason) && mb_trim($reason) !== '' ? $reason : null;
    }

    private function requiresQualificationEvent(AffiliateConversion $conversion): bool
    {
        $versionId = $conversion->program_policy_version_id;

        if (! is_string($versionId) || $versionId === '') {
            return false;
        }

        return app(ProgramPolicyReader::class)->snapshotById($versionId)?->qualificationEvent !== null;
    }
}
