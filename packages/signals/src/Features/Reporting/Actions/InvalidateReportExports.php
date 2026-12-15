<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Reporting\Api\InvalidatePropertyExports;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class InvalidateReportExports implements InvalidatePropertyExports
{
    public function invalidate(string $propertyId): void
    {
        $owner = OwnerContext::resolve();
        $rows = SignalReportExport::query()->forOwner()->where('tracked_property_id', $propertyId)
            ->orderBy('id')->lockForUpdate()->get(['id', 'storage_path']);

        if ($rows->isEmpty()) {
            return;
        }

        $ids = [];
        $paths = [];

        foreach ($rows as $row) {
            $ids[] = $row->id;
            $paths[] = $row->storage_path;
        }

        SignalReportExport::query()->forOwner()->whereKey($ids)->delete();

        $connection = (new SignalReportExport)->getConnection();

        $connection->afterCommit(function () use ($owner, $ids, $paths): void {
            $this->deleteExportFilesSafely($owner, $ids, $paths);
        });
    }

    /**
     * @param  list<string>  $ids
     * @param  list<string|null>  $paths
     */
    private function deleteExportFilesSafely(?Model $owner, array $ids, array $paths): void
    {
        foreach ($paths as $path) {
            if (is_string($path) && $path !== '') {
                try {
                    OwnerFilesystem::delete($owner, $path);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        try {
            $disk = Storage::disk(config('commerce-support.filesystem.disk'));

            foreach ($ids as $id) {
                $directory = OwnerFilesystem::path($owner, 'signals/exports/' . $id);

                try {
                    foreach ($disk->files($directory) as $file) {
                        $disk->delete($file);
                    }

                    $disk->deleteDirectory($directory);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
