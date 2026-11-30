<?php

declare(strict_types=1);

namespace AIArmada\Membership\Traits;

use AIArmada\Membership\Actions\CancelPendingMembershipRequestsAction;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Support\MembershipSubjectDeletionVetoed;
use AIArmada\Membership\Support\MembershipUserModel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;
use LogicException;

/**
 * @mixin Model
 *
 * @phpstan-require-extends Model
 *
 * @template TUser of \Illuminate\Contracts\Auth\Authenticatable
 *
 * @property-read Collection<int, TUser> $members
 * @property-read Collection<int, MembershipApplication> $applications
 * @property-read Collection<int, MembershipInvitation> $invitations
 *
 * Deleting a subject cancels all pending applications and revokes all pending
 * invitations, including records from other owner scopes, in the same
 * transaction as the delete. The trait wraps a plain delete() so a vetoing
 * deleting listener or a failed child update rolls the whole unit back;
 * callers already inside a transaction keep that transaction as the unit.
 * The subject row is locked first so concurrent apply/invite traffic uses the
 * same lock order. Terminal application and invitation history is preserved.
 * Member pivot rows, member user records, and authorization roles are
 * intentionally not changed by this generic trait; host models own that
 * cleanup when their domain requires it. The trait does not refuse deletion
 * because members exist, although host model policies and observers may still
 * veto the delete.
 */
trait HasMembers
{
    public function delete(): ?bool
    {
        try {
            return $this->getConnection()->transaction(function (): bool {
                $deleted = parent::delete();

                if ($deleted !== true) {
                    throw new MembershipSubjectDeletionVetoed('Subject deletion was vetoed by a model listener.');
                }

                return true;
            });
        } catch (MembershipSubjectDeletionVetoed) {
            return false;
        }
    }

    public static function bootHasMembers(): void
    {
        static::deleting(function (self $subject): void {
            if ($subject->getConnection()->transactionLevel() === 0) {
                throw new LogicException('Deleting a HasMembers subject requires an active transaction; call the model delete() method so the trait can provide one.');
            }

            app(CancelPendingMembershipRequestsAction::class)->handle($subject);
        });
    }

    public function members(): BelongsToMany
    {
        $userModel = MembershipUserModel::resolve();

        return $this->belongsToMany(
            $userModel,
            $this->membersTable(),
        )->withPivot(['role', 'joined_at'])->withTimestamps();
    }

    public function membersTable(): string
    {
        return Str::snake(class_basename($this)) . (string) config('membership.pivot.table_suffix', '_members');
    }

    public function applications(): MorphMany
    {
        return $this->morphMany(MembershipApplication::class, 'subject');
    }

    /** @return MorphMany<MembershipInvitation, $this> */
    public function invitations(): MorphMany
    {
        return $this->morphMany(MembershipInvitation::class, 'subject');
    }
}
