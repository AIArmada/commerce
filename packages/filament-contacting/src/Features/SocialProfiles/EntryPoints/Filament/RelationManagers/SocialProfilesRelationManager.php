<?php

declare(strict_types=1);

namespace AIArmada\FilamentContacting\Features\SocialProfiles\EntryPoints\Filament\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\Contacting\Features\SocialProfiles\Api\SocialProfilesApi;
use AIArmada\FilamentContacting\Features\SocialProfiles\EntryPoints\Filament\Schemas\SocialProfileFormSchema;
use AIArmada\FilamentContacting\Features\SocialProfiles\EntryPoints\Filament\Tables\SocialProfileTable;
use AIArmada\FilamentContacting\Support\ContactingRelationOwnerScope;
use AIArmada\FilamentContacting\Support\GuardsContactingUi;
use Filament\Actions\CreateAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

final class SocialProfilesRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'socialProfiles';

    protected static ?string $title = 'Social Profiles';

    protected static ?string $recordTitleAttribute = 'handle';

    public function table(Table $table): Table
    {
        $guard = app(GuardsContactingUi::class);

        $tableConfig = SocialProfileTable::table($table);

        $tableConfig
            ->modifyQueryUsing(fn (Builder $query): Builder => ContactingRelationOwnerScope::scopeForParent($query, $this->getOwnerRecord()))
            ->headerActions([
                CreateAction::make()
                    ->form(SocialProfileFormSchema::make())
                    ->visible(fn (): bool => ! $guard->socialProfilesReadOnly())
                    ->disabled(fn (): bool => $guard->socialProfilesReadOnly())
                    ->using(function (array $data) use ($guard): Model {
                        abort_if($guard->socialProfilesReadOnly(), 403);
                        abort_unless(ContactingRelationOwnerScope::canAccessParent($this->getOwnerRecord()), 403);

                        $owner = $this->getOwnerRecord();
                        $created = app(SocialProfilesApi::class)->createSocialProfile($owner->getMorphClass(), (string) $owner->getKey(), $data);

                        return $this->relatedRecord((string) $created->id);
                    })
                    ->before(function (): void {
                        abort_unless(ContactingRelationOwnerScope::canAccessParent($this->getOwnerRecord()), 403);
                    }),
            ]);

        return $tableConfig;
    }

    private function relatedRecord(string $id): Model
    {
        $relationship = $this->getRelationship();

        if ($relationship instanceof Relation) {
            return $relationship->getQuery()->findOrFail($id);
        }

        return $relationship->findOrFail($id);
    }
}
