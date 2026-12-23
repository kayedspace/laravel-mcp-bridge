<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Contracts;

/**
 * Which tenant the current request belongs to, for binding a token to the
 * tenant it was issued in.
 *
 * Not bound by default: a single-tenant application has nothing to answer,
 * and binding it is what turns token binding on. Once bound, a token
 * remembers the answer when it is issued, and the guard refuses it wherever
 * the answer differs, so isolation no longer rests only on the tenancy
 * middleware running before authentication and on every host naming a
 * tenant.
 *
 * The Filament source reads it too: a panel with tenancy whose entry says
 * `tenancy` is entered as the tenant this names, so the key it answers
 * with must then be the key of that panel's tenant model.
 */
interface ResolvesTenant
{
    /**
     * The current tenant's key, or null when this request identifies none,
     * such as a central host or a console command run outside any tenant.
     */
    public function current(): int|string|null;
}
