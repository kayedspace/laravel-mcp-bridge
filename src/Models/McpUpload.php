<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Models;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use KayedSpace\McpBridge\Models\Concerns\OnBridgeConnection;

/**
 * A file an agent staged, waiting to be used by a tool call, or a link one
 * is still to arrive through.
 *
 * Staged rather than sent inline because base64 inside tool arguments spends
 * the agent's context on bytes it cannot read, and breaks outright on
 * anything large. The agent uploads once, gets an id, and passes the id.
 *
 * @property string $id
 * @property string $disk
 * @property string $path
 * @property string $name
 * @property string|null $mime_type
 * @property int $size
 * @property string $uploader_type
 * @property int|string $uploader_id
 * @property string|null $server the server a link was made on, and the only one its file is used on
 * @property string|null $tenant the tenant a link was made in
 * @property string|null $tool the tool a link was made for; null for a file sent as base64
 * @property string|null $field
 * @property CarbonInterface|null $received_at when the file arrived through its link
 * @property CarbonInterface|null $claimed_at
 * @property CarbonInterface|null $expires_at the link's own end until its file arrives, the file's after
 */
class McpUpload extends Model
{
    use HasUuids;
    use OnBridgeConnection;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'received_at' => 'datetime',
            'claimed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    protected function bridgeTable(): string
    {
        return 'uploads';
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Whether it was staged, or its link asked for, by this actor. */
    public function belongsToActor(Authenticatable $actor): bool
    {
        $caller = $actor->getAuthIdentifier();

        return $this->uploader_type === $actor::class && is_scalar($caller) && (string) $this->uploader_id === (string) $caller;
    }

    /** @return MorphTo<Model, $this> */
    public function uploader(): MorphTo
    {
        return $this->morphTo();
    }

    /** Who it belongs to, or null when they are gone or are not a model that can be found by key. */
    public function owner(): ?Authenticatable
    {
        $owner = is_a($this->uploader_type, Model::class, true) ? $this->uploader : null;

        return $owner instanceof Authenticatable ? $owner : null;
    }

    public function ownerName(): ?string
    {
        $owner = $this->owner();
        // Not every application's people have a name in a column of that name.
        $name = $owner instanceof Model && ($owner->hasAttribute('name')) ? $owner->getAttribute('name') : null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    /** Whether this is a link nothing has arrived through yet. */
    public function isAwaited(): bool
    {
        return $this->tool !== null && $this->received_at === null;
    }
}
