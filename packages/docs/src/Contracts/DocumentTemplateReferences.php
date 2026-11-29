<?php

declare(strict_types=1);

namespace AIArmada\Docs\Contracts;

interface DocumentTemplateReferences
{
    public function detachTemplate(string $templateId): int;
}
