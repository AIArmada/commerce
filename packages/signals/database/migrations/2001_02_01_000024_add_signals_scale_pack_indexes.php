<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $grammar = DB::connection()->getQueryGrammar();

        $projectionWorkTable = (string) config('signals.database.tables.projection_work', 'signal_projection_work');
        $eventsTable = (string) config('signals.database.tables.events', 'signal_events');
        $inboxTable = (string) config('signals.database.tables.inbox', 'signal_inbox');

        DB::statement(
            'CREATE INDEX IF NOT EXISTS ' . $grammar->wrap('signal_projection_work_prop_occurred_idx')
            . ' ON ' . $grammar->wrapTable($projectionWorkTable)
            . ' (tracked_property_id, occurred_at)'
        );

        DB::statement(
            'CREATE INDEX IF NOT EXISTS ' . $grammar->wrap('signal_events_non_anonymized_idx')
            . ' ON ' . $grammar->wrapTable($eventsTable)
            . " (tracked_property_id, occurred_at, id) WHERE consent_basis != 'anonymized'"
        );

        DB::statement(
            'CREATE INDEX IF NOT EXISTS ' . $grammar->wrap('signal_inbox_processed_discarded_idx')
            . ' ON ' . $grammar->wrapTable($inboxTable)
            . " (tracked_property_id, processed_at, id) WHERE status IN ('processed', 'discarded')"
        );
    }

    public function down(): void
    {
        $grammar = DB::connection()->getQueryGrammar();

        DB::statement('DROP INDEX IF EXISTS ' . $grammar->wrap('signal_projection_work_prop_occurred_idx'));
        DB::statement('DROP INDEX IF EXISTS ' . $grammar->wrap('signal_events_non_anonymized_idx'));
        DB::statement('DROP INDEX IF EXISTS ' . $grammar->wrap('signal_inbox_processed_discarded_idx'));
    }
};
