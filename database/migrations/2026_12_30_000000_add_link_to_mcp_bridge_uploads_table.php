<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an upload link was made for: the tool and its field, and the server
 * and tenant it may be used on. `received_at` is when the file arrived, null
 * until then. All nullable, because a file sent as base64 has none of them.
 */
return new class extends Migration
{
    protected const COLUMNS = ['server', 'tenant', 'tool', 'field', 'received_at'];

    public function up(): void
    {
        $schema = Schema::connection($this->connection());

        if (! $schema->hasTable($this->table()) || $schema->hasColumn($this->table(), 'received_at')) {
            return;
        }

        $schema->table($this->table(), function (Blueprint $table): void {
            $table->string('server')->nullable();
            $table->string('tenant')->nullable();
            $table->string('tool')->nullable();
            $table->string('field')->nullable();
            $table->timestamp('received_at')->nullable();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection());

        if ($schema->hasColumn($this->table(), 'received_at')) {
            $schema->table($this->table(), fn (Blueprint $table) => $table->dropColumn(self::COLUMNS));
        }
    }

    protected function table(): string
    {
        return config()->string('mcp-bridge.database.table_prefix', 'mcp_bridge_').'uploads';
    }

    protected function connection(): ?string
    {
        $connection = config('mcp-bridge.database.connection');

        return is_string($connection) && $connection !== '' ? $connection : null;
    }
};
