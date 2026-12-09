<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Actions;

use AIArmada\Cart\Data\SnapshotExportData;
use AIArmada\FilamentCart\Data\CartExport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use JsonException;

final readonly class BuildCartExport
{
    /**
     * @throws JsonException
     */
    public function execute(SnapshotExportData $snapshot): CartExport
    {
        $json = json_encode($this->payload($snapshot), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return new CartExport($this->filename($snapshot), $json);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(SnapshotExportData $snapshot): array
    {
        return [
            'id' => $snapshot->id,
            'identifier' => $snapshot->identifier,
            'instance' => $snapshot->instance,
            'owner_type' => $snapshot->ownerType,
            'owner_id' => $snapshot->ownerId,
            'items' => $snapshot->items,
            'conditions' => $snapshot->conditions,
            'metadata' => $snapshot->metadata,
            'exported_at' => CarbonImmutable::now()->toISOString(),
        ];
    }

    private function filename(SnapshotExportData $snapshot): string
    {
        $instance = $this->normalizeFileComponent($snapshot->instance, 'default');
        $identifier = $this->normalizeFileComponent($snapshot->identifier, 'cart');

        return sprintf('cart-%s-%s-%s.json', $instance, $identifier, $snapshot->id);
    }

    private function normalizeFileComponent(string $value, string $fallback): string
    {
        $normalized = Str::of($value)
            ->replaceMatches('/[^A-Za-z0-9._-]+/', '-')
            ->trim('-_.')
            ->toString();

        return $normalized === '' ? $fallback : $normalized;
    }
}
