<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Data;

use Illuminate\Routing\Route;

/**
 * @phpstan-type RouteTargetArray array{type: 'route', method: string, uri: string, route_name: string|null, domain: string|null}
 */
final readonly class RouteTarget implements Target
{
    public function __construct(
        public string $method,
        public string $uri,
        public ?string $routeName = null,
        public ?string $domain = null,
    ) {}

    /**
     * Whether this is the route the tool was made of. The router keeps one
     * route per method, domain and path, and a name is no part of that: one
     * without a name is given a new one each time routes are cached.
     */
    public function is(Route $route): bool
    {
        return $route->uri() === $this->uri && $route->getDomain() === $this->domain;
    }

    public function type(): string
    {
        return 'route';
    }

    public function describe(): string
    {
        return "{$this->method} /{$this->uri}";
    }

    /** @return RouteTargetArray */
    public function toArray(): array
    {
        return [
            'type' => 'route',
            'method' => $this->method,
            'uri' => $this->uri,
            'route_name' => $this->routeName,
            'domain' => $this->domain,
        ];
    }

    /** @param RouteTargetArray $data */
    public static function fromArray(array $data): self
    {
        return new self(
            method: $data['method'],
            uri: $data['uri'],
            routeName: $data['route_name'],
            domain: $data['domain'],
        );
    }
}
