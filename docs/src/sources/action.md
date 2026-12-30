# Actions

Action classes (one use case per class) are a shape many Laravel applications already organise their write paths in. This source exposes them as tools without asking for another abstraction.

## What it exposes

Classes under `sources.action.paths` (default `['app/Actions']`) that have a `handle()` or `__invoke()` method. `handle` is preferred when both exist. The source is off by default (`sources.action.enabled`).

## What it needs to be opted in

On the class: `#[McpTool]`, `#[McpScope]` and `#[McpAbility]`. A candidate whose signature cannot be built from JSON is refused with the parameter named, exactly as for [jobs](/sources/job). So is one whose rules cannot be read: the call would be validated by those rules, and an action served without them would run unvalidated.

## Where the schema comes from

- **An action with [`#[McpInput]`](/reference/attributes#mcpinput)** is read from the FormRequest or data object it names. See [a named request](#a-named-request).
- **An action that declares `rules()`** is read from those rules. This is what makes [`lorisleiva/laravel-actions`](https://github.com/lorisleiva/laravel-actions) work without this package depending on it: the rules are the declaration, wherever they came from. Rules describe what an action *accepts*, which is a better description than its signature, which only says what it needs.
- **An action without either** is read from its own signature: typed parameters, defaults, nullability, backed enums and models.
- **Either way, the signature's records and users** are inputs of their own: a model parameter is an id the agent sends, and a user parameter is what the code says it is. See [user parameters](#user-parameters).
- **A parameter typed as a [`spatie/laravel-data`](https://github.com/spatie/laravel-data) object** contributes the object's own validation rules, flat: an agent sees `title` and `status`, not a `data` whose shape it would have to guess. The executor builds the object with `validateAndCreate()`, so the object's rules are what validate the call.

## Example

An action in the shape `lorisleiva/laravel-actions` uses, where `rules()` says what is accepted, `authorize()` says who may and `handle()` does the work:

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

An action with no rules is the signature itself, and its safety is declared:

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

These compile to `publish_course` and `archive_course`: the class name, minus a trailing `Action`.

## A named request

The shape a controller and a Filament action both call, `handle(Model $record, array $data, User $actor)`, names its input with `#[McpInput]`:

```php
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpInput;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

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

The tool's inputs are `course`, the id of the record, and the fields of `UpdateCourseRequest`. `$data` receives the validated fields, and `$actor` the caller. The request's rules are read when the manifest compiles, against a blank `Course`, as [rules that need request state](/concepts/schema#rules-that-need-request-state) describes.

It is accepted only when the method has exactly one `array` parameter, to receive the input, and no field of the request is named like a parameter of the method, where one name would mean two things. A request whose rules read as none, or cannot be read, refuses the action.

An action with its own `rules()` and one `array` parameter that no rule names receives its validated input the same way; otherwise the validated fields are passed to the parameters of the same names.

## User parameters

A parameter typed as the `Authenticatable` interface is the caller, always, and is not an input.

A parameter typed as an Eloquent model that implements `Authenticatable` could be the caller or someone the agent names, and only the code can say which, so the action is refused until it does:

- `#[McpParam('actor', fromAuth: true)]` passes the caller itself. The field is hidden, whatever the agent sends for it is ignored, and a caller that is not an instance of the declared class is refused (`MCP_BRIDGE_FORBIDDEN`). A name listed in `security.fill_from_auth` counts as `fromAuth: true`.
- `#[McpParam('assignee', fromAuth: false)]` makes it an id the agent sends, looked up like any other record.

This holds whether the input comes from the signature, `rules()` or `#[McpInput]`, and the same rule applies to [jobs](/sources/job). Route tools are exempt: a controller's user parameter is a route-bound record under the route's own authorisation.

## How it runs

`ActionExecutor` runs the action the way your own code does:

1. Resolve the records and users of the signature: a model from the id the agent sent, a user from the caller. A record that does not exist is a not-found (`MCP_BRIDGE_NOT_FOUND`); a required one the agent did not send is a validation error, never a blank model; a nullable one is `null`.
2. Validate the arguments. With `#[McpInput]`, a FormRequest is built on a request carrying the arguments, with the caller as its user and the records on its route, and validates itself as over HTTP: its `authorize()`, `rules()` and hooks run; a data object runs its own validation. Otherwise the action's own `rules()` are called on the instance about to run, and rules that throw refuse the call rather than run it unvalidated. Keys the rules do not mention are **dropped**, because an action's rules are its statement of what it accepts. A failure becomes a field-by-field validation error. A parameter typed as a data object is then built from the arguments with its own `validateAndCreate()`, which validates the same way.
3. Call the action's own `authorize()` through the container, with the records. A `false` answer is a refusal (`MCP_BRIDGE_FORBIDDEN`). It is called rather than reimplemented, so an action behaves for an agent exactly as it does elsewhere, and an action package this one has never heard of gets the same treatment.
4. Call `handle()` or `__invoke()` through the container with the validated arguments and the records, as the actor.

Return an array, and it is shaped like any other output, with every model, collection or data object inside it as the JSON it becomes. A text or a number is answered as it is. An object returned by itself, such as a model or a resource, answers only that the call succeeded: put it in an array, `['course' => $course]`, to send it.

## Safety

An action is not destructive by default. It is a use case, so what it does is as opaque as a job, the declaration decides, and nothing is inferred from the class name. Declare `#[IsDestructive]` for confirmation.

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `sources.action.enabled` | `false` | Switch the source on. |
| `sources.action.paths` | `['app/Actions']` | Where classes are scanned. |

The shipped `ops` server lists `action` among its sources, so action tools land on `/mcp/ops`, behind `auth:mcp-bridge`. Set `sources.action.server` to place them elsewhere; the full order is in [where a tool lands](/guide/servers-and-modules#where-a-tool-lands).
