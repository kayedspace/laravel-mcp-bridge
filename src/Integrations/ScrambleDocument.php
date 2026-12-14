<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Integrations;

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Container\Container;
use KayedSpace\McpBridge\OpenApi\OpenApiDocument;
use Throwable;

/**
 * The OpenAPI document dedoc/scramble generates for this application, and
 * the operation it holds for a route.
 *
 * Generating it runs Scramble over every documented route, which is seconds
 * on a large application. Response typing and the route schema fallback
 * both read it, so it is generated once per process and shared rather than
 * paid for by each.
 */
class ScrambleDocument
{
    /** False until the generator has run once. */
    protected OpenApiDocument|null|false $document = false;

    public function __construct(
        protected Container $container,
        protected Repository $config,
    ) {}

    public static function installed(): bool
    {
        return class_exists(Generator::class);
    }

    /**
     * The operation a route serves, resolved, or null when Scramble does not
     * document it or cannot generate at all.
     *
     * @return array<array-key, mixed>|null
     */
    public function operation(string $method, string $uri): ?array
    {
        $document = $this->document();
        $operation = $document?->operationFor($method, $this->path($uri));

        // Scramble puts every schema in `components` and points at it, so
        // what a route takes and answers is reached through references.
        return $document === null || $operation === null ? null : $document->resolve($operation);
    }

    /**
     * A generator that throws, or a Scramble that is not configured, costs
     * what the document would have described and nothing else: the manifest
     * still compiles.
     */
    public function document(): ?OpenApiDocument
    {
        if ($this->document !== false) {
            return $this->document;
        }

        if (! self::installed()) {
            return $this->document = null;
        }

        try {
            $generator = $this->container->make(Generator::class);
            $generated = $generator(Scramble::getGeneratorConfig(Scramble::DEFAULT_API));
        } catch (Throwable) {
            $generated = null;
        }

        /** @var array<string, mixed>|null $generated */
        return $this->document = is_array($generated) ? new OpenApiDocument($generated) : null;
    }

    /**
     * Scramble documents paths relative to its `api_path`, whatever servers
     * the application configured, so the prefix comes off the route's URI.
     */
    protected function path(string $uri): string
    {
        $prefix = trim($this->config->string('scramble.api_path', 'api'), '/');
        $uri = trim($uri, '/');

        if ($prefix !== '' && ($uri === $prefix || str_starts_with($uri, $prefix.'/'))) {
            $uri = substr($uri, strlen($prefix));
        }

        return '/'.ltrim($uri, '/');
    }
}
