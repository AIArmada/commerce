<?php

declare(strict_types=1);

namespace AIArmada\FilamentMembership\EntryPoints\Filament\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Exceptions\AlreadyMemberException;
use AIArmada\Membership\Exceptions\InvalidInvitationException;
use AIArmada\Membership\Exceptions\PendingApplicationConflictException;
use AIArmada\Membership\Exceptions\PendingApplicationExistsException;
use AIArmada\Membership\Exceptions\PendingInvitationConflictException;
use AIArmada\Membership\Exceptions\PendingInvitationExistsException;
use Closure;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

abstract class MembershipRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    abstract protected static function authorizeSubject(Model $subject): void;

    protected static function authorizeSubjectView(Model $subject): void
    {
        static::authorizeSubject($subject);
    }

    #[Unexposed]
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return self::allows($ownerRecord, static::authorizeSubjectView(...));
    }

    protected function canMutate(): bool
    {
        return self::allows($this->getOwnerRecord(), static::authorizeSubject(...));
    }

    /** @param Closure(Model): void $authorize */
    private static function allows(Model $subject, Closure $authorize): bool
    {
        if (! $subject->exists || $subject->getKey() === null || (string) $subject->getKey() === '' || ! Filament::auth()->user() instanceof Model) {
            return false;
        }

        try {
            $authorize($subject);

            return true;
        } catch (AuthorizationException) {
            return false;
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 403) {
                throw $exception;
            }

            return false;
        }
    }

    protected function authorizedSubject(): Model
    {
        $subject = $this->getOwnerRecord();
        abort_unless($subject->exists && $subject->getKey() !== null && (string) $subject->getKey() !== '', 404);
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

    /** @return array<string, string> */
    public static function roleLabels(): array
    {
        return collect(MemberRole::cases())
            ->mapWithKeys(static fn (MemberRole $role): array => [$role->spatieRoleName() => $role->label()])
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
        $key = $subject->getKey();
        $recordKey = $record->getKey();
        $subjectId = $record->getRawOriginal('subject_id');

        abort_unless(
            $subject->exists && $record->exists
            && $key !== null && (string) $key !== ''
            && $recordKey !== null && (string) $recordKey !== ''
            && $subjectId !== null && (string) $subjectId !== ''
            && $record->getRawOriginal('subject_type') === $subject->getMorphClass()
            && (string) $subjectId === (string) $key,
            404,
        );
    }

    /** @param Closure(): mixed $mutation */
    protected function runMutation(Closure $mutation, string $message = 'Unable to complete the membership operation. Refresh and try again.'): void
    {
        try {
            $mutation();
        } catch (LogicException | RuntimeException $exception) {
            if (! in_array($exception::class, [
                InvalidArgumentException::class,
                LogicException::class,
                RuntimeException::class,
                AlreadyMemberException::class,
                InvalidInvitationException::class,
                PendingApplicationConflictException::class,
                PendingApplicationExistsException::class,
                PendingInvitationConflictException::class,
                PendingInvitationExistsException::class,
            ], true)) {
                throw $exception;
            }

            abort(422, $message);
        }
    }
}
