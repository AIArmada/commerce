<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Resources\RewardProgramResource\Pages;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentRewards\Queries\RewardProgramOwnerQuery;
use AIArmada\FilamentRewards\Resources\RewardProgramResource\RewardProgramResource;
use AIArmada\Rewards\Features\Programs\Actions\CreateRewardProgramAction;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CreateRewardProgram extends CreateRecord
{
    protected static string $resource = RewardProgramResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        abort_unless(RewardProgramResource::canCreate(), 403);

        $owner = self::resolveOwner($data);

        try {
            $program = OwnerContext::withOwner($owner, static fn (): RewardProgram => CreateRewardProgramAction::run(
                (string) ($data['family_key'] ?? ''),
                (string) ($data['title'] ?? ''),
                (string) ($data['mode'] ?? ''),
                $owner,
                null,
                (string) ($data['purpose'] ?? ''),
            ));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                self::validationKey($exception) => $exception->getMessage(),
            ]);
        }

        return $program;
    }

    /**
     * Resolve the submitted owner alias against the panel's configured owner
     * types and load the referenced record server-side. The form's Select only
     * presents configured aliases; the handler never trusts the submitted
     * alias or id, and hands the action a Model so it stores the morph class
     * (never the config alias) as `owner_type`.
     *
     * @param  array<string, mixed>  $data
     */
    private static function resolveOwner(array $data): ?Model
    {
        $ownerType = (string) ($data['owner_type'] ?? 'platform');

        if ($ownerType === 'platform') {
            if (! app(RewardProgramOwnerQuery::class)->platformProgramsAllowed()) {
                throw ValidationException::withMessages([
                    'data.owner_type' => 'Platform programs require an explicit global context and the platform-program ability.',
                ]);
            }

            return null;
        }

        $owner = app(RewardProgramOwnerQuery::class)->find($ownerType, (string) ($data['owner_record_id'] ?? ''));

        if (! $owner instanceof Model) {
            throw ValidationException::withMessages([
                'data.owner_record_id' => 'The selected owner record could not be found.',
            ]);
        }

        return $owner;
    }

    private static function validationKey(InvalidArgumentException $exception): string
    {
        $message = $exception->getMessage();

        return match (true) {
            $message === 'Unknown program mode.' => 'data.mode',
            str_starts_with($message, 'Family key '),
            str_starts_with($message, 'Program family already exists.') => 'data.family_key',
            str_starts_with($message, 'Owned programs require') => 'data.owner_record_id',
            default => 'data',
        };
    }

    protected function getRedirectUrl(): string
    {
        /** @var RewardProgram $record */
        $record = $this->getRecord();

        return RewardProgramResource::getUrl('view', ['record' => $record]);
    }
}
