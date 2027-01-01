# OpenAPI documents

This source turns the operations of an OpenAPI 3 document into tools, for an API your application calls rather than serves: a billing provider, a sibling service, a vendor. An agent uses your endpoint and your token, and never learns the API's credential.

## Declare a document

An operation has no PHP class to carry an attribute, so everything is configuration:

```php
// config/mcp-bridge.php
'sources' => [
    'openapi' => [
        'enabled' => true,
        'documents' => [
            'billing' => [
                'spec' => storage_path('openapi/billing.json'),
                'base_url' => env('BILLING_API_URL'),
                'token' => env('BILLING_API_TOKEN'),
                'scopes' => ['billing:read'],
                'abilities' => ['use-billing'],
                'only' => ['*'],
                'except' => ['voidInvoice'],
                'prefix' => 'billing',
            ],
        ],
    ],
],
```

A document with `listInvoices`, `getInvoice` and `voidInvoice` gives the agent `billing_list_invoices` and `billing_get_invoice` on the `ops` server. An operation without an `operationId` is named from its method and path, as a route without a name is.

| Document key | Meaning |
| --- | --- |
| `spec` | A file path or a URL, in JSON or, with `symfony/yaml` installed, YAML. Required. |
| `base_url` | Where the paths live. Defaults to the document's first `servers` entry; one or the other is needed to call anything. |
| `token` | Sent as a bearer token. |
| `headers` | Extra headers, as a name to value map. |
| `timeout` | Request timeout in seconds. Defaults to `sources.openapi.timeout`, and to `30` when that is unset. |
| `scopes`, `abilities` | What an actor of **this** application needs to call its operations. Required: a document without both is refused. |
| `only`, `except` | `operationId`s, or `METHOD /path` entries such as `DELETE /invoices/{id}`. `only` is an allowlist: `*`, or leaving it out, exposes every operation, and an empty list none. `except` takes away from it, and `*` in it takes everything. |
| `prefix` | Prepended to every name, snake-cased. Defaults to the document key. An empty string means no prefix. |

The document is read when the manifest compiles. One that cannot be read then gives no tools, and the rest of the build goes on.

## The schema comes from the document

| Part of the operation | Becomes |
| --- | --- |
| A `path` parameter | A required input. Parameters declared on the path item apply to every operation under it. |
| A `query` parameter | An input, required when the document says so, with its type, enum, format, bounds and description. |
| The `application/json` request body | Inputs for its properties, nested objects flattened to dotted paths and arrays typed by their items. |
| A `header` or `cookie` parameter | Nothing. |

References inside the document (`$ref: '#/components/...'`) are resolved, and `allOf` is folded into one object.

Two kinds of operation are refused:

- **One whose body is not `application/json`**, such as a form or a file upload. The refusal names the media types the document offers.
- **One whose path needs a parameter `security.fill_from_auth` hides**, `user_id` or `created_by` by default. That name is a person of this application, whom the API does not know. To let agents send it, take the name off the list, and hide it on your own tools with `#[McpParam(fromAuth: true)]`.

## What a call does

- **Your gate runs first.** Scopes, abilities, the rate limit, the kill switch and the audit trail apply as to any tool.
- **The API sees your application, never the person.** The request carries the configured token and headers, `X-Request-Id` and `X-Mcp-Tool`.
- **A path value is encoded, slashes included.** One that is missing, empty or has a `.` or `..` segment answers `MCP_BRIDGE_VALIDATION`, and nothing is sent: it would name another path of the API.
- **The status comes back as the API gave it**, so a `404` or a `422` is mapped as a route's is. An API that cannot be reached answers `MCP_BRIDGE_REMOTE_UNAVAILABLE` (HTTP 502), and one that answers something other than JSON `MCP_BRIDGE_NON_JSON`.

## Safety

The verb decides, as for a route: `GET` only reads, `PUT` is idempotent, `DELETE` is destructive and asks for [confirmation](/guide/security#destructive-calls-and-confirmation) by default. Anything else is a plain write.

A `POST` that destroys data is not seen as destructive, and a document cannot say so. Keep it out with `except`, or accept that nobody is asked.

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `sources.openapi.enabled` | `false` | Switch the source on. |
| `sources.openapi.documents` | `[]` | Documents, keyed by name. |
| `sources.openapi.timeout` | none | Request timeout for a document that sets none. |
| `sources.openapi.server` | none | The server these tools are served from. Unset, it is `ops`. To move one document, list its key in a server's `groups`: see [where a tool lands](/guide/servers-and-modules#where-a-tool-lands). |
| `sources.openapi.rate_limit` | none | The limit per actor and tool, such as `30/minute`. Compile time. |
