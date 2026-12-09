<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Fraud\EntryPoints\Filament\Actions;

use AIArmada\Affiliates\Features\Fraud\Api\FraudReviewApi;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalStatus;
use AIArmada\FilamentAffiliates\Features\Fraud\EntryPoints\Filament\Resources\AffiliateFraudSignalResource;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsAction;

final class UpdateAffiliateFraudSignalStatus
{
    use AsAction;

    public function handle(
        Model $record,
        FraudSignalStatus $status,
        ?string $reviewNotes = null,
        bool $rejectLinkedConversion = false,
    ): Model {
        Gate::authorize('update', $record);

        $reviewedBy = auth()->user()?->getAuthIdentifier();
        $result = app(FraudReviewApi::class)->execute(
            (string) $record->getKey(),
            $status,
            $reviewedBy === null ? null : (string) $reviewedBy,
            $reviewNotes,
            $rejectLinkedConversion,
        );
        $linkedRejectionError = $result->linkedRejectionError;

        if (is_string($linkedRejectionError)) {
            Notification::make()
                ->warning()
                ->title('Review saved; linked conversion kept')
                ->body($linkedRejectionError)
                ->send();
        }

        $model = AffiliateFraudSignalResource::getModel();

        return $model::query()->findOrFail($result->signalId);
    }
}
