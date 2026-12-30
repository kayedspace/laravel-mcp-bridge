<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property bool $hidden
 */
class Project extends Model
{
    protected $table = 'projects';

    protected $guarded = [];

    /** @return BelongsToMany<Person, $this, Membership> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Person::class, 'memberships')->using(Membership::class)->withPivot('id', 'role', 'token');
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /**
     * A relationship whose name is two words.
     *
     * @return HasMany<Task, $this>
     */
    public function openTasks(): HasMany
    {
        return $this->tasks()->where('done', false);
    }
}
