<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $user_id
 * @property string $title
 * @property string $status
 * @property string|null $headline
 * @property bool $hidden
 */
#[UsePolicy(OrderPolicy::class)]
class Order extends Model
{
    protected $table = 'orders';

    protected $guarded = [];

    protected $casts = ['hidden' => 'boolean'];

    /** @return BelongsTo<PanelUser, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(PanelUser::class);
    }

    /** @return HasMany<OrderNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(OrderNote::class);
    }
}
