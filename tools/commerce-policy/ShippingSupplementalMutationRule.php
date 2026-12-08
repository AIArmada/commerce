<?php

declare(strict_types=1);

namespace AIArmada\Commerce\StaticAnalysis;

use AIArmada\Jnt\Platform\FeatureCatalog as JntFeatureCatalog;
use AIArmada\Shipping\Platform\FeatureCatalog as ShippingFeatureCatalog;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/** @implements Rule<Node\Expr> */
final class ShippingSupplementalMutationRule implements Rule
{
    /** @var array<string, array{features: array<string, string>, owners: array<string, string>, writes: array<string, list<string>>, extensions: array<string, list<string>>}> */
    private array $catalogs = [];

    public function __construct(private readonly string $projectRoot) {}

    public function getNodeType(): string
    {
        return Node\Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node instanceof Node\Expr\MethodCall
            && ! $node instanceof Node\Expr\NullsafeMethodCall
            && ! $node instanceof Node\Expr\StaticCall) {
            return [];
        }

        $file = str_replace('\\', '/', $scope->getFile());
        $root = mb_rtrim(str_replace('\\', '/', $this->projectRoot), '/') . '/';

        if (! str_starts_with($file, $root)) {
            return [];
        }

        $relative = mb_substr($file, mb_strlen($root));

        if (preg_match('~^packages/(jnt|shipping)/src/(.+)$~', $relative, $matches) !== 1 || str_contains($relative, '/Database/Migrations/')) {
            return [];
        }

        if (! $node->name instanceof Node\Identifier) {
            return [];
        }

        $method = mb_strtolower($node->name->toString());
        $type = $node instanceof Node\Expr\StaticCall
            ? ($node->class instanceof Node\Name ? new ObjectType($scope->resolveName($node->class)) : $scope->getType($node->class))
            : $scope->getType($node->var);

        $dbMethods = [
            'save', 'savequietly', 'saveorfail', 'push', 'pushquietly',
            'create', 'createquietly', 'forcecreate', 'forcecreatequietly',
            'update', 'updatequietly', 'updateorcreate', 'firstorcreate', 'createorfirst',
            'delete', 'deletequietly', 'destroy', 'forcedestroy', 'forcedelete', 'restore',
            'increment', 'decrement', 'touch', 'insert', 'insertgetid', 'insertorignore', 'upsert', 'truncate',
            'attach', 'detach', 'sync', 'syncwithoutdetaching', 'toggle', 'statement', 'unprepared', 'affectingstatement',
            'transitionto',
        ];
        $storeMethods = [
            'put', 'putfile', 'putfileas', 'set', 'setex', 'setnx', 'mset', 'hset', 'hdel', 'del',
            'write', 'writestream', 'delete', 'deletedirectory', 'makedirectory',
            'copy', 'move', 'append', 'prepend', 'forget', 'flush', 'forever', 'remember', 'rememberforever', 'pull',
            'hit', 'clear', 'resetattempts', 'attempt',
        ];

        $isDatabase = $this->isA($type, ['Spatie\\ModelStates\\State']);
        $isStore = $this->isA($type, [
            'Illuminate\\Support\\Facades\\RateLimiter',
            'Illuminate\\Cache\\RateLimiter',
            'AIArmada\\CommerceSupport\\Persistence\\OwnerCache',
            'AIArmada\\CommerceSupport\\Persistence\\OwnerFilesystem',
            'AIArmada\\CommerceSupport\\Persistence\\VersionedCache',
        ]) || (in_array($method, ['hit', 'clear', 'resetattempts', 'attempt'], true) && $this->isA($type, [
            'Illuminate\\Contracts\\Cache\\Repository',
            'Illuminate\\Contracts\\Cache\\Store',
            'Illuminate\\Contracts\\Filesystem\\Filesystem',
            'Illuminate\\Redis\\Connections\\Connection',
            'Illuminate\\Support\\Facades\\Cache',
            'Illuminate\\Support\\Facades\\Storage',
            'Illuminate\\Support\\Facades\\Redis',
        ]));

        if (! ($isDatabase && in_array($method, $dbMethods, true)) && ! ($isStore && in_array($method, $storeMethods, true))) {
            return [];
        }

        $package = $matches[1];
        $sourceRelative = $matches[2];
        $packageNamespace = $package === 'jnt' ? 'AIArmada\\Jnt' : 'AIArmada\\Shipping';
        $packageRoot = $root . 'packages/' . $package;
        $catalog = $this->catalogs[$package] ??= $package === 'jnt'
            ? JntFeatureCatalog::scan($packageRoot, $packageNamespace)
            : ShippingFeatureCatalog::scan($packageRoot, $packageNamespace);

