<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Statements\Actions;

use AIArmada\Chip\Data\CompanyStatementData;
use AIArmada\Chip\Features\Statements\Api\AccountOperations;
use AIArmada\Chip\Support\CollectApi;

final readonly class AccountApi extends CollectApi implements AccountOperations
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function balance(array $filters = []): array
    {
        $queryString = http_build_query($filters);
        $endpoint = 'account/json/balance/' . ($queryString !== '' ? '?' . $queryString : '');

        return $this->attempt(
            fn () => $this->client->get($endpoint),
            'Failed to get CHIP account balance',
            ['filters' => $filters]
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function turnover(array $filters = []): array
    {
        $queryString = http_build_query($filters);
        $endpoint = 'account/json/turnover/' . ($queryString ? '?' . $queryString : '');

        return $this->attempt(
            fn () => $this->client->get($endpoint),
            'Failed to get CHIP account turnover',
            ['filters' => $filters]
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function companyStatements(array $filters = []): array
    {
        $queryString = http_build_query($filters);
        $endpoint = 'company_statements/' . ($queryString ? '?' . $queryString : '');

        return $this->attempt(
            fn () => $this->client->get($endpoint),
            'Failed to get CHIP company statements',
            ['filters' => $filters]
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function companyStatement(string $statementId): array
    {
        $this->assertSafePathSegment($statementId, 'Statement id');

        return $this->attempt(
            fn () => $this->client->get("company_statements/{$statementId}/"),
            'Failed to get CHIP company statement',
            ['statement_id' => $statementId]
        );
    }

    /**
     * @param  array<string, mixed>  $statement
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function scheduleCompanyStatement(array $statement, array $filters = []): array
    {
        $queryString = http_build_query($filters);
        $endpoint = 'company_statements/' . ($queryString ? '?' . $queryString : '');

        return $this->attempt(
            fn () => $this->client->post($endpoint, $statement),
            'Failed to schedule CHIP company statement',
            ['statement' => $statement, 'filters' => $filters]
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function cancelCompanyStatement(string $statementId): array
    {
        $this->assertSafePathSegment($statementId, 'Statement id');

        return $this->attempt(
            fn () => $this->client->post("company_statements/{$statementId}/cancel/"),
            'Failed to cancel CHIP company statement',
            ['statement_id' => $statementId]
        );
    }

    public function companyStatementDownloadUrl(string $statementId): ?string
    {
        return CompanyStatementData::from($this->companyStatement($statementId))->download_url;
    }
}
