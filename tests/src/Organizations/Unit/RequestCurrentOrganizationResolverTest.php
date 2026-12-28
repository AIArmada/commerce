<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Organizations\OrganizationsTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Organizations\OrganizationsServiceProvider;
use AIArmada\Organizations\Resolvers\CurrentOrganizationResolver;
use AIArmada\Organizations\Resolvers\RequestCurrentOrganizationResolver;
use Illuminate\Http\Request;

uses(OrganizationsTestCase::class);

test('request current organization resolver resolves membership-verified organization from header and query', function (): void {
    $creator = User::factory()->create();
    $member = User::factory()->create();
    $outsider = User::factory()->create();

    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Request Org']);
    AddMemberAction::make()->handle($organization, $member, MemberRole::Viewer);

    config(['organizations.resolver' => RequestCurrentOrganizationResolver::class]);
    app()->forgetInstance(CurrentOrganizationResolver::class);

    $resolver = app(CurrentOrganizationResolver::class);
    expect($resolver)->toBeInstanceOf(RequestCurrentOrganizationResolver::class);

    $request = Request::create('/org', 'GET');
    $request->headers->set('X-Organization-Id', (string) $organization->getKey());
    app()->instance('request', $request);

    $this->actingAs($member);
    expect($resolver->resolve()?->getKey())->toBe($organization->getKey());

    $this->actingAs($outsider);
    expect($resolver->resolve())->toBeNull();

    $queryRequest = Request::create('/org?organization_id=' . $organization->getKey(), 'GET');
    app()->instance('request', $queryRequest);
    $this->actingAs($creator);
    expect($resolver->resolve()?->getKey())->toBe($organization->getKey());
});

test('organization boot preserves both host resolver bindings', function (): void {
    $current = new RequestCurrentOrganizationResolver;
    $owner = new class implements OwnerResolverInterface
    {
        public function resolve(): ?RecordReference
        {
            return null;
        }
    };
    app()->instance(CurrentOrganizationResolver::class, $current);
    app()->instance(OwnerResolverInterface::class, $owner);
    $provider = new OrganizationsServiceProvider(app());
    $provider->registeringPackage();
    $provider->packageBooted();

    expect(app(OwnerResolverInterface::class))->toBe($owner)
        ->and(app(CurrentOrganizationResolver::class))->toBe($current);
});

test('ignores malformed organization keys without a database cast failure', function (): void {
    $creator = User::factory()->create();
    $organization = CreateOrganizationAction::make()->handle($creator, ['name' => 'Guarded Request Org']);

    config(['organizations.resolver' => RequestCurrentOrganizationResolver::class]);
    app()->forgetInstance(CurrentOrganizationResolver::class);

    $resolver = app(CurrentOrganizationResolver::class);
    $this->actingAs($creator);

    $headerRequest = Request::create('/org', 'GET');
    $headerRequest->headers->set('X-Organization-Id', 'not-a-uuid');
    app()->instance('request', $headerRequest);
    expect($resolver->resolve())->toBeNull();

    $queryRequest = Request::create('/org?organization_id=not-a-uuid', 'GET');
    app()->instance('request', $queryRequest);
    expect($resolver->resolve())->toBeNull();

    $arrayRequest = Request::create('/org?organization_id[]=' . $organization->getKey(), 'GET');
    app()->instance('request', $arrayRequest);
    expect($resolver->resolve())->toBeNull();

    $spacedRequest = Request::create('/org', 'GET');
    $spacedRequest->headers->set('X-Organization-Id', '  ' . $organization->getKey() . '  ');
    app()->instance('request', $spacedRequest);
    expect($resolver->resolve()?->getKey())->toBe($organization->getKey());
});
