<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Contacting\Data\SocialProfileData;
use AIArmada\Contacting\Features\ContactMethods\Actions\DeleteContactMethodsForEntityAction;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Contacting\Features\Snapshots\Actions\CreateContactSnapshotAction;
use AIArmada\Contacting\Features\Snapshots\Models\ContactSnapshot;
use AIArmada\Contacting\Features\SocialProfiles\Actions\DeleteSocialProfilesForEntityAction;
use AIArmada\Contacting\Features\SocialProfiles\Models\SocialProfile;
use AIArmada\Customers\Models\Customer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class ContactingTestOwner extends Model
{
    use HasUuids;

    protected $table = 'contacting_test_owners';

    protected $fillable = [
        'name',
    ];
}

beforeEach(function (): void {
    Schema::dropIfExists('contacting_test_owners');

    Schema::create('contacting_test_owners', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->timestamps();
    });
});

it('isolates contact methods and social profiles across owners', function (): void {
    $ownerA = ContactingTestOwner::query()->create(['name' => 'Owner A']);
    $ownerB = ContactingTestOwner::query()->create(['name' => 'Owner B']);

    $customerA = OwnerContext::withOwner($ownerA, function (): Customer {
        return Customer::query()->create([
            'first_name' => 'Owner',
            'last_name' => 'A',
            'email' => 'contacting-owner-a-' . uniqid() . '@example.com',
            'status' => 'active',
        ]);
    });

    $customerB = OwnerContext::withOwner($ownerB, function (): Customer {
        return Customer::query()->create([
            'first_name' => 'Owner',
            'last_name' => 'B',
            'email' => 'contacting-owner-b-' . uniqid() . '@example.com',
            'status' => 'active',
        ]);
    });

    $contactMethodA = OwnerContext::withOwner($ownerA, function () use ($customerA): ContactMethod {
        return $customerA->addContactMethod(ContactMethodData::email('owner-a-' . uniqid() . '@example.com'));
    });

    $contactMethodB = OwnerContext::withOwner($ownerB, function () use ($customerB): ContactMethod {
        return $customerB->addContactMethod(ContactMethodData::email('owner-b-' . uniqid() . '@example.com'));
    });

    $socialProfileA = OwnerContext::withOwner($ownerA, function () use ($customerA): SocialProfile {
        return $customerA->addSocialProfile(new SocialProfileData(
            platform: 'facebook',
            handle: 'owner-a-' . uniqid(),
        ));
    });

    $socialProfileB = OwnerContext::withOwner($ownerB, function () use ($customerB): SocialProfile {
        return $customerB->addSocialProfile(new SocialProfileData(
            platform: 'facebook',
            handle: 'owner-b-' . uniqid(),
        ));
    });

    expect(OwnerContext::withOwner($ownerA, function (): array {
        return ContactMethod::query()->pluck('id')->all();
    }))->toEqual([$contactMethodA->id]);

    expect(OwnerContext::withOwner($ownerA, function (): array {
        return SocialProfile::query()->pluck('id')->all();
    }))->toEqual([$socialProfileA->id]);

    expect(OwnerContext::withOwner($ownerB, function (): array {
        return ContactMethod::query()->pluck('id')->all();
    }))->toEqual([$contactMethodB->id]);

    expect(OwnerContext::withOwner($ownerB, function (): array {
        return SocialProfile::query()->pluck('id')->all();
    }))->toEqual([$socialProfileB->id]);
});

