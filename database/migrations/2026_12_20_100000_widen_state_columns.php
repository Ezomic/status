<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The state columns were created as string(10), but ServiceState::Maintenance is
     * 'maintenance', eleven characters. SQLite ignores varchar lengths, so it never
     * showed; PostgreSQL rejects the insert outright. Widened to 20 to leave room for
     * the next state without another migration.
     *
     * Skipped on SQLite: it does not enforce the length, and changing a column there
     * means rebuilding the table, which for checks is a copy of every row.
     */
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('checks', function (Blueprint $table) {
            $table->string('state', 20)->change();
        });

        Schema::table('services', function (Blueprint $table) {
            $table->string('current_state', 20)->default('unknown')->change();
        });

        Schema::table('incidents', function (Blueprint $table) {
            $table->string('severity', 20)->change();
        });
    }

    /**
     * Deliberately a no-op: narrowing back to 10 would fail on any row that already
     * holds 'maintenance', which is the bug this migration fixes.
     */
    public function down(): void
    {
        //
    }
};
