<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Counters\EntryPoints\Commands;

use AIArmada\Engagement\Features\Counters\Actions\ReconcileEngagementCountersAction;
use Illuminate\Console\Command;
use InvalidArgumentException;

final class ReconcileEngagementCountersCommand extends Command
{
    protected $signature = 'engagement:reconcile-counters
                            {subjectType? : The morph class type of the subject}
                            {subjectId? : The ID of the subject}
                            {--type= : Only reconcile specific counter types (bookmarks,responses,followers,reactions)}';

    protected $description = 'Reconcile engagement counters from source records';

    public function handle(ReconcileEngagementCountersAction $action): int
    {
        $subjectType = $this->argument('subjectType');
        $subjectId = $this->argument('subjectId');
        $type = $this->option('type');

        if (($subjectType !== null && ! is_string($subjectType)) || ($subjectId !== null && ! is_string($subjectId)) || ($type !== null && ! is_string($type))) {
            $this->error('Subject and counter type must be strings.');

            return self::INVALID;
        }

        try {
            $action->execute($subjectType, $subjectId, $type);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Reconciled engagement counters.');

        return self::SUCCESS;
    }
}
