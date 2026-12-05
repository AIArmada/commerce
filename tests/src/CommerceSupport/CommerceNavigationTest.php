<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\Filament\CommerceNavigation;
use AIArmada\CommerceSupport\Support\Filament\CommerceNavigationPlugin;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Illuminate\Http\Request;

beforeEach(function (): void {
    config()->set('commerce-support.filament.navigation', [
        'enabled' => true,
        'groups' => [],
        'packages' => [],
        'items' => [],
    ]);
});

it('applies class navigation visibility group parent and sort overrides', function (): void {
    config()->set('commerce-support.filament.navigation.items', [
        CommerceNavigationFixtureResource::class => [
            'visible' => false,
            'group' => 'Operations',
            'parent_item' => 'Catalog',
            'sort' => 25,
        ],
    ]);

    $item = NavigationItem::make('Products')
        ->group('Catalog')
        ->sort(10)
        ->url('/products');

    $configured = CommerceNavigation::configureNavigationItem($item, CommerceNavigationFixtureResource::class);

    expect($configured->isVisible())->toBeFalse()
        ->and($configured->getGroup())->toBe('Operations')
        ->and($configured->getParentItem())->toBe('Catalog')
        ->and($configured->getSort())->toBe(25);
});

it('applies package navigation overrides without making inaccessible items visible', function (): void {
    config()->set('commerce-support.filament.navigation.packages', [
        'filament-products' => [
            'group' => 'Catalog',
            'items' => [
                'products' => [
                    'visible' => true,
                    'sort' => 5,
                ],
                'categories' => [
                    'hidden' => true,
                ],
            ],
        ],
    ]);

    expect(CommerceNavigation::group(CommerceNavigationFixtureResource::class, 'Default', 'filament-products', 'products'))->toBe('Catalog')
        ->and(CommerceNavigation::sort(CommerceNavigationFixtureResource::class, 10, 'filament-products', 'products'))->toBe(5)
        ->and(CommerceNavigation::visible(CommerceNavigationFixtureResource::class, false, 'filament-products', 'products'))->toBeFalse()
        ->and(CommerceNavigation::visible(CommerceNavigationFixtureResource::class, true, 'filament-products', 'categories'))->toBeFalse();
});

it('resolves package defaults then item overrides then class overrides without losing unrelated fields', function (): void {
    $component = 'AIArmada\\FilamentProducts\\Resources\\ProductResource';
    config()->set('commerce-support.filament.navigation.packages', [
        'filament-products' => [
            'group' => 'Package',
            'sort' => 20,
            'label' => 'Package label',
            'items' => [
                'products' => [
                    'group' => 'Item',
                    'sort' => 30,
                    'parent_item' => 'Parent',
                ],
            ],
        ],
    ]);
    config()->set('commerce-support.filament.navigation.items', [
        $component => ['group' => 'Class', 'sort' => 40],
    ]);

    $item = NavigationItem::make('Default label')
        ->group('Default')
        ->sort(10)
        ->url('/products');

    $configured = CommerceNavigation::configureNavigationItem($item, $component);

    expect($configured->getGroup())->toBe('Class')
        ->and($configured->getSort())->toBe(40)
        ->and($configured->getLabel())->toBe('Package label')
        ->and($configured->getParentItem())->toBe('Parent');

    config()->set('commerce-support.filament.navigation.items', []);
    expect(CommerceNavigation::group($component, 'Default'))->toBe('Item')
        ->and(CommerceNavigation::sort($component, 10))->toBe(30);

    config()->set('commerce-support.filament.navigation.packages', []);
    expect(CommerceNavigation::group($component, 'Default'))->toBe('Default')
        ->and(CommerceNavigation::sort($component, 10))->toBe(10);
});

it('preserves defaults for unsupported override values and disables overrides when configured off', function (): void {
    $component = CommerceNavigationFixtureResource::class;
    config()->set('commerce-support.filament.navigation.items', [
        $component => [
            'group' => [],
            'label' => '',
            'parent_item' => 123,
            'sort' => 'invalid',
        ],
    ]);

    $defaultItem = static fn (): NavigationItem => NavigationItem::make('Default label')
        ->group('Default')
        ->parentItem('Parent')
        ->sort(10)
        ->url('/products');

    $configured = CommerceNavigation::configureNavigationItem($defaultItem(), $component);

    expect($configured->getGroup())->toBe('Default')
        ->and($configured->getLabel())->toBe('Default label')
        ->and($configured->getParentItem())->toBe('Parent')
        ->and($configured->getSort())->toBe(10);

    config()->set('commerce-support.filament.navigation.items', [
        $component => ['group' => 'Override', 'sort' => 30, 'hidden' => true],
    ]);
    config()->set('commerce-support.filament.navigation.enabled', false);

    $configured = CommerceNavigation::configureNavigationItem($defaultItem(), $component);

    expect($configured->getGroup())->toBe('Default')
        ->and($configured->getSort())->toBe(10)
        ->and($configured->isVisible())->toBeTrue();
});

