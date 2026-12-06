<?php

declare(strict_types=1);

namespace AIArmada\Membership\Actions;

use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Support\MembershipApplicationModel;
use AIArmada\Membership\Support\MembershipSubjectGuard;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final class DiscardMembershipApplicationAction
{
    use AsAction;

    public function __construct(
        private readonly MembershipSubjectGuard $guard,
    ) {}

    /** @param Closure(MembershipApplication): void|null $beforeDelete */
    public function handle(string $applicationId, ?Closure $beforeDelete = null): void
    {
        if (! Str::isUuid($applicationId)) {
            throw ValidationException::withMessages(['application' => 'Invalid application identifier.']);
        }

        MembershipApplicationModel::make()->getConnection()->transaction(function () use ($applicationId, $beforeDelete): void {
            $application = $this->guard->findApplicationOrFail($applicationId, lockForUpdate: true);

            if ($application->status !== ApplicationStatus::Pending) {
                throw ValidationException::withMessages(['application' => 'Only pending applications can be discarded.']);
            }

            if ($beforeDelete !== null) {
                $beforeDelete($application);
            }

            if ($application->delete() !== true) {
                throw new RuntimeException('Membership application deletion failed.');
            }
        });
    }
}
