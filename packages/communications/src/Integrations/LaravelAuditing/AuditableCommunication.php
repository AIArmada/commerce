<?php

declare(strict_types=1);

namespace AIArmada\Communications\Integrations\LaravelAuditing;

use AIArmada\Communications\Features\RecipientRouting\Api\RecipientRoutingApi;
use AIArmada\Communications\Features\Suppressions\Api\SuppressionsApi;
use AIArmada\Communications\Features\Templates\Api\TemplatesApi;
use OwenIt\Auditing\Auditable;

trait AuditableCommunication
{
    public function initializeAuditableCommunication(): void
    {
        if (! trait_exists(Auditable::class)) {
            return;
        }

        $this->mergeCasts([
            'metadata' => 'array',
        ]);
    }

    public function shouldAudit(): bool
    {
        if (! trait_exists(Auditable::class)) {
            return false;
        }

        if (! config('communications.integrations.laravel_auditing.enabled', false)) {
            return false;
        }

        return $this->isAuditableModel();
    }

    private function isAuditableModel(): bool
    {
        $auditableModels = [
            app(TemplatesApi::class)->templateModelClass(),
            app(TemplatesApi::class)->versionModelClass(),
            app(RecipientRoutingApi::class)->preferenceModelClass(),
            app(SuppressionsApi::class)->suppressionModelClass(),
        ];

        return in_array(static::class, $auditableModels, true);
    }

    /** @return array<string, mixed> */
    public function getAuditData(): array
    {
        $data = $this->toArray();

        unset(
            $data['content_text'],
            $data['content_html'],
            $data['payload'],
            $data['destination_hash'],
        );

        return $data;
    }

    /** @return list<string> */
    public function getAuditExclude(): array
    {
        return [
            'content_text',
            'content_html',
            'payload',
            'destination_hash',
        ];
    }
}
