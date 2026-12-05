<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Inventory\Fixtures\InventoryItem;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Persistence\LocationTreeService;
use Illuminate\Database\Eloquent\Collection;

describe('HasLocationHierarchy', function (): void {
    it('resolves relationships, ancestry, roots, leaves and breadcrumbs', function (): void {
        $root = InventoryLocation::factory()->create(['name' => 'Root']);
        $child = InventoryLocation::factory()->create(['name' => 'Child', 'parent_id' => $root->id]);
        $grandchild = InventoryLocation::factory()->create(['name' => 'Grandchild', 'parent_id' => $child->id]);

        expect($child->parent?->id)->toBe($root->id);
        expect($root->descendants->modelKeys())->toEqualCanonicalizing([$child->id, $grandchild->id]);
        expect($grandchild->ancestors->modelKeys())->toBe([$root->id, $child->id]);
        expect($root->ancestors)->toBeInstanceOf(Collection::class)->toBeEmpty();
        expect($root->getRoot()->id)->toBe($root->id);
        expect($grandchild->getRoot()->id)->toBe($root->id);
        expect($root->isRoot())->toBeTrue();
        expect($child->isRoot())->toBeFalse();
        expect($grandchild->isLeaf())->toBeTrue();
        expect($root->isLeaf())->toBeFalse();
        expect($root->isAncestorOf($grandchild))->toBeTrue();
        expect($child->isAncestorOf($grandchild))->toBeTrue();
        expect($child->isAncestorOf($root))->toBeFalse();
        expect($child->isDescendantOf($root))->toBeTrue();
        expect($root->isDescendantOf($child))->toBeFalse();
        expect($grandchild->getBreadcrumbs()->modelKeys())->toBe([$root->id, $child->id, $grandchild->id]);
    });

    it('handles a missing hierarchy path', function (): void {
        $location = new InventoryLocation(['name' => 'No Path']);
        $location->path = null;
        $other = InventoryLocation::factory()->create(['name' => 'Other']);

        expect($location->descendants)->toBeInstanceOf(Collection::class)->toBeEmpty();
        expect($location->ancestors)->toBeInstanceOf(Collection::class)->toBeEmpty();
        expect($location->isAncestorOf($other))->toBeFalse();

        $location->parent_id = 'some-id';
        expect($location->getRoot())->toBeNull();
    });

    describe('getSiblings', function (): void {
        it('keeps root siblings within the exact owner even when global locations are visible', function (): void {
            config([
                'inventory.owner.enabled' => true,
                'inventory.owner.include_global' => true,
                'inventory.owner.auto_assign_on_create' => true,
            ]);

            $owner = InventoryItem::create(['name' => 'Hierarchy owner']);
            $global = OwnerContext::withOwner(null, fn (): InventoryLocation => InventoryLocation::factory()->create());

            OwnerContext::withOwner($owner, function () use ($global): void {
                $first = InventoryLocation::factory()->create();
                $second = InventoryLocation::factory()->create();

                expect($first->isSiblingOf($second))->toBeTrue()
                    ->and($first->isSiblingOf($global))->toBeFalse()
                    ->and($global->isSiblingOf($first))->toBeFalse()
                    ->and($first->getSiblings()->modelKeys())->toBe([$second->id])
                    ->and($global->getSiblings()->modelKeys())->not->toContain($first->id, $second->id);
            });
        });

        it('identifies sibling relationships and exact sibling records', function (): void {
            $root = InventoryLocation::factory()->create(['name' => 'Root']);
            $child1 = InventoryLocation::factory()->create(['name' => 'Child 1', 'parent_id' => $root->id]);
            $child2 = InventoryLocation::factory()->create(['name' => 'Child 2', 'parent_id' => $root->id]);
            $child3 = InventoryLocation::factory()->create(['name' => 'Child 3', 'parent_id' => $root->id]);

            $siblings = $child1->getSiblings();

            expect($siblings)->toHaveCount(2);
            expect($siblings->modelKeys())->toEqualCanonicalizing([$child2->id, $child3->id]);
            expect($child1->isSiblingOf($child2))->toBeTrue();
            expect($root->isSiblingOf($child1))->toBeFalse();
            expect($child1->isSiblingOf($child1))->toBeFalse();
        });
    });

    describe('scopes', function (): void {
        beforeEach(function (): void {
            $this->root = InventoryLocation::factory()->create(['name' => 'Root']);
            $this->child = InventoryLocation::factory()->create(['name' => 'Child', 'parent_id' => $this->root->id]);
            $this->grandchild = InventoryLocation::factory()->create(['name' => 'Grandchild', 'parent_id' => $this->child->id]);
        });

        it('filters roots, leaves, depths and subtrees by exact identity', function (): void {
            $roots = InventoryLocation::roots()->get();

            expect($roots)->toHaveCount(1);
            expect($roots->first()->id)->toBe($this->root->id);
            expect(InventoryLocation::leaves()->get()->modelKeys())->toBe([$this->grandchild->id]);
            expect(InventoryLocation::atDepth(0)->get()->modelKeys())->toBe([$this->root->id]);
            expect(InventoryLocation::atDepth(1)->get()->modelKeys())->toBe([$this->child->id]);
            expect(InventoryLocation::atDepth(2)->get()->modelKeys())->toBe([$this->grandchild->id]);
            expect(InventoryLocation::withinSubtree($this->child)->get()->modelKeys())->toEqualCanonicalizing([$this->child->id, $this->grandchild->id]);
        });
    });

    describe('getAncestors', function (): void {
        it('returns empty collection when no path', function (): void {
            $location = InventoryLocation::factory()->create([
                'name' => 'Root Location',
                'path' => null,
                'depth' => 0,
            ]);

            $ancestors = $location->ancestors;

            expect($ancestors)->toBeEmpty();
        });

        it('returns ancestors when path exists', function (): void {
            $service = app(LocationTreeService::class);

            $parent = $service->createLocation('Parent', 'P-001');
            $child = $service->createLocation('Child', 'C-001', $parent);
            $grandchild = $service->createLocation('Grandchild', 'GC-001', $child);

            expect($grandchild->path)->toContain($parent->id);
            expect($grandchild->path)->toContain($child->id);

            $ancestors = $grandchild->ancestors;

            expect($ancestors)->toHaveCount(2);
            expect($ancestors->pluck('id')->toArray())->toBe([$parent->id, $child->id]);
        });
    });

    describe('path and depth updates', function (): void {
        it('sets path and depth on create', function (): void {
            $root = InventoryLocation::factory()->create(['name' => 'Root']);
            $child = InventoryLocation::factory()->create(['name' => 'Child', 'parent_id' => $root->id]);

            expect($root->depth)->toBe(0);
            expect($child->depth)->toBe(1);
            expect($child->path)->toContain($root->id);
        });

        it('updates depth on parent change', function (): void {
            $root1 = InventoryLocation::factory()->create(['name' => 'Root 1']);
            $root2 = InventoryLocation::factory()->create(['name' => 'Root 2']);
            $child = InventoryLocation::factory()->create(['name' => 'Child', 'parent_id' => $root1->id]);

            $originalDepth = $child->depth;

            $child->parent_id = $root2->id;
            $child->save();

            expect($child->fresh()->depth)->toBe($originalDepth);
            expect($child->fresh()->parent_id)->toBe($root2->id);
        });

        it('cascades children to parent on delete', function (): void {
            $root = InventoryLocation::factory()->create(['name' => 'Root']);
            $middle = InventoryLocation::factory()->create(['name' => 'Middle', 'parent_id' => $root->id]);
            $child = InventoryLocation::factory()->create(['name' => 'Child', 'parent_id' => $middle->id]);

            $middle->delete();

            expect($child->fresh()->parent_id)->toBe($root->id);
        });
    });
});
