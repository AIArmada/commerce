<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Lifecycle\Actions;

use AIArmada\Docs\Contracts\DocumentTemplateReferences;
use AIArmada\Docs\Models\Doc;

final readonly class DetachDocumentTemplate implements DocumentTemplateReferences
{
    public function detachTemplate(string $templateId): int
    {
        return Doc::query()
            ->withoutOwnerScope()
            ->where('doc_template_id', $templateId)
            ->update(['doc_template_id' => null]);
    }
}
