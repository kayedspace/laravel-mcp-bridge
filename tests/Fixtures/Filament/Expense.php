<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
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
}
