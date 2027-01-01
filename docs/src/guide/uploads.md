# File uploads

An agent cannot attach a file to a request the way a browser does, and base64 inside a tool's arguments would spend its context on bytes it cannot read and break on anything large. So uploads take two steps: a file is **staged** once and gets an id, then the agent passes that id to whichever tool wants a file.

There are two ways to stage one:

| Tool | Who sends the file | For |
| --- | --- | --- |
| [`upload_file`](#how-it-works) | The agent, as base64 in the call | A small file the agent holds itself. On by default. |
| [`request_upload`](#an-upload-link) | The user, through a link they open, or a shell | Any file, of any size you allow. Off until you switch it on. |

## How it works

1. A route tool whose FormRequest has a `file`, `image`, `mimes`, `mimetypes`, `extensions` or `dimensions` rule, or one of Laravel's `File` rules, gets an input described as "The upload_id of a file uploaded first, never the file itself", marked with the JSON Schema format `mcp-upload`. The rules stay in the description, a size with its unit, so the agent still reads the type and size constraint. A file inside a group, such as `details.scan`, and a list of files, such as `photos.*`, are inputs like any other.
2. The server adds a tool called `upload_file`, taking `name` (with its extension) and `contents` (base64). It returns an `upload_id`, the `name`, the `size` and an `expires_at`.
3. The agent calls the real tool with that id. The package claims the staged file and attaches it to the sub-request where a browser upload would have put it, so **your FormRequest's own rules run unchanged**.

`upload_file` is registered on a server only when a tool on that server takes a file. A tool an agent can see is a tool it will eventually try.

An [action](/sources/action) whose own `rules()`, or the FormRequest its `#[McpInput]` names, ask for a file gets the same input, and the `UploadedFile` in the array it is handed. A [Filament form](/sources/filament-forms#files) takes files in its file fields once you switch them on with `sources.filament.files`. A [model](/sources/model), a [job](/sources/job) and a [command](/sources/command) take none: a model tool leaves out a field that is a file, since it would keep the id as the value.

## An upload link

Most files are on the user's computer, where the agent cannot read them. Switch on the link, and the agent asks for one, gives it to the user, and calls the tool once the file is sent:

```ini
MCP_BRIDGE_UPLOAD_LINK=true
```

or `uploads.link.enabled` in `config/mcp-bridge.php`. The server then adds `request_upload` wherever a tool takes a file. Run `php artisan migrate` first, and `route:cache` again if you cache routes.

A published `config/mcp-bridge.php` without a `link` block under `uploads` does not read the variable. Copy the block from `vendor/kayedspace/laravel-mcp-bridge/config/mcp-bridge.php` first.

1. The agent calls `request_upload` with the `tool` and, when more than one of its inputs takes a file, the `field`. It gets an `upload_id`, a `url`, when the link ends as `expires_at`, the largest file as `max_bytes`, and, when your rules name types, those types as `accept`.
2. The user opens the link and sends the file. An agent with a shell sends it itself, `curl -F "file=@report.pdf" "<url>"`, and reads JSON.
3. The agent calls the tool with the `upload_id`. Before the file has arrived the answer is `MCP_BRIDGE_UPLOAD_PENDING`, and nothing runs.

The file is checked before it is stored, against the tool's own file rules and `uploads.link.max_kb`, so a wrong one is refused on the page and the link waits for another. Your FormRequest checks it again when the tool runs. PHP's `upload_max_filesize` and `post_max_size`, and your web server's own limit on a request, hold as well: raise them for large files. The page names the smallest of the limits it can read.

### Who can send a file

::: warning Whoever holds the link can send the file
The address is signed and is the only secret. It takes one file, ends after `uploads.link.ttl`, and is never written to the audit trail. The page shows the name of the person it was made for and what the file is for, and never shows a file. The file belongs to that person, and it does nothing until their agent calls the tool, which is checked as always.
:::

To take the file only from the person themselves, name the guard they sign in on:

```php
'uploads' => [
    'link' => [
        'enabled' => true,
        'guard' => 'web',
    ],
],
```

Someone who is not signed in is sent where your application sends any guest, and anyone else is refused. Laravel sends a guest to the route named `login`, and answers a bare `401` where there is none. Name another page, such as a panel's own, in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->redirectGuestsTo(fn (Request $request): string => $request->routeIs('mcp-bridge.upload*')
        ? '/admin/login'
        : route('login'));
})
```

A shell has nobody signed in, so the agent is not told of `curl` then.

On a multi-tenant application the page has to know the tenant, so add your tenancy middleware to `uploads.link.middleware`. A link opened in another tenant is refused, and so is one with a guard opened outside any. One with no guard takes its file outside a tenant too, as long as the page stores it on the disk the tenant's tools read. Where tenancy gives each tenant a disk of its own, the page answers `500` before it takes a file, and your log says what to add.

A link stops taking a file when the [kill switch](/guide/operations#the-kill-switch) turns off `request_upload` or the tool the file is for, by name, source, server or all at once, when the `accessMcp` gate no longer lets the person in, and when the person is no longer there.

### Its address and its page

`uploads.link.path`, `domain` and `middleware` say where the page is and what it runs through. `web` is the default, without its CSRF check, which a shell could not pass and the signature stands in for. Add a throttle or your [tenancy middleware](#who-can-send-a-file) there.

The page is one Blade file with no assets, in English and Arabic, light and dark. Publish it to make it yours:

```bash
php artisan vendor:publish --tag=mcp-bridge-upload-page
```

It lands in `resources/views/vendor/mcp-bridge/upload.blade.php`, with what it is given listed at the top. Its words are in `upload.php` of the [published translations](/guide/panel#language-and-direction).

### Files kept elsewhere

A link to a file on another service, such as a shared drive, is not taken: your application would fetch an address an agent chose, from inside your network. A tool that should work with such files takes the address as an input of its own, and your code decides what it may fetch.

## Example

```php
class CourseCoverRequest extends FormRequest
{
    public function rules(): array
    {
        return ['cover' => 'required|file|mimes:png,jpg|max:2048'];
    }
}

