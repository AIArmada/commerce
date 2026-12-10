<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Queries;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\LikeSearch;
use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use AIArmada\Ticketing\Features\Passes\Models\PassTransfer;
use AIArmada\Ticketing\Features\Passes\Persistence\PassDetacher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentPassesApi implements PassesApi
{
    public function __construct(private PassDetacher $detacher) {}

    /** @return class-string<Model> */
    public function passModelClass(): string
    {
        return Pass::class;
    }

    /** @return class-string<Model> */
    public function passHolderModelClass(): string
    {
        return PassHolder::class;
    }

    /** @return class-string<Model> */
    public function passTransferModelClass(): string
    {
        return PassTransfer::class;
    }

    public function checkInPassIds(string $registrationType, string $registrationClass, string $search = ''): array
    {
        $query = Pass::query()
            ->where('registration_type', $registrationType)
            ->whereHasMorph(
                'registration',
                [$registrationClass],
                fn (Builder $registrationQuery): Builder => $registrationQuery
                    ->whereHas('event', fn (Builder $eventQuery): Builder => OwnerUiScope::apply($eventQuery, includeGlobal: false)),
            );

        if ($search !== '') {
            $pattern = LikeSearch::contains($search);

            $query->where(function (Builder $q) use ($pattern, $registrationClass): void {
                LikeSearch::whereLike($q, 'pass_no', $pattern);
                $q->orWhereHasMorph(
                    'registration',
                    [$registrationClass],
                    fn (Builder $r) => LikeSearch::whereLike($r, 'registration_no', $pattern),
                );
            });
        }

        $ids = [];

        foreach ($query->latest()->get() as $pass) {
            $ids[] = (string) $pass->getKey();
        }

        return $ids;
    }

    public function detachPassesFromTicketType(string $ticketTypeId, ?string $ownerType, string | int | null $ownerId): void
    {
        $this->detacher->detachFromTicketType($ticketTypeId, $ownerType, $ownerId);
    }
}
