<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The exercise tables have older dates than the move to central ids. A database
 * that moved before they were added creates them afterwards, with foreign keys to
 * the local users and to the classes table that no longer exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['exercise_attempts' => 'user_id', 'exercise_classes' => 'classes_id'] as $table => $column) {
            $hasForeignKey = collect(Schema::getForeignKeys($table))
                ->contains(fn (array $key): bool => $key['columns'] === [$column]);

            if ($hasForeignKey) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropForeign([$column]));
            }
        }
    }

    public function down(): void
    {
        // The local user and class tables are no longer the source of these ids.
    }
};
