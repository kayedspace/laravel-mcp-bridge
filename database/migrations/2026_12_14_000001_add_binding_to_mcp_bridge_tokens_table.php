<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The tenant a token was issued in, for an application that binds
 * `ResolvesTenant`. Nullable, because a single-tenant application never
 * fills it, and a new migration rather than an edit to the shipped one,
 * because an application that already ran that never runs it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection($this->connection());

        if (! $schema->hasTable($this->table()) || $schema->hasColumn($this->table(), 'binding')) {
            return;
        }

        $schema->table($this->table(), function (Blueprint $table): void {
            $table->string('binding')->nullable();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection());

        if ($schema->hasColumn($this->table(), 'binding')) {
            $schema->table($this->table(), fn (Blueprint $table) => $table->dropColumn('binding'));
        }
    }

    protected function table(): string
    {
        return config()->string('mcp-bridge.database.table_prefix', 'mcp_bridge_').'tokens';
    }

    protected function connection(): ?string
    {
        $connection = config('mcp-bridge.database.connection');

        return is_string($connection) && $connection !== '' ? $connection : null;
    }
};
