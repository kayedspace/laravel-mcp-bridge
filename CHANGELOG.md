# Changelog

Every release of `kayedspace/laravel-mcp-bridge`, newest first, in the shape of [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Versions follow [semantic versioning](https://semver.org/); until 1.0 a patch release may add settings, as long as every new default keeps the behaviour of the release before it.

Each entry says what it means for an application that upgrades and does nothing: a new setting keeps today's behaviour unless the entry says it fixes a bug or a security weakness.

## [0.2.63] - 2027-01-02

More places to declare a tool: beside a Filament button, and in configuration for a route, a command, a job, an action or a model. An agent can also read what a Filament form holds, where you switch that on.

### Upgrading

- Three entries below are marked **Breaking**. Read them before `composer update`: one starts to serve actions whose attribute was ignored, one reads two keys of a route's entry that were ignored, and one takes away the tools of an excluded Filament resource.
- Rebuild the manifest with `php artisan mcp-bridge:cache` (or `optimize`). One that v0.2.62 cached is still read, so which tools are served, the exclusions included, and what they take changes only then.

### Added

- **Breaking: `#[McpAction]` is also read on the class that has the button**: a page of the resource, or a relation manager. There its entry leaves out what the class says already: `#[McpAction('refund', ...)]` on the edit page is `edit:refund`, and `#[McpAction('close', ...)]` on a relation manager is its `close` button. The whole key works there too, and chooses the page. A relation manager several resources use serves the action on each of them, and one on the resource or in configuration adds to it. Such an attribute was ignored before, so one you already have there starts to serve a tool: run `php artisan mcp-bridge:tools` to see what was added. The scope and ability of a relation manager's list are not borrowed for its actions. `mcp-bridge:lint` reports any other attribute beside it on a page, which does nothing there.
- **Breaking: an entry under `routes` takes `scopes` and `groups`**, in the file and in `McpBridge::routes()`, added to those `#[McpScope]` and `#[McpGroup]` declare. Before, an entry had no way to ask for a scope or to choose the server. **Check your entries for either key**: it was ignored, and is now read, so a caller whose token lacks that scope no longer sees the tool. A scope there is asked for **instead of** the one `security.default_scopes` gives, as with `#[McpScope]`, so a token that lacks the default one may now call the tool.
- **An entry under `classes` holds one command, job, action or model back**, keyed by its class: `exclude`, `confirm` and `rate_limit`. It changes a tool without touching its code and never serves one, which still takes the attributes on the class. `mcp-bridge:lint` reports an entry that changes nothing as `MCP_BRIDGE_LINT_UNKNOWN_CLASS`.
- **A Filament action's tool can be given a name**: `name` on `#[McpAction]` and in its entry under `actions`. Two actions that share a name, such as `archive` on the edit page and in the table, can now both be served; before, one was refused. A tool given no name keeps the one it has, and naming one serves no other.
- **An agent can read what a Filament form holds**, where you switch it on: `readForm: true` on `#[McpAction]`, `read_form` in an action's entry, or `read_forms` for a whole panel or every form. The tool that changes the record then takes `read_form: true` and answers each field the agent can change, as the tool takes it back, so a price in cents, a yes or no shown as a word and a list kept in another shape can be changed and sent back. The items of a list carry their hidden keys. Nothing runs and nothing is saved, and the tool's own scopes, abilities and limits hold. Secrets, withheld fields and files are never in it. Off by default, so an upgrade shows nothing new.

### Fixed

- **Breaking: an excluded Filament resource serves no action and no list of related records**, one its own entry lists included, as the documentation says. Before, `exclude` or `#[McpIgnore]` on the resource took out its list and get tools, and what an entry under `actions` or `relations` names was still served. To keep such a tool, take the exclusion off: a resource nobody lists serves no list and no get anyway, except under `expose = all`. In every release that serves Filament actions.
- **A rich text or a list an agent sends back as it was read counts as unchanged.** Before, a `RichEditor` always counted as changed, and so did a list with a value the form hides or has no field for. Its `afterStateUpdated()` ran, which can write over another field. A list's item with a disabled `RichEditor`, or with a rich text beside a value no agent fills, was refused when it was sent as read, and is now taken.
- **The items a new record starts with get the signed-in person** in a `Hidden` field that `security.fill_from_auth` names, also when the agent sends those items. Before, they kept the field's own default.
- **A list of blocks with a field that `security.withhold` names as an answer does**, such as `data.lines.data.margin`, is refused when an agent sends it, as one named `withhold` on the resource is. Before, it was taken, and the saved values of that field were lost.
- **Entries a section or a `RepeatableEntry` builds for the record are named by `mcp-bridge:lint`**, as the computed ones are. Before, those of a section were left out without a word, and a `RepeatableEntry` was listed as a field that `get` never answered. Nothing else is served, and nothing less.

## [0.2.62] - 2027-01-01

One fix, and nothing to do but `composer update`.

### Fixed

- **An action a tool runs is undone when it fails half way, on a panel with `databaseTransactions()`**, as a click in the panel is. Before, what it had written by then stayed: the panel gives its actions their transaction when a browser's request boots it, and a tool call boots none. An action's own `databaseTransaction(false)` still wins. Create and edit pages were not affected. In every release that serves Filament actions.

## [0.2.61] - 2027-01-01

What an agent saves through a Filament form is now what a person would have saved in the panel, or the call is refused and says why. Earlier releases could empty or change fields the agent never sent, and said the call had saved. This release also lets an agent send files to Filament forms, and adds a one-use link on which a person sends a file.

Read **Upgrading** first: it tells you what to run, which tools appear, and what is refused that was taken before.

### Upgrading

This is a patch release with breaking changes, so `composer update` brings it to an application that requires `^0.2`. Read the lines marked "Breaking" before you do.

#### First

- Run `php artisan migrate`: the table of staged files has new columns, and no file can be staged without them. `mcp-bridge:doctor` says when they are missing. An application that published the migrations runs `php artisan vendor:publish --tag=mcp-bridge-migrations` first, which writes only the ones it has no copy of.
- Rebuild the manifest with `php artisan mcp-bridge:cache` (or `optimize`). A manifest an earlier release cached is ignored until then, so each process compiles its own.
- **Check records that agents changed through a Filament form with v0.2.60 or earlier.** A save could empty or change fields the agent never sent: see **Saves that changed or lost data** below. The audit trail lists the calls that changed a record.
- `mcp-bridge:doctor` and `mcp-bridge:lint` fail where they passed when `sources.filament` is on and the installed Filament is older than 5.11.1. Nothing else changes for such an application: v0.2.60 already stopped serving its Filament actions there. A deploy or a CI step that runs either of them stops until Filament is updated.

#### Served or saved now

- **Breaking: a Filament form that was refused because its words or its fields ask for the record is now served**, under `expose = all` as when it is listed. Each such tool needs the scope and the ability its other tools need. There are three kinds:
  - on any page, an edit page's save included: a form whose label, help text, hint, section heading or tab's label is worked out from the record and failed for a blank one;
  - on a table's row, or a relation manager's: any form that asks for the record, such as one built with `schema(fn (Order $record) => [...])`, or one with a field that `visible(fn (Order $record) => ...)` shows for some rows;
  - on any page: a form with a field that no agent fills and that is named as an input the tool has of its own, such as a disabled `id`, or a disabled `project_id` that shows the parent.

  Run `php artisan mcp-bridge:tools` to see what was added, and switch one off with `'exclude' => true` under `sources.filament.actions`, or `#[McpAction(exclude: true)]`.
- **Breaking: the tool that reads a record now answers a `RepeatableEntry` over a list kept in a column**, such as an `array` cast, with one value per item. Before, the tool listed its fields and never answered them. Name them in `withhold` to keep them from agents.
- **Breaking: answers that a Filament form dropped without a word are now saved**: the fields of a layout with `relationship()`, which are written to the related record, a `CheckboxList` with `relationship()` on a record that exists, an empty list for a multiple `Select` with `relationship()`, and the rows of a `Repeater` with `relationship()` for a record that has none. Name a field in `withhold_input` to keep agents from filling it.
- **Breaking: a tool whose request asks for a file with `extensions`, or with one of Laravel's `File` rules, takes an `upload_id` for it**, so a server whose tools ask for a file only this way now offers `upload_file`. Before, the input read as text and no file could be sent. Set `uploads.enabled` to `false` to offer it on no server.

#### Refused now, or no longer an input

- **Breaking: a Filament form refuses by name what it dropped before**: a name that the form does not have inside a group or a list's items, a name beside the `type` and `data` of a `Builder` block, a map of items where a list of them is taken, a `Hidden` field there, a field the form does not show for the record or the other answers, `null` or a text for a whole group, and for a `Repeater` or a `Builder` that has items, which it emptied, or is in a new item, a text that is no object for a `KeyValue`, which it emptied as well, and a `Repeater` with `relationship()` for a record that has rows already. An item that is sent back with the `Hidden` values it was read with is taken, as long as they are one item's and are sent once, and so is a field that is not shown or is disabled and is sent as the form holds it.
- **Breaking: a field the form disables is no longer an input.** One disabled for every record, by `disabled()`, `disabledOn('edit')` or a disabled section around it, goes from the tool. One that a closure disables for some records stays, and is refused by name when it is disabled for the record of the call, unless it is sent as the record has it. Remove `disabled()` for a field that agents should fill.
- **Breaking: a field the form only shows, by `readOnly()`, is no longer an input either.** It goes from the tool as a disabled one does, and one that a closure makes read-only is refused by name when it is. What the form works out in it is saved as before. Remove `readOnly()` for a field that agents should fill.
- **Breaking: a `Repeater` or a `Builder` is refused where the call would lose what no agent fills of its items**, such as a `Hidden` key, a price that is disabled, or a reference an import wrote that the form has no field for. Before, an item sent without them, or with `null` for one, was saved without them, and the call said it saved. Each item that is there is now sent as it was read, these values included, with the changes to its other fields, and a new item in the place of another takes two calls: one that leaves the old one out, and one that adds the new one. An agent can send only what it was shown, so let the tool that reads the record show those fields. A list whose saved items have a field an agent can fill and no tool shows, such as one the resource's `withhold` names, is refused whole: each was emptied by a list sent without it.
- **Breaking: a `Repeater` or a `Builder` takes from an agent what its buttons let a person do.** With `addable(false)`, `deletable(false)` or `reorderable(false)`, a list with more items, with fewer, or in another order is refused by name, and so is more of a block than its `maxItems()`. Before, any list was saved. Items with no value that no agent fills can still be sent in another order, as each could be typed over in its place.
- **Breaking: a form field under a name of `security.withhold` is a secret**, as the field of that very name is: with `address` in the list, a Filament form that asks for `address.city` is refused. Before, an agent could fill it, and the audit trail showed what it sent. Name the field in the entry's `accept_secrets` to serve the form with it, or in `withhold_input` to serve it without. Security weakness.
- **Breaking: a list whose items hold a field of `security.fill_from_auth`, written `lines.*.owner_id`, or a key of a `KeyValue`, written `lines.*.tags.owner_id`, is no longer an input on a record that exists**, and is refused by name when it is sent. A create takes it, with the signed-in person in every item.
- **Breaking: a file an agent stages with `upload_file` is used on the server it was sent to**, and in the tenant `ResolvesTenant` names there. Its id is refused on any other. A file staged before the upgrade is taken as before, and so is one your own code stages without naming a server.
- **A staged file that cannot be used is refused before the tool runs.** An `upload_id` that is not the caller's, has expired or never was answers `MCP_BRIDGE_VALIDATION` on its input. Before, the file was left out and the call went on, so a tool whose file is optional ran without it and said nothing.

#### Named or taken otherwise

- **Breaking: the row key of a relationship with more than one word is written in snake case**: an action on a row of `orderItems` takes `order_item_id`, where it took `orderItem_id`. So is the key in each row of a list where a table lets a record be attached twice. A relationship of one word, such as `notes` with its `note_id`, is as it was. An agent reads the new name from the tool; change it in a script or a test that calls one by name.
- **Breaking: `withhold_input` with one field of a group that has a label of its own**, such as a `Fieldset` with `statePath('address')`, takes only that field out of the input, as it does for a group without a label. Before, the whole group went. Name the group itself to keep all of it from agents.

### Added

- **A one-use link the user opens to send a file.** Set `uploads.link.enabled`, or `MCP_BRIDGE_UPLOAD_LINK=true`, and a server whose tools take a file offers `request_upload`: the agent gives the user a link, the user sends the file on its page or a shell sends it with `curl`, and the agent passes the `upload_id` on. The file never goes through the agent, so it can be of any size you allow. A file is checked against the tool's own rules before it is stored, and a call made before it arrives answers `MCP_BRIDGE_UPLOAD_PENDING`. Off by default. Whoever holds a link can send its one file, unless `uploads.link.guard` names a guard the person must be signed in on. The page is in English and Arabic, can be published with `--tag=mcp-bridge-upload-page`, and its path, domain and middleware are settings. An application that published `config/mcp-bridge.php` adds the `link` block under `uploads` first, since the variable does nothing without it. One that caches routes runs `route:cache`.
- **An agent can send files to a Filament form.** Set `sources.filament.files` to `true`, or `files` in one panel's entry, and a `FileUpload`, a `SpatieMediaLibraryFileUpload` or another file field takes the `upload_id` of a file sent first. Filament checks and stores the file as it does a person's. One file takes the place of the one that is there, several are added, and a field that is sent none is left as it is: an agent cannot remove a file. Off by default, and on it also serves the forms that were refused only for asking for a file. A field inside a list, or in a form built per record, still takes none.
- `servers.<key>.max_tools`: how many tools a server may hold. Past it, `mcp-bridge:lint` reports `MCP_BRIDGE_LINT_TOO_MANY_TOOLS`, an error, and `mcp-bridge:doctor` and `php artisan doctor` fail, each with the count and the limit. No tool is dropped. Unset, there is no limit, as before.

### Security

- **An agent can no longer fill a `Hidden` field by sending it inside its group or a list's item.** It is refused by name, as it is at the top of a form, and a saved item's `Hidden` values go back with that item alone.
- **A name in `withhold` or `security.withhold` takes what is under it out of a Filament tool**, as it does where an answer nests it: `customer` takes the field `customer.email`, its sort and its filter. Before, only the whole name was compared, so the field was sent. A key inside the value of one field, such as `meta.internal` of a JSON column shown whole, is taken out of the answer and of a confirmation.
- **What a list's item holds under a name of `security.redact` or `security.withhold` is refused and masked, though the form has no such field.** A list sent as it was saved was taken, and the value was written to the audit trail as it was sent.
- **An agent can no longer change a field the form disables**, in a list's items as well, whether the record, another answer or the field's own value disables it. One with `disabled()->dehydrated()`, such as a total the form works out, was saved as the agent sent it. One with `disabled()` alone was offered as an input, and the call said it saved while nothing changed.
- **An answer for a field the form does not show is refused by name**, in a group and in a list's items as well, and the refusal says to send the answer that shows it. Before, the call said it saved while nothing changed. One with `dehydratedWhenHidden()` was saved, though nobody could change it in the panel.
- **A field that an answer brings into a Filament form is held to what one that was always there is**, in a group and in a list's items. A file field took any text as the path of a stored file, whatever `sources.filament.files` says, and a password was saved and written readable in the audit trail. Both are refused by name, before anybody is asked to confirm. So is a list whose saved items hold one, which would be lost.
- **A field filled from the signed-in person is out of an agent's hands inside a group and a list as well.** `meta.owner_id` could be sent to a form built per record, and `lines.*.owner_id` to any form with such a list. A `KeyValue` named `meta` keeps the `owner_id` the record has, whatever is sent for it, and holds the signed-in person's where a record is made.
- **A Filament form runs no `afterStateUpdated()` before the person has agreed.** A tool that asks for a confirmation fills the form first, to say what the call would do, and ran the hooks of the fields it was sent, so one that writes, such as a hook that deletes the files of an item taken out of a list, had done it by the time the person was asked. The answers are now set without them. An answer that only a hook or a rule of the form refuses is refused once the person has agreed.
- **`options_for` offers no choice of a field nobody could choose in**: one in a hidden section or list, or one that is disabled. A refusal no longer lists the choices of a field that `withhold_input` names.
- **A confirmation no longer names a record by a title this person is not shown**, by a `visible()` closure on its column or entry, or by an entry of `withhold` such as `data.title`.
- **A secret that `accept_secrets` serves inside a `Builder` block is masked in the audit trail.** Before, it was written as it was sent.
- An entry of `security.withhold` that names a field by its path in the answer, such as `data.email`, also takes it out of the filters and sorts of the model source and of a Filament list. Before, the value was not sent, but an agent could still filter and sort by it, which tells what it is. An entry that is the field's name alone, such as `email`, already did both.
- A Filament list offers no filter and no sort on a key inside a column kept from agents, such as `meta->note` with `meta` in `withhold`, in `security.withhold` or in the model's `$hidden`.
- **A route, an action or a job no longer gets a hidden input that an agent sends inside a group or a list.** A `Hidden` input such as `meta.source`, and one filled from the signed-in person such as `meta.owner_id`, was replaced or left out at the top of the input only: inside its group it travelled as the agent sent it. A confirmation did not show it, and it could be changed after the person had agreed.
- **A model tool keeps to the same inside a group.** On an update, a value the agent may not send stays as the record has it. A list whose items hold one is refused on an update, since nothing says which item of the record is which.
- **An object inside an action's answer is held to `security.redact` and `security.withhold`**, and to the limits on lists and texts. A model, a collection or a data object inside the array an action returns was sent as it encodes itself, with every key it has.
- **A file in a call that is refused no longer reaches the audit trail.** A call to `upload_file` where it is switched off, or to a name no tool has, was written down with everything it carried, and only names in `security.redact` were masked. The names of the arguments are kept and their values are not.
- **What is sent under a name the tool has no input for is kept out of the audit trail**, where its name is still written. Before, a password sent under a misspelt name was written as it was sent. So is all of a list that a Filament form refuses as a whole, such as one it disables, since nothing looks for such a name inside it.
- **A secret in a Filament list of single values, a `Repeater` with `simple()`, is masked in the audit trail**, whether `accept_secrets` takes it or the form refuses it, and so is a name such a list does not have. So is a single value sent where a route's `audit_mask` names a field inside it. Before, each was written as it was sent.
- **A Filament list whose items each show their own fields is held to the files of them all.** Where one item shows a file and another a text under the same name, a list sent could drop the saved file, and now it is refused by name. A `Hidden` value in an item whose name `security.redact` or `security.withhold` holds is refused though the list is sent back as it was. It was let through, and `security.withhold`'s names were written readable in the audit trail.
- **`job_status` answers only on the server and in the tenant a job was queued in.** With a database per tenant, the person with the same id in another tenant could read the status of a job, had they its id.
- **A file staged with `upload_file` belongs to its server and its tenant**, as one sent through a link does. Before, the person with the same id in another tenant could use it, had they its id.

### Fixed

#### Saves that changed or lost data

- **A Filament save no longer changes fields the agent did not send.** Sending one field of a group, such as `{"address": {"city": "Cairo"}}` for a `Section` with `statePath('address')`, emptied the group's other fields, though the tool says the rest keep their values. On a create page they lost their defaults. A group is now opened at every level, in an edit page's form, an action's and one built per record alike.
- **A field with `formatStateUsing()` is no longer formatted twice.** Any call that filled a form changed such a field even when it was not sent: a price kept as `1000` cents and shown as `10` pounds was saved as `10` cents after an agent changed the title. Inside a group or a list's items, one that was sent was formatted as well.
- **An item of a list keeps what no agent fills when an agent changes it.** An item of a `Repeater` or a `Builder` sent with its key and a new name lost its other `Hidden` values, those of its disabled fields, such as a price the form works out, and what the form has no field for, and the call said it saved. An item sent with any of these values, or as it was read, is now known as the saved one that has it, and keeps the rest. Where nothing says which one an item is, the call is refused and says what would be lost.
- **A field inside a group, or inside a list's items, is answered as one at the top is**: it takes the value as sent and its `afterStateUpdated()` runs. Before, a hook there never ran, so a field that writes another when it changes did nothing. What was sent for a field of an item stands, whatever the hook of a later one writes there.
- A file field that was sent no file is saved as the record had it. Before, an empty one was changed from `null` to `[]`, files kept under names of their own lost the names, and a group got an empty field it did not have.
- **An answer that the form already holds fires no `afterStateUpdated()`**, as a browser sends no change for it. Before, sending a value back unchanged ran the hook, so one that clears what depends on the field emptied it.
- A `Repeater` with a `default()` list takes the items an agent sends on a create page. Before, the defaults were saved instead. An item starts with the defaults of its own fields, as one a person adds does.
- A field that an earlier field's hook resets is still given its answer when it is a list, as it was when it is one value.

#### Filament forms

- **A form that opens in a modal is read for its own action.** `disabledOn('edit')`, `hiddenOn('edit')` or a closure that takes `$operation` was asked before the action was known, so the field was described as it is on no page.
- **A table's row action whose form asks for the record is served**, as the documentation says and as an edit or view page's is. Its form is read for a blank row, and every call is held to the form of the row it acts on.
- **An agent is no longer told words worked out from an empty record.** A label, a help text, a hint, a section heading or a tab's label such as `helperText(fn (Order $record) => "Remaining {$record->balance}")` was read for a blank record on an edit or view page, so it could say "Remaining 0.00" of every record, and one that failed for a blank record refused the whole form. They are now left out of what the agent reads, with an action's own label and modal description. The panel shows them as before.
- A form built per record takes the answers of a group that also holds a `Hidden` field or a file, and the answer for a field that another answer brings into the form. Before, it refused the whole group, and the field.
- A group that holds a field filled from the signed-in person, by `security.fill_from_auth`, takes the answers for its other fields on a record that exists. Before, the whole group was dropped without a word.
- An edit action's form requires no field, as an edit page's does not, since it opens with the record's own values. Before, its tool marked a `required()` field as required, though a call without it saved. Filament still refuses one that is sent empty.
- The fields of a list's item that are inside a group or a layout, such as `items.*.name.en`, are described like the others. Before, an agent learned of them only from the refusal. A refusal for a password there names its real path, such as `items.box.pin`, which `accept_secrets` takes.
- The description of a `Repeater` or a `Builder` tells the agent first that it replaces the whole list, so every item is sent with all of its fields. On a form that opens with the record's values, one of several choices, tags or keys and values says the same. Before, the tool only said that what is not sent keeps its value, which holds for a field and not for what is in it.
- The description of a `Repeater` or a `Builder` names the fields of its items that no agent fills, and the buttons to add, delete or move one that the form does not give.
- The description of a `Repeater` with `relationship()` says that it is taken only while the record has no rows saved.
- An invalid answer in a list's items is named by the item's place, `lines.1.price`, in the message as well. Before, it was named by a key Filament makes up, which the agent never sees.
- A call that a form built per record refuses names the answer as the agent sends it, `data.reason`, as its other refusals do. Before, a required or invalid answer was reported as `reason`, which the tool does not take.
- `options_for` searches a field of a list's items for the text sent as `search`. Before, it was answered as if nothing was searched for.

#### Filament reads and confirmations

- A Filament tool no longer names, in its output schema and in `output.fields` of `mcp-bridge:export`, a field that `security.withhold` or `security.redact` keeps from every agent. The value was never sent. An export compared with one from v0.2.60 shows each such name removed.
- A confirmation from a Filament tool says what will happen in the panel's words, such as "This will run the "Archive" action on one order, as the edit page in the desk panel offers it." Before, it named the PHP classes behind the tool. The message of a resource's or a relation manager's own `#[McpConfirm]` still wins.
- A record whose page does not show a relationship says so when an agent asks for its related records. Before, the answer read as if only the person lacked the permission.
- The list of a record's related records says which input takes a row's key only where a tool you serve takes one. Before, it named an input such as `note_id` even when no tool had it.

#### Files

- A staged file on a remote disk, such as S3, reaches the tool. Before, only a local disk worked.
- A tool takes a file inside a group, such as `details.scan`, and a list of files, such as `photos.*`, and its FormRequest gets them where a browser would put them. Before, neither reached it.
- A file is asked for where the request says so with `extensions` or one of Laravel's `File` rules, as with `file` and `image`. Before, the input read as text.
- An action whose `rules()`, or the FormRequest its `#[McpInput]` names, ask for a file is given the file. Before, it was given the upload's id, which its own rule refused.
- A model tool described by a FormRequest leaves out the fields that are files. Before, it offered them and wrote the upload's id in the column.
- A file input is no longer held to its size limit as if that were a number of characters: `max:20` on a file, which means 20 KB, told the agent that the id could have 20 characters. The limit is said in words with its unit.
- A confirmation names each file the call sends, by its input, name and size. Before, it showed only the id.
- A staged file whose row cannot be written is deleted from the disk again. Before, it stayed there and nothing knew of it.
- An input of a re-exported tool that takes an upload of its own application no longer adds `upload_file` to the server: the id would mean nothing there.

#### Commands and calls

- `mcp-bridge:doctor`, and `php artisan doctor`, fail when the installed Filament or Livewire lacks a member the Filament source relies on. Before, they passed while no action or list of related records was served. The check names the member, the installed versions and what to update.
- `mcp-bridge:lint` reports the same once, as `MCP_BRIDGE_LINT_FILAMENT_UNSUPPORTED`, and says that lists have no `search`, `sort`, `tab` or `filter` there, which nothing said before. An action or a list of related records that you list is still an error of its own, and its advice is to update Filament. Before, it was to change the configuration, which could not help.
- `mcp-bridge:lint` warns of an action that `sources.filament.expose = all` found and that is not served because its form cannot be built for a blank record, with what failed. Before, only `--all` showed it, so an action you use in the panel could be missing without a word, and some such refusals said the table has no action of that name. A warning does not fail the lint.
- `mcp-bridge:lint` names a Filament list's filter that has no input because its form has no field an agent can fill, such as one of your own whose form is only text. Before, it was left out without a word. Its advice for a filter, a sort or a search that was left out is about those now, where it was about table columns.
- `mcp-bridge:lint` warns of an entry or a `#[McpAction]` that excludes an action or a list no page of the resource has, under `expose = all`. Before, a mistyped `edit:delet` switched off nothing and said nothing.
- `mcp-bridge:export --diff` names what changed inside a key that holds keys of its own, such as `authority.scopes`, where it said `authority`.
- An idempotency key is held for a day at least while its call runs. With a short `execution.idempotency.ttl`, a retry of a call that took longer ran it twice.

## [0.2.60] - 2026-12-30

An agent finds more of a Filament panel as a person does: related records, nested resources, rows a filter shows, and the values and forms that were left out or refused. Several security weaknesses are fixed too, most of them outside Filament: look for "Security weakness" under Fixed.

### Upgrading

This is a patch release with breaking changes, so `composer update` brings it to an application that requires `^0.2`. Read the lines marked "Breaking" before you do.

- **Breaking: `sources.filament.expose = all` serves more.** Each relation manager on a view or edit page, and each page that extends `ManageRelatedRecords`, now has a tool that lists what it shows, behind `scopes.read` and an answer for both ends: the `viewAny` of the owner's policy and of the related model's, or with `authority = resource` the resource's own check and the relation manager's. One without such an answer is refused, and `mcp-bridge:lint` warns of it. Run `php artisan mcp-bridge:tools` to see what was added, and switch a list off with `'exclude' => true` under `sources.filament.relations`, or `#[McpIgnore]` on the relation manager. With `expose = listed` no list is added.
- **Breaking: Filament older than 5.11.1 loses its actions.** No Filament action or list of related records is served on one, and every other list has no `search`, `sort`, `tab` or `filter`, where v0.2.59 served them on 5.10. Update Filament before you upgrade, to 5.12.1 or later, which is the lowest version this package is tested with.
- **An attach or associate action you serve now names the records it can take**, as its dropdown does, to an agent that may run it. Before, the agent had to know the key. Name the title in the related resource's `withhold` to keep it back.
- **Breaking: a form refused only because a limit's closure needs a record is now served**, under `expose = all` as when it is listed. See the first fix below.
- **Breaking: a form with a file upload is now served when `withhold_input` names the file**, on the action or the resource. If yours does already, `php artisan mcp-bridge:tools` shows the tool it gains.
- **Breaking: `get` answers with what a view page works out for its record**, such as a count, and so does a confirmation's preview. An entry for one was left empty until now. Look through the entries of any view page that overrides `resolveRecord()` or `mount()`, and name in `withhold` what agents must not read.
- **Breaking: `get` sends the entries inside a layout with `relationship()`**, such as `author.name` for `Group::make()->relationship('author')->schema([TextEntry::make('name')])`. They were left out. Before upgrading, run `php artisan mcp-bridge:lint --source=filament`: the fields it lists as in "a layout component that reads another record" are the ones that start to be served, except those under a `statePath()` of its own. Name any that agents must not read in the resource's `withhold`, by that path.
- **Breaking: a table's record action reaches the rows its filters and tabs show.** It takes the `filter` and `tab` its list takes, so an agent can act on a row the table's default filters hide, such as a void order, and a `RestoreAction` can restore a deleted record. A call that sends neither reaches the rows it did before. Look through the record actions you serve on tables whose filters show more than the resource's pages do.
- **Breaking: the tools of a nested resource take the key of its parent**, such as `project_id`, as a required input. Its `list`, which never worked, now does, and its `get` finds a record only under the parent named. Under `expose = all` its creates, edits, other actions and lists of related records are served as well, where each used to be refused, and every tool of it needs an answer from each parent: a `viewAny` in the parent's policy, or with `authority = resource` the parent resource's own check. Run `php artisan mcp-bridge:tools` to see what was added.
- **An action that sends a danger notification no longer answers `status: success`.** It answers `status: uncertain` with the code `MCP_BRIDGE_UNCERTAIN`, and the audit trail records it as `failed`, so a count of failures may rise. A listener or a test that reads `success` for such an action needs the new status.
- **A route tool with `{user_id}` or `{created_by}` in its path answers for the signed-in person**, since those names are hidden from agents by default. For one that is about other people, declare `#[McpParam('user_id', fromAuth: false)]` on it. An OpenAPI operation with such a name in its path is no longer served: see `security.fill_from_auth`.
- **The activity page shows more.** The calls of soft-deleted people are on it, to whoever the `manageMcpTokens` gate allows.
- `mcp-bridge:kill --all`, and `--server`, now stop `upload_file` and `job_status` too, and an account the `accessMcp` gate turns away no longer has `job_status`.
- A queued job asks your `accessMcp` gate and your `GrantsMcpScopes` in the worker, where there is no HTTP request. If either reads the request, answer from the person and the server it is given instead, or its jobs may fail.
- Restart queue workers and Horizon with the deploy. One that still runs v0.2.59 cannot read a job this release queues, and fails it without running it; `queue:retry` runs it on a new worker. A job that v0.2.59 queued does not say its server or its scopes, so of the new questions it is asked only whether its tool, the job source or everything is switched off.
- A sort, a search or a filter of a Filament list goes when it compares a column the model hides. See Fixed. `php artisan mcp-bridge:lint --source=filament` names each input left out.
- An action of a relation manager is refused on a page whose `getRelationManagers()` leaves that manager out for the person or the record, as the page would not show it.
- Rebuild the manifest with `php artisan mcp-bridge:cache` (or `optimize`). A manifest an earlier release cached is ignored until then, so each process compiles its own. No migration is added.

### Added

- `sources.filament.relations`: a read tool per table of related records, `filament_list_<model>_related_<relationship>`, with the `search`, `sort`, `tab`, `filter` and `fields` of any Filament list, for one owner's records alone. A relation manager, or a page that manages related records, can declare its own with `#[McpTool]`, `#[McpScope]`, `#[McpAbility]`, `#[McpOutput(withhold:)]`, `#[McpConfirm]`, `#[McpRateLimit]`, `#[McpGroup]` and `#[McpIgnore]`.
- Creates, edits, actions and lists of related records of a [nested](https://filamentphp.com/docs/5.x/resources/nesting) Filament resource, listed like any other. A form field that has the name of a parent's key refuses the form.
- `options_for: recordId` with `search` on a tool that runs an `AttachAction` or `AssociateAction`: the records its dropdown offers for that text. Not offered when the title or a column it searches is withheld or redacted.
- `sources.filament.confirm_changes`, also in a panel's own entry: every create, edit and action of the Filament source asks for a confirmation, and no read does. An entry or `#[McpAction]` that says `confirm` either way still wins. Off by default.
- `McpBridgePlugin::make()->issueForOthers(false)`: administrators see and revoke everyone's tokens and cannot issue one that acts as someone else. On by default, as before.
- `mcp-bridge:prune-tokens --unused-clients=<days>` also deletes the OAuth clients that registered themselves and were never used, and `--pretend` lists them first. Off unless given.
- `servers.<key>.page_size`: how many tools one page of a server's list has, from 1 to 50. Unset, it is `laravel/mcp`'s 15, as before.
- `mcp-bridge:doctor`, and `php artisan doctor`, fail when audit rows would be lost: the `database` driver writes them after the response, which needs Laravel's `InvokeDeferredCallbacks` middleware, and an application upgraded from Laravel 10 with its own `app/Http/Kernel.php` usually lacks it. The check names what to add.

### Changed

- A route tool lists the values of a string-backed enum its action takes from the path, such as `draft` and `published` for `CourseStatus $status`. Before, the input was plain text and the agent had to guess. The route accepts what it did before. If an agent should not read every value, name the ones it may with `#[McpParam('status', enum: [...])]`.
- A confirmation of a table's record action answers `MCP_BRIDGE_NOT_FOUND` for a row the table does not show as the call narrows it. Before, it asked, and the confirmed call was then not found.
- A destructive tool's description says "Deletes data." only when it does: a `DELETE` route or OpenAPI operation, a model tool's delete, Filament's `DeleteAction` and `ForceDeleteAction`. A detach or dissociate says "Removes the link, not the record.", and any other, such as a command or a Filament action that records a payment, "May make a change that is hard to undo." Which tools are destructive and ask first has not changed. A source of your own can say it with `ToolCandidate::$consequence`.
- The server's `instructions` describe the confirmation handshake when a tool asks for one, whether or not it is destructive, and not when `security.destructive` is `allow` and nothing asks.
- `GrantsMcpScopes` is asked once for a list of tools, not once per tool. It is asked again for each call that runs, and nothing is kept for the next message, so a lowered level still narrows the next call in a stdio process or an Octane worker.
- With `sources.filament.authority = resource`, a list of tools asks a panel's `canAccessPanel()` and looks its tenant up once, not once per tool. Every call still asks for itself.
- A call asks only the tool it names whether the person may see it. Before, every tool of the server was asked its scope, policy and panel first.

### Fixed

- An OpenAPI tool could leave its operation's path: an id of `..` turned `/v1/orders/{id}/status` into `/v1/status`, sent with this application's token. A path value that is missing or empty, or that has a `.` or `..` segment, now answers `MCP_BRIDGE_VALIDATION` and nothing is sent, on a route tool as well, where a missing one reached the controller as the text `{parcel}`. Security weakness.
- A path parameter hidden from agents, such as the `user_id` in `people/{user_id}/orders`, took whatever an agent sent for it, though the documentation says a hidden field never does. It is now the signed-in person's id. A route or OpenAPI tool whose path needs a hidden parameter that nothing fills is refused, and `mcp-bridge:lint` reports it. Security weakness.
- A route whose request validates a path parameter by the same name sent the value in the body and left the path without it, so every call failed.
- A write that ran longer than its tool's timeout, 30 seconds by default, lost its idempotency key while it was still running, so a retry with the same key ran it a second time. The key is held until the call answers. A retry after the timeout answers `MCP_BRIDGE_IN_FLIGHT` with a message that says to check whether the work was done and to use a new key if it was not, also when the first call's process died; before, such a retry ran.
- A retry turned away because the first call with its idempotency key is still running was recorded in the audit trail as allowed. It is `refused`.
- An idempotency key and a confirmation handle did not name the tenant, so with one user model and a database per tenant, where ids repeat, or for one person in two tenants, a call sent to a second tenant with the same key could be answered with the first tenant's result and never run. With `ResolvesTenant` bound both now belong to its tenant. Security weakness.
- A read sent with an `idempotency_key`, which no read offers, was answered from memory for a day: with a record as it was, and still after its policy had started to refuse it. A key counts on tools that write only. Security weakness.
- `#[McpTool(operations: ['view'])]` on a model, a name that is not an operation (it is `get`), opened every operation `sources.model.operations` enables, its writes included, where the list asked for fewer. An unknown operation is refused by name and reported by `mcp-bridge:lint`, and the model offers only the others it lists. Security weakness.
- A model tool's create, update or delete that an observer stopped by returning `false` was answered as done, with `"deleted": true` for a record still there. It answers `MCP_BRIDGE_CANCELLED` and says the record was not changed.
- `'except' => ['*']` on a remote server, an OpenAPI document or `modules` took nothing away, so an application that switched a remote or a document off that way still served all of it, and one that wanted no modules still had them. It takes everything away, as `*` means everything in every other list. Security weakness.
- A password an agent sent to a Filament form was written readable in the audit trail when its field has a name `security.redact` does not match, such as `pin`: one the entry accepts with `accept_secrets`, and one the call refused. Both are written as `[redacted]`, and an action that asks for a confirmation refuses such a call before it asks. Rows already written keep what they hold. Security weakness.
- A model tool's list offered filters and sorts on columns the model leaves out of `$visible`, so an agent could work out a value no answer shows, such as a salary. They are no longer offered, as for a column in `$hidden`, and neither is a sort by a timestamp the model does not show. Writes have not changed. Security weakness.
- `mcp-bridge:kill` did not stop `upload_file` and `job_status`, which the server adds itself: with `--all`, or by their own name, an agent could still store files and ask after jobs. `job_status` was also listed to, and answered, an account the `accessMcp` gate turns away. Both ask both, when listing and again when called. Security weakness.
- A job an agent had queued still ran after its tool was switched off with `mcp-bridge:kill`, after the `accessMcp` gate turned the person away, or after `GrantsMcpScopes` lowered their level; only a revoked token or a lost ability stopped it. With `sources.job.reauthorize` on, the default, it now fails with `JobNoLongerAuthorized`, and `queue:retry` runs it once the call would be allowed again. Security weakness.
- A Filament confirmation named the record by its title even when the model has that attribute in `$hidden`, or leaves it out of `$visible`, so an agent read what no answer sends. The title is left out. Security weakness.
- A Filament list offered sorts, a search and filters on columns the model keeps in `$hidden`, or leaves out of `$visible`, so an agent could work out a value no answer shows, such as a salary the table lists. They are no longer offered, for the resource's model and for a related one, such as `author.email`, as for a column `withhold` names. Security weakness.
- A dotted name such as `customer.address` in `security.withhold`, `sources.route.withhold`, a route's `withhold` or `#[McpOutput(withhold:)]` removed nothing from an answer that nests the address in the customer, though a Filament field of that name was removed. It now takes the `address` inside `customer`, at any depth and in a list's items. Security weakness.
- Reading `app://records/{tool}/{id}` ran whichever model tool the URI named, so a client that read `app://records/model_delete_course/12` deleted course 12, within what its person may do, when `records` is exposed, the model's delete is served and `security.destructive` is `allow`. Only a `get` tool is read through now. Security weakness.
- `app://schema` and `app://routes`, which are on by default, named every tool to any token, with the scopes, target and inputs of tools its person may not see, and `app://routes` those of every other server too. Both now name the tools the caller has on that server, as `tools/list` does. Security weakness.
- A whole number over its schema's maximum was lowered to it in silence on a route or OpenAPI tool, so an agent that sent a payment of 150 to a request with `max:100` had 100 accepted and was told it was done. The number is sent as the agent wrote it, and the request's own rule refuses it. Only `per_page` is still lowered, so that pages follow on from each other.
- A path value could lead a route tool to a route nobody exposed: `parcel: "all"` sent to a tool of `DELETE parcels/{parcel}` ran `DELETE parcels/all`, `7/items` ran `parcels/{parcel}/items`, and an empty value ran `DELETE parcels`. That route's middleware and policy still ran, but not the scopes, abilities and confirmation its own tool would ask for. The same could happen with two domains that share a path, whose tools also read their inputs from the first of the two routes. A call that would reach any route but the tool's own now answers `MCP_BRIDGE_NOT_FOUND`. Security weakness.
- The activity page left out what the agents of a soft-deleted person did. It shows their calls and finds them in its person filter; every other global scope still holds, so another tenant's activity stays off the page.
- A call left its caller signed in on the package's own `mcp-bridge` guard when that guard is the default one or one of `security.guards`, so in a stdio server or a long-lived worker code that asked the guard after the call was answered with that person. The guard now forgets them, as Laravel's guards do. Security weakness.
- `mcp-bridge:prune-uploads` reported a staged file as deleted when its disk had not deleted it, and removed the row that names it, so the file stayed for good. Its row is kept for the next run, the command goes on to the rest, says how many were kept and exits non-zero. A disk that throws no longer ends the run at that file.
- `upload_file` answered with an id for a file its disk had not stored. It now answers an error.
- An error on the server while a file was staged, such as a query that failed, was answered to the agent word for word and never reached the application's log. It is reported, and the agent is told only that the call failed, unless `security.expose_error_details` is on. Security weakness.
- The token and activity pages could not find a person by a key that is a string but neither a UUID nor a ULID, such as a staff number, and issuing them a token was refused. What the key's column holds now decides what is compared with it.
- A route tool sent a value that is no case of the enum in its path, such as `shelves/{status}`, answered with the enum's class name. It says "Not found." instead, as for a missing record. Security weakness.
- On Laravel 13.50 a route tool answered for a missing record with "Not Found Use the matching list tool to find a valid id.", as Laravel changed its own message. It says "Not found." again, as on every other version.
- The confirmation of a create or an edit page's form did not name the zone its times are read in, as an action's does.
- A Filament action or page form that caught its exception, sent `Notification::make()->danger()` and returned was answered with `status: success`. The answer now says that the action reported a problem, and to read the notifications and check the record before trying again. It is not an error, since a client retries one and part of the work may be saved, and a retry with the same idempotency key is given this answer rather than run again.
- A file field named in `withhold_input` still had its whole form refused, with "asks for a file in [receipt]". The form is served without it, and the record keeps the file it has: a call writes neither the column nor the field's relationship, even when the file is missing from the disk, which in the panel empties the field. A form with no record that requires the file stays refused.
- A form with no record was served when a list `withhold_input` names starts with an item that requires an answer, and every call to it failed validation. It is refused, naming the list.
- `get` read its values from a record it found itself, not from the one the view page holds, so an entry such as `TextEntry::make('replies_count')`, filled by `loadCount('replies')` in the page's `resolveRecord()`, came back empty. Values now come from the page's record, and from the one `get` found when the page does not open.
- An entry inside a layout with `relationship()` was left out of `get` as one that "reads another record". It is a field through the relationship, under the same `visible()`, `withhold`, `redact` and `$hidden` rules as an entry written `author.name`.
- A record action of a table answered "No such record." for a row that a default filter hides, and a `RestoreAction` never ran, since nothing in the call could filter the table to the row.
- The list of a nested Filament resource was served and always answered `MCP_BRIDGE_NOT_FOUND`, since nothing in a call named the parent. Its `get` found a record under any parent.
- A limit a closure works out for a record, such as `maxValue(fn (Order $record) => $record->balance)`, was published as a fixed limit for everyone, read from a blank record. It is no longer in the schema, and the field's description says that its limits depend on the record or the other answers. The same goes for `required`, lengths, dates, item counts, `regex`, `in`, `enum`, rules and their conditions, the choices of a `Radio` or `ToggleButtons`, and `minDate(now())`, which published the day the manifest was built. A closure that asks only for `$operation` is kept. The call always checked the real limit.
- A Filament list left the record's key out of its rows when the resource sets `$recordRouteKeyName`, or its model a route key, to a column the table does not show, so the agent had nothing to give `get`.
- A relation manager given properties with `make([...])` ran its actions without them.
- A Filament list offered a sort, a search or a filter that compared a field its resource withholds when the table named that field another way: a column with `sortable(['salary'])` or `searchable(['salary'])`, or a filter with `->attribute('orders.salary')`. An agent could work the value out from which rows came back. Such an input is no longer offered. `security.withhold` already covered the filter.

## [0.2.59] - 2026-12-29

An agent chooses the columns of a Filament list, and gets each field exactly where the person it acts for would see it.

### Upgrading

- **Breaking: Filament tools expose more**, and this is a patch release, so `composer update` brings it to an application that requires `^0.2`. A column or entry with a `hidden()` or `visible()` closure was left out for everyone; it is now sent to each person the closure shows it to. Before upgrading, run `php artisan mcp-bridge:lint --source=filament`: the fields it lists as "decided per request" are the ones that start to be served. Name any that agents must not read in the resource's `withhold`.
- **Breaking: a list answers with the columns its table shows by default.** One with `toggleable(isToggledHiddenByDefault: true)` was always returned; an agent now asks for it with `fields`.
- Rebuild the manifest with `php artisan mcp-bridge:cache` (or `optimize`). A manifest an earlier release cached is ignored, so until then every process compiles its own: the tools work, more slowly, and the changes above apply from the first call. The same holds for going back to an earlier release, which ignores this one's manifest rather than sending everyone the fields it names. No migration and no configuration key is added.
- `get` on a resource with a view page and an infolist now mounts that page, as opening it in the panel does, so a refusal in its `mount()` refuses the call too.

### Added

- `fields` on every Filament list tool: the columns to return, beside the record's key. A column the person may not see is refused by name with `MCP_BRIDGE_VALIDATION`.

### Changed

- The visibility of a Filament field is asked on every call, as the person calling and of the record, through the layouts around it and per item of a `RepeatableEntry`. It covers `hidden()`, `visible()`, `hiddenOn()` and `visibleOn()`, in lists, gets and confirmation previews. A closure that throws hides its field and is reported. `hiddenJs()` and `visibleJs()` are still left out.
- A list's columns are read from its page as well as its resource, so a list page that overrides `table()` is served as it is shown.

### Fixed

- A column shown or hidden by a plain boolean worked out per request, such as `->hidden(auth()->user()?->is_intern ?? false)`, kept for every caller the answer it gave with nobody signed in when the manifest compiled. It is asked again on every call, so it no longer reaches a person it hides the column from.
- `output.drop_nulls` removed a `null` from inside a list, which left a gap and sent the list as an object keyed by number. A `null` in a list now keeps its place.

## [0.2.58] - 2026-12-29

Keyed object inputs and `present` fields are described as an application validates them, a cut list says so, and revoking ends the whole connection.

### Upgrading

- Rebuild the manifest with `php artisan mcp-bridge:cache` (or `optimize`). No migration and no configuration key is added. Clients see object schemas where they saw arrays for keyed inputs, and required keys where the application already required them. Connection lists gain `connection_expires_at`.

### Fixed

- OAuth connections expose `connection_expires_at` using the latest usable refresh expiry for the client and account, with access expiry as the fallback. The Filament table shows that date, and the JSON API still returns the access token expiry in `expires_at`.
- Revoking an OAuth connection in the API or Filament now revokes the client's access and refresh tokens for the selected account. An id listed before a refresh still revokes the replacement as long as Passport retains the old record.
- A cut nested output list now sets `truncated` in the result metadata and names the item cap in the text summary. Override the cap for one tool with `#[McpOutput(maxItems:)]`.
- Validation rules that use `present` now require the key in the input schema. `sometimes` still makes the key optional, and nullable and empty values follow the other rules on the field.
- Wildcard rules on inputs typed as objects advertise their value schema through `additionalProperties` and collection bounds through `minProperties` and `maxProperties`. Clients can send keyed objects, including nullable ones. Inputs declared as lists continue to use `items` and item bounds. For list inputs, declare Laravel's `list` rule or set the schema type to `array`.

## [0.2.57] - 2026-12-28

An OAuth connection stays listed, and revocable, for as long as its client can renew it.

### Upgrading

- Nothing to do: no migration, no configuration key and no manifest change. The connections list of the token API and of the Filament pages may show rows it left out before, each with an `expires_at` in the past.

### Changed

- `composer.json` no longer tells `composer audit` to ignore `PKSA-fzw3-cjhk-3239` (`openspout/openspout`, which reaches the package's own development install through Filament): `4.33.1` fixes it within the `^4.23` Filament asks for. The entry was never read in an application that requires the package, where only the root `composer.json` configures the audit.

### Fixed

- An OAuth connection is listed while its Passport access token is unrevoked and either unexpired or holding an unrevoked, unexpired refresh token, on `GET /mcp-bridge/api/connections` and in the Filament pages' connections table. Before, it was listed only while the access token itself was unexpired, so with short access tokens (`Passport::tokensExpireIn()` of a day, beside refresh tokens of months) a client idle for longer than one left the list while it could still renew, and could not be revoked there, because revoking is offered on listed rows. These are the rows `passport:purge` keeps. `expires_at` is still the access token's, so it is in the past on such a row, and a refresh replaces the access token and revokes the one before it, so a connection still shows once. A connection whose refresh token is revoked or expired leaves the list with its access token, as before. **Upgrade:** nothing to do.

## [0.2.56] - 2026-12-23

Serve several Filament panels with settings of their own, opt a panel into tenant-scoped calls, and generate complete token API schemas from an installed package.

### Upgrading

- Rebuild the manifest with `php artisan mcp-bridge:cache`. Its format is unchanged, no migrations are added, and no configuration key is removed or renamed.
- A Filament tool is hidden from a person its panel refuses, even when its declared scopes and abilities pass. Check the panel's guard, `canAccessPanel()` and email verification rule if tools disappear after upgrading.
- Existing single-panel settings keep their tool names. When moving to a list, keep the panel whose names clients use first, or keep the resource's explicit `panel` entry. Each later panel adds its id to tool names unless its entry sets `prefix`.
- A panel with tenancy stays refused until its own entry sets `'tenancy' => true` and the application binds `ResolvesTenant`. Binding that contract also enables package token binding across the application: replace tokens issued before binding and issue new tokens inside their tenant. A tenant must be known before listing tools; the caller must implement Filament's `HasTenants` and pass `canAccessTenant()`. A panel requiring a tenant subscription stays refused.
- Regenerate the OpenAPI document to pick up the token API's declared response types. Its JSON is unchanged.

### Added

- `sources.filament.panel` also takes a list of panel ids, such as `['admin', 'support']`, so one application serves several Filament panels. Under `expose = all` every resource and action of each named panel is served, and a resource of any of them may opt itself in with `#[McpTool]`. A resource is served through the `panel` its entry names, else each panel of the list that registers it, and each call runs inside its own panel: its guard, its `canAccessPanel()` and its email verification rule. A tool of the first panel keeps the name it has with one panel; a tool of a panel after the first carries that panel's id (`filament_list_support_orders`), so two panels that each show orders both get their tools. Only a named panel is served, an empty list is no panel, and a panel with tenancy is refused unless its entry switches it on. `mcp-bridge:doctor` names each listed panel that is not registered. **Upgrade:** nothing to do; a string or `null` behaves as before, tool for tool and name for name. Moving resources that carry their own `'panel'` entry onto a list renames their tools when their panel is not the first, so keep the entry, or put that panel first, where clients already use the names.
- A panel in `sources.filament.panel` may be written as its id keyed to its own settings, such as `'support' => ['expose' => 'all', 'scopes' => [...]]`: `expose`, `authority`, `scopes`, `rate_limit`, `prefix` and `group`. What it leaves out is what `sources.filament` says. `prefix` is the word the panel's tool names carry in place of its id, and `group` puts every tool of the panel in a group a server can claim.
- A resource class registered on several named panels is served through each of them. The first keeps its ids and names; each further one has `@<panel>` in its id and the panel's word in its names. An entry's `panel` also takes a list.
- A Filament panel with tenancy can be served: its entry says `'tenancy' => true` and the application binds `ResolvesTenant`. Each call runs inside the tenant the request belongs to, found by its key, for a person whose `canAccessTenant()` lets them in, and is refused when there is none. The tenant is never an input. Without the setting such a panel is refused, as before.

### Changed

- A Filament tool is listed only for someone its panel lets in. The door (`canAccessPanel()`, the panel's guard and its email verification rule) was already asked on every call; it is asked when tools are listed too, once per panel.
- `MCP_BRIDGE_LINT_FILAMENT_SCOPE` is also reported for a panel whose own entry sets `expose = all` and leaves a scope unset.

### Fixed

- The token API describes itself in full to an OpenAPI generator that reads the package from `vendor`, where a class is read by what it declares and never by its method bodies. With `dedoc/scramble` `0.13.50` the tokens list and the connections list were exported as `data: array<string>` and the tokens list lost its `meta`, and a connection's `client` and `last_used_at`, and the items of `scopes` on a connection and on a token, had no type. Both lists now declare their resource, the tokens list its `meta` (`scopes` as an array of strings, `issue` as a boolean), and those fields their types. The JSON the endpoints answer with is unchanged. **Upgrade:** nothing to do; regenerate the OpenAPI document to pick the types up.

## [0.2.55] - 2026-12-21

### Added

- A Filament resource can declare its MCP settings on its own class, so an application whose resources live in modules no longer lists every one in its core config file. Each attribute is the form of one setting of a `sources.filament.resources` entry: `#[McpTool]` opts the resource in (a resource of `sources.filament.panel`), `#[McpIgnore]` is `'exclude' => true`, `#[McpScope]` and `#[McpAbility]` are `scopes` and `abilities`, `#[McpOutput(withhold: [...])]` is `withhold`, `#[McpParam('field', withhold: true)]` is `withhold_input`, `#[McpConfirm]` is `'confirm' => true`, `#[McpRateLimit]` is `rate_limit`, and `#[McpGroup]` groups the resource's tools. **Upgrade:** nothing to do; the config lists keep working unchanged, and a resource with none of these attributes behaves as before.
- `#[McpAction]`, repeatable, on a Filament resource class: one entry of `sources.filament.actions`, keyed as the entry is (`'view:approve'`, `'notes:table:create'`), with `exclude`, `scopes`, `abilities`, `confirm`, `withholdInput`, `rateLimit` and `preview`. One attribute may name several entries that share its settings. It is a new attribute because an action is usually a closure with no class or method to carry `#[McpScope]` or `#[McpIgnore]`. **Upgrade:** nothing to do.
- An entry in configuration adds to what the resource declares, as a route's entry adds to its attributes: either one excludes or asks for a confirmation, `scopes`, `abilities`, `withhold`, `withhold_input` and `preview` add up, and the entry's `rate_limit` wins. An entry's `'confirm' => false` turns off an inferred confirmation, never a declared one. `mcp-bridge:lint` reports an attribute on a resource that nothing reads as `MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE`, and a resource or action declared by attribute and refused as an error, as a listed one is. **Upgrade:** nothing to do.

### Fixed

- `mcp-bridge:lint` prints one block per finding instead of a table: the level, the subject and the code on one line, the explanation indented beneath it and the fix on its own line starting `Fix:`, errors first, then warnings, then notes. A finding's sentence is longer than a terminal is wide, and the table's borders wrapped into screens of dashes. `MCP_BRIDGE_LINT_FIELDS_OMITTED` says each reason once with the fields it covers: "Left out of what the agent is given, because their visibility is decided per request: internal_code, internal_note." **Upgrade:** nothing to do; `--json` keeps its shape, so CI that reads it is unaffected, and only the `MCP_BRIDGE_LINT_FIELDS_OMITTED` message text is reworded there. A script that parsed the human table needs `--json`.
- A validation rule that names another field is said in words, never as the rule. A Filament action's date field read "Also validated: after_or_equal:mountedActions.0.data.effective_from." and now reads "Also validated: it must be on or after Effective from.": the other field is named by its label on a Filament form, and by the name an agent sends it as on a route, an action or a model, and a Livewire state path never reaches a description. This covers `after`, `after_or_equal`, `before`, `before_or_equal`, `date_equals`, `same`, `different`, `gt`, `gte`, `lt`, `lte`, `in_array`, the `required_if`, `required_unless`, `required_with*` and `required_without*` family, `required_if_accepted`, `required_if_declined`, `accepted_if`, `declined_if`, `prohibited_if`, `prohibited_unless`, `prohibits`, the `missing_*` rules, `confirmed` and `date_format`; "required_if:status,published" reads "it is required when status is published". A rule whose other field cannot be read says "further checks run when it is sent". A route's `confirmed` rule adds no words, because its `_confirmation` twin is already filled for the agent. **Upgrade:** descriptions change wording; the manifest recompiles on the next `mcp-bridge:compile`. A field's `unexpressible` list in an exported manifest holds the words instead of the rules.

## [0.2.54] - 2026-12-21

### Fixed

- The token API's answers are typed the standard way, which Scramble 0.13.50 reads: the lists return `XResource::collection(...)->additional(['meta' => ...])` and a revoke returns the resource, with return types, and each resource has a `@mixin` of its model and reads its fields from `$this`. Before, the lists returned a plain array holding a collection, which that Scramble described as a string. The JSON is the same under Laravel's default resource wrapping. **Upgrade:** regenerate your OpenAPI document. An app that calls `JsonResource::withoutWrapping()` now gets the connections list and both revokes without the `data` key, like its other resources; the tokens list keeps `data` because it carries `meta`.

## [0.2.53] - 2026-12-21

### Fixed

- A Filament field's description says what the form says. Its helper text, when it is a plain string, follows its label ("Kind. Only a diagnosis can be recorded."), and a labelled layout around the fields of one object, such as a `Fieldset` holding `title.ar` and `title.en`, gives that object its label as a description. **Upgrade:** descriptions are longer; the manifest recompiles on the next `mcp-bridge:compile`.
- A multiple `Select`, `CheckboxList` or `TagsInput` always has an item type, `items: {type: string}`, with the choices as `enum` when they are written down, also when a closure or a search works them out; before, such a field was a bare array an agent could not fill. **Upgrade:** a client that sent such a field is unaffected; one that read its schema sees `items`.
- A description never names a PHP class. "Also validated: Closure, Illuminate\Validation\Rules\Unique." reads "Also validated: further checks run when it is sent, it must not be taken already." `Unique`, `Exists` and `NotIn` rules and every closure or custom rule object are put in plain words, once each. **Upgrade:** a client that matched a class name in a description sees the words; a field's `unexpressible` list in an exported manifest holds the words instead of class names.
- The API endpoints' answers are typed for OpenAPI generators such as Scramble: `McpTokenResource`, `McpConnectionResource` and `McpActivityResource` read typed model properties, so `id`, `client`, `error_code`, `duration_ms` and the dates are described as what they are. The JSON is unchanged. **Upgrade:** nothing to do; regenerate your OpenAPI document.

- A route tool named after an "X of Y" resource inflects its head noun: `episodes-of-care` gives `list_episodes_of_care`, `get_episode_of_care` and `list_episode_of_care_conditions`, where it gave `list_episodes_of_cares`, `get_episodes_of_care` and `list_episodes_of_care_conditions`. **Upgrade:** route tools named after such a resource get new names; update a client allow-list that names the old ones.

### Added

- `options_for` accepts a `Select` whose choices come only from `getSearchResultsUsing()`, with a new optional `search` input, offered only on a tool with such a field: the text typed into the panel's search box. The answer is what the panel shows for it, through the field's own `getSearchResults()` and cut to its `optionsLimit()`. A form field named `search` on such a tool is refused, as one named `options_for` is. **Upgrade:** nothing to do; a tool with a search-only select gains `search` and the field joins the `options_for` enum.

## [0.2.52] - 2026-12-21

### Fixed

- A tool call no longer clears the user its request authenticated as from the default guard. `actingAs()` put back the previous actor, which is nothing at the top level, so it forgot the guard's user, and each following tool in a `tools/list` resolved the bearer token again: the user, the token, and the roles and permissions of a fresh model (739 queries for 147 Filament tools, 732 of them repeats). It now restores the user the guard held before the call, and forgets the user only where the guard held nobody. **Upgrade:** nothing to do.

### Added

- `sources.filament.panel_names`: a map from panel id to the words a Filament tool description uses for that panel, such as `['admin' => 'the back office']`. A panel not listed keeps the default. **Upgrade:** nothing to do; default `[]`.

### Changed

- Filament tool descriptions name the panel without brackets: "the operations panel", not "the [operations] panel". **Upgrade:** a client that matched the bracketed text sees the new wording; the manifest recompiles on the next `mcp-bridge:compile`.

## [0.2.51] - 2026-12-20

### Added

- `servers.<key>.oauth`: a server's own OAuth sign-in through Passport, `['guard' => ..., 'login' => ...]`, chosen by the `resource` the client names. `guard` is required: without it the consent screen is refused and `mcp-bridge:doctor` fails the server, since its tokens belong to the people that guard reads. The consent screen signs the person in on the server's guard, sends a guest to the server's `login` page, asks the `accessMcp` gate for that server, and lists "Use" and the server's name. The token it issues holds the scope `mcp-bridge:server:<key>`: it works on that server only, a server with a sign-in of its own refuses an OAuth token approved elsewhere or without a `resource`, a client cannot ask for the scope itself, and a refresh keeps it by reissuing every scope the token held. An approval that names no server always shows the consent screen, since Passport would skip it for a client someone with the same id on another user table approved. This keeps a token from being read as someone else when two guards read user tables whose ids overlap. The server is kept in the session with the approval Passport puts on screen, keyed by its `authToken`, so an approve or deny answers that approval's server and guard whatever consent screen opened or failed since, and someone else signed in on that guard since is refused with a `403`; a consent view reads the server as the request attribute `mcp.server`. A client's own list of allowed scopes does not drop the server's scope: the package binds Passport's `Bridge\ScopeRepository` to a subclass that keeps it, on the code and on every refresh, unless one was bound before the package registered, and while the application gives Passport one that is not a subclass of it, a server's consent screen, and exchanging a code or refreshing a token that carries a server's scope, are refused rather than issued unbound. `mcp-bridge:doctor` checks each sign-in and that binding. Default `null` keeps Passport's one sign-in. **Upgrade:** the sign-in itself changes nothing until a server sets `oauth`; the changes to `EnsureMcpAccess` under Changed apply to every application that uses it. Once a server sets `oauth`, set `passport.guard` to `null` and keep `EnsureMcpAccess` in `passport.middleware`; the server's existing OAuth connections stop working, since they were approved without it, and people connect again once. While any server sets `oauth`, every Passport client of the application refreshes with the scopes its token held, and approvals that name no server are never skipped. Tokens from Passport's device flow carry no server, so a server with its own sign-in refuses them. Only a request to Passport's token endpoint is read as a refresh.

- OAuth connections in the token API: `GET {api.prefix}/connections` lists the signed-in person's live Passport access tokens (`id`, `client`, `scopes`, `server`, `last_used_at`, `expires_at`, `created_at`), and `DELETE {api.prefix}/connections/{connection}` revokes one with its refresh token, as the Filament pages do. Someone else's connection answers `403` through the new `McpTokenPolicy::revokeConnection`. Without Passport the list is empty. **Upgrade:** the two routes exist wherever `api.enabled` is on; run `route:cache` with a cached route table.
- `api.issue`: `false` stops people issuing their own tokens through the token API, for an application where someone else hands them out. The issue call answers `403`; listing and revoking still work. The token list says which under `meta.issue`. Default `true` keeps today's behaviour.
- The token API's issue answer carries `servers`, each configured server's `key`, `name` and address on this host, and the panel's issued notice lists the same addresses, as the Filament page already did.
- The token API's answers are built from API resources, `McpTokenResource`, `McpConnectionResource` and `McpActivityResource`, so an OpenAPI generator such as Scramble describes their fields. The JSON is unchanged.
- A route's allow-list outside its code: `routes.<name>.tool => true` opts a named route in as `#[McpTool]` does, `routes.<name>.confirm` (`true` or a message) asks for confirmation as `#[McpConfirm]` does, `routes.<name>.abilities` adds Gate abilities as `#[McpAbility]` does, and `routes.<name>.description` and `title` describe the tool as `#[McpTool]` does, so a route declared only in config lints clean. `McpBridge::routes([...])` adds entries of the same shape from a service provider, so a module can declare its own routes. One value (`name`, `title`, `description`, `rate_limit`, the confirmation message) comes from the provider, then the file, then the attribute; a route is a tool, and asks for confirmation, if any of them says so; abilities add up; no layer takes away what another asks for, and `#[McpIgnore]` still wins. Entries are read when the manifest compiles. `mcp-bridge:lint` warns about an entry whose route discovery never finds, as `MCP_BRIDGE_LINT_UNKNOWN_ROUTE`. **Upgrade:** an existing entry holds only `name` and `rate_limit`, so it opts nothing in; the lint may now warn about entries for routes that no longer exist, which changed nothing before either.
- Withholding on route tools, as Filament resources have it. `sources.route.withhold` (every route tool), `routes.<name>.withhold` and `#[McpOutput(withhold: [...])]` remove keys from the answer at any depth, from `included` and `meta` too, matched as `security.withhold` matches; a withheld JSON:API relationship takes its `included` records with it. Read when the tool is called. `sources.route.withhold_input`, `routes.<name>.withhold_input` and `#[McpParam('x', withhold: true)]` leave fields out of the input and refuse them by name, with a `422`, when sent; a field of a list's items, written with or without its `*` (`lines.*.price` or `lines.price`), withholds the whole list. Filament's `withhold_input` takes both spellings too, compared in one place. Input names are read at compile and again on every call. `#[McpOutput(withhold:)]` applies on every source, and `#[McpParam(withhold: true)]` hides the field on every source. Defaults `[]` and `false` keep today's behaviour. **Upgrade:** a manifest cached by an earlier release still reads.
- `execution.idempotency.header`: a header such as `'Idempotency-Key'` that every route tool which is not read-only sends to its route, for an API that requires its own key on writes. Its value is a UUID made from the tool, the actor, the agent's `idempotency_key` and the arguments, so a retry sends the same one; without a key it is the call's request id, so every call is new to the route. It is set last, so neither the input nor `execution.forward_headers` can choose it, and a header of that name the API documentation describes is hidden from the input. Default `null` sends nothing.
- Masking one tool's arguments in the audit trail: `routes.<name>.audit_mask`, the same key through `McpBridge::routes()`, and `#[McpParam('answers', auditMask: true)]` name arguments whose values the audit writes as `[redacted]`, while the tool's answer and every other tool's stay as they are. Paths are exact, unlike `security.redact`'s loose match: `answers`, or `answers.*.note`, where `*` stands for any list index or map key and a list's items may go unstarred. The three places add up, and the entry's paths are read when the tool is called. A mask the input does not describe still masks and adds no field. `security.redact` is unchanged. **Upgrade:** nothing to do; a definition carries `audit_mask` only when set, so an export taken before still diffs clean.

### Fixed

- A tool's paging and its `meta`, read out of the answer as `pagination` and `meta` and into the text summary, are read once the answer is withheld and redacted as the rows are: a `total` or `next_cursor` named by `security.withhold`, `security.redact` or a route's withholding, or sitting under a key one of them names such as `meta`, no longer reaches the agent there, and withholding `included` drops a JSON:API document's related records, as sent or inlined by `output.jsonapi`. **Upgrade:** nothing to do unless one of those lists names a paging key or a key holding one, which is then left out.
- `#[McpOutput(withhold:)]` on a class and `#[McpOutput]` on its method add up: the method's `fields` and `maxItems` win, and the keys either withholds are withheld. The method's attribute took the class's withholding away.
- `mcp-bridge:doctor` checks each guard of a server middleware that names several, such as `auth:mcp-bridge,api`, rather than reporting a guard named `mcp-bridge,api` as undefined.

### Changed

- `EnsureMcpAccess` runs before authentication in the middleware priority rather than last, so on Passport's approve route it can set the guard the server signs in on. It still runs after the session starts. With no server setting `oauth` it does what it did.
- Passport's consent controller is built again on each request to its consent routes while a server sets `oauth`, since a route keeps the controller it built, with the guard it was given, across requests under Octane.
- `EnsureMcpAccess` asks the `accessMcp` gate for the server a client names with `resource`, whether or not that server has a sign-in of its own, rather than letting the account through when the gate allows it any server, and asks it again for that server on approve. **Upgrade:** applies to every application with `EnsureMcpAccess` in `passport.middleware`, with or without a server's own sign-in. An account the gate denies the named server is turned away at the consent screen instead of approving a client whose token that server would refuse on every call. A client that names no server is let through as before.
- `EnsureMcpAccess` keeps the server and the person with each approval Passport puts on screen, keyed by its `authToken`, and an approve answered by someone other than the person it was shown to, signed in on the same guard since, is refused with a `403`. On approve and deny the request attribute `mcp.server` is set only when the form's `auth_token` matches the approval on screen. What is kept is forgotten once Passport approves, denies or refuses that approval. An approve or deny the package refuses, for an account the gate denies by then, for someone else signed in since, or for a server set up wrongly by then (a scope repository that may drop its scope, or no `oauth.guard`), ends the approval, Passport's pending one with it, so nobody answers it later. **Upgrade:** applies to every application with `EnsureMcpAccess` in `passport.middleware`. The session key `mcp-bridge.oauth_server` now holds an array; a consent screen left open across the upgrade is answered without its server, so on a server with its own sign-in the person opens it again.
- With Passport installed, the package binds `Laravel\Passport\Bridge\ScopeRepository` to `KayedSpace\McpBridge\Security\ScopeRepository`, which returns what Passport's returns and also keeps a server's scope that a client's own list of allowed scopes would drop. A binding made before the package registers is kept. While the container gives Passport a scope repository that is not this one or a subclass of it, the consent screen of a server that sets `oauth` is refused with an error naming the class, and so is exchanging a code or refreshing a token that carries a server's scope, which answers OAuth's `invalid_grant` with a `400` and logs a warning naming the cause, rather than issuing a token that may come out unbound; `mcp-bridge:doctor` fails that server's sign-in. **Upgrade:** nothing changes for an application with no server setting `oauth`. One that binds its own scope repository must extend this one for such a server's consent, codes and refreshes to work.
- What a parent class or a trait hides, at any depth, or a parent's or trait's method that a tool's method overrides, applies to the classes and methods that extend, use or override it, adding up with the class's and the method's own: `#[McpOutput]`'s `withhold`, and `#[McpParam]`'s `withhold` and `auditMask`. Nothing else is inherited: `#[McpTool]`, `#[McpIgnore]`, `#[McpScope]`, `#[McpAbility]`, `#[McpConfirm]`, `#[McpGroup]`, safety annotations and an `#[McpParam]`'s description are read from the class and the method alone, as before, so the tool set and each tool's authority do not change. **Upgrade:** no tool appears or disappears. A tool whose class extends a class, uses a trait or overrides a method declaring one of these now withholds or masks as declared there; `mcp-bridge:export --diff` shows the tools whose input changes.
- OAuth connections, on the Filament pages and in the token API, are read as someone's from what Passport stores and the configuration says, never from a client's grant types, its `provider` column or the default guard. The person asking is matched by their model's exact class and table against every user provider, the ones `auth.providers` lists and the ones a guard names, so a model extending another on a table of its own is not the other; someone no provider reads sees an empty list and revokes nothing. A token bound to a server belongs, by user id, to the people of that server's `oauth.guard`. An unbound token belongs to its user id only where every user provider reads the same class and table, a provider whose model cannot be built counting as another; anywhere else it is listed for nobody and revoked by nobody there, and the application revokes it through Passport. Matched on the user id alone, a person saw and could revoke the connections of someone with the same id on another user table. **Upgrade:** an application with one user table sees no change. One with several no longer lists its unbound connections, which closes that exposure; connections approved through a server's own sign-in stay listed for that server's people. Revoke a server's bound tokens before pointing its `oauth.guard` at another guard. A `connectionsQuery()` override is unaffected.
- `ramsey/uuid` (`^4.7`) is a direct requirement, for the idempotency header's UUIDs. Laravel already installs it.

## [0.2.5] - 2026-12-18

### Added

- Actions on a resource's `ManageRelatedRecords` pages: `<page>:<action>` for the page's header actions and `<page>:table:<action>` for its table's header and record actions, where `<page>` is the page's key in `getPages()`. The owner is found through the resource, the page's own `canAccess()` is asked for it as Filament asks on mount, and a related record is found through the page's table query, so another owner's record is not found. The tool's name adds the relationship, as a relation manager's does, and a record action takes the related key as `<relationship, singular>_<key>`. Nothing changes under `listed`. **Upgrade:** under `expose = all` these actions are found too, after every other page's, so an application on `all` with such pages gains change tools when it updates, each behind the write scope and the model policy's `viewAny` (or the resource's own check with `authority = resource`), as every action `all` finds is. `mcp-bridge:export --diff` lists them; switch one off with `'exclude' => true` on its entry, such as `'notes:table:delete' => ['exclude' => true]` under the resource in `sources.filament.actions`.
- `options_for` on a form built per record, `schema(fn ($record) => [...])`, named under its answers as `data.<field>`. Every `Select`, `Radio`, `CheckboxList` and `ToggleButtons` of such a form is asked this way, written down choices too, because the form writes down the record's own; a relationship's or a search's choices still come from a read tool. A refused answer on such a field lists the choices too.
- `options_for` on a field of a repeater's items, named `<repeater>.*.<field>` and answered for each item sent as `items`, each with its `path` and `options`.
- Both make `options_for` appear on more tools, which `mcp-bridge:export --diff` shows as changed tools.
- A `SelectFilter` with `relationship()` is offered on a list tool as the related record's key, as the table filters by it. It was left out before, because the filter form was read without the table's model. **Upgrade:** list tools on such tables gain a `filter.<name>` input, which `mcp-bridge:export --diff` shows. It is not offered when the resource or `security.withhold` withholds the relation, its title (`user.name`) or a `BelongsTo` foreign key (`user_id`), since filtering by the key would answer the withheld value a row at a time.
- `withhold_input` on a Filament resource entry or action entry: form fields an agent never fills, named by path (`meeting_url`, or `slots.room` for a field of a repeater's items). The action is still served: the field is left out of its input, and out of a per record form's `data` and `options_for`; sent anyway it is refused by name; the form keeps its own value, so an edit keeps what is saved. A repeater whose items hold such a field is left out of the input too, and refused when sent, since its items carry no key and a list an agent sends would drop or move values the agent never saw onto other items; the form's other fields are still the agent's to fill. The resource's names reach every action of it, and on a relation manager or a related page the related resource's too, found as for `exclude` below. `options_for` on such a field is refused. A form with no record that requires such a field is refused, as a lint error when listed and a warning under `expose = all`. A field a resource withholds from reads can now be kept out of every action's input as well, rather than only refused with the whole action through `security.withhold`. Default `[]` keeps today's behaviour.
- A Filament date or time input's description gives an example in the input's format, a date for a date picker (`2027-01-04`, format `date`) and a date and time for a time picker (`2027-01-04T09:30:00`). A time's description says the form reads it as a clock time and ignores any offset, and names the zone only when the picker fixes it with a string `timezone()`. A zone worked out per person or per record, a `timezone()` closure or Filament's default set for the signed-in person, cannot be known while the manifest compiles, so the description does not guess one: the answer names the zone each time was read in, as `time_zones`, and so does a confirmation of an action, for this person and record, before it runs. To do so an action whose form has a time field is mounted for its confirmation, as `modal_in_confirmation` mounts one; its modal's words stay out unless that setting is on, and a form that fails to open leaves the confirmation as it was. A form built per record carries the note in its `data` description, and a `DateTimePicker` without a time now declares format `date`. `mcp-bridge:export --diff` shows the tools as changed.
- A relationship filter's description says when no resource of the panel serves the related model, since its keys then come only from what other tools return.

### Fixed

- A record key the model's route binding refuses, such as a malformed UUID on a model with `HasUuids` or `HasUlids`, answers `MCP_BRIDGE_NOT_FOUND` from `get`, an action and a confirmation, as a well formed key that finds nothing does. So does a malformed related key on a relation manager or a related page, which on PostgreSQL reached the database as a query error. It answered `MCP_BRIDGE_SERVER_ERROR`.
- A button Filament turns into a link is refused, by the rule Filament uses: a create, edit or view button links to that page of the resource, or of a relation manager's or related page's `$relatedResource`, when the resource has the page and the action's model is blank or the resource's, unless the button is a `modal()` or keeps its click handler. Only an action's own `url()`, and a create button on a resource with a create page, were refused before. Filament does not mount such a button (checked on 5.12.6), so its tool answered `MCP_BRIDGE_FORBIDDEN` on every call and changed nothing. **Upgrade:** these tools disappear when the manifest is rebuilt, `mcp-bridge:export --diff` shows them removed, and an entry that lists one is now a lint error naming the page it links to. Serve that page instead: `create:create`, `edit:save`, or the resource's `get`.
- A button that only shows something, with no action closure and its modal's submit turned off, such as a table `ViewAction` on a resource with no view page, is refused. It was served as a change tool, behind the write scope, that changed nothing. **Upgrade:** these tools disappear when the manifest is rebuilt; `get` reads the record.
- A Filament action's tool is named for the action itself. Its name went through `naming.verbs`, the route vocabulary, so an action named `show` was called `filament_get_<model>` and collided with the resource's own `get` tool, and one named `list` with its `list` tool. **Upgrade:** only an action whose name is a key of `naming.verbs` (`index`, `show`, `store`, `destroy` by default; `update` keeps its name) or `list` is renamed, to `filament_<action>_<model>`. `mcp-bridge:export --diff` shows the rename. An agent or a saved prompt that used the old name needs the new one.
- An `ImageColumn` or `ImageEntry`, and the image columns and entries built on them, is left out of `list` and `get` by type, as a form's file upload already is, so an image's address never reaches an agent through a field nobody withheld. **Upgrade:** those fields disappear from the tools' output; the lint names each as left out.
- An action that cannot be resolved while the manifest compiles is refused with what Filament said, after the usual reason.
- `mcp-bridge:token` issues a token with an expiry in an application that has the date factory make immutable dates (`Date::use(CarbonImmutable::class)`). It threw a `TypeError` for any expiry, the 90 day default included, so only `--expires=never` worked. The token models' date properties are typed `CarbonInterface` for the same reason.
- An exception a source caught while running a call is reported to the application's exception handler whenever it answers a server error, as one thrown in a middleware already was: a Filament action, a model, a Laravel action or an OpenAPI request that threw, a job that could not be dispatched, a command that threw, an unreachable remote MCP server or OpenAPI API, and one thrown while a confirmation previews a Filament action. It left only the audit trail's line, so an error tracker never saw it. An application that wants one kind kept out of its tracker uses Laravel's own `dontReport` or `reportable`.
- Under `expose = all`, a relation manager or a page that manages related records whose related resource is excluded offers no actions, as that resource's own pages do not. Its related resource is the one it names in `$relatedResource`, or else the panel's resource for its relationship's model. Its actions were served through the owner's pages, which reached the excluded resource's records. A related page's actions are new in this release; a relation manager's were found before. **Upgrade:** on `all`, a relation manager whose related resource is excluded loses its tools when the manifest is rebuilt, and `mcp-bridge:export --diff` shows them removed. List one under `actions` to keep it.

### Changed

- The test suite runs a real Passport 13 access token, for an account keyed by UUID, through `auth:mcp-bridge,api` on a host-tenanted application: the Filament tools listed follow its scopes, or for a token holding only `mcp:use` the person's level through `GrantsMcpScopes`, a call is audited under the UUID, and the token is refused at another tenant's host. No code changed.
- The multi-tenancy and security pages say that an OAuth token is kept in its tenant by the application's tenant scoped user model alone, since token binding covers only the package's own tokens, and that on a user model without one it works at every tenant's host.
- The Filament page says which actions `expose = all` finds: not a list table's header actions, nor an action placed inside a schema.

## [0.2.4] - 2026-12-18

### Added

- `sources.filament.authority`: under `expose = all`, `resource` takes the default ability from the resource itself, as the person inside its panel: `mcp-bridge.canAccess,<Resource>` asks `Resource::canAccess()`, and a create's `mcp-bridge.canCreate,<Resource>` also asks `canCreate()`. A resource with no answer of its own, neither an override nor a policy method, is refused, and a resource that throws while asked hides the tool and reports the exception. Default `policy` keeps today's behaviour.
- `options_for` on a Filament tool whose form has a `Select`, `Radio`, `CheckboxList` or `ToggleButtons` with closure options: the call fills the form with the answers given and returns that field's choices, without running anything. It is neither confirmed nor answered from or spent against an idempotency key; the kill switch, scopes, abilities, the tool's rate limit (the write one, for an action) and the audit hold. Such tools gain this input, which `mcp-bridge:export --diff` shows as a changed tool; every other tool is unchanged. A refused answer on such a field also lists the choices offered for the answers given.
- An action entry's `accept_secrets` names form fields the action may take although they are secrets. See Changed.
- `sources.filament.modal_in_confirmation`: `true` adds the action's custom `modalHeading()` and its `modalDescription()`, worked out for the record as the caller, to the confirmation as `heading` and `description`. The preview then mounts the action as its modal opens, so an action this person may not run is answered at the first call instead of a handle. Default `false` keeps today's confirmations, since redaction and withholding cannot reach the application's own sentences.
- `sources.<key>.rate_limit` may be `['read' => ..., 'write' => ...]`, chosen by whether the tool compiles read only. A member that is not a rate, or another key, refuses the tools it would limit with `MCP_BRIDGE_INVALID_RATE_LIMIT`. A single rate keeps today's behaviour; an array was silently no limit before.
- The Filament activity page filters by person, searched by email, name or key among the people the page shows.
- The issued token's notification on both Filament token pages names each configured server and its address on the panel's host, under the plain text.
- An Arabic catalog (`resources/lang/ar`) for the token panel and the Filament pages; the panel lays itself out right to left in it. An application's own `lang/vendor/mcp-bridge/ar` still wins line by line.

### Changed

- A Filament action, create page or edit page whose form has a secret field, a `TextInput` marked `password()` or a field `security.redact` or `security.withhold` names (whole path or last segment, inside repeaters and builders too), is refused unless the entry's `accept_secrets` names it. Whatever an agent types passes through the company that runs it, and under `expose = all` every create and edit form that sets a password became such a tool. The lint reports it as an error when listed and a warning when `all` found it. The same check runs on every call, against the form built for the record, so a manifest compiled by 0.2.3 refuses the field at the call until it is rebuilt with `php artisan mcp-bridge:cache`. Security weakness.

## [0.2.3] - 2026-12-16

### Added

- `KayedSpace\McpBridge\Http\Middleware\EnsureMcpAccess` asks the `accessMcp` gate at Passport's consent screen, so an account it denies cannot approve a client. It does nothing until an application adds it to `passport.middleware`.
- `mcp-bridge:doctor` checks that the tokens table's owner column can hold the keys of the guard's user model, and names the `database.morph_key_type` value that fixes it when it cannot.
- `mcp-bridge:export --diff=<file>` compares the compiled tools with an earlier JSON export and exits `1` when a tool was added, removed or changed, for a CI step that should notice what agents can reach. Without the option the command behaves as before.

### Changed

- Requires `laravel/mcp` 1.2.1 or later. Earlier releases have a client that follows redirects from a remote MCP server ([GHSA-xm6v-m5jf-fqcc](https://github.com/laravel/mcp/security/advisories/GHSA-xm6v-m5jf-fqcc)), which the remote source connects through. Security weakness.
- The documentation lists the lowest versions every change is tested against (Laravel 13.46 and 12.77, `laravel/mcp` 1.2.1, Filament 5.12.1, Livewire 4.4.9, Passport 13.7.1), and explains what `tool_search_threshold` counts and how to keep a large panel's tool list useful.

## [0.2.2] - 2026-12-16

### Added

- `security.withhold`: key names an agent never receives from any tool, matched exactly, or as the last segment of a dotted key. A model column it names is left out of filters and sorts. Unlike `security.redact`, which takes any key containing an entry, withholding `address` leaves `billing_address` alone. Default `[]` keeps today's behaviour.
- `sources.filament.resources.<resource>.withhold`: fields of one resource that its list and get tools never read. Default keeps today's behaviour.
- Filament entries take `confirm` (`true` or `false`, over the inferred safety), `rate_limit` and `preview`, and `sources.filament.rate_limit` sets a limit for every Filament tool. Unset, each keeps today's behaviour.
- A confirmation names what the call acts on when the source can tell: the Filament source gives the record's title and the entry's `preview` fields under `confirmation.subject`, found as the caller, so a record they cannot reach is answered as not found. A source opts in by implementing the new `Contracts\PreviewsCalls`.
- `sources.filament.expose`: `all` serves every resource on the panel and every action its pages offer, each behind `sources.filament.scopes.read` or `.write` and the model policy's `viewAny` (or `create`, for a create), refused when either is missing; an entry overrides those or carries `exclude`. Default `listed` keeps today's behaviour: only listed resources and actions are served.
- An ability may be written as the `can:` middleware writes one, `viewAny,App\Models\Order`, which asks that model's policy. Before, such a string was one ability name that no application defines, so nothing that works today changes.
- Filament actions in every shape a person can click: list page header actions (`index:<action>`), the create and edit pages' own forms (`create:create`, `edit:save`, partial), relation manager header and record actions (`edit:<relationship>:<action>`), forms built per record (one `data` object, held on the call to the form that record gets), and modals that offer further footer actions (served as their own submit). A created record's key comes back as `record`. Each is opt-in per entry, as before.
- `McpBridgePlugin::make()->pages([...])` registers only the pages given. Without it, every page is registered, as today.
- The token pages' queries are protected hooks an application overrides in a subclass: `tokensQuery()` on both, and `owners()` and `issuableTo()` on the page for everyone's tokens.
- With `GrantsMcpScopes` bound, a level issued from the page for everyone's tokens is narrowed to the scopes the person holds, and a level they hold none of is refused under the field. Unbound, nothing changes.
- With `laravel/passport` installed, the Filament token pages list OAuth connections under the tokens: client, person, connected, last call and expiry, with a revoke that revokes the access token and its refresh tokens together, scoped as the tokens are.
- A Filament activity page, "MCP activity", over the audit trail: who, tool, outcome, client and when, scoped through the owner model's own query. It is among the plugin's default pages, so on upgrade whoever the `manageMcpTokens` gate allows sees a new navigation item; register the pages you want with `pages()` to leave it out.
- The token panel and the Filament pages read every label from `mcp-bridge::` translation files, published with `vendor:publish --tag=mcp-bridge-translations`, and the panel lays itself out right to left when the locale's `direction` line says `rtl`. English is unchanged.

### Changed

- The page for everyone's tokens picks the person from a search over the panel guard's user model, through its own query and global scopes, instead of an id or email typed in. It compares a key only with text that could be one, so a word never reaches a `uuid` column on PostgreSQL. It lists only tokens whose owner that query returns, so an administrator of one tenant no longer sees or revokes the tokens of another tenant's people when the user model is scoped. Security weakness.

- Filament list tools take the table's `search`, `sort`, `tab` and `filter.<name>` inputs, read from the table definition and applied through Filament's own filtered and sorted query. A filter, tab or column hidden from the caller answers a validation error naming it. A list called without them now applies the table's default filters, default sort and default tab, as the page does: before, it ignored default filter values and the default sort, so it could list rows the page does not show. Bug.
- The Filament source reads its resources inside `schema.context`, the class an application already uses to start a stand-in tenant for FormRequest rules, so a table or form that reads settings or the database can be read when the manifest compiles. Default keeps today's behaviour: with no context set, nothing changes.

### Fixed

- A call to a tool the caller cannot see, or to a name no tool has, left no trace, so a token trying names went unseen. Both are now recorded in the audit trail as refusals with `MCP_BRIDGE_UNKNOWN_TOOL`, a name no tool has under the source `unknown`, and a hidden tool's call also fires `ToolCalled`, so an existing listener receives refusals it did not before. Security weakness.

- Past `tool_search_threshold`, `execute_tools` answered a hidden tool with "is not available" and an unknown name with "was not found in the catalog", which told a token which names exist. It now answers both as a direct call does. Security weakness.

- A call made with a Passport 13 token was audited with no token, because Passport 13 hands back an access token that is not a model. Its type and id are now recorded. Bug.
- A job queued by a Passport 13 caller ran after the token was revoked, for the same reason, and a revoked Passport token was taken for a live one. The worker now refuses it. Security weakness.

- A Filament form is given its answers one field at a time, in the form's order, so a live field that clears a later one no longer clears the agent's answer to it. Bug.
- A Filament action on an existing record no longer fills a `security.fill_from_auth` field with the caller's id, which handed the record to whoever ran the action; only a call that makes a record fills it. Bug.
- A Filament resource whose `getPages()` threw while the manifest compiled failed the whole build. It is now refused on its own, with the exception's message, like any other resource that cannot be read. Bug.

## [0.2.1] - 2026-12-14

A fix release. Nothing to change in your application, your configuration or your database.

### Fixed

- A route call no longer leaves the caller signed in on other guards. A route tool gives the caller to every guard in `security.guards`, and with `security.route_guards` on to the guards the route's `auth:` middleware names. Only the default guard was put back afterwards, so the others kept the caller signed in for the rest of the process. Each of those guards now holds whoever it held before the call. Security weakness. (#6)
- A route call no longer changes which guard is the default. The route's `auth:` middleware left its guard as the application's default after the call. Every tool call now restores the default guard as well as the user. Bug. (#6)

## [0.2.0] - 2026-12-14

Filament resources and actions as tools, multi-tenant token binding, person-level scopes, OAuth through Passport, a JSON token API, an OpenAPI fallback for route schemas, and JSON:API output. Several changes refuse what 0.1 allowed; read "Upgrading" first.

### Upgrading

- Run the three new migrations: the owner key type, token binding and audit context. An application that calls `ignoreMigrations()` republishes them first.
- Rebuild the manifest (`php artisan mcp-bridge:cache`, or `optimize`). The manifest format is version 3, and a manifest cached by 0.1 is not read.
- `mcp-bridge:call` needs `--as=<id or email>`; it no longer calls as user 1.

### Changed: refuses what 0.1 allowed

- An action or job parameter typed as the user model is refused until `#[McpParam(fromAuth:)]` or `security.fill_from_auth` says what it means. Before, the agent chose the id. Security weakness.
- An action whose `rules()` cannot be read is refused rather than run unvalidated. Security weakness.
- `mcp-bridge:lint` reports unreadable rules as an error (`MCP_BRIDGE_LINT_RULES_UNREADABLE`).
- The Filament `McpTokens` page needs the `viewMcpBridge` gate outside the local environment, and its issue form starts with no scopes selected.

### Changed: exposes more than 0.1

- An action or job parameter typed as `Authenticatable` is served, always filled with the caller.
- Route and model tools whose FormRequest reads the bound model, the user or a tenant gain the fields those rules describe.
- Actions carrying `#[McpInput]` are served.

### Changed: what agents see

- A hidden or unknown tool answers with a tool error in the same words for both, instead of a JSON-RPC `-32602` error.
- JSON:API responses are shaped as rows with the related records those rows reference, limited and redacted like any list.
- Confirmation handles, idempotency keys and rate-limit windows include the caller's model class, so they reset once on deploy.
- A `tokens.max_lifetime` that is not a duration throws when a token is issued, instead of applying no cap.

### Added

- The `filament` source: resources as `filament_list_*` and `filament_get_*` read tools, and listed actions (`'<page>:<action>'` on `edit`, `view` or `table`) as change tools, run as the caller on the panel's guard through the resource's query and policies.
- `ManageMcpTokens`, a Filament page for administrators holding the `manageMcpTokens` gate.
- `security.default_scopes`, `GrantsMcpScopes`, `tokens.max_lifetime`, `database.morph_key_type`.
- OAuth through Passport, documented and tested end to end.
- A JSON token API behind `api.enabled`, off by default.
- Token binding to a tenant through `ResolvesTenant`, a multi-tenancy guide and the `assertTokenRefusedAt()` test helper.
- `schema.context` and stand-ins for FormRequest rules that read the route, the user or a tenant; `schema.openapi` as a fallback for routes with no readable rules.
- `output.jsonapi`, `security.route_guards`, `mcp-bridge:tools --as --scopes`, and `AddsAuditContext`.

### Fixed

- `upload_file` was listed to, and callable by, accounts the `accessMcp` gate turns away. Security weakness.
- Revoking a package or Sanctum token now stops jobs it already queued, and `sanctum.expiration` is honoured. Security weakness.
- The shipped `throttle:mcp` limiters keyed by user id alone, so two user models sharing an id shared a window. Bug.
- Nothing kept the token panel out of discovery in opt-out mode. Security weakness.
- Actions shaped `handle(Model $record, array $data, User $actor)` could not be called. Bug.

## [0.1.0] - 2026-11-01

The first release: routes, Artisan commands, jobs, actions, models, resources, remote MCP servers and OpenAPI documents as MCP tools on top of `laravel/mcp`, with scopes and abilities checked at listing and at call, confirmation for destructive work, rate limits, an audit trail, package tokens, a token panel at `/mcp-bridge`, and the `mcp-bridge:*` commands.

[0.2.63]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.62...v0.2.63
[0.2.62]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.61...v0.2.62
[0.2.61]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.60...v0.2.61
[0.2.60]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.59...v0.2.60
[0.2.59]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.58...v0.2.59
[0.2.58]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.57...v0.2.58
[0.2.57]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.56...v0.2.57
[0.2.56]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.55...v0.2.56
[0.2.55]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.54...v0.2.55
[0.2.54]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.53...v0.2.54
[0.2.53]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.52...v0.2.53
[0.2.52]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.51...v0.2.52
[0.2.51]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.5...v0.2.51
[0.2.5]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.4...v0.2.5
[0.2.4]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.3...v0.2.4
[0.2.3]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.2...v0.2.3
[0.2.2]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.1...v0.2.2
[0.2.1]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/kayedspace/laravel-mcp-bridge/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/kayedspace/laravel-mcp-bridge/releases/tag/v0.1.0
