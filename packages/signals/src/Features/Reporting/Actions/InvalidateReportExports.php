<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExportArtifact;
use AIArmada\Signals\Features\Reporting\Support\ReportExportArtifactStatus;
use Carbon\CarbonImmutable;

final class InvalidateReportExports implements InvalidatePropertyExports
{
    private const STALE_WRITER_GRACE_SECONDS = 60;

    public function invalidate(string $propertyId): void
    {
        (new SignalReportExport)->getConnection()->transaction(function () use ($propertyId): void {
            $now = CarbonImmutable::now();
            $rows = SignalReportExport::query()->forOwner()->where('tracked_property_id', $propertyId)
                ->orderBy('id')->lockForUpdate()->get(['id']);

            if ($rows->isEmpty()) {
                return;
            }

            $ids = $rows->pluck('id')->all();
            $artifacts = SignalReportExportArtifact::query()->forOwner()
                ->whereIn('export_id', $ids)
                ->whereIn('status', [ReportExportArtifactStatus::Allocated, ReportExportArtifactStatus::Published])
                ->orderBy('id')->lockForUpdate()->get();

            foreach ($artifacts as $artifact) {
                $cleanupAvailableAt = $artifact->status === ReportExportArtifactStatus::Published
                    ? $now
                    : $this->staleWriterDeadline($artifact->lease_until, $now);

                $artifact->fill([
                    'status' => ReportExportArtifactStatus::CleanupPending,
                    'retired_at' => $now,
                    'cleanup_available_at' => $cleanupAvailableAt,
                    'lease_until' => null,
                ])->save();
            }

            SignalReportExport::query()->forOwner()->whereKey($ids)->delete();
        }, attempts: 3);
    }

    private function staleWriterDeadline(?CarbonImmutable $leaseUntil, CarbonImmutable $now): CarbonImmutable
    {
        $deadline = ($leaseUntil ?? $now)->addSeconds(self::STALE_WRITER_GRACE_SECONDS);

        return $deadline->greaterThan($now) ? $deadline : $now;
    }
}
