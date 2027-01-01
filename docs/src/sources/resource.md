# Resources

This source serves read-only facts about the application as MCP resources, not tools. An agent that can read the whole API surface can tell "this application cannot do that" from "that is not exposed to me".

It is on by default, for the two resources that name only what the caller may already use.

## Choose what to serve

Resources are chosen by name in configuration. There is no class behind them to carry an attribute:

```php
// config/mcp-bridge.php
'sources' => [
    'resource' => [
        'enabled' => true,
        'expose' => ['routes', 'schema', 'schedule'],
        'scopes' => ['*'],
    ],
],
```

| Name | URI | Contents | On by default |
| --- | --- | --- | --- |
| `routes` | `app://routes` | Every route the [discovery filter](/sources/route#what-it-exposes) lets through: method, URI, route name, and the caller's tool for it on this server, or `null`. Never the controller behind it. | Yes |
| `schema` | `app://schema` | Every tool the caller has on this server: name, source, module, target, description, safety, scopes, whether it confirms, and its inputs. | Yes |
| `schedule` | `app://schedule` | The scheduler's events: description, cron expression, timezone, `without_overlapping`, `on_one_server`. | No |
| `config` | `app://config` | A fixed summary: name, environment, locale, fallback locale, timezone, currency (if Cashier configures one), Laravel and PHP versions. Never a dump of `config()`. | No |
| `records` | `app://records/{tool}/{id}` | One record, read through the model `get` tool named in the URI. | No |

- `routes` and `schema` name a tool only where the caller's own tool list would: scopes, abilities, the `accessMcp` gate, the panel and the kill switch are all asked. A route whose tool the caller may not see looks like one that is no tool.
- `schema` leaves out hidden inputs, those of `security.fill_from_auth` and of a hidden `#[McpParam]`.

A server offers the first four when its `sources` lists `resource`. The shipped `default` server does, and `ops` does not.

Your own `laravel/mcp` `Resource` classes are not part of this source. List them under [`servers.<key>.resources`](/guide/servers-and-modules#next-to-an-existing-laravel-mcp-setup).

## Reading one record

With `records` exposed, a client can attach a record to a conversation: `app://records/model_get_course/12` reads course 12 through the `model_get_course` tool. Every server that carries a model `get` tool offers it, whatever its `sources` says, so with the shipped configuration it is on `ops`.

Two checks run, in this order:

1. **The resource scopes**, as for every resource.
2. **The tool's own gate.** The read runs the tool as a call does: its scope and ability, the model's policy, the shaping and the audit entry. Who cannot call the tool cannot read through it.

A URI that names anything but a model `get` tool of this server, or an id that does not exist, answers with an error that says so.

## Who may read them

`sources.resource.scopes` is one list for all five. A token must hold every scope in it:

- `['*']`, the shipped value, lets any authenticated caller read them.
- `['ops:read']` limits them to tokens with that scope.
- `[]` grants nobody.

It is checked when resources are listed and again when one is read. No ability is asked, except the tool's own for `records`. See the [security page](/guide/security).

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `sources.resource.enabled` | `true` | Switch resources off for every server. Call time. |
| `sources.resource.expose` | `['routes', 'schema']` | Which of `routes`, `schema`, `schedule`, `config`, `records` are served. `*` is all five, and an empty list is none. Call time. |
| `sources.resource.scopes` | `['*']` | Scopes a token must hold to list or read the resources. `*` is any authenticated caller, and an empty list grants nobody. Call time. |
| `servers.<key>.sources` | `default` lists `resource` | Whether that server offers the first four. `records` follows the model `get` tools instead. Call time. |
