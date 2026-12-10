<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\Events\Features\Registrations\Api\RegistrationSummary;
use AIArmada\Events\Features\Registrations\Api\RegistrationsWriteApi;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

final readonly class SyncEventOrderRegistrationsAction
{
    public function __construct(
        private RegistrationServiceInterface $registrationService,
        private RegistrationsApi $registrations,
        private RegistrationsWriteApi $registrationsWrite,
    ) {}

    /**
     * @param  list<string>|null  $registrationIds
     */
    public function handle(string $orderId, string $orderType, string $eventType, ?array $registrationIds = null): int
    {
        if (! in_array($eventType, ['paid', 'free', 'cancelled', 'refunded', 'refund_failed'], true)) {
            throw new InvalidArgumentException("Unsupported event order lifecycle type: {$eventType}.");
        }

        if ($registrationIds !== null && array_filter($registrationIds, static fn (mixed $id): bool => is_string($id) && $id !== '') !== $registrationIds) {
            throw new InvalidArgumentException('Registration IDs must be a list of non-empty strings.');
        }

        $count = 0;

        foreach ($this->registrations->forOrder($orderId, $orderType, $registrationIds) as $summary) {
            match ($eventType) {
                'paid' => $this->syncPaid($summary),
                'free' => $this->syncFree($summary),
                'cancelled' => $this->syncCancelled($summary),
                'refunded' => $this->syncRefunded($summary),
                'refund_failed' => $this->syncRefundFailed($summary),
            };
            $count++;
        }

        return $count;
    }

    private function connection(): ConnectionInterface
    {
        $registrationClass = ModelResolver::registrationClass();

        return (new $registrationClass)->getConnection();
    }

    private function syncPaid(RegistrationSummary $summary): void
    {
        $this->connection()->transaction(function () use ($summary): void {
            $this->registrations->lock($summary->id);

            $this->registrationService->approve($summary->id);
            $this->registrationsWrite->recordPaymentStatus($summary->id, 'paid');
        });
    }

    private function syncFree(RegistrationSummary $summary): void
    {
        $this->connection()->transaction(function () use ($summary): void {
            $this->registrations->lock($summary->id);

            $this->registrationService->approve($summary->id);
        });
    }

    private function syncCancelled(RegistrationSummary $summary): void
    {
        $this->connection()->transaction(function () use ($summary): void {
            $this->registrations->lock($summary->id);

            $this->registrationService->cancel($summary->id, 'Order cancelled');
            $this->registrationsWrite->recordPaymentStatus($summary->id, 'cancelled');
        });
    }

    private function syncRefunded(RegistrationSummary $summary): void
    {
        $this->connection()->transaction(function () use ($summary): void {
            $this->registrations->lock($summary->id);

            $this->registrationService->refund($summary->id, 'Order refunded');
            $this->registrationsWrite->recordPaymentStatus($summary->id, 'refunded');
        });
    }

    private function syncRefundFailed(RegistrationSummary $summary): void
    {
        $this->connection()->transaction(function () use ($summary): void {
            $this->registrations->lock($summary->id);

            $current = $this->registrations->summarize($summary->id);

            if ($current === null || $current->status !== 'refund_pending') {
                return;
            }

            $this->registrationService->restoreFromRefundPending($summary->id, 'Refund failed');
            $this->registrationsWrite->recordPaymentStatus($summary->id, 'paid');
        });
    }
}
