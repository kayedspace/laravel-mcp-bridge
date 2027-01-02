# Filament forms

An [action](/sources/filament-actions) that is served takes one input per field of its form, and so do a create page and an edit page. This page says what each field takes, what a call changes, and what an agent can never send.

These settings decide what of a form an agent fills, and whether it can read the rest of what the form holds:

| To | On the resource | In configuration |
| --- | --- | --- |
| Keep a field from every form of the resource | `#[McpParam('status', withhold: true)]` | `withhold_input` of the resource's entry |
| Keep a field from one action's form | `#[McpAction('edit:save', withholdInput: ['status'], ...)]` | `withhold_input` of the action's entry |
| Let an agent [read the form](#read-a-form) | `#[McpAction('edit:save', readForm: true, ...)]` | `read_form` of the action's entry, or `read_forms` for every form |
| Take a field although it is a secret | None | `accept_secrets` of the action's entry |
| Take files | None | `sources.filament.files`, or the [panel's](/sources/filament-panels#settings-of-one-panel) |

## What each field takes

Fields, labels and validation rules are read when the manifest compiles:

| A field that is | Is |
| --- | --- |
| A toggle or a checkbox | A boolean |
| A select, radio or toggle buttons with its options written down | One of those. Options a closure works out are [asked for](#ask-for-the-choices-of-a-field) |
| A multiple select, `CheckboxList` or `TagsInput` | A list of strings |
| A date picker | A date, `2027-01-04` |
| A time picker | A clock time, `2027-01-04T09:30:00` or `09:30`, in the [panel's zone](#times) |
| A `Repeater` | A list of objects, or of values for a `simple()` one |
| A `Builder` | A list of blocks, each with its `type` and `data` |
| A group: `statePath('address')`, or `name.en` and `name.ar` | An object, described by its layout's label |
| Shown only when another answer asks for it | An input that is not marked required. The description says it is asked for under some conditions |
| Disabled or read-only by a closure | An input whose description says so |
| `Hidden`, or disabled or read-only for every record | No input. The form keeps its own value |
| Added by a closure only once another answer or a file is there, such as the columns an `ImportAction` asks to match | No input: it is not there when the manifest compiles |

The description is the field's label, its helper text when that is plain text, and what the panel does with it. Words a closure works out from the record are left out. A rule the schema cannot say is put in words, such as "it must not be taken already" for `Rule::unique()`, or "further checks run when it is sent" for a closure. Filament's own validation decides on the call.

### Limits

A limit that is written down is in the schema: `maxLength(50)`, `maxValue(1000)`, `required()`. One a closure works out, such as `maxValue(fn (Order $record) => $record->balance)`, is not: the description says it depends on the record or the other answers, and Filament checks it on the call.

- A closure that asks only for `$operation`, such as `required(fn (string $operation) => $operation === 'create')`, is kept: the tool's page answers it.
- A date given as an object, such as `minDate(now())`, is left out, since it would be the day of the build. One written as a string is kept.
- Options written in the code are those of the day the manifest was built. Give choices that follow the date as a closure.

### Times

A form reads a time as a clock time in the zone Filament applies, whatever offset is sent with it: `09:00` for a form in `Africa/Cairo` is stored as `07:00` UTC in winter. The description names a zone only when the picker fixes it with `timezone('Africa/Cairo')`. One worked out per person or per record is named in the answer and in a confirmation, as `time_zones`, keyed by field.

## What an answer changes

A call changes the fields it sends and no other, as a person does who opens the form, changes a field and saves:

```json
{"id": 7, "title": "Taxi", "address": {"city": "Cairo"}}
```

| Sent | Result |
| --- | --- |
| A group of fields | Opened at every level. The city changes, and the street stays as it is saved, or as its default on a create page |
| A value | What the form shows, not what the database keeps: a price stored in cents and shown in pounds is sent in pounds. An agent can [read the form](#read-a-form) to see it |
| The value a field has already | Nothing changes and its `afterStateUpdated()` does not run, as in a browser. So what was read can be sent back, hidden and disabled fields included, but for what no tool shows. A field another answer of the same call hides or disables is the exception: it is refused, since what it held would be lost |
| A field the form does not show for these answers | Refused by name. Send the answer that shows it in the same call, in any order. An empty one in a list's item is let through |
| A name the form does not have, a `Hidden` field, or one that is disabled or read-only for this record | Refused by name |
| A field that an answer brings into the form | Taken, and held to the same rules as any other |
| A list | [Replaces the whole list](#lists) |

### Lists

A list is replaced whole: a multiple select, a `CheckboxList`, a `TagsInput`, a `KeyValue`, a `Repeater` or a `Builder`. `[]` empties it. So [read the form](#read-a-form), or the record, first, change what should change, and send every item.

```json
{"id": 7, "lines": [{"name": "Taxi", "price": "120"}, {"name": "Parking", "price": "30"}]}
```

- **Each item is sent whole.** A field left out of one is as on a new item: empty, or its default. One of a group in it too, so send `name.ar` with `name.en`.
- **An item of a `simple()` repeater** is the value alone, or keyed by its field.
- **`null` for a whole group is refused, and for a `Repeater` or `Builder` that has items or is in a new item**, so nothing is emptied by the way. Leave it out instead. Inside an item send it as it was read, since what is left out of an item is emptied.
- **A `Repeater` with `relationship()`** makes the rows it is sent when the record has none. Once it has some, the list is refused: its items carry no key, and replacing them would delete the rows. Change those rows with the actions of a relation manager.

**The list's buttons hold for an agent too.** With `addable(false)`, `deletable(false)` or `reorderable(false)`, a list with more items, with fewer or in another order is refused by name, and so is more of a block than its `maxItems()`. The items that are there can still be changed.

| Detail of the buttons | Behaviour |
| --- | --- |
| Items with no value of their own, in another order where none can be moved | Taken: each counts as typed over in its place, and its hooks run |
| A block of another type in the place of one | One deleted and one added |
| A button a closure decides | Asked with the number of items, the values in them that no agent fills, and the answers outside the list. What a person could change in an item first stops nobody |
| A list inside an item | Held to its own buttons when it is known which saved item that is |

### What no agent fills in an item

An item can hold values an agent never fills: a `Hidden` key, a disabled price, or what the form has no field for, such as a reference an import wrote or a key the page adds in `mutateFormDataBeforeFill()`. The list's description names the fields among them. Such a value stays with **its own item**, and a list that would lose one is refused.

A list carries no row ids, so which saved item one that is sent is has to be told, and it is never guessed:

| An item sent | Is |
| --- | --- |
| With a value no new item could have, such as its key | The saved item that has it, renamed or moved as you like. It keeps its other values |
| As it was read | That item, with those values or without them. |
| Where the list's buttons leave nothing else it could be | The one that is left: with no adding, deleting or moving, each is the one in its place |
| With only a value a person could have typed | Not told by that |

So let the agent [read the form](#read-a-form), which gives each item with those fields, or have the tool that reads the record **show** them. The agent then sends every item as it read it, with its changes to the other fields. An item without a key whose own value no tool shows can be sent back as it was read, and not changed.

| Refused | Instead |
| --- | --- |
| A saved item with values of its own, in it or in a list it holds, is missing, and one that was sent could be it or a new one | Send the item as it was read, or make the two changes in two calls: one that leaves the old item out, one that adds the new one |
| A value no saved item has, values of two items in one, or one item sent twice | Send each with its own |
| A value under a name of `security.redact`, of `security.withhold` or of the resource's `withhold` | Leave it out. It stays with the item, and a right guess is answered as a wrong one |
| An item sent without a key the page adds to each one and only the page needs | Work it out where the page shows it, and leave it out of the form's data |
| A row with such a value is taken out of a list in an item that nothing else tells | Take the whole item out in one call, and add it again without the row in the next. That loses what the form has no field for |
| A list whose items hold a file, a secret or a field [no agent fills by setting](#fields-an-agent-never-fills) | Leave the list out |
| A list whose saved items have a field an agent can fill and no tool shows, such as a secret `accept_secrets` takes | Leave the list out. An agent cannot send back what it was not shown, so it would be lost |

A list whose items hold no such value is never refused for this, and nor is one of a new record. A total that a hook of the item works out is worked out again.

## Read a form

The tool that reads a record answers what the database keeps, which can differ from what the form takes: a price in cents, a yes or no the form shows as a word, a list kept in another shape. With `read_form` on, the tool that changes the record also answers what its form holds:

::: code-group

```php [Beside the button]
#[McpAction('save', scopes: ['orders:write'], abilities: ['edit-orders'], readForm: true)]
class EditOrder extends EditRecord
```

```php [On the resource]
#[McpAction('edit:save', scopes: ['orders:write'], abilities: ['edit-orders'], readForm: true)]
class OrderResource extends Resource
```

```php [In configuration]
'actions' => [
    OrderResource::class => [
        'edit:save' => ['scopes' => ['orders:write'], 'abilities' => ['edit-orders'], 'read_form' => true],
    ],
],
```

```php [Every form]
'filament' => ['read_forms' => true],
```

:::

`read_forms` also goes in [one panel's entry](/sources/filament-panels#settings-of-one-panel), and `readForm: false` takes one action out. The tool then has one more input, `read_form`:

```json
{"id": 7, "read_form": true}
```

```json
{"form": {"title": "Taxi", "price": "12.50", "lines": [{"key": "k1", "name": "Ride", "billable": "false"}]}}
```

The agent changes what should change and sends the fields back to the same tool.

- **Nothing runs and nothing is saved.** The form opens as its modal or page does, with the hooks that fill it, and no `afterStateUpdated()` runs.
- **Who may read it is who may call the tool.** The scopes, abilities, `authorize()`, `visible()`, rate limit, kill switch and audit trail hold as for any call. It asks for no confirmation and never spends an `idempotency_key`.
- **It is sent with what names the record and no more**, and alone on a create page, which answers its defaults. An answer or `options_for` beside it is refused.
- **An item of a list has its `Hidden` and disabled values too**, so it can be [told from the others](#what-no-agent-fills-in-an-item).
- **A value is never cut short**: `output.max_items` and `output.max_string` do not apply, and a `null` is kept.

| Not in the answer | Named in `left_out` |
| --- | --- |
| A [secret](#secret-fields), one in `accept_secrets` included | Yes |
| A field of the resource's `withhold`, of `security.withhold` or of [`withhold_input`](#fields-an-agent-never-fills) | Yes |
| A file. The images of a rich text stay in it by their id on the disk, which keeps them there when it is sent back | Yes |
| A field that JavaScript shows or hides: `hiddenJs()`, `visibleJs()`, or inside such a layout | Yes |
| A list whose items have a field like those | Yes, the whole list |
| A `simple()` list of toggles, rich texts or keys and values, which Filament itself opens wrong | Yes |
| A `Repeater` with `relationship()` that has rows, which [no call replaces](#lists) | Yes |
| What would take the answer over `output.token_budget`, the longest field first | Yes |
| A field that is hidden, disabled or read-only for this person and record, a `Hidden` one outside a list, or one filled from the signed-in person | No |

A tool with no field to fill has no `read_form`. Nor has one whose form has a field of that name, which stays the form's.

## Ask for the choices of a field

A `Select`, `Radio`, `CheckboxList` or `ToggleButtons` whose `options()` is a closure has no choices to write into the tool: the times a booking form offers depend on the day. Such a tool takes one more input, `options_for`, which names the field. A call that sends it runs nothing and saves nothing. The form is filled with the other answers, their `afterStateUpdated()` included, and the answer is the choices for them:

```json
{"day": "mon", "options_for": "time"}
```

```json
{"options_for": "time", "options": [{"value": "09:00", "label": "Nine in the morning"}, {"value": "10:00", "label": "Ten in the morning"}]}
```

- An option `disableOptionWhen()` refuses is left out, and a field the form hides or disables for those answers offers none. A name that is no such field is refused.
- Such a call asks for no confirmation and never spends an `idempotency_key`. The scopes, abilities, rate limit, kill switch and audit trail hold as for any call.
- When Filament refuses the answer to such a field, the error lists the choices for the answers given.
- A select with `relationship()` is not asked this way. Its choices are rows, which an agent finds through that resource's list and sends by key.

| The field is | `options_for` is | The answer is |
| --- | --- | --- |
| In the form | `time` | `options` |
| In a repeater's items | `slots.*.time` | `items`: a `path` such as `slots.0.time` and its `options`, for each item the call sent |
| In a [form built per record](#forms-built-per-record) | `data.time` | `options`. Every field with choices is asked this way, ones written down too |
| A select with `getSearchResultsUsing()` and no `options()` | Its name, with `search` for the text to look for | `options`, as the panel's search box shows them, up to `optionsLimit()` |

### Find a record to attach

The record an `AttachAction` or `AssociateAction` asks for is found by name, as in its dropdown:

```json
{"id": 7, "options_for": "recordId", "search": "ada"}
```

`recordId` then takes the key of one. Records already attached are left out. The search is not offered when the title it shows or a column it searches is [kept back](/sources/filament-related-records#what-is-kept-back), and the agent needs the key from another tool. A form with a field of its own named `search` goes without it as well.

## Secret fields

Whatever an agent fills in passes through the company that runs it. A form that would ask an agent for a secret is refused, naming the field and why. A secret is:

- a `TextInput` marked `password()`, whatever it is called;
- a field whose path contains an entry of `security.redact`, such as `client_secret` or `api_token`;
- a field `security.withhold` names exactly, itself or by a name above it: `address` names `address.city` too.

A field in a group or in a list's items counts as well. `redact` matches loosely, so `token` also catches `last_token.used_at`, and `national_id` catches `national_id_expiry`. The list is yours: [edit it](/guide/audit-and-events#redaction) where it catches too much.

To serve the action anyway, name the field in `accept_secrets`, by its **whole path**:

```php
'actions' => [
    UserResource::class => [
        'create:create' => ['scopes' => ['users:write'], 'abilities' => ['create-users'], 'accept_secrets' => ['password', 'bank.iban']],
    ],
],
```

In a list's items a secret is taken on a create page, and while the record's list is empty.

It is configuration only, because nothing lifts a refusal from the code it keeps out. It is checked again on every call, against the form as it then stands, so taking a name out takes effect at once. The [audit trail](/guide/audit-and-events) writes `[redacted]` for a field it names and for a secret the form refused. A call turned away before its form is built, by a scope or a rate limit, masks only what `accept_secrets` and `security.redact` name.

## Fields an agent never fills

`withhold` keeps a field out of what an agent **reads**. To keep one out of what it **writes**, such as a status only staff set:

::: code-group

```php [On the resource]
#[McpParam('meeting_url', withhold: true)]
#[McpAction('edit:save', scopes: ['orders:write'], abilities: ['edit-orders'], withholdInput: ['status', 'lines.price', 'customer.notes'])]
class OrderResource extends Resource
```

```php [In configuration]
'resources' => [
    OrderResource::class => ['withhold_input' => ['meeting_url']],
],
'actions' => [
    OrderResource::class => [
        'edit:save' => [
            'scopes' => ['orders:write'],
            'abilities' => ['edit-orders'],
            'withhold_input' => ['status', 'lines.price', 'customer.notes'],
        ],
    ],
],
```

:::

| A name is | Keeps out |
| --- | --- |
| A field: `status` | That field |
| A field of a group: `customer.notes` | That field. The group's others are still inputs |
| A group: `customer` | Every field in it |
| A field of a list's items: `lines.price`, or `lines.*.price` | The whole list, since a list an agent sends would drop or move values it never saw |

- **The action is still served**, without the field. Sent anyway, it is refused by name.
- **The form keeps its own value**: what is saved on an edit, the default on a create.
- **On a relation manager or a related page**, the related resource's `withhold_input` applies as well.
- **A form with no record that requires the field is refused**, since nothing would ever fill it. So is one whose withheld list starts with an item that requires an answer: `defaultItems()` is 1 unless you change it. An action on a record is served, and one whose form does not fill the field gets Filament's validation error.
- **A name added in configuration** takes effect at once. One in an attribute needs the manifest rebuilt.
- **A field so named is no longer a [secret](#secret-fields)** the form asks for.

A file field is named the same way: `withhold_input: ['receipt', 'lines.*.scan']`. The record keeps the file it has. Neither the field's column is written nor what the field saves through a relationship, as `SpatieMediaLibraryFileUpload` does, even where the file is missing from the disk or a hook of the form clears it.

## Files

File fields are not inputs until you switch them on, for every panel or in [one panel's entry](/sources/filament-panels#settings-of-one-panel):

```php
'filament' => ['files' => true],
```

`FileUpload`, `SpatieMediaLibraryFileUpload` and any field built on `BaseFileUpload` then take the `upload_id` of a file sent first, with [`upload_file` or an upload link](/guide/uploads). Under `expose = all` this also serves the forms that were refused only for asking for a file, so read the new list with `php artisan mcp-bridge:tools`.

- **Filament checks and stores the file**, as one a person uploads: its types, size, number, disk, directory and names. Livewire's own limit holds as well, 12 MB unless you change `temporary_file_upload.rules`.
- **A field of one file** takes the new file in place of the old one. **A `multiple()` field** adds to the files it has. An agent cannot remove a file: an empty value leaves the field as it is.
- **Only an upload's id is taken**, of a file this person sent. The path of a file already on the disk is refused.
- **A field that was sent no file is left alone**, as a withheld one is.

| No file is taken by | Then |
| --- | --- |
| A field inside a `Repeater` or a `Builder` | The form is served only when `withhold_input` names it: replacing the list would lose the files its items have |
| A field of a [form built per record](#forms-built-per-record) | The same |
| A field that is hidden or disabled for the record | The file is refused by name |

## Forms built per record

`schema(fn (Order $record) => [...])` can ask different things of different records. So such a form takes its answers as one `data` object, whose description names the fields it has for a blank record:

```json
{"id": 7, "data": {"reason": "late"}}
```

On the call Filament builds the form for the real record, and the answers are held to that form. A field it does not have, a `Hidden` one, a file, and one filled from the signed-in user are refused by name under `data.<field>`. A form that cannot be built for a blank record is refused with what stopped it.
