<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Events\MembershipApplicationCancelled;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Support\MembershipApplicationModel;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use AIArmada\Membership\Support\MembershipUserModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class CancelMembershipApplicationAction
{
    use AsAction;

    public function __construct(
        private MembershipSubjectGuard $guard,
    ) {}

    public function handle(MembershipApplication $application, ?Model $actor = null): void
    {
        if ($actor !== null) {
            MembershipUserModel::assertPersisted($actor);
        }

        $cancelledApplication = MembershipApplicationModel::make()->getConnection()->transaction(function () use ($actor, $application): MembershipApplication {
            $lockedApplication = $this->guard->findApplicationOrFail((string) $application->getKey(), lockForUpdate: true);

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

            if (! $lockedApplication->forceFill($attributes)->save()) {
                throw new RuntimeException('Membership application cancellation was cancelled.');
            }

            return $lockedApplication;
        });

        $cancelledApplication->getConnection()->afterCommit(static function () use ($cancelledApplication): void {
            MembershipApplicationCancelled::dispatch($cancelledApplication);
        });
    }
}