        $feature = preg_match('~^Features/([^/]+)/~', $sourceRelative, $m) ? $m[1] : null;
        $class = $scope->getClassReflection()?->getName();
        $declaredResources = $class === null ? [] : ($catalog['writes'][$class] ?? []);
        $resource = $isDatabase ? $this->tableResource($node) : $this->storeResource($node);
        $owner = $resource === null ? null : ($catalog['owners'][$resource] ?? null);

        if ($isDatabase) {
            foreach ($this->modelFeatures($type, $packageNamespace) as $modelFeature) {
                if ($modelFeature !== $feature) {
                    return [$this->error(
                        "Eloquent mutation in '{$relative}' targets package feature '{$modelFeature}'. Call {$packageNamespace}\\Features\\{$modelFeature}\\Api\\ instead.",
                        'commerce.shippingForeignWrite'
                    )];
                }
            }
        }

        if ($feature === null && $owner === null) {
            if (str_starts_with($sourceRelative, 'Drivers/') || str_starts_with($sourceRelative, 'Persistence/')) {
                return [];
            }

            return [$this->error(
                "Storage mutation in '{$relative}' belongs inside an owning Feature's Actions/Persistence class declared in feature.json.",
                'commerce.shippingWriteLocation'
            )];
        }

        if ($owner !== null && $owner !== $feature) {
            return [$this->error(
                "Durable resource '{$resource}' belongs to package feature '{$owner}'. Call {$packageNamespace}\\Features\\{$owner}\\Api\\ instead.",
                'commerce.shippingForeignWrite'
            )];
        }

        if ($resource !== null && ! in_array($resource, $declaredResources, true)) {
            return [$this->error(
                "Class '{$class}' is not listed as a writer for '{$resource}' in feature.json. Delegate to an owning Action or declare it.",
                'commerce.shippingWriteOwner'
            )];
        }

        if ($resource === null) {
            $prefix = $isDatabase ? 'table:' : 'store:';
            $allowed = array_filter($declaredResources, static fn (string $v): bool => str_starts_with($v, $prefix));
            if ($allowed === []) {
                return [$this->error(
                    "Unregistered storage write in '{$relative}'. Move mutations into a named Actions/ or Persistence/ class listed in feature.json.",
                    'commerce.shippingWriteOwner'
                )];
            }
        }

        return [];
    }

    /** @param list<string> $bases */
    private function isA(Type $type, array $bases): bool
    {
        foreach ($type->getObjectClassNames() as $class) {
            foreach ($bases as $base) {
                if ((new ObjectType($base))->isSuperTypeOf(new ObjectType($class))->yes()) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private function modelFeatures(Type $type, string $packageNamespace): array
    {
        $prefix = $packageNamespace . '\\Features\\';
        $classes = [
            ...$type->getObjectClassNames(),
            ...$type->getTemplateType('Illuminate\Database\Eloquent\Builder', 'TModel')->getObjectClassNames(),
            ...$type->getTemplateType('Illuminate\Database\Eloquent\Relations\Relation', 'TRelatedModel')->getObjectClassNames(),
        ];

        $features = [];
        foreach ($classes as $class) {
            if (! str_starts_with($class, $prefix)) {
                continue;
            }

            [$feature, $layer] = array_pad(explode('\\', mb_substr($class, mb_strlen($prefix)), 3), 2, '');

            if (in_array($layer, ['Models', 'States'], true)) {
                $features[$feature] = $feature;
            }
        }

        return array_values($features);
    }

    private function tableResource(Node\Expr $node): ?string
    {
        while ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall) {
            if ($node->name instanceof Node\Identifier
                && in_array(mb_strtolower($node->name->toString()), ['table', 'from'], true)
                && ($node->args[0] ?? null) instanceof Node\Arg
                && $node->args[0]->value instanceof Node\Scalar\String_) {
                return 'table:' . $node->args[0]->value->value;
            }
            if ($node instanceof Node\Expr\StaticCall) {
                break;
            }
            $node = $node->var;
        }

        return null;
    }

    private function storeResource(Node\Expr $node): ?string
    {
        while ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall) {
            if ($node->name instanceof Node\Identifier
                && in_array(mb_strtolower($node->name->toString()), ['disk', 'store', 'connection'], true)
                && ($node->args[0] ?? null) instanceof Node\Arg
                && $node->args[0]->value instanceof Node\Scalar\String_) {
                return 'store:' . $node->args[0]->value->value;
            }
            if ($node instanceof Node\Expr\StaticCall) {
                break;
            }
            $node = $node->var;
        }

        return null;
    }

    private function error(string $message, string $identifier): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message)->identifier($identifier)->build();
    }
}
