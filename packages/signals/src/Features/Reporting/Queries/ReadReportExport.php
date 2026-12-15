<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Queries;

use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerReference;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Api\ReportExportRead;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class ReadReportExport implements ReportExportRead
{
    public function __construct(private TelemetryRead $telemetry) {}

    /** @return array{id: string, status: string, format: string, rows: int|null, bytes: int|null, expires_at: string, failure_code: string|null, notification_status: string|null} */
    public function status(string $id, Model $requester): array
    {
        $record = $this->find($id, $requester);

        return ['id' => $record->id, 'status' => $record->status, 'format' => $record->format, 'rows' => $record->row_count, 'bytes' => $record->content_bytes, 'expires_at' => $record->expires_at->toIso8601String(), 'failure_code' => $record->failure_code, 'notification_status' => $record->notification_status];
    }

    /** @return list<array<string, mixed>> */
    public function recent(Model $requester): array
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report export access requires an owner context.');

        $query = SignalReportExport::query()->forOwner()
            ->where('requester_type', $requester->getMorphClass())->where('requester_id', (string) $requester->getKey())
            ->where('expires_at', '>', CarbonImmutable::now())->whereNull('invalidated_at')->orderByDesc('id')->limit(10);
        $this->telemetry->constrainToOwnedProperties($query, 'tracked_property_id');

        $rows = $query->get(['id', 'tracked_property_id', 'status', 'format', 'row_count', 'content_bytes', 'expires_at', 'failure_code', 'notification_status'])
            ->map(static fn (SignalReportExport $row): array => $row->toArray())->all();

        return array_values($rows);
    }

    /** @return array{format: string, stream: Closure} */
    public function download(string $id, Model $requester): array
    {
        $record = $this->find($id, $requester);

        if ($record->status !== 'ready' || $record->invalidated_at !== null || $record->storage_path === null || $record->storage_path === '') {
            throw new ModelNotFoundException;
        }

        $owner = OwnerReference::fromTypeAndId($record->owner_type, $record->owner_id);
        $relativePath = $record->storage_path;

        if (! OwnerFilesystem::exists($owner, $relativePath)) {
            throw new ModelNotFoundException;
        }

        $fullPath = OwnerFilesystem::path($owner, $relativePath);
        $stream = static function () use ($fullPath): void {
            $handle = Storage::disk(config('commerce-support.filesystem.disk'))->readStream($fullPath);

            if ($handle === null) {
                return;
            }

            try {
                while (($line = fgets($handle)) !== false) {
                    $line = mb_trim($line);

                    if ($line === '') {
                        continue;
                    }

                    echo Crypt::decryptString($line);
                }
            } finally {
                fclose($handle);
            }
        };

        return ['format' => $record->format, 'stream' => $stream];
    }

    private function find(string $id, Model $requester): SignalReportExport
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report export access requires an owner context.');
        if (! Str::isUuid($id)) {
            throw new ModelNotFoundException;
        }

        try {
            $record = SignalReportExport::query()->forOwner()->whereKey($id)
                ->where('requester_type', $requester->getMorphClass())->where('requester_id', (string) $requester->getKey())
                ->where('expires_at', '>', CarbonImmutable::now())->whereNull('invalidated_at')
                ->firstOrFail(['id', 'owner_type', 'owner_id', 'tracked_property_id', 'status', 'format', 'row_count', 'content_bytes', 'expires_at', 'failure_code', 'notification_status', 'storage_path', 'invalidated_at']);
        } catch (InvalidArgumentException) {
            throw new ModelNotFoundException;
        }

        $this->telemetry->requirePropertyCurrency($record->tracked_property_id);

        return $record;
    }
}
