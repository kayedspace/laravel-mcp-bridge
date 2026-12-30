<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A record keyed by UUID, whose route binding refuses a malformed key.
 *
 * @property string $id
 * @property string $code
 * @property string|null $parent_id
 */
class Voucher extends Model
{
    use HasUuids;
    use SoftDeletes;

    protected $table = 'vouchers';

    protected $guarded = [];

    /** @return HasMany<Voucher, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(Voucher::class, 'parent_id');
    }
}