class CourseController extends Controller
{
    #[McpTool(description: 'Attach a cover image to a course.')]
    public function cover(CourseCoverRequest $request): JsonResponse
    {
        $file = $request->file('cover');
        // $file->getClientOriginalName() is the name the agent staged it with
    }
}
```

The agent calls `upload_file` with `name` and `contents`, or `request_upload` for a link, then `attach_course_cover` (or whatever the tool is named) with `cover` set to the returned id.

## Ownership and lifetime

A staged file belongs to whoever staged it, on the server it was staged on and in the tenant [`ResolvesTenant`](/guide/multi-tenancy#binding-tokens-to-a-tenant) named then. Claiming checks all three as well as the id, so one agent cannot attach another's upload to its own call by guessing an id. An id that is not the actor's to use there, has expired or was never staged is refused with `MCP_BRIDGE_VALIDATION` on its input, in the same words for each, before anything runs and before anyone is asked to confirm.

A tool that asks for a confirmation names each file in it by its input, name and size, since an id tells the person who agrees nothing.

Files are stored on `uploads.disk` under `mcp-bridge/uploads/`, with a row in `mcp_bridge_uploads`. They expire after `uploads.ttl` (default `24h`). `upload_file` takes at most `uploads.max_kb` (default 10240, so 10 MB) and a link `uploads.link.max_kb`. Expiry stops a file being claimed; it does not delete it. Delete old files and rows:

```bash
php artisan mcp-bridge:prune-uploads
php artisan mcp-bridge:prune-uploads --older-than=12h
```

Schedule it; see [operating in production](/guide/operations#scheduling).

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `uploads.enabled` | `true` | Whether the `upload_file` tool is offered. |
| `uploads.disk` | `local` | The filesystem disk staged files are written to. |
| `uploads.max_kb` | `10240` | Largest file `upload_file` takes, in kilobytes. |
| `uploads.ttl` | `24h` | How long a staged file waits to be used. |
| `uploads.link.enabled` | `false` | Whether the `request_upload` tool is offered. |
| `uploads.link.guard` | `null` | The guard the person must be signed in on to send a file. |
| `uploads.link.ttl` | `30m` | How long a link waits for its file. |
| `uploads.link.max_kb` | `204800` | Largest file a link takes, in kilobytes. |

The rest is in the [configuration reference](/reference/configuration#uploads).

::: warning `upload_file` and `request_upload` are not manifest tools
They are added to the server directly, outside the compiled manifest, so they have no definition to run through `ToolRunner` and declare no scope or ability of their own. `request_upload` answers only for a tool the person can see. Each writes its own audit entry, for a link when it is made and again when its file arrives, carrying the file's name and size and never its bytes or the link's address: a trail that copied every byte an agent sent would be a second place the files are stored rather than a record of them.

Staging a file on its own grants nothing. The upload is useful only to a tool that accepts a file, and that tool is scope-checked and policy-checked as usual, so the receiving tool is where the authority is enforced. What bounds the uploader itself is the server's middleware, the `accessMcp` gate, the kill switch, the size limit and the expiry. If that is not enough for your application, set `uploads.enabled` to `false` and leave `uploads.link.enabled` off.
:::
