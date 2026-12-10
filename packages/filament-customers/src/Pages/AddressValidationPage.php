<?php

declare(strict_types=1);

namespace AIArmada\FilamentCustomers\Pages;

use AIArmada\Addressing\Contracts\AddressValidator;
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressAdminApi;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Customers\Models\Customer;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class AddressValidationPage extends Page
{
    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedMapPin;

    protected string $view = 'filament-customers::pages.address-validation';

    protected static ?string $slug = 'address-validation';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-customers.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-customers.pages.navigation_sort.address_validation');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function getNavigationLabel(): string
    {
        return 'Address Validation';
    }

    public function getTitle(): string
    {
        return 'Address Validation';
    }

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user !== null && Gate::forUser($user)->allows('viewAny', self::addressModelClass());
    }

    /**
     * @return array<int, array{id: string, customer_name: string, full_address: string, country: string|null, violations: array<string, string>}>
     */
    public function getInvalidAddresses(): array
    {
        $user = Filament::auth()->user();
        abort_unless($user !== null, 403);
        Gate::forUser($user)->authorize('viewAny', self::addressModelClass());

        $validator = app(AddressValidator::class);

        return $this->customerAddressesQuery()
            ->limit(100)
            ->get()
            ->map(function (Model $address) use ($validator): ?array {
                $violations = $validator->validate(AddressData::from($address->attributesToArray()));

                if ($violations === []) {
                    return null;
                }

                return [
                    'id' => (string) $address->getKey(),
                    'customer_name' => $this->resolveCustomerName($address),
                    'full_address' => $address->getAttribute('formatted_address')
                        ?? implode(', ', array_filter([
                            $address->getAttribute('line1'),
                            $address->getAttribute('city'),
                            $address->getAttribute('postcode'),
                        ])),
                    'country' => $address->getAttribute('country') ?? $address->getAttribute('country_code'),
                    'violations' => $violations,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function resolveCustomerName(Model $address): string
    {
        $links = $address->getRelationValue('addressableLinks');

        if (! is_iterable($links)) {
            return 'Unknown';
        }

        foreach ($links as $link) {
            if (! $link instanceof Model) {
                continue;
            }

            $addressable = $link->getRelationValue('addressable');

            if ($addressable instanceof Customer) {
                return $addressable->full_name;
            }
        }

        return 'Unknown';
    }

    /**
     * @return Builder<Model>
     */
    private function customerAddressesQuery(): Builder
    {
        $query = self::addressModelClass()::query()
            ->with(['addressableLinks.addressable'])
            ->whereHas('addressableLinks', function (Builder $query): void {
                $query->where('addressable_type', (new Customer)->getMorphClass());
            })
            ->orderByDesc('updated_at');

        return OwnerUiScope::apply($query, includeGlobal: false);
    }

    /**
     * @return class-string<Model>
     */
    private static function addressModelClass(): string
    {
        return ModelClassGuard::assertModelClass(app(AddressAdminApi::class)->addressModelClass());
    }
}
