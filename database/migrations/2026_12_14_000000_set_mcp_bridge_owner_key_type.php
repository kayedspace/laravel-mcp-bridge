<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The owner column of tokens and uploads, in the key type the application's
 * users have.
 *
 * The tables are created with morphs(), an integer owner unless
 * Schema::morphUsingUuids() or morphUsingUlids() says otherwise, so an
 * application with UUID or ULID users and neither call could not issue a
 * token. `database.morph_key_type` names the type. A new migration rather
 * than an edit to the shipped ones, because an application that already ran
 * those never runs them again.
 *
 * A table that already holds rows is left alone: its rows were stored in the
 * column it has, so it works for them, and changing a column under live data
 * is the application's call.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = config('mcp-bridge.database.morph_key_type');

        if (! in_array($type, ['int', 'uuid', 'ulid'], true)) {
            return;
        }

        $this->retype('tokens', 'tokenable', $type, nullable: false);
        $this->retype('uploads', 'uploader', $type, nullable: true);
    }

    public function down(): void
    {
        // Nothing to undo: the create migrations drop the tables.
    }

    protected function retype(string $name, string $morph, string $type, bool $nullable): void
    {
        $schema = Schema::connection($this->connection());
        $table = config()->string('mcp-bridge.database.table_prefix', 'mcp_bridge_').$name;

        if (! $schema->hasTable($table) || DB::connection($this->connection())->table($table)->exists()) {
            return;
        }

        $schema->table($table, fn (Blueprint $table) => $table->dropMorphs($morph));

        $schema->table($table, fn (Blueprint $table) => match ([$type, $nullable]) {
            ['uuid', false] => $table->uuidMorphs($morph),
            ['uuid', true] => $table->nullableUuidMorphs($morph),
            ['ulid', false] => $table->ulidMorphs($morph),
            ['ulid', true] => $table->nullableUlidMorphs($morph),
            ['int', false] => $table->numericMorphs($morph),
            default => $table->nullableNumericMorphs($morph),
        });
    }

    protected function connection(): ?string
    {
        $connection = config('mcp-bridge.database.connection');

        return is_string($connection) && $connection !== '' ? $connection : null;
    }
};
