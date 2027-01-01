<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Doctor;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Cache\RateLimiter;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use KayedSpace\McpBridge\Audit\DatabaseAuditLogger;
use KayedSpace\McpBridge\Contracts\AddsAuditContext;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Contracts\StoresAudit;
use KayedSpace\McpBridge\Execution\FilamentActionRunner;
use KayedSpace\McpBridge\Execution\FilamentExecutor;
use KayedSpace\McpBridge\Http\Middleware\EnsureMcpAccess;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Models\McpKill;
use KayedSpace\McpBridge\Models\McpToken;
use KayedSpace\McpBridge\Models\McpUpload;
use KayedSpace\McpBridge\Schema\OpenApiFallback;
use KayedSpace\McpBridge\Security\ActorResolver;
use KayedSpace\McpBridge\Security\KillSwitch;
use KayedSpace\McpBridge\Security\OAuthServers;
use KayedSpace\McpBridge\Security\ScopeRepository;
use KayedSpace\McpBridge\Server\GeneratedServer;
use KayedSpace\McpBridge\Uploads\UploadLinks;
use ReflectionFunction;
use Throwable;

/**
 * The things that are only wrong once, in production, at the worst moment:
 * a guard the configuration names and nothing defines, a rate limiter that
 * does not exist, a manifest that was never built, a missing table.
 *
 * One place, read by `mcp-bridge:doctor` and by the diagnostics registered
 * with `laravel/doctor`, so the two never disagree about what healthy is.
 * Every check answers with what to do rather than only what is wrong.
 */
class Checkup
{
    public function __construct(
        protected Application $app,
        protected Repository $config,
        protected Router $router,
        protected RateLimiter $limiter,
        protected ManifestRepository $manifest,
        protected KillSwitch $kill,
        protected ActorResolver $actors,
        protected OpenApiFallback $openapi,
        protected OAuthServers $oauth,
    ) {}

    /** @return list<Check> */
    public function all(): array
    {
        return array_values(array_filter([
            $this->enabled(),
            ...$this->servers(),
            ...$this->guards(),
            ...$this->limiters(),
            $this->localActor(),
            $this->filament(),
            $this->schemaFallback(),
            $this->cache(),
            ...$this->middleware(),
            $this->manifest(),
            ...$this->toolLimits(),
            ...$this->tables(),
            $this->auditFlush(),
            $this->killSwitch(),
        ]));
    }

    public function enabled(): Check
    {
        $enabled = $this->config->boolean('mcp-bridge.enabled', true);

        return new Check('Package enabled', $enabled, $enabled ? '' : 'set MCP_BRIDGE_ENABLED=true');
    }

    /** @return list<Check> */
    public function servers(): array
    {
        $checks = [];

        foreach ($this->config->array('mcp-bridge.servers', []) as $key => $server) {
            $path = is_array($server) ? ($server['path'] ?? null) : null;

            if (! is_string($path)) {
                $checks[] = new Check("Server [{$key}]", false, 'has no path');

                continue;
            }

            $registered = false;
            $other = null;

            foreach ($this->router->getRoutes()->getRoutes() as $route) {
                if ('/'.ltrim($route->uri(), '/') !== $path) {
                    continue;
                }

                $registered = true;

                if (in_array('POST', $route->methods(), true)) {
                    $other = $this->foreignServer($route);
                }
            }

            $checks[] = match (true) {
                ! $registered => new Check("Server [{$key}]", false, "{$path} is not routed"),
                $other !== null => new Check("Server [{$key}]", false, "{$path} is served by [{$other}], so this server is not reachable; set servers.{$key}.path to a free path"),
                default => new Check("Server [{$key}]", true, $path),
            };
        }

        return $checks;
    }

