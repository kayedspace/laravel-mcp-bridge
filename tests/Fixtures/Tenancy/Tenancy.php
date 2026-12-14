<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Tenancy;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Host-based tenancy in miniature, shaped like stancl/tenancy's
 * single-database mode: a middleware identifies the tenant from the host,
 * and a global scope filters by it only while a tenant is initialised.
 */
final class Tenancy
{
    public static ?string $current = null;

    /** @var array<string, string> */
    public const HOSTS = ['a.test' => 'a', 'b.test' => 'b'];

    public function handle(Request $request, Closure $next): Response
    {
        self::$current = self::HOSTS[$request->getHost()] ?? null;

        return $next($request);
    }
}
