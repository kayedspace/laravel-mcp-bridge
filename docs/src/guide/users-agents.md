# Your users' agents

This page is for an application whose own users connect their own AI agent, such as Claude, ChatGPT, Cursor or n8n, to it. Each user's agent acts as that user, with that user's rights, and nothing more.

## How it works for a user

1. The user gets a token from your application.
2. The user adds your MCP address and that token to their agent.
3. The agent calls your tools. Every call runs as that user, through your middleware, validation and policies.
4. The user can see what the agent did and revoke the token at any time.

Your part is steps 1 and 4, plus telling users what to paste in step 2. The rest is the package.

## Decide who may connect

If MCP access is part of a plan, define an `accessMcp` gate. Every account it denies sees no tools and is refused on every call, whatever token it holds, and access follows the plan as it changes.

```php
use Illuminate\Support\Facades\Gate;

Gate::define('accessMcp', fn (User $user): bool => $user->subscribed());
```

The gate also receives the server's key, so you can keep the `ops` server for staff. The same rule can also be a middleware, on the MCP server or on your own routes with `$request->isMcp()`; see [who may use MCP at all](/guide/security#who-may-use-mcp-at-all) for both and how they differ from the gate.

## Choose how users get a token

| Credential | Best when | Per-tool scopes | Revocable by the user |
| --- | --- | --- | --- |
| [Package tokens](#package-tokens) | You have no API tokens yet, or want agent tokens separate from them | Yes | Yes, in the panel or your own screen |
| [Sanctum tokens](#sanctum-tokens) | Your users already create Sanctum personal access tokens | Yes, as token abilities | Yes, wherever you list Sanctum tokens |
| [OAuth with Passport](#oauth-with-passport) | Users connect from Claude.ai, ChatGPT or a desktop client that signs in with OAuth instead of a pasted token | What the person holds, through [`GrantsMcpScopes`](/guide/security#scope-levels) | Yes, by revoking the Passport token |
| [JWT or another guard](#jwt-or-another-guard) | Your API already authenticates with JWT or a custom guard | Yes, if the user model answers `tokenCan()` | Depends on your guard |

Scopes matter only for tools that declare one with `#[McpScope]`. A route tool without a scope is decided by your middleware and policies alone, so it works with every credential above.

## Package tokens

The package's own token type. The user model needs the `HasMcpTokens` trait, and the `/mcp` server already authenticates with it (`auth:mcp-bridge`).

There are four ways to let users issue their own:

- **The token panel.** Open it to every signed-in user by defining the gate in a service provider:

  ```php
  use Illuminate\Support\Facades\Gate;

  Gate::define('viewMcpBridge', fn (User $user): bool => true);
  ```

  Users then issue, revoke and inspect their tokens at `/mcp-bridge`. See [the token panel](/guide/panel).

- **The token API,** if your front end draws its own screen: JSON endpoints for the same tokens and activity, under the same gate, switched on with `api.enabled`. See [a JSON API for your own screen](/guide/panel#a-json-api-for-your-own-screen).

- **The Filament page,** if your users already work in a Filament panel. See [Filament](/guide/filament).

- **Your own screen.** Issue the token in your own controller and show the plain value once:

  ```php
  $token = $request->user()->createMcpToken('Claude', ['courses:read'], now()->addDays(90));

  return view('tokens.created', ['plainText' => $token->plainText]);
  ```

  Validate requested scopes against the scopes your tools declare, so a user cannot grant themselves one your screen never offered. See [five ways to issue one](/guide/connecting-clients#five-ways-to-issue-one).

## Sanctum tokens

If your users already create personal access tokens, for example on a Jetstream API tokens page, those tokens can connect an agent too.

1. Authenticate the server with Sanctum in `config/mcp-bridge.php`:

   ```php
   'servers' => [
       'default' => [
           'middleware' => ['auth:sanctum', 'throttle:mcp'],
       ],
   ],
   ```

2. Keep `sanctum` in `security.guards`, which it is by default.

3. Issue tokens with abilities named after your scopes. The package checks them through Sanctum's `tokenCan()`:

   ```php
   $plainText = $user->createToken('Claude', ['courses:read'])->plainText;
   ```

A Sanctum token with the `*` ability holds every scope, the same as a package token with `*`.

## OAuth with Passport

Claude.ai custom connectors and ChatGPT connectors prefer to sign the user in with OAuth rather than take a pasted token. `laravel/mcp` provides the OAuth discovery and client registration routes on top of [Laravel Passport](https://laravel.com/docs/passport).

1. Install and configure Passport, so users can approve an authorization request in your application.

2. Register the OAuth routes, for example in `routes/web.php` or `routes/ai.php`:

   ```php
   use Laravel\Mcp\Facades\Mcp;

   Mcp::oauthRoutes();
   ```

   This publishes the `.well-known` metadata clients look for and a dynamic client registration endpoint.

3. Authenticate the server with Passport's guard, `api` in a default Passport install:

   ```php
   'servers' => [
       'default' => [
           'middleware' => ['auth:api', 'throttle:mcp'],
       ],
   ],
   ```

   and add that guard to `security.guards`, so route tools pass your routes' own `auth:` middleware:

   ```php
   'security' => [
       'guards' => ['mcp-bridge', 'sanctum', 'api'],
   ],
   ```

4. Allow the redirect schemes of desktop clients. Claude.ai and ChatGPT redirect to an `https` address, which `mcp.redirect_domains` covers. Native clients such as Cursor and VS Code redirect to a private scheme instead, which `laravel/mcp` refuses unless you list it. Publish its configuration with `php artisan vendor:publish --tag=mcp-config` and add the schemes:

   ```php
   // config/mcp.php
   'custom_schemes' => ['cursor', 'vscode'],
   ```

5. With an [`accessMcp` gate](#decide-who-may-connect), ask it at the consent screen too, so an account it turns away cannot approve a client. Passport puts `passport.middleware` on all of its routes; publish its configuration with `php artisan vendor:publish --tag=passport-config` and add the package's middleware:

   ```php
   // config/passport.php
   'middleware' => [KayedSpace\McpBridge\Http\Middleware\EnsureMcpAccess::class],
   ```

The user then adds your MCP address in their client, signs in to your application, and approves the connection. Nothing is pasted.

To accept package tokens and OAuth tokens on the same server, name both guards: `auth:mcp-bridge,api`. Laravel tries them in order; the package's guard takes only tokens it issued and leaves any other bearer token to Passport's.

With the [Filament plugin](/guide/filament#oauth-connections) on, the person sees the connection under their tokens and can revoke it there, which revokes its refresh token too.

### What an OAuth token may reach

`laravel/mcp`'s flow grants each token the single scope `mcp:use`, and the consent screen says only "Use MCP server". Route tools without `#[McpScope]` work as they are. A tool that declares a scope is refused, because the token holds none, until you bind [`GrantsMcpScopes`](/guide/security#scope-levels): then a token holding only `mcp:use` holds whatever the signed-in person holds, asked at every call. Add [`security.default_scopes`](/guide/security#scope-levels) and the route tools without a scope ask for a read or a write one too, so a person who may only read is held to reading.

Any client can register itself through the dynamic registration endpoint, so treat the person's answer as what they may do through any agent. Turn people on with the [`accessMcp` gate](#decide-who-may-connect): an OAuth user it turns away sees no tool and is refused every call, the `upload_file` and `request_upload` tools included.

### A sign-in per server

Passport signs everyone in on one guard and issues tokens that any of your MCP servers would take. When your servers are for different people, say one for customers who sign in on `web` and one for staff who sign in on `staff`, give each server its own sign-in:

```php
'servers' => [
    'default' => [
        'path' => '/mcp',
        'middleware' => ['auth:api', 'throttle:mcp'],
        'oauth' => ['guard' => 'web', 'login' => 'login'],
    ],
    'ops' => [
        'path' => '/mcp/ops',
        'middleware' => ['auth:api-staff', 'throttle:mcp-ops'],
        'oauth' => ['guard' => 'staff', 'login' => '/staff/login'],
    ],
],
```

`guard` is the session guard the person approves the client on, and it is required: the server's tokens belong to the people that guard reads, so it is never guessed, and without it the consent screen is refused and `mcp-bridge:doctor` fails the server. Revoke a server's tokens before pointing its `guard` at another guard, since they then belong to whoever the new one reads. `login` is the route name or address a guest is sent to; leave it out, or set it to `null`, and the application's own sign-in page applies. Then:

1. Set `passport.guard` to `null` in `config/passport.php`, so Passport signs in on the default guard, which the middleware sets to the server's guard for the request.
2. Add `EnsureMcpAccess` to `passport.middleware`, as in step 5 above. Without it a server with a sign-in of its own takes no OAuth token at all.

A client names the server it connects to with the `resource` parameter, as the MCP authorization specification requires, and the server is read from it. The consent screen then signs the person in on that server's guard, asks your [`accessMcp` gate](#decide-who-may-connect) for that server only, and lists "Use" and the server's `name` beside "Use MCP server". The token it issues holds the scope `mcp-bridge:server:ops`, which binds it:

- a token approved through one server is refused on every other one, with a 401 that points the client back to that server's sign-in;
- a server with a sign-in of its own refuses an OAuth token approved anywhere else, a token approved without a `resource` included;
- a client cannot ask for a server's scope itself; it is taken out of what the client asks for;
- a refresh keeps the server: on Passport's token endpoint it reissues every scope the token held, whatever narrower list the client asks for;
- connecting the same client to a second server asks the person again, and so does an approval that names no server, which Passport would otherwise skip for a client someone with the same id on another user table already approved.

The application reads the server for its own consent view from the request: `$request->attributes->get('mcp.server')` holds the server's key.

The server and the person are kept with the approval Passport puts on screen, so approving answers that approval and nothing else: a consent screen opened for another server since, even one Passport turned down, does not change which server's gate and guard the approval goes through, and someone else signed in on that guard since is refused with a `403`. They are forgotten once Passport approves, denies or refuses that approval. An approve or deny the package refuses, for an account the gate denies by then, for someone else signed in since, or for a server set up wrongly by then (a scope repository that may drop its scope, or no `oauth.guard`), ends the approval, Passport's with it, so nobody answers it later; the person opens the consent screen again.

A token approved through a server's sign-in is not issued without the server's scope, on the code or on a refresh. A client's own list of allowed scopes, when its registration has one, does not drop it: that scope narrows a token rather than widening it, and the package binds Passport's `Laravel\Passport\Bridge\ScopeRepository` to its own `KayedSpace\McpBridge\Security\ScopeRepository`, which keeps it, unless something bound one before the package registered, which it keeps. If your application binds a scope repository of its own, extend the package's, and call the parent's `finalizeScopes()` if you override it. While the container gives Passport one that is not the package's or a subclass of it, the consent screen of a server that sets `oauth` is refused with an error naming the class, and so is exchanging a code or refreshing a token that carries a server's scope, rather than issuing the token unbound: Passport's token endpoint answers OAuth's `invalid_grant` with a `400`, so the client signs in again and meets the consent screen's error, and a warning naming the cause goes to the log. `mcp-bridge:doctor` reports it too.

The binding protects you when two guards read different user tables whose ids overlap: Passport stores only the user id, so the same token could otherwise be read as someone else on the other server's guard.

::: warning Upgrading a server to its own sign-in
Turning `oauth` on for a server ends the OAuth connections it already has, because they were approved without one; people connect again once.

What it does not cover:

- **Passport's device flow.** It issues tokens with no server, which a server with its own sign-in refuses.
- **The rest of your Passport clients.** While any server sets `oauth`, every Passport client of the application, MCP or not, refreshes with every scope its token held rather than a narrower list it asks for, and every approval that names no server shows the consent screen.
:::

`php artisan mcp-bridge:doctor` checks each server's sign-in: the guard defined, `passport.guard` left `null` and the middleware in place.

### One host or many

`laravel/mcp` builds its discovery metadata, the issuer and the authorization server address, from `url('/')`, the host the request arrived on. Leave `mcp.authorization_server` unset and each host advertises itself, which is what an application that serves a tenant per host needs. Set it only when one central server signs everyone in.

## JWT or another guard

Any guard that authenticates the user from the request works for authentication. Point the server at it and list it in `security.guards`:

```php
'servers' => [
    'default' => [
        'middleware' => ['auth:jwt', 'throttle:mcp'],
    ],
],
'security' => [
    'guards' => ['mcp-bridge', 'jwt'],
],
```

For tools that declare a scope, the package asks the user model `tokenCan($scope)`. A guard that cannot answer it is refused for every scoped tool, because the check [fails closed](/guide/security#a-guard-that-cannot-report-abilities-fails-closed). Answer it from the token's claims, here with `tymon/jwt-auth`:

```php
use Illuminate\Support\Str;

class User extends Authenticatable
{
    public function tokenCan(string $ability): bool
    {
        $granted = (array) auth('jwt')->payload()->get('scopes', []);

        return in_array('*', $granted, true)
            || collect($granted)->contains(fn (string $scope): bool => Str::is($scope, $ability));
    }
}
```

## Tell users what to paste

Users need two things: the address of your MCP server and their token. Show them on the screen where they issue the token. The address is your `APP_URL` followed by the server's path, `/mcp` by default.

**Claude Code**

```bash
claude mcp add --transport http your-app https://your-app.com/mcp \
  --header "Authorization: Bearer <their token>"
```

**Cursor, VS Code and other JSON-configured clients**

```json
{
  "mcpServers": {
    "your-app": {
      "type": "http",
      "url": "https://your-app.com/mcp",
      "headers": { "Authorization": "Bearer <their token>" }
    }
  }
}
```

**Codex**

```bash
export YOUR_APP_MCP_TOKEN=<their token>
codex mcp add your-app --url https://your-app.com/mcp --bearer-token-env-var YOUR_APP_MCP_TOKEN
```

**Gemini CLI and GitHub Copilot CLI**

```bash
gemini mcp add --transport http your-app https://your-app.com/mcp \
  --header "Authorization: Bearer <their token>"
```

Copilot takes the same arguments as `copilot mcp add`.

**Claude.ai and ChatGPT**

Add a custom connector with the address `https://your-app.com/mcp`. With OAuth set up, they sign in; otherwise they add the `Authorization` header in the connector settings.

`php artisan mcp-bridge:connect <client> --token=...` prints the exact setup for `claude`, `codex`, `gemini`, `qwen`, `copilot`, `cursor`, `vscode`, `opencode`, `windsurf`, `chatgpt` and `n8n`, and `json` for any other client, which you can copy into your own instructions page.

## What users can see and stop

- **Activity.** The panel's activity page shows every call an agent made as the user, allowed or refused, with secrets redacted. See [activity](/guide/panel#activity).
- **Revoking.** Revoking a token stops the agent at its next request. Revoking a package or Sanctum token also stops the jobs it already queued; a job queued with a Passport token is checked on the account and its abilities only.
- **Kill switch.** You, as the operator, can switch off one tool or everything with `php artisan mcp-bridge:kill`, without a deploy.

## Before you invite users

- Every tool you expose answers to a policy or middleware that knows who the user is.
- Write tools that delete, refund or email are marked destructive, so the agent asks the user to confirm first.
- `php artisan mcp-bridge:lint` passes, and `php artisan mcp-bridge:tools` lists exactly what you meant to expose.
- The token screen tells users how to connect, and where to revoke.
