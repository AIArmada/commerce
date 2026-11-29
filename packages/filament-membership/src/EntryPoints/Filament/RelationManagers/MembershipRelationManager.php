<?php

declare(strict_types=1);

namespace AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\Membership\Enums\MemberRole;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

abstract class MembershipRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    abstract protected static function authorizeSubject(Model $subject): void;

    #[Unexposed]
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        try {
            static::authorizeSubject($ownerRecord);

            return Filament::auth()->user() instanceof Model;
        } catch (AuthorizationException) {
            return false;
        }
    }

    protected function authorizedSubject(): Model
    {
        $subject = $this->getOwnerRecord();
        abort_unless(Filament::auth()->user() instanceof Model, 403);
        static::authorizeSubject($subject);

        return $subject;
    }

    protected function actor(): Model
    {
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof Model, 403);

        return $actor;
    }

    /** @return array<string, string> */
    public static function assignableRoles(): array
    {
        return collect(MemberRole::cases())
            ->reject(static fn (MemberRole $role): bool => $role === MemberRole::Owner)
            ->mapWithKeys(static fn (MemberRole $role): array => [$role->value => $role->label()])
            ->all();
    }

    public static function assignableRole(mixed $value): MemberRole
    {
        $role = is_string($value) ? MemberRole::tryFrom($value) : null;
        abort_unless($role !== null && $role !== MemberRole::Owner, 422);

        return $role;
    }

    public static function assertSubject(Model $subject, Model $record): void
    {
        abort_unless(
            $record->getAttribute('subject_type') === $subject->getMorphClass()
            && (string) $record->getAttribute('subject_id') === (string) $subject->getKey(),
            404,
        );
    }
}