    /**
     * The MCP server class a route starts, when it is not this package's:
     * laravel/mcp registers a web server as a closure that captures the
     * class, and an application's own server registered at the same path
     * silently replaces ours.
     */
    protected function foreignServer(Route $route): ?string
    {
        $uses = $route->getAction('uses');

        if (! $uses instanceof Closure) {
            return null;
        }

        $class = (new ReflectionFunction($uses))->getClosureUsedVariables()['serverClass'] ?? null;

        return is_string($class) && ! is_a($class, GeneratedServer::class, true) ? $class : null;
    }

    /** @return list<Check> */
    public function guards(): array
    {
        $checks = [];

        // `auth:mcp-bridge,api` names two guards, tried in turn.
        $guards = array_unique(array_merge(...array_map(fn (string $names): array => explode(',', $names), $this->middlewareWithPrefix('auth:'))));

        foreach ($guards as $guard) {
            $defined = $this->config->get("auth.guards.{$guard}") !== null;

            $checks[] = new Check("Guard [{$guard}]", $defined, $defined ? '' : 'define it in config/auth.php');
        }

        foreach ($this->oauth->configured() as $server) {
            $checks[] = $this->oauthSignIn($server);
        }

        return $checks;
    }

    /**
     * A server's own OAuth sign-in only holds when Passport follows it: its
     * guard defined, `passport.guard` left to the default guard the
     * middleware sets, the middleware on Passport's routes, without which
     * the server takes no OAuth token at all, and the scope repository that
     * keeps the server's scope.
     */
    protected function oauthSignIn(string $server): Check
    {
        $guard = $this->oauth->signIn($server)['guard'] ?? null;
        $passport = $this->config->get('passport.guard');
        $middleware = (array) $this->config->get('passport.middleware', []);

        $problem = match (true) {
            $guard === null => "set servers.{$server}.oauth.guard to the guard this server's people sign in on, or its consent is refused",
            $this->config->get("auth.guards.{$guard}") === null => "the [{$guard}] guard is not defined in config/auth.php",
            $passport !== null && $passport !== $guard => 'set passport.guard to null, so Passport signs in on the guard this server names',
            ! in_array(EnsureMcpAccess::class, $middleware, true) => 'add '.EnsureMcpAccess::class.' to passport.middleware, or this server takes no OAuth token',
            ! $this->oauth->keepsScopes() => 'extend '.ScopeRepository::class.' in the application\'s own Passport ScopeRepository binding, or this server\'s consent is refused',
            default => null,
        };

        return new Check("OAuth sign-in [{$server}]", $problem === null, $problem ?? (string) $guard);
    }

    /** @return list<Check> */
    public function limiters(): array
    {
        $checks = [];

        foreach ($this->middlewareWithPrefix('throttle:') as $limiter) {
            $defined = $this->limiter->limiter($limiter) !== null;

            $checks[] = new Check("Rate limiter [{$limiter}]", $defined, $defined ? '' : 'define it in a service provider');
        }

        return $checks;
    }

    /**
     * A stdio server with nobody to run as refuses every call, and the
     * refusal arrives in a client's log rather than on this screen. Asked
     * here, before anyone connects. Null when stdio is off.
     */
    public function localActor(): ?Check
    {
        if (! $this->config->boolean('mcp-bridge.local', false)) {
            return null;
        }

        if ($this->config->string('mcp-bridge.security.auth', 'passthrough') === 'service-account') {
            return new Check('Stdio actor', true, 'the service account');
        }

        $problem = $this->actors->localProblem();

        return new Check(
            'Stdio actor',
            $problem === null,
            $problem === null ? 'security.local_actor' : 'set security.local_actor to a user that exists',
        );
    }

