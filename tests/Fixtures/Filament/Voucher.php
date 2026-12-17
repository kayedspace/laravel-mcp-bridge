<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A record keyed by UUID, whose route binding refuses a malformed key.
 *
 * @property string $id
 * @property string $code
 */
class Voucher extends Model
{
    use HasUuids;

    protected $table = 'vouchers';

    protected $guarded = [];
}
