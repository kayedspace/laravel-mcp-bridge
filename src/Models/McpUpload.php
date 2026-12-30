<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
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

    /** Whether this is a link nothing has arrived through yet. */
    public function isAwaited(): bool
    {
        return $this->tool !== null && $this->received_at === null;
    }
}