    /**
     * The Filament source switched on with nothing to read through. Without
     * Filament it is never registered, and a panel that is not there refuses
     * every resource, and both compile to no tools rather than failing, so
     * the silence is broken here. So is that of a Filament that lacks what
     * the source relies on, which refuses every action and leaves the lists
     * without their inputs. Null when the source is off.
     */
    public function filament(): ?Check
    {
        if (! $this->config->boolean('mcp-bridge.sources.filament.enabled', false)) {
            return null;
        }

        if (! class_exists(Filament::class)) {
            return new Check('Filament source', false, 'install filament/filament, or turn sources.filament off');
        }

        if (($unsupported = $this->app->make(FilamentActionRunner::class)->unsupported()) !== null) {
            return new Check('Filament source', false, "{$unsupported}: ".FilamentActionRunner::REMEDY);
        }

        // Asked of the executor, so the doctor and a call read the setting alike.
        $ids = $this->app->make(FilamentExecutor::class)->panelIds();
        $words = fn (string ...$ids): string => 'the '.implode(', ', array_map(fn (string $id): string => "[{$id}]", $ids)).(count($ids) === 1 ? ' panel' : ' panels');

        if (($missing = array_values(array_diff($ids, array_keys(Filament::getPanels())))) !== []) {
            return new Check('Filament source', false, "register {$words(...$missing)} that sources.filament.panel names");
        }

        // An empty list is no panel, never the default one.
        if ($ids === [] && is_array($this->config->get('mcp-bridge.sources.filament.panel'))) {
            return new Check('Filament source', false, 'name a panel in sources.filament.panel, or set it to null for the default panel');
        }

        return new Check('Filament source', true, $ids === [] ? 'the default panel' : $words(...$ids));
    }

    /**
     * A document that cannot be read gives every route without rules no
     * fields, which looks exactly like routes that take no input. Null while
     * nothing is configured.
     */
    public function schemaFallback(): ?Check
    {
        $setting = $this->openapi->setting();

        if ($setting === null) {
            return null;
        }

        $problem = $this->openapi->problem();

        return new Check('OpenAPI schema fallback', $problem === null, $problem ?? "reads [{$setting}]");
    }

    /**
     * Confirmation handles are spent, idempotency keys claimed and job
     * statuses kept in the cache, and each of those is a promise only a
     * store every worker shares can keep. The array store keeps it for one
     * request and the null store for nobody.
     */
    public function cache(): Check
    {
        $store = $this->config->string('cache.default', 'array');
        $driver = $this->config->string("cache.stores.{$store}.driver", $store);
        $shared = ! in_array($driver, ['array', 'null'], true);

        return new Check(
            "Cache store [{$store}]",
            $shared,
            $shared ? $driver : 'confirmation handles and idempotency keys need a store every worker shares',
        );
    }

    /**
     * A middleware named in the configuration and missing from the code
     * stops every call, so it is the kind of thing to hear about before a
     * client does.
     *
     * @return list<Check>
     */
    public function middleware(): array
    {
        $checks = [];

        foreach ($this->config->array('mcp-bridge.execution.middleware', []) as $class) {
            $name = is_scalar($class) ? (string) $class : gettype($class);
            $exists = is_string($class) && class_exists($class) && method_exists($class, 'handle');

            $checks[] = new Check("Call middleware [{$name}]", $exists, $exists ? '' : 'no such class with a handle() method');
        }

        return $checks;
    }

    /**
     * Not cached is not broken: the manifest is compiled on demand, and
     * outside production that is the state a developer editing declarations
     * wants. It is a discovery pass on every process start, which is what
     * the file is there to avoid, so production is told to write it. A file
     * another version of the package wrote is read as absent at run time,
     * so it is reported that way here too.
     */
    public function manifest(): Check
    {
        $cached = $this->manifest->isCurrent();
        $stale = ! $cached && $this->manifest->isCached();
        $wanted = $this->config->boolean('mcp-bridge.discovery.cache', true);
        $production = $this->app->isProduction();

        return new Check(
            'Compiled manifest',
            $cached || (! $stale && (! $wanted || ! $production)),
            match (true) {
                $cached => count($this->manifest->all()).' tools',
                $stale => 'written by another version of the package; run mcp-bridge:cache',
                ! $wanted => 'discovery.cache is off, so it is compiled on every process start',
                $production => 'compiled on demand until you run mcp-bridge:cache',
                default => 'compiled on demand; run mcp-bridge:cache in your deploy',
            },
        );
    }

