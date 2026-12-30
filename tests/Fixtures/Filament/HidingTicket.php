<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A ticket whose `$hidden` and `$visible`, and its author's `$hidden`, a test sets. */
class HidingTicket extends Ticket
{
    /** @var list<string> */
    public static array $hides = [];

    /** @var list<string> */
    public static array $shows = [];

    /** @var list<string> */
    public static array $authorHides = [];

    public function getHidden(): array
    {
        return self::$hides;
    }

    public function getVisible(): array
    {
        return self::$shows;
    }

    public function author(): BelongsTo
    {
        $author = parent::author();
        $author->getRelated()->makeHidden(self::$authorHides);

        return $author;
    }
}
