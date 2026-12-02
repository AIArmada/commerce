<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Actions;

use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerJobContextMapper;
use AIArmada\Docs\Contracts\DocServiceInterface;
use AIArmada\Docs\Models\Doc;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final readonly class GenerateDocPdfs
{
    public function __construct(private DocServiceInterface $docService) {}

    /**
     * @param  array<int, string>  $docIds
     * @return array{generated: int, skipped: int, failed: int}
     */
    public function execute(array $docIds, OwnerJobContext $ownerContext): array
    {
        return OwnerContext::withOwner(
            OwnerJobContextMapper::resolve($ownerContext),
            fn (): array => $this->generate($docIds),
        );
    }

    /**
     * @param  array<int, string>  $docIds
     * @return array{generated: int, skipped: int, failed: int}
     */
    private function generate(array $docIds): array
    {
        $generated = 0;
        $skipped = 0;
        $failed = 0;

        $uniqueIds = array_unique(array_map(mb_strtolower(...), $docIds));
        $validIds = array_values(array_filter($uniqueIds, static fn (string $id): bool => Str::isUuid($id)));
        $skipped = count($uniqueIds) - count($validIds);

        foreach (array_chunk($validIds, 100) as $chunk) {
            $docs = OwnerUiScope::apply(Doc::query(), includeGlobal: false)
                ->whereKey($chunk)
                ->get()
                ->keyBy(static fn (Doc $doc): string => mb_strtolower((string) $doc->getKey()));

            foreach ($chunk as $docId) {
                $doc = $docs->get(mb_strtolower($docId));

                if (! $doc instanceof Doc) {
                    $skipped++;

                    continue;
                }

                try {
                    $this->docService->generatePdf((string) $doc->getKey(), save: true);
                    $generated++;
                } catch (Throwable $exception) {
                    report($exception);
                    $failed++;
                }
            }
        }

        Log::info('GenerateDocPdfsJob completed.', [
            'generated' => $generated,
            'skipped' => $skipped,
            'failed' => $failed,
        ]);

        return ['generated' => $generated, 'skipped' => $skipped, 'failed' => $failed];
    }
}