it('hides an item moved into a hidden group and never grants visibility to an inaccessible item', function (): void {
    $component = CommerceNavigationFixtureResource::class;
    config()->set('commerce-support.filament.navigation.groups', [
        'Hidden' => ['hidden' => true],
    ]);
    config()->set('commerce-support.filament.navigation.items', [
        $component => ['group' => 'Hidden', 'visible' => true],
    ]);

    $item = NavigationItem::make('Visible by default')->group('Default')->url('/products');
    expect(CommerceNavigation::configureNavigationItem($item, $component)->isVisible())->toBeFalse();

    config()->set('commerce-support.filament.navigation.items', [
        $component => ['group' => 'Default', 'visible' => true],
    ]);

    $inaccessible = NavigationItem::make('Inaccessible')->visible(false)->url('/products');
    expect(CommerceNavigation::configureNavigationItem($inaccessible, $component)->isVisible())->toBeFalse();
});

it('builds configured navigation groups in configured order', function (): void {
    config()->set('commerce-support.filament.navigation.groups', [
        'Catalog' => [
            'label' => 'Catalog',
            'sort' => 20,
        ],
        'Operations' => [
            'label' => 'Operations',
            'sort' => 10,
            'collapsed' => true,
        ],
    ]);

    $groups = array_values(CommerceNavigation::groups());
    $groupLabels = array_map(
        static fn ($group): ?string => $group->getLabel(),
        $groups,
    );

    expect($groupLabels)->toContain('Operations', 'Catalog');

    $opsIndex = array_search('Operations', $groupLabels, true);
    expect($opsIndex)->not->toBeFalse();
    $catIndex = array_search('Catalog', $groupLabels, true);
    expect($catIndex)->not->toBeFalse();
    expect($opsIndex)->toBeLessThan($catIndex);

    $operationGroup = $groups[$opsIndex];
    expect($operationGroup->isCollapsed())->toBeTrue();
});

it('configures panels with commerce navigation groups and builder', function (): void {
    config()->set('commerce-support.filament.navigation.groups', [
        'Catalog' => [
            'label' => 'Catalog',
        ],
    ]);

    $panel = new CommerceNavigationPanelFixture;

    CommerceNavigation::configurePanel($panel);

    expect($panel->builder)->toBeInstanceOf(Closure::class);
});

it('configures each panel instance exactly once', function (): void {
    $panelA = new CommerceNavigationPanelFixture;
    $panelB = new CommerceNavigationPanelFixture;

    CommerceNavigation::configurePanel($panelA);
    CommerceNavigation::configurePanel($panelA);
    CommerceNavigation::configurePanel($panelB);

    expect($panelA->builder)->toBeInstanceOf(Closure::class)
        ->and($panelA->navigationCalls)->toBe(1)
        ->and($panelB->builder)->toBeInstanceOf(Closure::class)
        ->and($panelB->navigationCalls)->toBe(1);
});

it('registers the canonical navigation builder through its plugin', function (): void {
    $panel = Mockery::mock(Panel::class);
    $panel->shouldReceive('navigation')
        ->once()
        ->with(Mockery::type(Closure::class))
        ->andReturnSelf();

    CommerceNavigationPlugin::make()->register($panel);

    expect($panel)->toBeInstanceOf(Panel::class);
});

it('memoizes the navigation builder only for the current request', function (): void {
    filament()->setCurrentPanel('admin');

    $firstBuilder = CommerceNavigation::builder();
    $secondBuilder = CommerceNavigation::builder();

    expect($secondBuilder)->toBe($firstBuilder);

    $originalRequest = app('request');
    $newRequest = Request::create('/different-request');
    app()->instance('request', $newRequest);

    try {
        expect(CommerceNavigation::builder())->not->toBe($firstBuilder);
    } finally {
        app()->instance('request', $originalRequest);
    }
});

final class CommerceNavigationFixtureResource {}

final class CommerceNavigationPanelFixture
{
    /**
     * @var array<int, mixed>
     */
    public array $groups = [];

    public ?Closure $builder = null;

    public int $navigationCalls = 0;

    /**
     * @param  array<int, mixed>  $groups
     */
    public function navigationGroups(array $groups): static
    {
        $this->groups = $groups;

        return $this;
    }

    public function navigation(Closure $builder): static
    {
        $this->builder = $builder;
        $this->navigationCalls++;

        return $this;
    }
}
