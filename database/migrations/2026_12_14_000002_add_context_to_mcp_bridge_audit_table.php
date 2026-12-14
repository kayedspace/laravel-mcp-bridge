<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the application's AddsAuditContext adds to a row, such as a
        // tenant or the OAuth client. Its own column, so the trail's fixed
        // fields never collide with an application's keys.
        Schema::connection($this->connection())->table($this->table(), function (Blueprint $table): void {
            $table->json('context')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection())->table($this->table(), function (Blueprint $table): void {
            $table->dropColumn('context');
        });
    }

    protected function table(): string
    {
        return config()->string('mcp-bridge.database.table_prefix', 'mcp_bridge_').'audit';
    }

    protected function connection(): ?string
    {
        $connection = config('mcp-bridge.database.connection');

        return is_string($connection) && $connection !== '' ? $connection : null;
    }
};
