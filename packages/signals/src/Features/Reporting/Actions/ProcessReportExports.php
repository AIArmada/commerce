<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Reporting\Api\ReportConfiguration;
use AIArmada\Signals\Features\Reporting\Models\SignalReportExport;
use AIArmada\Signals\Features\Reporting\Support\ReportRequester;
use AIArmada\Signals\Support\AnalyticsExport;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final readonly class ProcessReportExports
{
    public function __construct(private AnalyticsRead $analytics, private ReportConfiguration $configuration) {}

    /** @return array{ready: int, retry: int, failed: int, expired: int} */
    public function run(int $limit = 10): array
    {
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve(), 'Report export processing requires an owner context.');
        $owner = OwnerContext::resolve();
        $limit = max(1, min(20, $limit));
        $connection = (new SignalReportExport)->getConnection();
        $counts = ['ready' => 0, 'retry' => 0, 'failed' => 0, 'expired' => 0];
        $counts['expired'] = $this->cleanupExpired($owner);

        if ($connection->transactionLevel() === 0 && ! $connection->getPdo()->inTransaction()) {
            $this->sweepOrphanFiles($owner);
        }

        for ($i = 0; $i < $limit; $i++) {
            $claim = $connection->transaction(fn (): ?array => $this->claim(), attempts: 3);

            if ($claim === null) {
                break;
            }

            if ($claim['outcome'] === 'failed') {
                $counts['failed']++;

                continue;
            }

            $recordId = $claim['id'];
            $claimToken = $claim['token'];
            $attempts = $claim['attempts'];
            $relativePath = 'signals/exports/' . $recordId . '/' . $claimToken . '.enc';
            $outcome = null;

            try {
                $record = SignalReportExport::query()->forOwner()->whereKey($recordId)
                    ->firstOrFail(['id', 'requester_type', 'requester_id', 'tracked_property_id', 'query_specification', 'format', 'status', 'claim_token', 'expires_at', 'invalidated_at']);
                $requester = ReportRequester::resolve($record->requester_type, $record->requester_id);

                if ($requester === null || ! Gate::forUser($requester)->allows('signal-report.view') || ! Gate::forUser($requester)->allows('signal-report.export')) {
                    throw new AuthorizationException('Requester authorization unavailable.');
                }

                $result = $connection->transaction(function () use ($record, $connection): array {
                    $connection->statement("SET LOCAL statement_timeout = '30s'");

                    return $this->queryResult($record);
                });

                if ($result['truncated']) {
                    throw new InvalidArgumentException('The report exceeds the export group limit.');
                }

                [$rowCount, $bytes] = $this->writeEncrypted($owner, $record, $relativePath, $result);
                $now = CarbonImmutable::now();
                $updated = SignalReportExport::query()->forOwner()->whereKey($recordId)
                    ->where('status', 'processing')->where('claim_token', $claimToken)->whereNull('invalidated_at')->where('expires_at', '>', $now)
                    ->where('lease_until', '>', $now)
                    ->update(['status' => 'ready', 'storage_path' => $relativePath, 'row_count' => $rowCount, 'content_bytes' => $bytes, 'failure_code' => null, 'lease_until' => null, 'updated_at' => $now]);

                if ($updated === 0) {
                    OwnerFilesystem::delete($owner, $relativePath);
                } else {
                    $outcome = 'ready';
                }
            } catch (AuthorizationException) {
                $outcome = $this->failClaim($recordId, $claimToken, ['status' => 'failed', 'failure_code' => 'scope_or_permission_unavailable']) > 0 ? 'failed' : null;
                OwnerFilesystem::delete($owner, $relativePath);
            } catch (InvalidArgumentException | ModelNotFoundException) {
                $outcome = $this->failClaim($recordId, $claimToken, ['status' => 'failed', 'failure_code' => 'invalid_or_oversize_report']) > 0 ? 'failed' : null;
                OwnerFilesystem::delete($owner, $relativePath);
            } catch (Throwable) {
                $terminal = $attempts >= 3;
                $updated = $this->failClaim($recordId, $claimToken, [
                    'status' => $terminal ? 'failed' : 'pending',
                    'failure_code' => 'generation_failed',
                    'available_at' => CarbonImmutable::now()->addSeconds(60 * $attempts),
                ]);
                OwnerFilesystem::delete($owner, $relativePath);
                $outcome = $updated > 0 ? ($terminal ? 'failed' : 'retry') : null;
            }

            if ($outcome !== null) {
                $counts[$outcome]++;
            }
        }

        return $counts;
    }

    /** @return array{outcome: string, id: string, token: string, attempts: int}|null */
    private function claim(): ?array
    {
        $now = CarbonImmutable::now();
        $record = SignalReportExport::query()->forOwner()->where('status', 'pending')
            ->where('available_at', '<=', $now)->where('expires_at', '>', $now)->whereNull('invalidated_at')
            ->orderBy('available_at')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')
            ->first(['id', 'owner_type', 'owner_id', 'status', 'attempts', 'available_at', 'expires_at', 'lease_until', 'invalidated_at']);

        if ($record === null) {
            $record = SignalReportExport::query()->forOwner()->where('status', 'processing')
                ->where('lease_until', '<=', $now)->where('expires_at', '>', $now)->whereNull('invalidated_at')
                ->orderBy('lease_until')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')
                ->first(['id', 'owner_type', 'owner_id', 'status', 'attempts', 'available_at', 'expires_at', 'lease_until', 'invalidated_at']);

            if ($record === null) {
                return null;
            }

            if ($record->attempts >= 3) {
                $record->fill(['status' => 'failed', 'failure_code' => 'lease_expired', 'claim_token' => null, 'lease_until' => null])->save();

                return ['outcome' => 'failed', 'id' => $record->id, 'token' => '', 'attempts' => $record->attempts];
            }
        }

        $token = (string) Str::uuid7();
        $record->attempts++;
        $record->fill(['status' => 'processing', 'claim_token' => $token, 'lease_until' => $now->addMinutes(5)])->save();

        return ['outcome' => 'claimed', 'id' => $record->id, 'token' => $token, 'attempts' => $record->attempts];
    }

    /** @param  array<string, mixed>  $values */
    private function failClaim(string $recordId, string $claimToken, array $values): int
    {
        return SignalReportExport::query()->forOwner()->whereKey($recordId)
            ->where('status', 'processing')->where('claim_token', $claimToken)->whereNull('invalidated_at')
            ->update([...$values, 'claim_token' => null, 'lease_until' => null, 'updated_at' => CarbonImmutable::now()]);
    }

    /**
     * @param  array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null}  $result
     * @return array{0: int, 1: int}
     */
    private function writeEncrypted(?Model $owner, SignalReportExport $record, string $relativePath, array $result): array
    {
        $temp = fopen('php://temp', 'r+b');

        if ($temp === false) {
            throw new RuntimeException('Report export temporary stream unavailable.');
        }

        $bytes = 0;

        try {
            foreach (AnalyticsExport::chunks($result, $record->format) as $chunk) {
                $length = mb_strlen($chunk, '8bit');

                for ($offset = 0; $offset < $length; $offset += 65536) {
                    $piece = mb_substr($chunk, $offset, 65536, '8bit');
                    $bytes += mb_strlen($piece, '8bit');

                    if ($bytes > 8388608) {
                        throw new InvalidArgumentException('The report exceeds the export byte limit.');
                    }

                    if (fwrite($temp, Crypt::encryptString($piece) . "\n") === false) {
                        throw new RuntimeException('Report export temporary stream write failed.');
                    }
                }
            }

            rewind($temp);

            if (! OwnerFilesystem::put($owner, $relativePath, $temp)) {
                throw new RuntimeException('Report export storage write failed.');
            }
        } finally {
            fclose($temp);
        }

        return [count($result['rows']), $bytes];
    }

    /**
     * @return array{rows: list<array{dimensions: array<string, string|null>, value: string|null}>, truncated: bool, currency: string|null}
     */
    private function queryResult(SignalReportExport $record): array
    {
        $specification = $record->query_specification;
        $query = AnalyticsQuery::fromSettings($specification['from'], $specification['until'], $record->tracked_property_id, $specification['segment_id'], $specification['settings']);

        if ($query->segmentId !== null && $this->configuration->segment($query->segmentId) === null) {
            throw new InvalidArgumentException('Report export segment is unavailable.');
        }

        return $this->analytics->queryForExport($query);
    }

    private function cleanupExpired(?Model $owner): int
    {
        $connection = (new SignalReportExport)->getConnection();

        return $connection->transaction(function () use ($owner, $connection): int {
            $rows = SignalReportExport::query()->forOwner()
                ->where('expires_at', '<=', CarbonImmutable::now())
                ->orderBy('expires_at')->orderBy('id')->limit(100)->lock('FOR UPDATE SKIP LOCKED')
                ->get(['id', 'storage_path']);

            if ($rows->isEmpty()) {
                return 0;
            }

            $ids = $rows->pluck('id')->all();
            $paths = $rows->pluck('storage_path')->all();
            $deleted = SignalReportExport::query()->forOwner()->whereKey($ids)->delete();

            $connection->afterCommit(function () use ($owner, $ids, $paths): void {
                foreach ($paths as $path) {
                    if (is_string($path) && $path !== '') {
                        try {
                            OwnerFilesystem::delete($owner, $path);
                        } catch (Throwable $e) {
                            report($e);
                        }
                    }
                }

                foreach ($ids as $id) {
                    try {
                        $this->deleteExportDirectory($owner, $id);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

            return $deleted;
        });
    }

    private function sweepOrphanFiles(?Model $owner): void
    {
        $base = OwnerFilesystem::path($owner, 'signals/exports');
        $disk = Storage::disk(config('commerce-support.filesystem.disk'));
        $files = $disk->allFiles($base);

        if ($files === []) {
            return;
        }

        $prefix = $base . '/';
        $relativeByFile = [];

        foreach ($files as $file) {
            if (str_starts_with($file, $prefix) && str_ends_with($file, '.enc')) {
                $relativeByFile[$file] = 'signals/exports/' . mb_substr($file, mb_strlen($prefix, '8bit'), null, '8bit');
            }
        }

        if ($relativeByFile === []) {
            return;
        }

        $exportIds = [];

        foreach ($relativeByFile as $relative) {
            $segments = explode('/', $relative);

            if (count($segments) === 4 && Str::isUuid($segments[2])) {
                $exportIds[] = $segments[2];
            }
        }

        $validIds = array_values(array_unique($exportIds));
        $exports = $validIds === []
            ? collect()
            : SignalReportExport::query()->forOwner()->whereIn('id', $validIds)
                ->get(['id', 'status', 'claim_token', 'lease_until', 'storage_path', 'invalidated_at'])->keyBy('id');

        foreach ($relativeByFile as $relative) {
            $segments = explode('/', $relative);
            $row = count($segments) === 4 && Str::isUuid($segments[2]) ? $exports->get($segments[2]) : null;

            if ($row instanceof SignalReportExport && $row->invalidated_at === null && $row->storage_path === $relative) {
                continue;
            }

            if (
                $row instanceof SignalReportExport
                && $row->status === 'processing'
                && $row->invalidated_at === null
                && is_string($row->claim_token)
                && $row->claim_token !== ''
                && $row->lease_until !== null
                && $row->lease_until->isFuture()
                && $relative === 'signals/exports/' . $row->id . '/' . $row->claim_token . '.enc'
            ) {
                continue;
            }

            OwnerFilesystem::delete($owner, $relative);
        }
    }

    private function deleteExportDirectory(?Model $owner, string $exportId): void
    {
        $disk = Storage::disk(config('commerce-support.filesystem.disk'));
        $directory = OwnerFilesystem::path($owner, 'signals/exports/' . $exportId);

        foreach ($disk->files($directory) as $file) {
            $disk->delete($file);
        }
    }
}
