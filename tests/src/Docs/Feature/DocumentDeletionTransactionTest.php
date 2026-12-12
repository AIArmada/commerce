<?php

declare(strict_types=1);

use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Draft;
use Illuminate\Support\Facades\DB;

function documentWithDeletionDependents(): Doc
{
    $doc = Doc::factory()->create(['status' => Draft::class]);
    $doc->statusHistories()->create(['status' => Draft::class, 'notes' => 'Created']);
    $doc->versions()->create(['version_number' => 1, 'snapshot' => [], 'changed_by' => 'tester']);
    $doc->emails()->create([
        'recipient_email' => 'customer@example.test',
        'subject' => 'Invoice',
        'body' => 'Body',
    ]);
    $doc->approvals()->create([
        'requested_by' => '01920000-0000-7000-8000-000000000818',
        'status' => 'pending',
    ]);
    $doc->shareLinks()->create([
        'token_hash' => hash('sha256', 'round4-share-token'),
        'allowed_actions' => ['view'],
        'expires_at' => now()->addDay(),
    ]);

    return $doc;
}

it('rejects a separate document database connection before touching dependents', function (): void {
    $doc = documentWithDeletionDependents();
    $connection = DB::connection();
    expect($connection->transactionLevel())->toBe(0);

    $configuration = $connection->getConfig();
    unset($configuration['name']);
    config()->set('database.connections.docs_round4_alias', $configuration);
    $connection->statement("SET lock_timeout = '500ms'");

    try {
        $selected = Doc::on('docs_round4_alias')->findOrFail($doc->id);
        expect($selected->getConnectionName())->toBe('docs_round4_alias')
            ->and($selected->getConnection() === $connection)->toBeFalse();
        expect(fn () => $selected->delete())->toThrow(LogicException::class, 'Document deletion requires the canonical database connection.')
            ->and(Doc::query()->whereKey($doc->id)->exists())->toBeTrue()
            ->and($doc->versions()->count())->toBe(1)
            ->and($doc->emails()->count())->toBe(1)
            ->and($doc->approvals()->count())->toBe(1)
            ->and($doc->shareLinks()->count())->toBe(1)
            ->and($doc->statusHistories()->count())->toBe(1);
    } finally {
        $connection->statement('RESET lock_timeout');
        DB::purge('docs_round4_alias');
    }

    expect($doc->delete())->toBeTrue()
        ->and($doc->versions()->count())->toBe(0)
        ->and($doc->emails()->count())->toBe(0)
        ->and($doc->approvals()->count())->toBe(0)
        ->and($doc->shareLinks()->count())->toBe(0)
        ->and($doc->statusHistories()->count())->toBe(0);
});

it('rolls back every dependent deletion when the document deletion is vetoed', function (): void {
    $doc = documentWithDeletionDependents();
    Doc::deleting(static fn (Doc $candidate): ?bool => $candidate->is($doc) ? false : null);

    expect($doc->delete())->toBeFalse()
        ->and(Doc::query()->whereKey($doc->id)->exists())->toBeTrue()
        ->and($doc->versions()->count())->toBe(1)
        ->and($doc->emails()->count())->toBe(1)
        ->and($doc->approvals()->count())->toBe(1)
        ->and($doc->shareLinks()->count())->toBe(1)
        ->and($doc->statusHistories()->count())->toBe(1)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});
