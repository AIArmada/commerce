<?php

declare(strict_types=1);

namespace AIArmada\Membership\Traits;

use AIArmada\Membership\Actions\CancelPendingMembershipRequestsAction;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Models\MembershipInvitation;
use AIArmada\Membership\Support\MembershipUserModel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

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
 * invitations, including records from other owner scopes. Those two lifecycle
 * updates run after the delete commits, in their own application-level
 * transaction: a vetoed or failed delete never strands cancelled requests,
 * and actions that resolve the subject under lock cannot create new pending
 * rows afterwards. Terminal application and invitation history is preserved.
 * Member pivot rows, member user records, and authorization roles are
 * intentionally not changed by this generic trait; host models own that
 * cleanup when their domain requires it. The trait does not refuse deletion
 * because members exist, although host model policies and observers may still
 * veto the delete.
 */
trait HasMembers
{
    public static function bootHasMembers(): void
    {
        static::deleted(function (self $subject): void {
            app(CancelPendingMembershipRequestsAction::class)->handleDeleted($subject);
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

    public function invitations(): MorphMany
    {
        return $this->morphMany(MembershipInvitation::class, 'subject');
    }
}
