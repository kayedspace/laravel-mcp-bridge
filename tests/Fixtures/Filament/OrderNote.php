<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $order_id
 * @property int|null $user_id
 * @property string $body
 */
class OrderNote extends Model
{
    protected $table = 'order_notes';

    protected $guarded = [];
}
