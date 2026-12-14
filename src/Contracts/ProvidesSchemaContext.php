<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Contracts;

use Closure;

/**
 * Runs around every reading of a FormRequest's or data object's rules, so
 * rules that need application state find it.
 *
 * The manifest is compiled once for every user and every tenant, with no
 * live request, so a rule that calls a tenant helper has nothing to call.
 * The reader already supplies a stand-in route and user; what it cannot
 * supply is the application's own state, such as a current tenant. This is
 * where the application starts a stand-in one, and ends it again: the rules
 * read here describe the input, and the values they bake in (a tenant key in
 * an `exists` rule) are never used to validate a call.
 *
 * Registered in `mcp-bridge.schema.context` as a class name and resolved from
 * the container, so it can take the services it needs and the configuration
 * stays cacheable.
 */
interface ProvidesSchemaContext
{
    /**
     * Call `$read` inside the context and return what it returns. Whatever is
     * started here has to be ended before returning, also when `$read` throws:
     * the manifest may be compiled inside a live request.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $read
     * @return TReturn
     */
    public function __invoke(Closure $read): mixed;
}
