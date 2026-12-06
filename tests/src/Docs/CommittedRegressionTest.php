<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Docs\DocRegressionFixtures;
use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;
use AIArmada\Docs\Contracts\DocumentPdfPublisher;
use AIArmada\Docs\Contracts\PdfRenderer;
use AIArmada\Docs\Data\DocData;
use AIArmada\Docs\Enums\EmailStatus;
use AIArmada\Docs\Features\Delivery\Actions\DeliverDocEmail;
use AIArmada\Docs\Features\Delivery\Actions\DocEmailService;
use AIArmada\Docs\Features\Delivery\EntryPoints\Jobs\SendDocEmailJob;
use AIArmada\Docs\Features\Delivery\Mail\DocMail;
use AIArmada\Docs\Features\Delivery\Models\DocEmail;
use AIArmada\Docs\Features\Numbering\Actions\SequenceManager;
use AIArmada\Docs\Features\Numbering\Models\DocSequence;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\Runtime\DocumentRecords;
use AIArmada\Docs\Runtime\DocumentRendering;
use AIArmada\Docs\States\Sent;
use AIArmada\Docs\Support\DocPdfPath;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\PdfBuilder;

uses(FreshPostgresSchema::class);

beforeEach(function (): void {
    $connection = DB::connection();

    while ($connection->transactionLevel() > 0) {
        $connection->commit();
    }
});

afterEach(function (): void {
    Mockery::close();
    CarbonImmutable::setTestNow();
});

test('duplicate explicit doc numbers are rejected with a domain error', function (): void {
    app(DocumentRecords::class)->create(DocData::from([
        'doc_number' => 'REPAIR-DUP-1',
        'items' => DocRegressionFixtures::items(),
    ]));

    expect(fn (): Doc => app(DocumentRecords::class)->create(DocData::from([
        'doc_number' => 'REPAIR-DUP-1',
        'items' => DocRegressionFixtures::items(),
    ])))->toThrow(InvalidArgumentException::class, 'already in use');
});

test('queued sends dispatch a job that marks the email sent', function (): void {
    config()->set('docs.email.queue_enabled', true);
    Queue::fake();

    $doc = Doc::factory()->create();

    $email = app(DocEmailService::class)->send($doc, 'queued@example.test');

    expect($email->status)->toBe(EmailStatus::Queued);

    Queue::assertPushed(SendDocEmailJob::class, fn (SendDocEmailJob $job): bool => $job->docEmailId === $email->id);

    Mail::fake();
    (new SendDocEmailJob((string) $email->id, (string) $doc->id, attachPdf: false))->handle(app(DeliverDocEmail::class));

    expect($email->fresh()->status)->toBe(EmailStatus::Sent)
        ->and($email->fresh()->sent_at)->not->toBeNull();

    (new SendDocEmailJob((string) $email->id, (string) $doc->id, attachPdf: false))->handle(app(DeliverDocEmail::class));
    Mail::assertSent(DocMail::class, 1);
});

test('queued document email cannot deliver a different document', function (): void {
    config()->set('docs.email.queue_enabled', true);
    Queue::fake();
    Mail::fake();

    $doc = Doc::factory()->create();
    $otherDoc = Doc::factory()->create();
    $email = app(DocEmailService::class)->send($doc, 'queued@example.test');

    (new SendDocEmailJob((string) $email->id, (string) $otherDoc->id, attachPdf: false))->handle(app(DeliverDocEmail::class));

    Mail::assertNothingSent();
    expect($email->fresh()->status)->toBe(EmailStatus::Queued);
});

test('duplicate default sequences for one owner are rejected', function (): void {
    config()->set('docs.owner.enabled', true);

    $owner = DocRegressionFixtures::owner('Repair Sequence Owner');
    $manager = app(SequenceManager::class);

    $manager->createDefaultSequence('invoice', $owner);

    expect(fn (): DocSequence => $manager->createDefaultSequence('invoice', $owner))
        ->toThrow(QueryException::class);
});

test('mail attachments reuse an existing stored pdf', function (): void {
    Storage::fake('local');

    $doc = Doc::factory()->create(['doc_type' => 'invoice', 'doc_number' => 'INV-REUSE-1']);
    $driver = Mockery::mock(PdfRenderer::class);
    $driver->shouldReceive('render')->once()->andReturn('pdf-bytes');
    app()->instance(PdfRenderer::class, $driver);
    app()->forgetInstance(DocumentRendering::class);
    app(DocumentPdfPublisher::class)->execute((string) $doc->getKey());

    $docEmail = DocEmail::query()->create([
        'doc_id' => $doc->id,
        'recipient_email' => 'reuse@example.test',
        'subject' => 'Invoice',
        'body' => 'Body',
        'status' => EmailStatus::Queued,
    ]);

    $attachments = (new DocMail($docEmail, $doc, attachPdf: true))->attachments();

    expect($attachments)->toHaveCount(1);
});

test('deleting a doc removes its stored pdf', function (): void {
    Storage::fake('local');

    $doc = Doc::factory()->create(['doc_type' => 'invoice']);
    $doc->forceFill(['pdf_path' => 'docs/' . $doc->id . '.pdf'])->save();
    Storage::disk('local')->put('docs/' . $doc->id . '.pdf', 'pdf-bytes');

    $doc->delete();

    Storage::disk('local')->assertMissing('docs/' . $doc->id . '.pdf');
});

test('preview does not create sequences or require a transaction', function (): void {
    $preview = app(SequenceManager::class)->preview('invoice');

    expect($preview)->toBe(app(SequenceManager::class)->preview('invoice'))
        ->and(DocSequence::query()->count())->toBe(0);
});

test('caller pdf options are constrained to safe values', function (): void {
    Storage::fake('local');
    config()->set('docs.storage.disk', 'local');

    $doc = Doc::factory()->create([
        'doc_type' => 'invoice',
        'doc_number' => 'INV-PDFOPT-1',
        'metadata' => ['pdf' => ['format' => 'huge-poster', 'orientation' => 'diagonal', 'margin' => ['top' => -50]]],
    ]);

    $pdfBuilder = Mockery::mock(PdfBuilder::class);
    $pdfBuilder->shouldReceive('format')->once()->with('a4')->andReturnSelf();
    $pdfBuilder->shouldReceive('orientation')->once()->with('portrait')->andReturnSelf();
    $pdfBuilder->shouldReceive('margins')->once()->with(0, 10, 10, 10)->andReturnSelf();
    $pdfBuilder->shouldReceive('withBrowsershot')->once()->andReturnSelf();
    $pdfBuilder->shouldReceive('generatePdfContent')->once()->andReturn('PDF CONTENT');

    Pdf::shouldReceive('html')->once()->andReturn($pdfBuilder);

    $path = app(DocumentRecords::class)->generatePdf($doc);

    expect($path)->toBe(DocPdfPath::forDocument('invoice', (string) $doc->id, (string) $doc->fresh()->pdf_fingerprint));
});
