<?php

declare(strict_types=1);

namespace AIArmada\Chip\Services;

use AIArmada\Chip\Builders\PurchaseBuilder;
use AIArmada\Chip\Contracts\ChipCollectTransport;
use AIArmada\Chip\Data\ClientData;
use AIArmada\Chip\Data\ClientDetailsData;
use AIArmada\Chip\Data\CompanyStatementData;
use AIArmada\Chip\Data\PaymentData;
use AIArmada\Chip\Data\ProductData;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Exceptions\ChipValidationException;
use AIArmada\Chip\Features\Collect\Api\ClientOperations;
use AIArmada\Chip\Features\Collect\Api\PurchaseOperations;
use AIArmada\Chip\Features\Statements\Api\AccountOperations;
use AIArmada\Chip\Features\WebhookDelivery\Api\WebhookRegistrationOperations;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

class ChipCollectService
{
    private PurchaseOperations $purchases;

    private ClientOperations $clients;

    private AccountOperations $account;

    private WebhookRegistrationOperations $webhooks;

    private ?SubscriptionService $subscriptionService = null;

    public function __construct(
        private ChipCollectTransport $client,
        ?CacheRepository $cache = null,
    ) {
        $this->purchases = app(PurchaseOperations::class, ['cache' => $cache, 'client' => $client]);
        $this->clients = app(ClientOperations::class, ['client' => $client]);
        $this->account = app(AccountOperations::class, ['client' => $client]);
        $this->webhooks = app(WebhookRegistrationOperations::class, ['client' => $client]);
    }

