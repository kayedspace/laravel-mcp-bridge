<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $title
 * @property bool $archived
 */
#[UsePolicy(TicketPolicy::class)]
class Ticket extends Model
{
    protected $table = 'tickets';

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected $casts = ['archived' => 'boolean'];

    /** @return BelongsTo<PanelUser, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(PanelUser::class, 'author_id');
    }

    /** @return HasMany<TicketReply, $this> */
    public function replies(): HasMany
    {
        return $this->hasMany(TicketReply::class);
    }
}
