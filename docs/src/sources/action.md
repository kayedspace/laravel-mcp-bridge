# Actions

An action class, one use case per class, becomes a tool. Its own rules validate the call and its own `authorize()` allows it.

## Declare an action

Put three attributes on the class:

```php
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

#[McpTool(description: 'Publish a course.')]
#[McpScope('courses:write')]
#[McpAbility('publish-courses')]
class PublishCourse
{
    public function rules(): array
    {
        return [
            'course_id' => 'required|integer|min:1',
            'announce' => 'boolean',
            'note' => 'nullable|string|max:120',
        ];
    }

    public function authorize(): bool
    {
        return true;
    }

    public function handle(int $course_id, bool $announce = false, ?string $note = null): array
    {
        return ['id' => $course_id, 'announced' => $announce, 'note' => $note];
    }
}
```

Then switch the source on, since it is off by default:

```php
// config/mcp-bridge.php
'sources' => [
    'action' => [
        'enabled' => true,
        'paths' => ['app/Actions'],
    ],
],
```

The agent now has `publish_course` on the `ops` server: the class name, less a trailing `Action`. The method is `handle()`, or `__invoke()` where there is none.

The attributes are the only way to opt an action in. A package's class cannot carry them: extend it in a class of your own under `paths`.

### Settings, on the class or in configuration

| Setting | On the action | In configuration |
| --- | --- | --- |
| Name, title, description | `#[McpTool(name:, title:, description:)]` | None. Left out, they come from the class name |
| Who may call it | `#[McpScope]`, `#[McpAbility]`, and its own `authorize()` | None |
| The rules of its input | `rules()`, or `#[McpInput(UpdateCourseRequest::class)]` | None |
| Whose user a parameter is | `#[McpParam('actor', fromAuth: true)]` | `security.fill_from_auth`, by name, for every tool |
| Confirmation | `#[IsDestructive]`, `#[McpConfirm('Archive it?')]` | `confirm` in [its entry](/reference/configuration#classes) |
| Rate limit | `#[McpRateLimit(10)]` | `sources.action.rate_limit`, or `rate_limit` in [its entry](/reference/configuration#classes) |
| How long to expect | `#[McpTimeout(120)]` | `sources.action.timeout` |
| Server | `#[McpGroup('catalogue')]`, for a server whose `groups` claims it | `sources.action.server` |
| Keys left out of the answer | `#[McpOutput(withhold:)]` | `security.withhold`, for every tool |
| Never served | `#[McpIgnore]` | `exclude` in [its entry](/reference/configuration#classes) |

An attribute beats the source's setting. An entry under [`classes`](/reference/configuration#classes) holds one class back without touching its code, and never serves one:

```php
// config/mcp-bridge.php
'classes' => [
    App\Actions\ArchiveCourse::class => ['confirm' => 'Archive it?', 'rate_limit' => '10/hour'],
],
```

## Inputs

They come from the first of these the action has:

1. **`#[McpInput]`**: the fields of the FormRequest or data object it names. See [a named request](#a-named-request).
2. **`rules()`**: the fields those rules name. This is how [`lorisleiva/laravel-actions`](https://github.com/lorisleiva/laravel-actions) classes work.
3. **The signature**: typed parameters, defaults, nullability, backed enums.

A model parameter is an id the agent sends in all three. A [`spatie/laravel-data`](https://github.com/spatie/laravel-data) parameter gives the fields of its own rules, flat, and the action receives the object, built with `validateAndCreate()`.

An action without rules is its signature:

```php
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[McpTool(description: 'Archive a course, with an optional reason.')]
#[McpScope('courses:write')]
#[McpAbility('publish-courses')]
#[IsDestructive]
class ArchiveCourse
{
    public function __invoke(int $courseId, ?string $reason = null): array
    {
        return ['id' => $courseId, 'reason' => $reason];
    }
}
```

An action is refused when the manifest compiles if JSON cannot fill one of its parameters, or if its rules cannot be read, since it would then run unvalidated.

### A named request

For the shape a controller and a Filament action both call, name the request that validates the array:

```php
use KayedSpace\McpBridge\Attributes\McpInput;
use KayedSpace\McpBridge\Attributes\McpParam;

#[McpTool(description: 'Rename a course.')]
#[McpScope('courses:write')]
#[McpAbility('publish-courses')]
#[McpInput(UpdateCourseRequest::class)]
#[McpParam('actor', fromAuth: true)]
class RenameCourse
{
    public function handle(Course $course, array $data, User $actor): Course
    {
        // ...
    }
}
```

The tool takes `course`, a record's id, and the fields of `UpdateCourseRequest`. `$data` receives the validated fields, and `$actor` the caller. The rules are read against a blank `Course`, as [rules that need request state](/concepts/schema#rules-that-need-request-state) describes.

It needs exactly one `array` parameter, and no field of the request may share a name with a parameter. A request whose rules read as none, or cannot be read, refuses the action.

An action with its own `rules()` and one `array` parameter that no rule names receives its validated input there too. Otherwise each validated field goes to the parameter of its name.

### User parameters

A parameter typed as the `Authenticatable` interface is the caller, and is not an input.

One typed as a user model could be the caller or somebody the agent names. The action is refused until it says which:

- `#[McpParam('actor', fromAuth: true)]` is the caller. It is no input, what an agent sends for it is ignored, and a caller of another class is refused with `MCP_BRIDGE_FORBIDDEN`. A name in `security.fill_from_auth` counts as this.
- `#[McpParam('assignee', fromAuth: false)]` is an id the agent sends.

[Jobs](/sources/job) follow the same rule. Routes do not: a controller's user parameter is a record of the route, under the route's own authorisation.

## What a call does

1. **Finds the records.** A record that does not exist answers `MCP_BRIDGE_NOT_FOUND`. A required one the agent left out is a validation error, never a blank model.
2. **Validates.** A FormRequest runs whole, `authorize()` and hooks included, with the caller as its user and the records on its route. The action's own `rules()` are called on the instance about to run, and rules that throw refuse the call. Fields no rule mentions are **dropped**.
3. **Asks `authorize()`**, with the records. `false` answers `MCP_BRIDGE_FORBIDDEN`.
4. **Calls the method** through the container, as the actor.

Return an array: every model, collection or data object in it is sent as its JSON. A text or a number is sent as it is. A model or a resource returned by itself answers only that the call succeeded, so wrap it: `['course' => $course]`.

## Safety

An action is **not** destructive by default, and nothing is read from its name. Mark one that destroys data `#[IsDestructive]`, and it asks for [confirmation](/guide/security#destructive-calls-and-confirmation).

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `sources.action.enabled` | `false` | Switch the source on. |
| `sources.action.paths` | `['app/Actions']` | Where classes are scanned. |
| `sources.action.server` | none | The server these tools are served from. Unset, it is `ops`, which [lists the source](/guide/servers-and-modules#where-a-tool-lands). |
| `sources.action.rate_limit` | none | The limit of an action without `#[McpRateLimit]`, such as `30/minute`. Compile time. |
