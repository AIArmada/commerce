<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\TelemetryRead;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final readonly class ReadReportExport
{
    public function __construct(private TelemetryRead $telemetry) {}

    /** @return array{id: string, status: string, format: string, rows: int|null, bytes: int|null, expires_at: string, failure_code: string|null} */
    public function status(string $id, Model $requester): array
    {
        $record = $this->find($id, $requester);

        return ['id' => $record->id, 'status' => $record->status, 'format' => $record->format, 'rows' => $record->row_count, 'bytes' => $record->content_bytes, 'expires_at' => $record->expires_at->toIso8601String(), 'failure_code' => $record->failure_code];
    }

    /** @return array{format: string, content: string} */
    public function download(string $id, Model $requester): array
    {
        $record = $this->find($id, $requester);

        if ($record->status !== 'ready' || $record->output === null) {
            throw new ModelNotFoundException;
        }

        return ['format' => $record->format, 'content' => $record->output];
    }

    private function find(string $id, Model $requester): SignalReportExport
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report export access requires an owner context.');
        $record = SignalReportExport::query()->forOwner()->whereKey($id)
            ->where('requester_type', $requester->getMorphClass())->where('requester_id', (string) $requester->getKey())
            ->where('expires_at', '>', CarbonImmutable::now())->firstOrFail();

        $this->telemetry->requirePropertyCurrency($record->tracked_property_id);

        return $record;
    }
}
