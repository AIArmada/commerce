<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Events\MembershipApplicationCancelled;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use AIArmada\Membership\Support\MembershipUserModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class CancelMembershipApplicationAction
{
    use AsAction;

    public function __construct(
        private readonly MembershipSubjectGuard $guard,
    ) {}

    public function handle(MembershipApplication $application, ?Model $actor = null): void
    {
        if ($actor !== null) {
            MembershipUserModel::assertPersisted($actor);
        }

        $cancelledApplication = DB::transaction(function () use ($actor, $application): MembershipApplication {
            $guardedApplication = $this->guard->findApplicationOrFail((string) $application->getKey());

            $lockedApplication = MembershipApplication::query()
                ->lockForUpdate()
                ->whereKey($guardedApplication->getKey())
                ->firstOrFail();

            if ($lockedApplication->status !== ApplicationStatus::Pending) {
                throw new RuntimeException('Only pending membership applications can be cancelled.');
            }

            $attributes = [
                'status' => ApplicationStatus::Cancelled,
                'cancelled_at' => CarbonImmutable::now(),
            ];

            if ($actor instanceof Model) {
                $attributes['cancelled_by'] = $actor->getKey();
            }

            $lockedApplication->forceFill($attributes)->save();

            return $lockedApplication;
        });

        DB::afterCommit(static function () use ($cancelledApplication): void {
            MembershipApplicationCancelled::dispatch($cancelledApplication);
        });
    }
}
