<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property int $salary
 */
class Person extends Model
{
    protected $table = 'people';

    protected $guarded = [];

    /** @var list<string> what a test adds to `$hidden` */
    public static array $hides = [];

    public function getHidden(): array
    {
        return self::$hides;
    }

    /** @return BelongsToMany<Project, $this> */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'memberships');
    }
}
