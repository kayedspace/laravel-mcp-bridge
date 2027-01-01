<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int|null $parent_id
 * @property string|null $title
 * @property string|null $answer
 * @property string|null $receipt
 * @property list<array<string, mixed>>|null $lines
 * @property array<string, mixed>|null $meta
 */
class Expense extends Model
{
    protected $table = 'expenses';

    protected $guarded = [];

    protected $casts = ['lines' => 'array', 'meta' => 'array'];

    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class);
    }

    /** @return HasMany<self, $this> */
    public function parts(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return BelongsToMany<self, $this> */
    public function related(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'related_expenses', 'expense_id', 'related_id');
    }
}
