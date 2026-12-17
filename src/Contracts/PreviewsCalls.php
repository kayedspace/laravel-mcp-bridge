<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Contracts;

use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolCall;

/**
 * What a call would act on, said before it runs, for the confirmation an
 * agent shows its user.
 *
 * A confirmation that repeats the arguments back says "close ticket 42",
 * and the person agreeing has to know which ticket that is. Nothing in
 * laravel/mcp or the framework previews a call, so a source that can name
 * the record does it here, as the caller, through the same checks the call
 * itself would meet: a record the caller cannot see is not found at the
 * preview, rather than named in it.
 *
 * Optional: a source that does not implement it confirms with the arguments
 * alone, as every source did before.
 */
interface PreviewsCalls
{
    /**
     * A successful result carries `subject`, an array of what the call acts
     * on (a record's title, a few of its fields), and may carry `heading`
     * and `description`, the words the application itself shows before the
     * person agrees; a failed one is answered instead of a confirmation handle.
     */
    public function preview(ToolCall $call): SourceResult;
}
