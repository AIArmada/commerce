<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateLinkResource\Pages;

use AIArmada\Affiliates\Exceptions\AffiliateNotFoundException;
use AIArmada\Affiliates\Exceptions\ProgramEnrollmentDenied;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkAdministration;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateLinkResource;
use AIArmada\FilamentAffiliates\Features\Attribution\Support\TrackingLinkFormReferences;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class CreateAffiliateLink extends CreateRecord
{
    protected static string $resource = AffiliateLinkResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return app(TrackingLinkFormReferences::class)->validate($data);
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $created = app(TrackingLinkAdministration::class)->create((string) $data['affiliate_id'], $data['destination_url'], $data);
        } catch (AffiliateNotFoundException | ModelNotFoundException $exception) {
            throw ValidationException::withMessages([
                'data.affiliate_id' => $exception->getMessage(),
            ]);
        } catch (AuthorizationException | InvalidArgumentException | ProgramEnrollmentDenied $exception) {
            throw ValidationException::withMessages([
                'data.program_id' => $exception->getMessage(),
            ]);
        }

        return AffiliateLink::query()->findOrFail($created->id);
    }
}