    /**
     * Only of a server that sets `max_tools`.
     *
     * @return list<Check>
     */
    public function toolLimits(): array
    {
        $checks = [];

        foreach ($this->manifest->limits() as $server => ['tools' => $tools, 'limit' => $limit, 'problem' => $problem]) {
            $checks[] = new Check(
                "Tools on server [{$server}]",
                $problem === null,
                $problem === null
                    ? "{$tools} of {$limit}"
                    : "{$problem}; serve fewer, or change servers.{$server}.max_tools",
            );
        }

        return $checks;
    }

    /** @return list<Check> */
    public function tables(): array
    {
        $checks = [];

        foreach (['tokens' => McpToken::class, 'audit' => McpAuditEntry::class, 'kills' => McpKill::class] as $name => $model) {
            try {
                $model::query()->count();
                $checks[] = new Check("Table for {$name}", true, '');
            } catch (Throwable) {
                $checks[] = new Check("Table for {$name}", false, 'run migrate');
            }
        }

        return array_values(array_filter([...$checks, $this->tokenBinding(), $this->auditContext(), $this->uploadColumns(), $this->ownerKeyType()]));
    }

    /**
     * A token is attached to its owner by key, so the owner column has to
     * hold the key the guard's users have: an integer column cannot store a
     * uuid, a uuid column cannot store a ulid, and PostgreSQL will not
     * compare a uuid column with an integer key. Every token issued would
     * fail. Null when the guard's users are not Eloquent models or the table
     * cannot be read, which the table check already reports.
     */
    public function ownerKeyType(): ?Check
    {
        $provider = $this->config->get('auth.guards.mcp-bridge.provider');
        $model = is_string($provider) ? $this->config->get("auth.providers.{$provider}.model") : null;

        if (! is_string($model) || ! is_a($model, Model::class, true)) {
            return null;
        }

        try {
            $token = new McpToken;
            $column = strtolower($token->getConnection()->getSchemaBuilder()->getColumnType($token->getTable(), 'tokenable_id'));
        } catch (Throwable) {
            return null;
        }

        $traits = class_uses_recursive($model);
        $owner = new $model;
        $key = match (true) {
            in_array(HasUlids::class, $traits, true) => 'ulid',
            in_array(HasUuids::class, $traits, true) => 'uuid',
            $owner->getKeyType() === 'int' => 'int',
            default => 'string',
        };
        $integer = preg_match('/^(tiny|small|medium|big)?int(eger)?\d*$/', $column) === 1;
        $fits = match ($key) {
            'int' => $integer,
            'ulid' => ! $integer && $column !== 'uuid',
            default => ! $integer,
        };
        $setting = $key === 'string' ? 'uuid or ulid' : $key;

        return new Check(
            'Token owner key type',
            $fits,
            $fits ? '' : "the tokens table's tokenable_id is {$column} and ".class_basename($model)." keys are {$key}: set database.morph_key_type to {$setting} and run migrate while the table is empty, or change the column yourself",
        );
    }

    /**
     * The database logger writes a call's row after the response, with
     * `defer()`, and in an HTTP request only Laravel's own middleware runs
     * what was deferred. An application that kept its `app/Http/Kernel.php`
     * from before that middleware existed loses every row, and nothing says
     * so. On the server's route does as well as globally. Null when no row
     * is deferred: another driver, or no server reached over HTTP.
     */
    public function auditFlush(): ?Check
    {
        if (! $this->app->make(StoresAudit::class) instanceof DatabaseAuditLogger) {
            return null;
        }

        /** @var Kernel $kernel an application may bind one of its own */
        $kernel = $this->app->make(Kernel::class);
        $global = $kernel instanceof HttpKernel && $kernel->hasMiddleware(InvokeDeferredCallbacks::class);
        $served = false;
        $without = [];

        foreach ($this->config->array('mcp-bridge.servers', []) as $key => $server) {
            $path = is_array($server) ? ($server['path'] ?? null) : null;
            $route = Arr::first(
                $this->router->getRoutes()->getRoutes(),
                fn (Route $route): bool => '/'.ltrim($route->uri(), '/') === $path && in_array('POST', $route->methods(), true),
            );

            if ($route === null) {
                continue;
            }

            $served = true;

            if (! $global && ! in_array(InvokeDeferredCallbacks::class, $this->router->gatherRouteMiddleware($route), true)) {
                $without[] = "[{$key}]";
            }
        }

        return $served ? new Check(
            'Audit rows written',
            $without === [],
            $without === [] ? 'after each response' : 'add '.InvokeDeferredCallbacks::class.' to $middleware in app/Http/Kernel.php: without it, no call to '.implode(', ', $without).' reaches the audit trail',
        ) : null;
    }

