<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Delivery\Queries;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Docs\Features\Delivery\Actions\DocEmailService;
use AIArmada\Docs\Features\Delivery\Actions\ManageDocEmailTemplates;
use AIArmada\Docs\Features\Delivery\Api\DeliveryApi;
use AIArmada\Docs\Features\Delivery\Models\DocEmail;
use AIArmada\Docs\Features\Delivery\Models\DocEmailTemplate;
use AIArmada\Docs\Features\Delivery\Models\DocShareLink;

final readonly class EloquentDeliveryApi implements DeliveryApi
{
    public function __construct(
        private ManageDocEmailTemplates $emailTemplates,
        private DocEmailService $emailService,
    ) {}

    public function emailModelClass(): string
    {
        return DocEmail::class;
    }

    public function shareLinkModelClass(): string
    {
        return DocShareLink::class;
    }

    public function emailTemplateModelClass(): string
    {
        return DocEmailTemplate::class;
    }

    public function createEmailTemplate(array $data): string
    {
        return $this->emailTemplates->create($data);
    }

    public function updateEmailTemplate(string $templateId, array $data): void
    {
        $this->emailTemplates->update($templateId, $data);
    }

    public function duplicateEmailTemplate(string $templateId): string
    {
        return $this->emailTemplates->duplicate($templateId);
    }

    public function deleteEmailTemplates(array $templateIds): void
    {
        $this->emailTemplates->remove($templateIds);
    }

    public function sendTemplateOptions(?string $docType): array
    {
        $query = OwnerUiScope::apply(DocEmailTemplate::query(), includeGlobal: false)
            ->where('is_active', true)
            ->where('trigger', 'send')
            ->orderBy('name');

        if ($docType !== null && $docType !== '') {
            $query->where('doc_type', $docType);
        }

        /** @var array<string, string> $options */
        $options = $query->pluck('name', 'id')->toArray();

        return $options;
    }

    public function sendDocumentEmail(string $docId, string $recipientEmail, ?string $recipientName = null, ?string $templateId = null, ?string $subject = null, ?string $body = null, array $metadata = []): string
    {
        return $this->emailService->sendTo(
            docId: $docId,
            recipientEmail: $recipientEmail,
            recipientName: $recipientName,
            templateId: $templateId,
            subject: $subject,
            body: $body,
            metadata: $metadata,
        );
    }
}