it('blocks cross-owner contacting writes', function (): void {
    $ownerA = ContactingTestOwner::query()->create(['name' => 'Owner A']);
    $ownerB = ContactingTestOwner::query()->create(['name' => 'Owner B']);

    $customerA = OwnerContext::withOwner($ownerA, function (): Customer {
        return Customer::query()->create([
            'first_name' => 'Owner',
            'last_name' => 'A',
            'email' => 'contacting-owner-a-write-' . uniqid() . '@example.com',
            'status' => 'active',
        ]);
    });

    $customerB = OwnerContext::withOwner($ownerB, function (): Customer {
        return Customer::query()->create([
            'first_name' => 'Owner',
            'last_name' => 'B',
            'email' => 'contacting-owner-b-write-' . uniqid() . '@example.com',
            'status' => 'active',
        ]);
    });

    expect(fn (): ContactMethod => OwnerContext::withOwner($ownerA, function () use ($customerB): ContactMethod {
        return $customerB->addContactMethod(ContactMethodData::email('cross-owner-' . uniqid() . '@example.com'));
    }))->toThrow(AuthorizationException::class);

    expect(fn (): SocialProfile => OwnerContext::withOwner($ownerA, function () use ($customerB): SocialProfile {
        return $customerB->addSocialProfile(new SocialProfileData(
            platform: 'facebook',
            handle: 'cross-owner-' . uniqid(),
        ));
    }))->toThrow(AuthorizationException::class);

    expect(fn (): ContactMethod => OwnerContext::withOwner($ownerA, function () use ($customerB): ContactMethod {
        return ContactMethod::query()->create([
            'contactable_type' => $customerB->getMorphClass(),
            'contactable_id' => $customerB->getKey(),
            'type' => 'email',
            'purpose' => 'general',
            'value' => 'raw-cross-owner-' . uniqid() . '@example.com',
        ]);
    }))->toThrow(AuthorizationException::class);

    $contactMethodB = OwnerContext::withOwner($ownerB, function () use ($customerB): ContactMethod {
        return $customerB->addContactMethod(ContactMethodData::email('snapshot-source-' . uniqid() . '@example.com'));
    });

    expect(fn (): ContactSnapshot => app(CreateContactSnapshotAction::class)->fromContactMethod(
        $customerA,
        $contactMethodB->id,
        'cross-owner',
    ))->toThrow(AuthorizationException::class);
});

it('requires ownership of every parent before cascading contact deletion', function (): void {
    $ownerA = ContactingTestOwner::query()->create(['name' => 'Owner A']);
    $ownerB = ContactingTestOwner::query()->create(['name' => 'Owner B']);

    $customerA = OwnerContext::withOwner($ownerA, fn (): Customer => Customer::query()->create(['first_name' => 'Owner', 'last_name' => 'A', 'status' => 'active']));
    $customerB = OwnerContext::withOwner($ownerB, fn (): Customer => Customer::query()->create(['first_name' => 'Owner', 'last_name' => 'B', 'status' => 'active']));

    foreach ([[$ownerA, $customerA], [$ownerB, $customerB]] as [$owner, $customer]) {
        OwnerContext::withOwner($owner, function () use ($customer): void {
            $customer->addContactMethod(ContactMethodData::email('cascade-' . uniqid() . '@example.com'));
            $customer->addSocialProfile(new SocialProfileData(platform: 'facebook', handle: 'cascade-' . uniqid()));
        });
    }

    OwnerContext::withOwner($ownerA, function () use ($customerA, $customerB): void {
        $contacts = app(DeleteContactMethodsForEntityAction::class);
        $profiles = app(DeleteSocialProfilesForEntityAction::class);
        $ids = [(string) $customerA->getKey(), (string) $customerB->getKey()];

        expect(fn () => $contacts->execute($customerB))->toThrow(AuthorizationException::class)
            ->and(fn () => $profiles->execute($customerB))->toThrow(AuthorizationException::class)
            ->and(fn () => $contacts->executeForEntities($customerA->getMorphClass(), $ids))->toThrow(AuthorizationException::class)
            ->and(fn () => $profiles->executeForEntities($customerA->getMorphClass(), $ids))->toThrow(AuthorizationException::class)
            ->and($customerA->contactMethods()->count())->toBe(1)
            ->and($customerA->socialProfiles()->count())->toBe(1);

        $contacts->executeForEntities($customerA->getMorphClass(), [(string) $customerA->getKey()]);
        $profiles->execute($customerA);

        expect($customerA->contactMethods()->count())->toBe(0)
            ->and($customerA->socialProfiles()->count())->toBe(0);
    });

    OwnerContext::withOwner($ownerB, function () use ($customerB): void {
        expect($customerB->contactMethods()->count())->toBe(1)
            ->and($customerB->socialProfiles()->count())->toBe(1);
    });
});
