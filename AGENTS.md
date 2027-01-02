# kayedspace/laravel-mcp-bridge

A Laravel package that turns what an application already declares (routes,
Artisan commands, jobs, actions, models) into MCP tools for AI agents, on top
of the official `laravel/mcp` package.

Read this before changing anything here. What you need to work safely is in
this file, in `tests/ArchTest.php`, and in the comments, which say why rather
than what.

## Quick commands

| Command | What it does |
| --- | --- |
| `composer test` | The whole gate: PHPStan at max, Pint in check mode, the suite. Same as CI |
| `composer analyse` | PHPStan at max level over `src` and `database` |
| `composer lint` | Pint, fixing. `composer lint:check` reports instead |
| `composer test:unit` | Pest alone, in random order |
| `composer serve` | The workbench app, with a live `/mcp` endpoint to point a client at |
| `composer build` | Rebuild the workbench database and assets |

Run `composer test` before you believe a change works. Between edits, run only
the affected test file.

## How this package is put together

A call goes through the same sequence whatever it came from, and each step is
one object:

1. **Discovery.** A `Source` finds candidates. There are nine: `route`,
   `command`, `job`, `action`, `model`, `filament`, `resource`, `remote`,
   `openapi`. They never decide whether a call is allowed and never shape
   their own output.
2. **Schema.** Layers merge into one `InputSchema`, later layers winning per
   field: route parameters, validation rules, API documentation attributes,
   the allowed query of a list endpoint, this package's own attributes, then
   config. `JsonSchemaCompiler` turns the result into `Illuminate\JsonSchema`
   types as the very last step.
3. **Compilation.** `ManifestCompiler` names, authorises, limits and groups
   each candidate once, at build time, into a `ToolDefinition`.
4. **Running.** `ToolRunner` is the one path: authorize, execute through the
   source, shape, record. A connected client, `mcp-bridge:call` and the
   testing helpers all go through it, and none of them may skip it.

## Conventions this repository keeps

- `declare(strict_types=1)` everywhere. `tests/ArchTest.php` enforces this and
  several other rules; read it before wondering whether something is allowed.
- One name per concept, the technical one, renamed everywhere in one pass.
- Before writing a class: does a package do it, does the framework do it, does
  the platform do it, is it a few lines at the call site. Only then your own
  class, and say in a comment what gap it fills.
- Comments say **why**, never what. The diff already says what.
- Never shadow another package's vocabulary. Consume `dedoc/scramble` and
  `laravel/mcp` attributes by their fully qualified names; declare our own
  only for concepts nobody else declares.
- An attribute that nothing checks is worse than no attribute. If you add one,
  add the thing that reads it in the same change.
- Never test what Laravel or a dependency guarantees. Test this package's own
  logic.

## The rule that matters most

Every tool is something an agent can reach into an application with, so
exposure is opt-in and authority is explicit:

- Only HTTP routes follow the configured `mode`, because a route arrives
  wrapped in middleware, a guard and usually a policy, and a tool call
  inherits all of it.
