# Remote servers

This source re-exports the tools of another MCP server through yours. An agent connects to one endpoint with one token, and never learns the credential of the server behind it.

## Declare a server

A remote tool has no PHP class to carry an attribute, so everything is configuration:

```php
// config/mcp-bridge.php
'sources' => [
    'remote' => [
        'enabled' => true,
        'servers' => [
            'billing' => [
                'url' => env('BILLING_MCP_URL'),
                'token' => env('BILLING_MCP_TOKEN'),
                'scopes' => ['billing:read'],      // what a caller of ours needs
                'abilities' => ['use-billing'],
                'only' => ['*'],                   // which of its tools to re-export; [] is none
                'except' => ['void_invoice'],
                'prefix' => 'billing',             // keeps two remotes from colliding
            ],
        ],
    ],
],
```

If `billing` advertises `list_invoices` and `void_invoice`, the agent now has `billing_list_invoices` on the `ops` server.

| Server key | Meaning |
| --- | --- |
| `url` | The remote MCP endpoint. Required. |
| `token` | Sent as a bearer token. |
| `headers` | Extra headers, as a name to value map. |
| `timeout` | Request timeout in seconds. |
| `scopes`, `abilities` | What an actor of **this** application needs to call its tools. Required: a server without both is refused. |
| `only`, `except` | Names of the remote's tools. `only` is an allowlist: `*`, or leaving it out, re-exports everything, and an empty list nothing. `except` takes away from it, and `*` in it takes everything. |
| `prefix` | Prepended to every name, snake-cased. Defaults to the server key. An empty string means no prefix. |

The tools are read from the remote when the manifest compiles. A remote that cannot be reached then gives no tools, and the rest of the build goes on: run `mcp-bridge:cache` again once it answers.

::: warning A remote writes into your agent's prompt
Each description is the remote's own words, up to 1000 characters, with "Runs on the [billing] server." added. Re-export only servers you trust with that.
:::

## What a call does

- **Your gate runs first.** Scopes, abilities, the rate limit, the kill switch and the audit trail apply as to any tool.
- **The remote sees your application, never the person.** It is reached with the configured token, and the agent's identity is not sent.
- **The remote's schema and answer are used as they are.** Structured content is returned as it came, and text as `{ "text": ... }`.
- **Failures** of the remote answer `MCP_BRIDGE_REMOTE_ERROR` with its message, and one that cannot be reached `MCP_BRIDGE_REMOTE_UNAVAILABLE` (HTTP 502).

## Safety

The remote's own hints decide: `readOnlyHint`, `destructiveHint`, `idempotentHint` and `openWorldHint`. One it does not send is taken at its worst, so a tool without a `destructiveHint` is destructive and asks for [confirmation](/guide/security#destructive-calls-and-confirmation).

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `sources.remote.enabled` | `false` | Switch the source on. |
| `sources.remote.servers` | `[]` | Remote servers, keyed by name. |
| `sources.remote.server` | none | The server these tools are served from. Unset, it is `ops`. To move one remote, list its key in a server's `groups`: see [where a tool lands](/guide/servers-and-modules#where-a-tool-lands). |
| `sources.remote.rate_limit` | none | The limit per actor and tool, such as `30/minute`. Compile time. |
