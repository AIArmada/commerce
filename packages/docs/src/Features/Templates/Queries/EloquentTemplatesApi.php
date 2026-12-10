<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Templates\Queries;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\Docs\Enums\DocTemplateBlockType;
use AIArmada\Docs\Features\Templates\Actions\ManageDocTemplates;
use AIArmada\Docs\Features\Templates\Api\TemplatesApi;
use AIArmada\Docs\Features\Templates\Models\DocTemplate;
use AIArmada\Docs\Support\TemplateBlockRegistry;
use Illuminate\Database\Eloquent\Builder;

final readonly class EloquentTemplatesApi implements TemplatesApi
{
    public function __construct(
        private ManageDocTemplates $templates,
    ) {}

    public function templateModelClass(): string
    {
        return DocTemplate::class;
    }

    public function createTemplate(array $data): string
    {
        return $this->templates->create($data);
    }

    public function updateTemplate(string $templateId, array $data): void
    {
        $this->templates->update($templateId, $data);
    }

    public function setDefaultTemplate(string $templateId): void
    {
        $this->templates->setDefault($templateId);
    }

    public function deleteTemplate(string $templateId): void
    {
        $this->templates->remove($templateId);
    }

    public function searchTemplateOptions(?string $docType, string $search): array
    {
        /** @var Builder<DocTemplate> $query */
        $query = OwnerUiScope::apply(DocTemplate::query(), includeGlobal: false);

        if ($docType !== null && $docType !== '') {
            $query->where('doc_type', $docType);
        }

        $results = LikeSearch::whereLike($query, 'name', LikeSearch::contains($search))
            ->orderBy('name')
            ->limit(50)
            ->pluck('name', 'id')
            ->all();

        /** @var array<string, string> $results */
        return $results;
    }

    public function templateName(string $templateId): ?string
    {
        $name = OwnerUiScope::apply(DocTemplate::query(), includeGlobal: false)
            ->whereKey($templateId)
            ->value('name');

        return is_string($name) ? $name : null;
    }

    public function templateUsesBlock(?string $selectedTemplateId, ?string $recordTemplateId, ?string $docType, string $blockType): bool
    {
        $type = DocTemplateBlockType::tryFrom($blockType);

        if ($type === null) {
            return false;
        }

        $template = $this->resolveTemplate($selectedTemplateId, $recordTemplateId, $docType);

        if ($template === null) {
            return TemplateBlockRegistry::hasBlock(TemplateBlockRegistry::defaultLayout(), $type);
        }

        return TemplateBlockRegistry::hasBlock($template->layout, $type);
    }

    private function resolveTemplate(?string $selectedTemplateId, ?string $recordTemplateId, ?string $docType): ?DocTemplate
    {
        if ($selectedTemplateId !== null && $selectedTemplateId !== '') {
            /** @var Builder<DocTemplate> $query */
            $query = OwnerUiScope::apply(DocTemplate::query(), includeGlobal: false);

            if ($docType !== null && $docType !== '') {
                $query->where('doc_type', $docType);
            }

            /** @var DocTemplate|null */
            return $query->find($selectedTemplateId);
        }

        if ($recordTemplateId !== null && $recordTemplateId !== '') {
            return DocTemplate::query()->find($recordTemplateId);
        }

        if ($docType === null || $docType === '') {
            return null;
        }

        /** @var Builder<DocTemplate> $query */
        $query = OwnerUiScope::apply(DocTemplate::query(), includeGlobal: false)
            ->where('doc_type', $docType)
            ->where('is_default', true);

        /** @var DocTemplate|null */
        return $query->first();
    }
}
