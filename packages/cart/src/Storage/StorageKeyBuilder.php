<?php

declare(strict_types=1);

namespace AIArmada\Cart\Storage;

final readonly class StorageKeyBuilder
{
    public function __construct(
        private string $prefix = 'cart',
        private ?string $ownerType = null,
        private string | int | null $ownerId = null,
    ) {}

    public function basePrefix(): string
    {
        if ($this->ownerType !== null && $this->ownerId !== null) {
            return "{$this->prefix}.{$this->ownerType}.{$this->ownerId}";
        }

        return $this->prefix;
    }

    public function forField(string $identifier, string $instance, string $field): string
    {
        return "{$this->basePrefix()}.{$identifier}.{$instance}.{$field}";
    }

    public function items(string $identifier, string $instance): string
    {
        return $this->forField($identifier, $instance, 'items');
    }

    public function conditions(string $identifier, string $instance): string
    {
        return $this->forField($identifier, $instance, 'conditions');
    }

    public function metadata(string $identifier, string $instance, string $key): string
    {
        return "{$this->basePrefix()}.{$identifier}.{$instance}.metadata.{$key}";
    }

    public function metadataRegistry(string $identifier, string $instance): string
    {
        return "{$this->basePrefix()}.{$identifier}.{$instance}.metadata._keys";
    }

    public function metadataLock(string $identifier, string $instance): string
    {
        return "{$this->basePrefix()}.lock.{$identifier}.{$instance}.metadata";
    }

    public function version(string $identifier, string $instance): string
    {
        return $this->forField($identifier, $instance, 'version');
    }

    public function id(string $identifier, string $instance): string
    {
        return $this->forField($identifier, $instance, 'id');
    }

    public function createdAt(string $identifier, string $instance): string
    {
        return $this->forField($identifier, $instance, 'created_at');
    }

    public function updatedAt(string $identifier, string $instance): string
    {
        return $this->forField($identifier, $instance, 'updated_at');
    }

    public function expiresAt(string $identifier, string $instance): string
    {
        return $this->forField($identifier, $instance, 'expires_at');
    }

    public function instanceRegistry(string $identifier): string
    {
        return "{$this->basePrefix()}.{$identifier}._instances";
    }

    public function identifiersRegistry(): string
    {
        return "{$this->basePrefix()}._identifiers";
    }

    public function lock(string $key): string
    {
        return "lock.{$key}";
    }

    public function withOwner(?string $ownerType, string | int | null $ownerId): self
    {
        return new self(
            prefix: $this->prefix,
            ownerType: $ownerType,
            ownerId: $ownerId,
        );
    }
}
