<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferCategoryResource\Pages;

use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferCategoryResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

final class EditAffiliateOfferCategory extends EditRecord
{
    protected static string $resource = AffiliateOfferCategoryResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $parentId = $data['parent_id'] ?? null;

        if (is_scalar($parentId) && (string) $parentId !== '') {
            app(CatalogApi::class)->assertCategoryExistsUnscoped((string) $parentId);

            $data['parent_id'] = (string) $parentId;

            self::assertParentIsNotSelfOrDescendant((string) $record->getKey(), $data['parent_id']);
        }

        app(CatalogApi::class)->updateCategory((string) $record->getKey(), $data);

        $model = static::getResource()::getModel();

        return $this->record = $model::query()
            ->withoutGlobalScope(OwnerScope::class)
            ->findOrFail($record->getKey());
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }

    /**
     * Reject parent assignments that would create a hierarchy cycle: the
     * parent must be neither the record itself nor one of its descendants.
     * Walks the candidate parent chain upward (depth-capped) in explicit
     * global context so cross-tenant parents stay visible to the admin form.
     *
     * @throws ValidationException
     */
    private static function assertParentIsNotSelfOrDescendant(string $recordId, string $parentId): void
    {
        $seen = [$recordId];
        $currentId = $parentId;
        $depth = 0;

        while ($currentId !== null && $depth < 100) {
            if ($currentId === $recordId) {
                throw ValidationException::withMessages([
                    'data.parent_id' => 'A category cannot be assigned to itself or one of its descendants.',
                ]);
            }

            if (in_array($currentId, $seen, true)) {
                break;
            }

            $seen[] = $currentId;

            $currentId = app(CatalogApi::class)->categoryParentIdUnscoped($currentId);

            $depth++;
        }
    }
}
