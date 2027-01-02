<?php

declare(strict_types=1);
use KayedSpace\McpBridge\Http\Middleware\Authorize;

return [

    'enabled' => env('MCP_BRIDGE_ENABLED', true),

    'mode' => env('MCP_BRIDGE_MODE', 'opt-in'), // opt-in | opt-out | read-only

    // Past this many tools on one server, clients search the catalog instead
    // of listing it. 0 turns it off.
    'tool_search_threshold' => 40,

    // Also serve every server over stdio (`php artisan mcp:start <server>`).
    // Needs `security.local_actor`: a subprocess carries no token.
    'local' => env('MCP_BRIDGE_LOCAL', false),

    'servers' => [
        'default' => [
            'path' => '/mcp',
            'name' => env('APP_NAME', 'Laravel').' API',
            'instructions' => null, // null generates them from what the server serves; false sends none
            'middleware' => ['auth:mcp-bridge', 'throttle:mcp'],
            'groups' => ['*'],   // #[McpGroup] names served here; `*` is whatever arrives by source
            'sources' => ['route', 'resource'],
            'prompts' => [],     // laravel/mcp Prompt classes; nothing discovers these
            'tools' => [],       // your own laravel/mcp Tool classes, served beside the generated ones
            'resources' => [],   // your own laravel/mcp Resource classes
            'page_size' => null, // items on one page of a list, 1 to 50; null is laravel/mcp's 15
            'max_tools' => null, // the lint and the doctor fail past this many tools; none is dropped. null is no limit
            // OAuth through Passport with this server's own sign-in, chosen by the client's
            // resource indicator: ['guard' => 'web', 'login' => 'login'], the guard a person
            // approves a client on (required) and the route name or URL a guest is sent to. A token
            // approved here works on this server only, and this server takes no OAuth token
            // approved elsewhere. Needs passport.guard null and EnsureMcpAccess in
            // passport.middleware. null is Passport's one sign-in.
            'oauth' => null,
        ],

        'ops' => [
            'path' => '/mcp/ops',
            'name' => env('APP_NAME', 'Laravel').' Operations',
            'instructions' => null, // null generates them from what the server serves; false sends none
            'middleware' => ['auth:mcp-bridge', 'throttle:mcp-ops'],
            'groups' => ['ops'],
            'sources' => ['command', 'job', 'action', 'model', 'filament', 'remote', 'openapi'], // a source on no server lands on default
            'page_size' => null, // as on default
            'max_tools' => null, // as on default
            'oauth' => null, // as on default
        ],
    ],

    // In every list below, `*` is everything and [] is nothing. `exclude`,
    // `deny` and `except` take away from what the allowlist granted.
    'discovery' => [
        'prefixes' => ['api'],
        'include' => ['*'],
        'exclude' => ['api/*/webhooks/*', 'api/internal/*'],
        'methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
        'domains' => ['*'],

        // Middleware a route must carry to be discovered: `auth:sanctum` is
        // exact, `auth:*` is any guard. Every pattern must match.
        'middleware' => [],
        'strip_version' => true,
        'cache' => env('MCP_BRIDGE_CACHE', true),
        'respect_docs_exclusions' => true,
    ],

    'sources' => [
        'route' => [
            'enabled' => true,
            'withhold' => [],       // keys removed from every route tool's answer, matched as security.withhold
            'withhold_input' => [], // input fields no route tool takes from an agent, by path (owner_id, items.*.price)
        ],

        'command' => [
            'enabled' => false,
            'server' => 'ops',
            'namespaces' => ['*'],  // command namespaces that may opt in
            'deny' => [],           // added to CommandFilter::ALWAYS_DENY, which cannot be lifted
            'allow_denied' => [],   // the only escape hatch, one command name at a time
            'destructive_by_default' => true,
            'timeout' => 60,
            'rate_limit' => '5/minute',
            'capture_output' => true,
            'output_tail_lines' => 20,
            'stream_output' => true, // each printed line is a progress notification when the client asked for progress
        ],

        'job' => [
            'enabled' => false,
            'server' => 'ops',
            'queue' => 'mcp-bridge',  // agent work never shares the application's queues
            'paths' => ['app/Jobs'],
            'timeout' => 30,
            'reauthorize' => true,    // ask again when the job runs, so a revoked token or a switched off tool stops queued work
            'status_ttl' => '24h',    // how long `job_status` can answer after dispatch; lives in the cache
        ],
        'action' => [
            'enabled' => false,
            'paths' => ['app/Actions'],
        ],
        'model' => [
            'enabled' => false,
            'operations' => ['list', 'get'],  // create, update and delete are opt-in on top of a policy
            'require_policy' => true,         // no policy, no tools; `security.require_policy` is about route writes
            'paths' => ['app/Models'],
        ],
        // Filament resources as list and get tools, read through a panel's
        // own query, policies and guard. Each resource is opted in here, with
        // the authority a caller needs, as for an OpenAPI document.
        'filament' => [
            'enabled' => false,
            // The panel resources are read through; null is Filament's default panel. A list, such as
            // ['admin', 'support'], serves several: a resource is served through each that registers
            // it, and a tool of a panel after the first carries that panel's id in its name.
            // A panel may be keyed to settings of its own, and what it leaves out is what this block says:
            // ['admin', 'support' => [
            //     'expose' => 'all', 'authority' => 'resource',
            //     'scopes' => ['read' => 'support:read', 'write' => 'support:write'],
            //     'rate_limit' => '30/minute',
            //     'confirm_changes' => true,
            //     'files' => true,       // agents may send files to its forms
            //     'read_forms' => true,  // agents may read what its forms hold
            //     'prefix' => 'desk',    // the word its tool names carry: filament_list_desk_orders
            //     'group' => 'support',  // a group a server's `groups` can claim
            //     'tenancy' => true,     // serve a panel with tenancy, inside the tenant ResolvesTenant names
            // ]]
            'panel' => null,
            // The words a tool description uses for a panel, by panel id; a panel not listed is "the <id> panel".
            'panel_names' => [
                // 'admin' => 'the back office',
            ],
            // `listed` serves only what is listed below. `all` serves every resource on each panel
            // named above, every list of related records it shows and every action it offers, each behind the scope below for its kind and the
            // ability `authority` names; an entry overrides either, and `'exclude' => true`
            // switches one off.
            'expose' => 'listed',
            // Under `all`, who answers for a tool whose entry names no abilities. `policy`: the
            // model policy's `viewAny` (or `create`, for a create). `resource`: the resource's own
            // canAccess() (and canCreate()), as the panel asks before it shows the resource.
            'authority' => 'policy',
            'scopes' => [
                'read' => null,  // for a list, a get and a list of related records under `all`, such as 'panel:read'
                'write' => null, // for actions under `all`, such as 'panel:write'
            ],
            'resources' => [
                // App\Filament\Resources\OrderResource::class => [
                //     'scopes' => ['orders:read'],
                //     'abilities' => ['view-orders'],
                //     'panel' => 'admin', // overrides sources.filament.panel for this resource; a list serves it through each
                //     'withhold' => ['customer.address'], // fields list and get never read
                //     'withhold_input' => ['customer_id'], // fields no action of it takes from an agent
                //     'confirm' => false, // true or false over the inferred safety; unset infers
                //     'rate_limit' => '30/minute',
                //     'preview' => ['status'], // named in a confirmation beside the record's title
                // ],
                // App\Filament\Resources\AuditResource::class => ['exclude' => true], // under `all`
                // A resource can say the same with attributes on its class, so a module keeps its own:
                // #[McpTool] lists it (a resource of a panel `panel` names), #[McpIgnore] is `exclude`, #[McpScope] and
                // #[McpAbility] are `scopes` and `abilities`, #[McpOutput(withhold: [...])] is `withhold`,
                // #[McpParam('x', withhold: true)] is `withhold_input`, #[McpConfirm] is `confirm => true`
                // and #[McpRateLimit] is `rate_limit`. An entry here adds to them: either excludes or asks
                // for a confirmation, the lists add up, and its rate limit wins.
            ],
            // Lists of one record's related records, each `view:<relationship>` or `edit:<relationship>` for
            // the relation manager on that page, or `<page>:table` for a page that manages related records.
            // Each needs its own scopes and abilities; a resource's read authority is not theirs.
            'relations' => [
                // App\Filament\Resources\OrderResource::class => [
                //     'view:notes' => ['scopes' => ['orders:read'], 'abilities' => ['view-orders'], 'withhold' => ['internal']],
                //     'payments:table' => ['exclude' => true], // under `all`
                // ],
                // Or on the relation manager or the page class: #[McpTool] lists it, and the attributes
                // named above for a resource say the rest, but for #[McpParam].
            ],
            // Actions as change tools, each `<page>:<action>`: a header action of the index,
            // edit or view page, `table:<action>` for a record action of the index table,
            // `create:create` and `edit:save` for the pages' own forms, and
            // `edit:<relationship>:<action>` for a relation manager's action.
            // Each needs its own scopes and abilities; a resource's read authority is not theirs.
            'actions' => [
                // App\Filament\Resources\OrderResource::class => [
                //     'edit:refund' => ['scopes' => ['orders:write'], 'abilities' => ['refund-orders']],
                //     'table:archive' => ['scopes' => ['orders:write'], 'abilities' => ['archive-orders'], 'preview' => ['status'],
                //         'name' => 'archive_listed_order'], // what the tool is called, where another action has its name
                //     'edit:save' => ['scopes' => ['orders:write'], 'abilities' => ['edit-orders'], 'withhold_input' => ['status']],
                //     'edit:delete' => ['exclude' => true], // under `all`
                // ],
                // Or on the resource class, one entry or several per attribute, combined with
                // these as a resource's attributes are; or on the page or the relation manager
                // that has the button, as #[McpAction('refund', ...)]:
                // #[McpAction('edit:refund', scopes: ['orders:write'], abilities: ['refund-orders'])]
                // #[McpAction(['edit:delete', 'table:delete'], exclude: true)]
                // #[McpAction('edit:save', withholdInput: ['status'], confirm: true, rateLimit: '10/minute', preview: ['status'], readForm: true)]
            ],
            'rate_limit' => null, // for every Filament tool whose entry sets none; or ['read' => '60/minute', 'write' => '10/minute']
            // Every create, edit and action asks for a confirmation, not only a destructive
            // one; an entry's `'confirm' => false` lets one run unasked. Reads never ask.
            'confirm_changes' => false,
            // The file fields of a form take the id of a file sent first, through upload_file or
            // an upload link. Off, a form that asks for one is served only when withhold_input names it.
            'files' => false,
            // A tool with a form also answers what it holds for each field an agent can change, as the
            // tool takes it back, and runs nothing; an entry's `read_form` says so for one action.
            'read_forms' => false,
            // A confirmation also states the action's own modalHeading() and
            // modalDescription(), worked out for the record. Off by default:
            // they are the application's sentences, which withhold and redact
            // cannot reach, so a heading that names a withheld field would carry it.
            'modal_in_confirmation' => false,
        ],
        'resource' => [
            'enabled' => true,
            'expose' => ['routes', 'schema'],
            'scopes' => ['*'],  // scopes a token needs to read these; `*` is any authenticated agent
        ],
        'remote' => [
            'enabled' => false,
            'servers' => [
                // 'billing' => [
                //     'url' => env('BILLING_MCP_URL'),
                //     'token' => env('BILLING_MCP_TOKEN'),
                //     'scopes' => ['billing:read'],   // what a caller of ours needs
                //     'abilities' => ['use-billing'],
                //     'only' => ['*'],                // which of its tools to re-export; [] is none
                //     'except' => [],
                //     'prefix' => 'billing',          // keeps two remotes from colliding
                // ],
            ],
        ],

        // Operations of an OpenAPI 3 document this application calls. The
        // authority is this application's, as for a remote.
        'openapi' => [
            'enabled' => false,
            'documents' => [
                // 'billing' => [
                //     'spec' => storage_path('openapi/billing.json'), // a file or a URL, JSON or YAML
                //     'base_url' => env('BILLING_API_URL'),           // overrides the document's first server
                //     'token' => env('BILLING_API_TOKEN'),            // sent as a bearer token
                //     'headers' => [],
                //     'timeout' => 10,
                //     'scopes' => ['billing:read'],                   // what a caller of ours needs
                //     'abilities' => ['use-billing'],
                //     'only' => ['*'],                                // operationIds or "GET /path"; [] is none
                //     'except' => [],
                //     'prefix' => 'billing',                          // keeps two documents from colliding
                // ],
            ],
        ],
    ],

    // Locators only decide which module a class belongs to, for grouping,
    // prefixes and per-module servers. Discovery needs none of this.
    'modules' => [
        'enabled' => true,
        'locators' => ['nwidart', 'path-repositories', 'directories'],
        'directories' => [],  // for the `directories` locator: globs whose matching directories are modules
        'only' => ['*'],
        'except' => [],
        'grouping' => 'module', // module | none
        'per_module_servers' => false,
        'always_prefix_module' => false,
    ],

    'execution' => [
        'forward_headers' => ['Accept-Language', 'User-Agent'], // outer request headers copied onto a route tool's sub-request

        // Classes with handle(ToolCall $call, Closure $next): ToolResult, run
        // after the gate and before the source. Return a ToolResult to stop.
        'middleware' => [],

        'idempotency' => [
            'enabled' => true,  // offers write tools an `idempotency_key`; a retried call gets the first answer
            'ttl' => '24h',
            // A header a route tool that writes sends to its route, such as 'Idempotency-Key',
            // for routes that require their own: a UUID made from the agent's key, the same on
            // a retry, or a new one when the agent sends none. null sends nothing.
            'header' => null,
        ],
    ],

    'schema' => [
        'rule_mappers' => [],  // KayedSpace\McpBridge\Contracts\MapsRules classes, asked before the built-in mapping
        'context' => null,     // a KayedSpace\McpBridge\Contracts\ProvidesSchemaContext class run around reading rules, e.g. to start a stand-in tenant
        'openapi' => null,     // 'scramble', or an OpenAPI file path: a route with no readable rules takes its inputs from its operation there
    ],

    'naming' => [
        'pattern' => '{verb}_{resource}',
        'style' => 'snake',  // snake | camel | kebab
        'verbs' => [
            'index' => 'list',
            'show' => 'get',
            'store' => 'create',
            'update' => 'update',
            'destroy' => 'delete',
        ],

        // Prefix per source. Model tools mirror resource routes, so
        // `get_course` from both would collide. #[McpTool(name:)] is never prefixed.
        'source_prefixes' => ['model' => 'model', 'filament' => 'filament'],
    ],

    'query' => [
        'enabled' => true,
        'read_chains' => true,     // read fluent Spatie QueryBuilder chains by static analysis
        'max_includes' => 3,       // per call
        'max_include_depth' => 2,  // lessons.author is two, lessons.author.company is three
    ],

    'protocol' => [
        'cache_hints' => [
            'enabled' => true,
            'ttl' => '5m',        // how long a client may reuse a list it already has
            'scope' => 'private', // tools/list is filtered per caller, so never shared
        ],
    ],

    'output' => [
        'max_items' => 25,
        'max_string' => 2000,
        'token_budget' => 8000,  // rows are dropped until the list fits; one row always survives; 0 turns it off
        'drop_nulls' => true,
        'structured' => true,    // send structuredContent as well as the text, which carries the same data
        // A JSON:API document's resources as {id, ...attributes}, each related
        // record inlined where the document included it and its id otherwise.
        'jsonapi' => false,
    ],

    'security' => [
        // passthrough: the call is the token holder's own. service-account:
        // every call runs as one configured user. For OAuth, point a server's
        // middleware at Passport's guard and bind GrantsMcpScopes.
        'auth' => 'passthrough', // passthrough | service-account
        'service_account' => null, // an id or email of a real user, with real policies
        'local_actor' => env('MCP_BRIDGE_LOCAL_ACTOR'), // who a stdio call runs as under passthrough; read only when nothing authenticated the caller

        'destructive' => 'confirm', // allow | confirm | deny
        'expose_error_details' => false,
        'fill_from_auth' => ['user_id', 'created_by'],
        'require_policy' => false,  // refuse a route write whose bound model has no policy
        'guards' => ['mcp-bridge', 'sanctum'],
        // Also hand the user to the guards a route's own auth: middleware
        // names, when that guard's users are the caller's model. Off, because
        // for a guard such as auth:admin being signed in is the privilege.
        'route_guards' => false,
        'require_scope_for_non_http' => true,
        // ['read' => 'mcp:read', 'write' => 'mcp:write']: a tool declaring no
        // #[McpScope] asks for one by its read-only hint. Never stands in for
        // the scope a non-route tool must declare itself.
        'default_scopes' => null,
        'confirm_handle_ttl' => '5m',
        'redact' => ['password', 'token', 'secret', 'national_id'], // any key containing one: removed from output, masked in the audit
        'withhold' => [], // exact key names (address), or where one is nested (customer.address), removed from every tool's output
    ],

    'integrations' => [
        'scramble' => [
            'enabled' => true,
            'read_headers' => false,
            'responses' => false,  // type route outputs from the response Scramble infers; seconds on first compile
        ],
        'scribe' => ['enabled' => true],
    ],

    'tokens' => [
        'prefix' => 'mcpb_',
        'default_expiry' => '90d',
        'max_lifetime' => null,  // e.g. '90d': every token expires, and no later than this
    ],

    // Open in the local environment, elsewhere to users the `viewMcpBridge`
    // gate allows. Off answers 404.
    'panel' => [
        'enabled' => env('MCP_BRIDGE_PANEL', true),
        'path' => env('MCP_BRIDGE_PANEL_PATH', 'mcp-bridge'),
        'middleware' => ['web', Authorize::class],
    ],

    // JSON endpoints for a front end that builds its own token screen: the
    // signed-in user's tokens, OAuth connections and the calls made as them,
    // under the panel's `viewMcpBridge` rule. Off unless asked for. Read at
    // boot, so a cached route table is rebuilt after changing it. The
    // middleware is the application's own stack, and names the guard its
    // front end signs in on.
    'api' => [
        'enabled' => env('MCP_BRIDGE_API', false),
        'prefix' => env('MCP_BRIDGE_API_PREFIX', 'mcp-bridge/api'),
        'middleware' => ['api', 'auth:sanctum'],
        // false when someone else hands tokens out: people still list and
        // revoke their own, and the issue call answers 403. Read per request.
        'issue' => true,
    ],

    'uploads' => [
        'enabled' => true,
        'disk' => 'local',
        'max_kb' => 10240,
        'ttl' => '24h',   // how long a staged file waits to be used

        // The request_upload tool: a one-use link the user opens to send a
        // file, so it never passes through the agent. Whoever holds the link
        // can send it, unless a guard says who has to be signed in.
        'link' => [
            'enabled' => env('MCP_BRIDGE_UPLOAD_LINK', false),
            'path' => 'mcp-bridge/upload',
            'domain' => null,
            'middleware' => ['web'],
            'guard' => null,      // such as 'web': only the person the link was made for
            'ttl' => '30m',       // how long the link waits for its file
            'max_kb' => 204800,   // PHP's own upload limits hold as well
        ],
    ],

    'audit' => [
        'driver' => 'database',  // database | log | none
        'retention_days' => 90,
    ],

    'database' => [
        'connection' => null,
        'table_prefix' => 'mcp_bridge_',
        // int | uuid | ulid: the key type of the models that own tokens and
        // uploads. Null follows Laravel's default, which Schema::morphUsingUuids()
        // changes. Read once by a migration: set it before the first migrate.
        'morph_key_type' => env('MCP_BRIDGE_MORPH_KEY_TYPE'),
    ],

    // Per-route settings, keyed by route name: an application's allow-list in
    // one place. McpBridge::routes([...]) in a service provider adds entries
    // of the same shape. Where a route is also declared by attribute, one
    // value (name, title, description, rate_limit, the confirm message) comes
    // from the provider, then this file, then the attribute; a route is a tool,
    // and asks for confirmation, if any of them says so, and the lists add up.
    'routes' => [
        // 'api.v1.courses.store' => [
        //     'tool' => true,                     // opt the route in, as #[McpTool]
        //     'confirm' => true,                  // or the message to show, as #[McpConfirm]
        //     'scopes' => ['courses:write'],      // what the token must hold, as #[McpScope]
        //     'abilities' => ['create-course'],   // Gate abilities, as #[McpAbility]
        //     'groups' => ['back-office'],        // which server serves it, as #[McpGroup]
        //     'name' => 'create_course',
        //     'description' => 'Create a draft course.', // and 'title', as #[McpTool]
        //     'rate_limit' => '10/minute',
        //     'withhold' => ['internal_notes'],   // keys removed from its answer
        //     'withhold_input' => ['owner_id'],   // fields it never takes from an agent
        //     'audit_mask' => ['answers.*.note'], // arguments masked in the audit trail only
        // ],
    ],

    // Per-class settings of commands, jobs, actions and models, keyed by class.
    // They hold a tool back without touching its code and never serve one: that
    // takes #[McpTool], #[McpScope] and #[McpAbility] on the class.
    'classes' => [
        // App\Jobs\SendInvoices::class => [
        //     'exclude' => true,            // never served, as #[McpIgnore]
        //     'confirm' => true,            // or the message to show, as #[McpConfirm]
        //     'rate_limit' => '5/minute',   // in place of #[McpRateLimit]
        // ],
    ],

];
