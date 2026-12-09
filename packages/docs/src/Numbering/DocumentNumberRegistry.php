<?php

declare(strict_types=1);

namespace AIArmada\Docs\Numbering;

use AIArmada\Docs\Numbering\Contracts\DocumentNumberStrategy;
use AIArmada\Docs\Numbering\Strategies\DefaultNumberStrategy;
use AIArmada\Docs\Support\DocTypeKey;

final class DocumentNumberRegistry
{
    /**
     * @var array<string, DocumentNumberStrategy>
     */
    private array $strategies = [];

    public function register(string $docType, DocumentNumberStrategy $strategy): void
    {
        $this->strategies[$docType] = $strategy;
    }

    public function get(string $docType): DocumentNumberStrategy
    {
        return $this->strategies[$docType] ??= $this->resolveStrategy($docType);
    }

    public function generate(string $docType): string
    {
        return $this->get($docType)->generate($docType);
    }

    private function resolveStrategy(string $docType): DocumentNumberStrategy
    {
        $typeKey = DocTypeKey::sanitize($docType);

        if ($typeKey !== null) {
            /** @var array<string, mixed> $typeConfig */
            $typeConfig = config("docs.types.{$typeKey}", []);

            $explicitStrategy = data_get($typeConfig, 'numbering.strategy');

            if (is_string($explicitStrategy)
                && class_exists($explicitStrategy)
                && is_subclass_of($explicitStrategy, DocumentNumberStrategy::class)) {
                return app($explicitStrategy);
            }
        }

        return app(DefaultNumberStrategy::class);
    }
}
