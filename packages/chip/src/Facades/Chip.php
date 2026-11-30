<?php

declare(strict_types=1);

namespace AIArmada\Chip\Facades;

use AIArmada\Chip\Services\ChipCollectService;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \AIArmada\Chip\Builders\PurchaseBuilder purchase()
 * @method static \AIArmada\Chip\Data\PurchaseData createPurchase(array<string, mixed> $data, ?string $idempotencyKey = null)
 * @method static \AIArmada\Chip\Data\PurchaseData getPurchase(string $id)
 * @method static \AIArmada\Chip\Data\PurchaseData cancelPurchase(string $id, ?string $idempotencyKey = null)
 * @method static \AIArmada\Chip\Data\PurchaseData|\AIArmada\Chip\Data\PaymentData refundPurchase(string $id, int $amount = null, ?string $idempotencyKey = null)
 * @method static \AIArmada\Chip\Data\PurchaseData capturePurchase(string $id, int $amount = null, ?string $idempotencyKey = null)
 * @method static \AIArmada\Chip\Data\PurchaseData releasePurchase(string $id, ?string $idempotencyKey = null)
 * @method static \AIArmada\Chip\Data\PurchaseData chargePurchase(string $id, string $recurringToken, ?string $idempotencyKey = null)
 * @method static \AIArmada\Chip\Data\PurchaseData markPurchaseAsPaid(string $id, int $paidOn = null, ?string $idempotencyKey = null)
 * @method static \AIArmada\Chip\Data\PurchaseData resendInvoice(string $id, ?string $idempotencyKey = null)
 * @method static \AIArmada\Chip\Data\PurchaseData deleteRecurringToken(string $id, ?string $idempotencyKey = null)
 * @method static array<string, mixed> getPaymentMethods(array<string, mixed> $filters = [])
 * @method static \AIArmada\Chip\Data\PurchaseData createCheckoutPurchase(array<int, \AIArmada\Chip\Data\ProductData> $products, \AIArmada\Chip\Data\ClientDetailsData $clientDetails, array<string, mixed> $options = [])
 * @method static string getBrandId()
 * @method static \AIArmada\Chip\Data\ClientData createClient(array<string, mixed> $data)
 * @method static \AIArmada\Chip\Data\ClientData getClient(string $id)
 * @method static \AIArmada\Chip\Data\ClientData updateClient(string $id, array<string, mixed> $data)
 * @method static \AIArmada\Chip\Data\ClientData partialUpdateClient(string $id, array<string, mixed> $data)
 * @method static void deleteClient(string $id)
 * @method static array<string, mixed> listClients(array<string, mixed> $filters = [])
 * @method static array<string, mixed> listClientRecurringTokens(string $clientId)
 * @method static array<string, mixed> getClientRecurringToken(string $clientId, string $tokenId)
 * @method static void deleteClientRecurringToken(string $clientId, string $tokenId)
 * @method static string getPublicKey()
 * @method static array<string, mixed> getAccountBalance(array<string, mixed> $filters = [])
 * @method static array<string, mixed> getAccountTurnover(array<string, mixed> $filters = [])
 * @method static array<string, mixed> listCompanyStatements(array<string, mixed> $filters = [])
 * @method static \AIArmada\Chip\Data\CompanyStatementData getCompanyStatement(string $statementId)
 * @method static \AIArmada\Chip\Data\CompanyStatementData cancelCompanyStatement(string $statementId)
 * @method static \AIArmada\Chip\Data\CompanyStatementData scheduleCompanyStatement(array{format?: string, timezone?: string} $statement, array<string, mixed> $filters = [])
 * @method static array<string, mixed> createWebhook(array<string, mixed> $data)
 * @method static array<string, mixed> getWebhook(string $id)
 * @method static array<string, mixed> updateWebhook(string $id, array<string, mixed> $data)
 * @method static array<string, mixed> partialUpdateWebhook(string $id, array<string, mixed> $data)
 * @method static void deleteWebhook(string $id)
 * @method static array<string, mixed> listWebhooks(array<string, mixed> $filters = [])
 * @method static \AIArmada\Chip\Services\SubscriptionService subscriptions()
 *
 * @see ChipCollectService
 */
final class Chip extends Facade
{
    /**
     * Get the absolute URL for the CHIP webhook endpoint.
     */
    public static function webhookUrl(): string
    {
        $route = config('chip.webhooks.route', '/chip/webhooks');

        return url()->to((string) $route);
    }

    protected static function getFacadeAccessor(): string
    {
        return ChipCollectService::class;
    }
}