    public function purchase(): PurchaseBuilder
    {
        return new PurchaseBuilder($this);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createPurchase(array $data, ?string $idempotencyKey = null): PurchaseData
    {
        return $this->purchases->create($data, $idempotencyKey);
    }

    public function getPurchase(string $purchaseId): PurchaseData
    {
        return $this->purchases->find($purchaseId);
    }

    public function cancelPurchase(string $purchaseId, ?string $idempotencyKey = null): PurchaseData
    {
        return $this->purchases->cancel($purchaseId, $idempotencyKey);
    }

    public function refundPurchase(string $purchaseId, ?int $amount = null, ?string $idempotencyKey = null): PurchaseData | PaymentData
    {
        return $this->purchases->refund($purchaseId, $amount, $idempotencyKey);
    }

    /**
     * Get available payment methods
     *
     * @param  array<string, mixed>  $filters  Optional filters to override defaults (brand_id, currency, etc.)
     * @return array<string, mixed>
     */
    public function getPaymentMethods(array $filters = []): array
    {
        $filters['brand_id'] ??= $this->getBrandId();

        if (! is_string($filters['brand_id']) || mb_trim($filters['brand_id']) === '') {
            throw new ChipValidationException('brand_id is required');
        }

        $filters['currency'] ??= config('chip.defaults.currency', 'MYR');
        // CHIP documents 1000 minor units as the safe lookup amount for
        // exposing payment methods. Callers may provide a different amount
        // when their purchase currency or payment-method rules require it.
        $filters['amount'] ??= 1000;

        return $this->purchases->paymentMethods($filters);
    }

    public function chargePurchase(string $purchaseId, string $recurringToken, ?string $idempotencyKey = null): PurchaseData
    {
        return $this->purchases->charge($purchaseId, $recurringToken, $idempotencyKey);
    }

    public function capturePurchase(string $purchaseId, ?int $amount = null, ?string $idempotencyKey = null): PurchaseData
    {
        return $this->purchases->capture($purchaseId, $amount, $idempotencyKey);
    }

    public function releasePurchase(string $purchaseId, ?string $idempotencyKey = null): PurchaseData
    {
        return $this->purchases->release($purchaseId, $idempotencyKey);
    }

    public function markPurchaseAsPaid(string $purchaseId, ?int $paidOn = null, ?string $idempotencyKey = null): PurchaseData
    {
        return $this->purchases->markAsPaid($purchaseId, $paidOn, $idempotencyKey);
    }

    public function resendInvoice(string $purchaseId, ?string $idempotencyKey = null): PurchaseData
    {
        return $this->purchases->resendInvoice($purchaseId, $idempotencyKey);
    }

    public function deleteRecurringToken(string $purchaseId, ?string $idempotencyKey = null): PurchaseData
    {
        return $this->purchases->deleteRecurringToken($purchaseId, $idempotencyKey);
    }

    public function getBrandId(): string
    {
        return $this->client->getBrandId();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createClient(array $data): ClientData
    {
        return $this->clients->create($data);
    }

    public function getClient(string $clientId): ClientData
    {
        return $this->clients->find($clientId);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listClients(array $filters = []): array
    {
        return $this->clients->list($filters);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateClient(string $clientId, array $data): ClientData
    {
        return $this->clients->update($clientId, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function partialUpdateClient(string $clientId, array $data): ClientData
    {
        return $this->clients->partialUpdate($clientId, $data);
    }

    public function deleteClient(string $clientId): void
    {
        $this->clients->delete($clientId);
    }

    /**
     * @return array<string, mixed>
     */
    public function listClientRecurringTokens(string $clientId): array
    {
        return $this->clients->recurringTokens($clientId);
    }

    /**
     * @return array<string, mixed>
     */
    public function getClientRecurringToken(string $clientId, string $tokenId): array
    {
        return $this->clients->recurringToken($clientId, $tokenId);
    }

    public function deleteClientRecurringToken(string $clientId, string $tokenId): void
    {
        $this->clients->deleteRecurringToken($clientId, $tokenId);
    }

    /**
     * @param  array<int, ProductData>  $products
     * @param  array<string, mixed>  $options
     */
    public function createCheckoutPurchase(array $products, ClientDetailsData $clientDetails, array $options = []): PurchaseData
    {
        return $this->purchases->createCheckoutPurchase($products, $clientDetails, $options);
    }

    public function getPublicKey(): string
    {
        return $this->purchases->publicKey();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getAccountBalance(array $filters = []): array
    {
        return $this->account->balance($filters);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getAccountTurnover(array $filters = []): array
    {
        return $this->account->turnover($filters);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listCompanyStatements(array $filters = []): array
    {
        $response = $this->account->companyStatements($filters);

        if (isset($response['results']) && is_array($response['results'])) {
            $response['results'] = array_map(
                static fn (mixed $item): CompanyStatementData => CompanyStatementData::from(is_array($item) ? $item : []),
                $response['results'],
            );

            return $response;
        }

        return $response;
    }

    public function getCompanyStatement(string $statementId): CompanyStatementData
    {
        $response = $this->account->companyStatement($statementId);

        return CompanyStatementData::from($response);
    }

    public function cancelCompanyStatement(string $statementId): CompanyStatementData
    {
        $response = $this->account->cancelCompanyStatement($statementId);

        return CompanyStatementData::from($response);
    }

    /**
     * @param  array{format?: string, timezone?: string}  $statement
     * @param  array<string, mixed>  $filters
     */
    public function scheduleCompanyStatement(array $statement, array $filters = []): CompanyStatementData
    {
        $this->assertValidStatementRequest($statement);

        $response = $this->account->scheduleCompanyStatement($statement, $filters);

        return CompanyStatementData::from($response);
    }

    /**
     * @param  array<string, mixed>  $statement
     */
    private function assertValidStatementRequest(array $statement): void
    {
        $format = $statement['format'] ?? null;

        if ($format !== null && ! in_array($format, ['csv', 'xlsx'], true)) {
            throw new ChipValidationException('Company statement format must be csv or xlsx.', [
                'format' => $format,
            ]);
        }

        $timezone = $statement['timezone'] ?? null;

        if ($timezone !== null && (! is_string($timezone) || mb_trim($timezone) === '')) {
            throw new ChipValidationException('Company statement timezone must be a non-empty string.', [
                'timezone' => $timezone,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createWebhook(array $data): array
    {
        return $this->webhooks->create($data);
    }

    /**
     * @return array<string, mixed>
     */
    public function getWebhook(string $webhookId): array
    {
        return $this->webhooks->find($webhookId);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateWebhook(string $webhookId, array $data): array
    {
        return $this->webhooks->update($webhookId, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function partialUpdateWebhook(string $webhookId, array $data): array
    {
        return $this->webhooks->partialUpdate($webhookId, $data);
    }

    public function deleteWebhook(string $webhookId): void
    {
        $this->webhooks->delete($webhookId);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listWebhooks(array $filters = []): array
    {
        return $this->webhooks->list($filters);
    }

    public function subscriptions(): SubscriptionService
    {
        return $this->subscriptionService ??= new SubscriptionService($this);
    }
}
