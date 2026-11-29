<?php

declare(strict_types=1);

namespace AIArmada\Docs\Runtime;

use AIArmada\Docs\Models\Doc;
use Closure;

interface DocumentDeletion
{
    /** @param Closure(): (?bool) $delete */
    public function execute(Doc $document, Closure $delete): ?bool;
}
