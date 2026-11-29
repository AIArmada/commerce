<?php

declare(strict_types=1);

namespace AIArmada\Membership\Enums;

use LogicException;

/**
 * @property array{id: string, name: string, label: string, spatie_role_name: string} $toArray
 */
enum MemberRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Editor = 'editor';
    case Viewer = 'viewer';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Admin => 'Admin',
            self::Editor => 'Editor',
            self::Viewer => 'Viewer',
        };
    }

    /**
     * Permissions granted to this role.
     * '*' means all permissions. Apps should override via config if needed.
     *
     * @return list<string>
     */
    public function permissions(): array
    {
        return config('membership.role_permissions', [
            'owner' => ['*'],
            'admin' => ['update', 'manage-members'],
            'editor' => ['update'],
            'viewer' => ['view'],
        ])[$this->value] ?? $this->defaultPermissions();
    }

    /**
     * @return list<string>
     */
    public function defaultPermissions(): array
    {
        return match ($this) {
            self::Owner => ['*'],
            self::Admin => ['update', 'manage-members'],
            self::Editor => ['update'],
            self::Viewer => ['view'],
        };
    }

    public function spatieRoleName(): string
    {
        return self::validatedMapping()[$this->value];
    }

    public static function fromSpatieRoleName(string $name): ?self
    {
        foreach (self::validatedMapping() as $role => $mappedName) {
            if ($mappedName === $name) {
                return self::from($role);
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private static function validatedMapping(): array
    {
        $configured = config('membership.role_mapping', []);

        if (! is_array($configured)) {
            throw new LogicException('Membership role mapping must be an array.');
        }

        $mapping = [];
        $seen = [];

        foreach (self::cases() as $role) {
            $name = array_key_exists($role->value, $configured) ? $configured[$role->value] : $role->value;

            if (! is_string($name) || mb_trim($name) === '' || mb_trim($name) !== $name) {
                throw new LogicException('Membership role names must be non-empty strings without surrounding whitespace.');
            }

            $normalized = mb_strtolower($name);

            if (isset($seen[$normalized])) {
                throw new LogicException('Membership role mapping must be unique.');
            }

            $seen[$normalized] = true;
            $mapping[$role->value] = $name;
        }

        return $mapping;
    }
}