- Every other source is opt-in per item in every mode, and must declare both
  `#[McpScope]` and `#[McpAbility]`. Model tools additionally need a policy
  with a method for the operation. The one source-level opt-in is Filament's
  `expose = all`, which an application sets on purpose: every tool it serves
  still needs a configured scope for its kind and an ability with an answer
  behind it (a model policy method, or with `authority = resource` the
  resource's own check), and is refused without either. A list of a record's
  related records needs that answer for both ends: who may read orders has
  not been given leave to read what is written about them. So does any tool
  of a nested resource, for every parent.
- A tool of a nested Filament resource takes the key of each parent as a
  required input, and a call without a parent this person may see is not
  found. It never answers with the records of every parent.
- Scopes and abilities are checked when listing **and** again when calling,
  because hiding a tool is not enforcement.
- A guard that cannot report token abilities fails closed.
- A Filament form field that is a secret (`password()`, or named by
  `security.redact`, or by `security.withhold` itself or with a name above it)
  is never an input unless its entry names it in `accept_secrets`, because
  whatever an agent types passes through the company that runs it. It is
  refused at compile and again on every call, and what an agent sent for one
  the entry accepts, or the form refuses, is masked in the audit trail.
- A file reaches a tool only as an upload's id, checked against its owner,
  its server and its end on every call and refused before the tool runs. An
  upload link takes one file at an address whose signature is the secret, so
  the address is never written down. Filament's file fields are inputs only
  where `sources.filament.files` says so, asked again on every call. A file
  field holds what the form held and files this package was sent, never a
  text an agent wrote, since Filament saves a text there as a path. One that
  was sent no file is left alone: neither its column nor what it saves
  through a relationship is written.
- What an agent may fill in a Filament form is asked of the form as it stands
  once its answers and their hooks are in, of every field wherever the form
  has it, never of the compiled input alone: an answer can bring a file or a
  secret into the form, close a field or open one. A value no agent fills in
  a list's item is taken back only with the item that had it, once.
- A form filled for its confirmation runs no `afterStateUpdated()`: a hook is
  the application's code and can write, and nobody has agreed yet. It refuses
  only what no agent may send, and what else it holds is judged by the call.
- What a Filament form holds is answered only where `read_form` says so, by
  the tool that changes it, to who may call that tool, and for the fields an
  agent may fill there. A secret is not in it, whatever `accept_secrets`
  takes, nor is a withheld field or a file, and a list with one in its items
  is left out whole. No value is cut: one sent back short would take the
  rest out.
- A Filament column or entry a `hidden()` or `visible()` closure decides is a
  field, asked on every call as the actor, of the record and on the page
  Filament would ask it on. What the closure hides, or fails to answer, is
  not sent, in an answer or a confirmation's preview, and a list asked for it
  by name is refused. Nothing the build saw stands in for that answer.
- A Filament tool is listed only for someone its panel lets in, and a panel
  with tenancy is refused unless its own entry under `sources.filament.panel`
  says `tenancy`. A call then runs inside the tenant `ResolvesTenant` names,
  found by its key, for a person the tenant lets in. The tenant is never an
  input, and a call with no tenant it may run in is refused when listing and
  again when calling, because Filament's scope filters nothing while no
  tenant is set.

If a change makes any of those weaker, it needs a reason in the commit
message. Weakening an exposure default is the one change in this package that
cannot be quiet.

## Attributes and configuration say the same things

Every per-tool knob that exists in configuration is also an attribute on the
code it concerns, and every attribute is read by something; the lint reports
one that is not (`MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE`). Precedence is one rule:
an attribute beats a source-level or global default in configuration, and a
per-route entry under `routes` beats both, because it exists to change one
tool without touching its code. So does a class's entry under `classes`, for a
command, a job, an action or a model, which takes only `exclude`, `confirm`
and `rate_limit`: what opts such a class in, and its authority, stay on the
class. A group a server claims places a tool before the source's server or
the module's does.

A Filament resource's entries are the one place an entry adds to its
attributes rather than beating them, as a route's lists and `confirm` do:
the lists add up, either one excludes or asks for a confirmation, and the
entry's rate limit wins. An action is usually a closure with no class of its
own to carry an attribute, so it is declared with `#[McpAction]` on the class
that has its button, a page or a relation manager, or on the resource class,
keyed there as its entry is. A relation manager, or a page that manages
related records, is a class, so the list of what it shows is declared on it,
with the attributes a resource takes; an action never borrows the authority
they give the list.

Exempt, on purpose: remote and OpenAPI settings (no PHP code to carry an
attribute), a Filament panel's own entry under `sources.filament.panel`
(`expose`, `authority`, `scopes`, `rate_limit`, `confirm_changes`, `files`,
`read_forms`, `prefix`, `group` and `tenancy` are the source's defaults said for one
panel, and a tool's attribute or entry still beats them), a Filament resource's `panel` (the
panel is where the resource is found) and `preview`, `allow_denied`, `accept_secrets`,
`discovery.include`, `discovery.exclude` and `sources.command.deny`
(allowlists and escape hatches are not liftable from the code they keep
out), and `sources.model.operations`, which an attribute can narrow and
never widen.

## Local skills

- `.agents/skills/add-a-source/SKILL.md`: adding a new kind of tool source,
  which is the package's main extension point.
- `.agents/skills/package-release/SKILL.md`: cutting a release.
- `.agents/skills/documentation/SKILL.md`: the documentation site, including the
  checklist that keeps it from falling behind the code.

## What ships, and what does not

`.gitattributes` decides. Tests, CI, the workbench and the design documents
are `export-ignore`d, so a `composer require` downloads `src`, `config`,
`database` and `resources` only. If you add a development-only directory, add
it there too.
