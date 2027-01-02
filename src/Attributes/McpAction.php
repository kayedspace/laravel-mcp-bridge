<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Attributes;

use Attribute;

/**
 * One action of a Filament resource: the attribute form of a
 * `sources.filament.actions.<Resource>.<entry>` entry, with the same
 * settings. Written on the class that has the button, a page or a relation
 * manager, or on the resource class, keyed there as that entry is.
 *
 * Its own attribute because an action is usually a closure, with no class
 * or method of its own to carry #[McpIgnore], #[McpScope] or #[McpConfirm].
 * Read by `FilamentSource`.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class McpAction
{
    /**
     * @param  string|list<string>  $entry  on the resource `<page>:<action>` or `<page>:<relationship>:<action>`, beside the button the same, or what follows the page and the relationship: `<action>`, or `table:<action>` on a page for its table's; or several that share these settings
     * @param  bool  $exclude  the entry's `exclude`: never served
     * @param  list<string>  $scopes
     * @param  list<string>  $abilities
     * @param  bool|null  $confirm  true or false over the inferred safety; null infers
     * @param  list<string>  $withholdInput  the entry's `withhold_input`
     * @param  string|null  $rateLimit  the entry's `rate_limit`, such as '10/minute'
     * @param  list<string>  $preview  the entry's `preview`
     * @param  string|null  $name  the entry's `name`: what the tool is called, for an action whose own name another one has
     * @param  bool|null  $readForm  the entry's `read_form`: whether the tool also answers what its form holds; null leaves it to the panel or the source
     */
    public function __construct(
        public string|array $entry,
        public bool $exclude = false,
        public array $scopes = [],
        public array $abilities = [],
        public ?bool $confirm = null,
        public array $withholdInput = [],
        public ?string $rateLimit = null,
        public array $preview = [],
        public ?string $name = null,
        public ?bool $readForm = null,
    ) {}
}
