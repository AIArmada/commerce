<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Drivers\Payouts;

use AIArmada\Affiliates\Contracts\PayoutProcessorInterface;
use AIArmada\Affiliates\Data\PayoutRequest;
use AIArmada\Affiliates\Data\PayoutResult;
use AIArmada\Affiliates\Data\PayoutStatusResult;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PayPalProcessor implements PayoutProcessorInterface
{
    private string $clientId;

    private string $clientSecret;

    private string $apiUrl;

    private ?string $accessToken = null;

    public function __construct()
    {
        $this->clientId = (string) config('affiliates.payouts.paypal.client_id', '');
        $this->clientSecret = (string) config('affiliates.payouts.paypal.client_secret', '');
        $this->apiUrl = config('affiliates.payouts.paypal.sandbox', true)
            ? 'https://api-m.sandbox.paypal.com'
            : 'https://api-m.paypal.com';
    }

    public function process(PayoutRequest $payout): PayoutResult
    {
        if ($this->clientId === '' || $this->clientSecret === '') {
            return PayoutResult::failure('PayPal is not configured.', 'PAYPAL_NOT_CONFIGURED');
        }

        $operationId = $payout->operationId;

        if ($operationId === null || ! $payout->hasAffiliate) {
            return PayoutResult::failure('The payout operation is invalid.', 'INVALID_PAYOUT_OPERATION');
        }

        $email = $payout->methodDetails['email'] ?? null;

        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return PayoutResult::failure('The PayPal payout destination is invalid.', 'INVALID_PAYPAL_ACCOUNT');
        }

        $netAmount = $payout->totalMinor - $this->getFees($payout->totalMinor, $payout->currency);

        if ($netAmount <= 0) {
            return PayoutResult::failure('The payout amount does not cover provider fees.', 'NON_POSITIVE_NET_AMOUNT');
        }

        $token = $this->getAccessToken();

        if ($token === null) {
            return PayoutResult::unknown('PAYPAL_AUTH_OUTCOME_UNKNOWN');
        }

        $providerOperationId = mb_substr(hash('sha256', $operationId), 0, 30);

        try {
            $response = $this->request()->withToken($token)->post("{$this->apiUrl}/v1/payments/payouts", [
                'sender_batch_header' => [
                    'sender_batch_id' => $providerOperationId,
                    'email_subject' => 'You have a payout',
                ],
                'items' => [[
                    'recipient_type' => 'EMAIL',
                    'amount' => [
                        'value' => str_replace(',', '', MoneyFormatter::decimalFromMinor($netAmount, $payout->currency)),
                        'currency' => mb_strtoupper($payout->currency),
                    ],
                    'sender_item_id' => $providerOperationId,
                    'receiver' => $email,
                ]],
            ]);

            $batchId = $response->json('batch_header.payout_batch_id');

            if ($response->successful() && is_string($batchId) && $batchId !== '') {
                return PayoutResult::pending($batchId, ['provider' => 'paypal']);
            }

            return $this->classifyFailure($response);
        } catch (ConnectionException) {
            return PayoutResult::unknown('PAYPAL_CONNECTION_OUTCOME_UNKNOWN');
        } catch (Throwable $throwable) {
            Log::error('PayPal payout submission failed unexpectedly.', [
                'payout_id' => $payout->id,
                'exception' => $throwable::class,
            ]);

            return PayoutResult::unknown('PAYPAL_SUBMISSION_OUTCOME_UNKNOWN');
        }
    }

    public function getStatus(PayoutRequest $payout): PayoutStatusResult
    {
        if (! is_string($payout->externalReference) || $payout->externalReference === '') {
            return new PayoutStatusResult('unknown');
        }

        $token = $this->getAccessToken();

        if ($token === null) {
            return new PayoutStatusResult('unknown');
        }

        try {
            $response = $this->request(attempts: 1)->withToken($token)
                ->get("{$this->apiUrl}/v1/payments/payouts/{$payout->externalReference}");

            if ($response->status() === 404) {
                return new PayoutStatusResult('not_found');
            }

            if (! $response->successful()) {
                return new PayoutStatusResult('unknown');
            }

            $operationId = $payout->operationId;
            $destination = $payout->methodDetails['email'] ?? null;
            $netAmount = $payout->totalMinor - $this->getFees($payout->totalMinor, $payout->currency);

            if ($operationId === null || ! is_string($destination) || $netAmount <= 0
                || $response->json('batch_header.payout_batch_id') !== $payout->externalReference) {
                return new PayoutStatusResult('unknown');
            }

            $senderId = mb_substr(hash('sha256', $operationId), 0, 30);

            if ($response->json('batch_header.sender_batch_header.sender_batch_id') !== $senderId) {
                return new PayoutStatusResult('unknown');
            }

            $batchStatus = $response->json('batch_header.batch_status');

            if (in_array($batchStatus, ['PENDING', 'PROCESSING', 'NEW'], true)) {
                return new PayoutStatusResult('processing', $payout->externalReference);
            }

            $items = $response->json('items');
            $expectedAmount = str_replace(',', '', MoneyFormatter::decimalFromMinor($netAmount, $payout->currency));

            if (! is_array($items) || count($items) !== 1
                || $response->json('total_items') !== 1
                || $response->json('total_pages') !== 1
                || $response->json('items.0.payout_batch_id') !== $payout->externalReference
                || $response->json('items.0.payout_item.sender_item_id') !== $senderId
                || $response->json('items.0.payout_item.recipient_type') !== 'EMAIL'
                || $response->json('items.0.payout_item.receiver') !== $destination
                || $response->json('items.0.payout_item.amount.value') !== $expectedAmount
                || $response->json('items.0.payout_item.amount.currency') !== mb_strtoupper($payout->currency)) {
                return new PayoutStatusResult('unknown');
            }

            $itemStatus = $response->json('items.0.transaction_status');

            if ($batchStatus === 'SUCCESS' && $itemStatus === 'SUCCESS') {
                return new PayoutStatusResult('completed', $payout->externalReference);
            }

            if (in_array($batchStatus, ['SUCCESS', 'DENIED', 'CANCELED'], true)
                && in_array($itemStatus, ['FAILED', 'DENIED', 'RETURNED', 'REFUNDED'], true)) {
                return new PayoutStatusResult('failed', $payout->externalReference);
            }

            return new PayoutStatusResult('unknown');
        } catch (Throwable $throwable) {
            Log::warning('PayPal payout reconciliation request failed.', [
                'payout_id' => $payout->id,
                'exception' => $throwable::class,
            ]);

            return new PayoutStatusResult('unknown');
        }
    }

    public function cancel(PayoutRequest $payout): bool
    {
        return false;
    }

    public function getEstimatedArrival(PayoutRequest $payout): DateTimeInterface
    {
        return CarbonImmutable::now()->addDays(1);
    }

    public function getFees(int $amountMinor, string $currency): int
    {
        $amountMinor = max(0, $amountMinor);

        return min(intdiv(($amountMinor * 2) + 99, 100), 100);
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, string>
     */
    public function validateDetails(array $details): array
    {
        $email = $details['email'] ?? null;

        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['email' => 'A valid PayPal email is required'];
        }

        return [];
    }

    public function getIdentifier(): string
    {
        return 'paypal';
    }

    private function getAccessToken(): ?string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }

        try {
            $response = $this->request()->withBasicAuth($this->clientId, $this->clientSecret)
                ->asForm()
                ->post("{$this->apiUrl}/v1/oauth2/token", ['grant_type' => 'client_credentials']);

            $token = $response->successful() ? $response->json('access_token') : null;

            if (is_string($token) && $token !== '') {
                return $this->accessToken = $token;
            }
        } catch (Throwable $throwable) {
            Log::warning('PayPal OAuth request failed.', ['exception' => $throwable::class]);
        }

        return null;
    }

    private function request(?int $attempts = null): PendingRequest
    {
        $attempts ??= max(1, (int) config('affiliates.payouts.transport.attempts', 2));

        return Http::connectTimeout(max(1, (int) config('affiliates.payouts.transport.connect_timeout_seconds', 3)))
            ->timeout(max(1, (int) config('affiliates.payouts.transport.timeout_seconds', 15)))
            ->retry($attempts, max(0, (int) config('affiliates.payouts.transport.retry_delay_milliseconds', 100)), throw: false);
    }

    private function classifyFailure(Response $response): PayoutResult
    {
        $providerCode = $response->json('name');

        if (in_array($response->status(), [408, 409, 425, 429], true) || $response->serverError() || $providerCode === 'DUPLICATE_REQUEST_ID') {
            return PayoutResult::unknown('PAYPAL_HTTP_OUTCOME_UNKNOWN');
        }

        $safeCode = is_string($providerCode) && preg_match('/^[A-Za-z0-9_.-]{1,48}$/', $providerCode) === 1
            ? 'PAYPAL_' . mb_strtoupper($providerCode)
            : 'PAYPAL_REQUEST_REJECTED';

        return PayoutResult::failure('PayPal rejected the payout request.', $safeCode);
    }
}
