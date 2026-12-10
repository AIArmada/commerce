<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Templates\Api;

interface TemplatesApi
{
    /** @return class-string */
    public function templateModelClass(): string;

    /** @param array<string, mixed> $data */
    public function createTemplate(array $data): string;

    /** @param array<string, mixed> $data */
    public function updateTemplate(string $templateId, array $data): void;

    public function setDefaultTemplate(string $templateId): void;

    public function deleteTemplate(string $templateId): void;

    /**
     * @return array<string, string>
     */
    public function searchTemplateOptions(?string $docType, string $search): array;

    public function templateName(string $templateId): ?string;

    public function templateUsesBlock(?string $selectedTemplateId, ?string $recordTemplateId, ?string $docType, string $blockType): bool;
}
