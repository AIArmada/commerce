<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Actions;

use AIArmada\Affiliates\Enums\PayoutStatus as PayoutStatusEnum;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;
use AIArmada\FilamentAffiliates\Features\Payouts\Queries\AuthorizedPayoutSelection;
use BackedEnum;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Stringable;

final class BulkPayoutAction extends BulkAction
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Process Payouts');
        $this->icon('heroicon-o-banknotes');
        $this->color('success');
        $this->requiresConfirmation();
        $this->modalHeading('Process Selected Payouts');
        $this->modalDescription('Are you sure you want to process these payouts? This will initiate payment transfers.');

        $this->failureNotificationTitle('Payout processing failed');
        $this->successNotificationTitle('Payout processing complete');

        $this->action(function (Collection $records): void {
            $processed = 0;
            $failed = 0;

            foreach (app(AuthorizedPayoutSelection::class)->resolve($records) as $payout) {

                if (self::statusString($payout->getAttribute('status')) !== PayoutStatusEnum::Pending->value) {
                    continue;
                }

                $result = app(PayoutAdministration::class)->process((string) $payout->getKey());

                if ($result->success) {
                    $processed++;

                    continue;
                }

                $failed++;
            }

            if ($processed > 0 && $failed === 0) {
                $this->success();

                $this->sendSuccessNotification();

                return;
            }

            if ($processed === 0) {
                $this->failure();

                $this->sendFailureNotification();

                return;
            }

            $this->success();

            Notification::make()
                ->warning()
                ->title('Payout processing partially complete')
                ->body("Processed: {$processed}, Failed: {$failed}")
                ->send();
        });

        $this->deselectRecordsAfterCompletion();
    }

    public static function getDefaultName(): string
    {
        return 'bulk_process_payouts';
    }

    private static function statusString(mixed $state): string
    {
        if ($state instanceof BackedEnum) {
            return (string) $state->value;
        }

        return is_scalar($state) ? (string) $state : ($state instanceof Stringable ? (string) $state : '');
    }
}
