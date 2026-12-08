<?php

declare(strict_types=1);

namespace AIArmada\Links\Support;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use LogicException;

final readonly class CurrentLinkRequest
{
    public function __construct(private Container $container) {}

    public function resolve(): ?Request
    {
        if (! $this->container->bound('request')) {
            return null;
        }

        $request = $this->container->make('request');

        if (! $request instanceof Request) {
            throw new LogicException('The current request binding must be an HTTP request.');
        }

        return $request;
    }
}
