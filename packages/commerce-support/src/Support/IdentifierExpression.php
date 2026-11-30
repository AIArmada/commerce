<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Support;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

final readonly class IdentifierExpression implements Expression
{
    /**
     * @param  literal-string  $template
     * @param  list<string>  $identifiers
     */
    public function __construct(
        private string $template,
        private array $identifiers,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        return vsprintf($this->template, array_map($grammar->wrap(...), $this->identifiers));
    }
}