    /**
     * A context hook and no column to keep its answer in: every row is still
     * written, without the context. Null while nothing is bound.
     */
    public function auditContext(): ?Check
    {
        if (! $this->app->bound(AddsAuditContext::class)) {
            return null;
        }

        try {
            $entry = new McpAuditEntry;
            $present = $entry->getConnection()->getSchemaBuilder()->hasColumn($entry->getTable(), 'context');
        } catch (Throwable) {
            $present = false;
        }

        return new Check(
            'Audit context column',
            $present,
            $present ? '' : 'run migrate, or publish the migrations again and then migrate: AddsAuditContext is bound, and audit rows have no context column, so its answers are dropped',
        );
    }

    /**
     * No columns to keep what server, tenant and link a staged file is of:
     * nothing can be staged. Null for an application that never made the
     * table, which takes no files, unless links are on.
     */
    public function uploadColumns(): ?Check
    {
        try {
            $upload = new McpUpload;
            $schema = $upload->getConnection()->getSchemaBuilder();

            if (! $schema->hasTable($upload->getTable()) && ! UploadLinks::enabled($this->config)) {
                return null;
            }

            $present = $schema->hasColumn($upload->getTable(), 'received_at');
        } catch (Throwable) {
            return null;
        }

        return new Check(
            'Upload columns',
            $present,
            $present ? '' : 'run migrate, or publish the migrations again and then migrate: the table of staged files is missing, or has no columns for the server and tenant of each, so no file can be staged',
        );
    }

    /**
     * Binding on and no column to keep it in means every token is refused,
     * since each one reads back as bound to no tenant. Null while binding is
     * off, when the column is not needed.
     */
    public function tokenBinding(): ?Check
    {
        if (! $this->app->bound(ResolvesTenant::class)) {
            return null;
        }

        try {
            $token = new McpToken;
            $present = $token->getConnection()->getSchemaBuilder()->hasColumn($token->getTable(), 'binding');
        } catch (Throwable) {
            $present = false;
        }

        return new Check(
            'Token binding column',
            $present,
            $present ? '' : 'run migrate: tenants are resolved, and tokens have no binding column, so every token is refused',
        );
    }

    public function killSwitch(): Check
    {
        $killed = $this->kill->killed();

        return new Check(
            'Kill switch',
            $killed === [],
            $killed === [] ? 'nothing switched off' : 'off: '.implode(', ', $killed),
        );
    }

    /**
     * What every configured server's middleware names after a prefix, which
     * is how `auth:mcp-bridge` and `throttle:mcp-ops` say which guard and
     * which limiter have to exist.
     *
     * @return list<string>
     */
    protected function middlewareWithPrefix(string $prefix): array
    {
        $names = [];

        foreach ($this->config->array('mcp-bridge.servers', []) as $server) {
            $middleware = is_array($server) ? ($server['middleware'] ?? []) : [];

            foreach (is_array($middleware) ? $middleware : [] as $entry) {
                if (is_string($entry) && str_starts_with($entry, $prefix)) {
                    $names[] = substr($entry, strlen($prefix));
                }
            }
        }

        return array_values(array_unique($names));
    }
}
