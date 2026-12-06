<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Reporting\Actions;

use AIArmada\CommerceSupport\Features\Reporting\Models\Report;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class DeleteReports
{
    public function __construct(private Gate $gate) {}

    /** @param list<string> $ids */
    public function execute(array $ids, Model & Authenticatable $actor): int
    {
        $model = app(Report::class);
        if (! $actor->exists || $actor->getConnection() !== $model->getConnection()) {
            throw new InvalidArgumentException('The report deletion actor must be persisted on the report database connection.');
        }

        $ids = array_values(array_unique(array_map(Str::lower(...), array_filter($ids, Str::isUuid(...)))));

        sort($ids, SORT_STRING);

        return $model->getConnection()->transaction(function () use ($model, $ids, $actor): int {
            $authorizedIds = [];

            foreach (array_chunk($ids, 100) as $batch) {
                $reports = $model->newQuery()->whereKey($batch)->orderBy('id')->lockForUpdate()->get();

                foreach ($reports as $report) {
                    $this->gate->forUser($actor)->authorize('commerce-support.delete-report', $report);
                    $authorizedIds[] = (string) $report->getKey();
                }
            }

            $deleted = 0;

            foreach (array_chunk($authorizedIds, 100) as $batch) {
                $reports = $model->newQuery()->whereKey($batch)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                foreach ($batch as $id) {
                    $report = $reports->get($id);

                    if (! $report instanceof Report) {
                        continue;
                    }

                    if ($report->delete() !== true) {
                        throw new RuntimeException('Report deletion was rejected.');
                    }

                    $deleted++;
                }
            }

            return $deleted;
        });
    }
}
