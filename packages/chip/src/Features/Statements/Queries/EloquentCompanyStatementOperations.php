<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Statements\Queries;

use AIArmada\Chip\Features\Statements\Actions\CancelCompanyStatement;
use AIArmada\Chip\Features\Statements\Api\CompanyStatementOperations;
use AIArmada\Chip\Features\Statements\Models\CompanyStatement;
use AIArmada\CommerceSupport\Support\OwnerContext;

final readonly class EloquentCompanyStatementOperations implements CompanyStatementOperations
{
    public function __construct(
        private CancelCompanyStatement $cancelCompanyStatement,
    ) {}

    public function companyStatementModelClass(): string
    {
        return CompanyStatement::class;
    }

    public function companyStatementExistsForCurrentOwner(string $statementId): bool
    {
        return CompanyStatement::query()
            ->forOwner(OwnerContext::CURRENT, false)
            ->whereKey($statementId)
            ->exists();
    }

    public function cancelCompanyStatementRecord(string $statementId): void
    {
        $this->cancelCompanyStatement->handle($statementId);
    }

    public function companyStatementStatusColor(?string $status): string
    {
        $statement = new CompanyStatement;
        $statement->forceFill(['status' => $status]);

        return $statement->statusColor();
    }
}
