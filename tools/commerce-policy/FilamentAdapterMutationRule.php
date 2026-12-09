<?php

declare(strict_types=1);

namespace AIArmada\Commerce\StaticAnalysis;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/** @implements Rule<Node\Expr> */
final readonly class FilamentAdapterMutationRule implements Rule
{
    public function __construct(private string $projectRoot) {}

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

        if (preg_match('~^packages/filament-(?:events|jnt|shipping)/src/~', $relative) !== 1 || str_contains($relative, '/Database/Migrations/')) {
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

        $isDatabase = $this->isA($type, [
            'Spatie\ModelStates\State',
            'Illuminate\Database\Eloquent\Model',
            'Illuminate\Database\Eloquent\Builder',
            'Illuminate\Database\Eloquent\Relations\Relation',
            'Illuminate\Database\Query\Builder',
            'Illuminate\Database\ConnectionInterface',
            'Illuminate\Support\Facades\DB',
        ]);
        $isStore = $this->isA($type, [
            'Illuminate\Contracts\Cache\Repository',
            'Illuminate\Contracts\Cache\Store',
            'Illuminate\Contracts\Filesystem\Filesystem',
            'Illuminate\Redis\Connections\Connection',
            'Illuminate\Support\Facades\Cache',
            'Illuminate\Support\Facades\RateLimiter',
            'Illuminate\Cache\RateLimiter',
            'Illuminate\Support\Facades\Storage',
            'Illuminate\Support\Facades\Redis',
            'AIArmada\CommerceSupport\Persistence\OwnerCache',
            'AIArmada\CommerceSupport\Persistence\OwnerFilesystem',
            'AIArmada\CommerceSupport\Persistence\VersionedCache',
        ]);

        if (! ($isDatabase && in_array($method, $dbMethods, true)) && ! ($isStore && in_array($method, $storeMethods, true))) {
            return [];
        }

        return [RuleErrorBuilder::message('Storage mutation belongs in the owning domain package. Call its API from the Filament adapter.')
            ->identifier('commerce.filamentAdapterMutation')
            ->build()];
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
}
