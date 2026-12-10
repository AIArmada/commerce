<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Delivery\Api;

interface DeliveryApi
{
    /** @return class-string */
    public function emailModelClass(): string;

    /** @return class-string */
    public function shareLinkModelClass(): string;

    public function emailTemplateModelClass(): string;

    /** @param array<string, mixed> $data */
    public function createEmailTemplate(array $data): string;

    /** @param array<string, mixed> $data */
    public function updateEmailTemplate(string $templateId, array $data): void;

    public function duplicateEmailTemplate(string $templateId): string;

    /** @param list<string> $templateIds */
    public function deleteEmailTemplates(array $templateIds): void;

    /**
     * @return array<string, string>
     */
    public function sendTemplateOptions(?string $docType): array;

    /** @param array<string, mixed> $metadata */
    public function sendDocumentEmail(string $docId, string $recipientEmail, ?string $recipientName = null, ?string $templateId = null, ?string $subject = null, ?string $body = null, array $metadata = []): string;
}
