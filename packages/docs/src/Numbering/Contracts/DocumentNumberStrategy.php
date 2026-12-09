<?php

declare(strict_types=1);

namespace AIArmada\Docs\Numbering\Contracts;

interface DocumentNumberStrategy
{
    public function generate(string $docType): string;
}
