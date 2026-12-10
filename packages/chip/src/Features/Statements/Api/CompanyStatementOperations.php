<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Statements\Api;

interface CompanyStatementOperations
{
    public function companyStatementModelClass(): string;

    public function companyStatementExistsForCurrentOwner(string $statementId): bool;

    public function cancelCompanyStatementRecord(string $statementId): void;

    public function companyStatementStatusColor(?string $status): string;
}
