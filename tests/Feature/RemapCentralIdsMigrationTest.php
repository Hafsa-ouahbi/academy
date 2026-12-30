<?php

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * These tests run the real migrations on their own database file, stopping just
 * before the switch to central ids so rows with local ids can be added.
 */

beforeEach(function () {
    $this->databasePath = tempnam(sys_get_temp_dir(), 'academy-remap-');
    config([
        'database.connections.remap' => [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
            // Only speeds up the test: nothing has to survive a crash.
            'synchronous' => 'OFF',
            'journal_mode' => 'MEMORY',
        ],
        'database.default' => 'remap',
    ]);

    remapMigrate(remapMigrations()->filter(fn (string $file) => basename($file) < '2026_12_07'));

    // Local ids 1 and 2 are swapped in the central database.
    foreach ([1 => 2, 2 => 1, 3 => 30] as $id => $centralId) {
        DB::table('users')->insert([
            'id' => $id, 'central_id' => $centralId, 'name' => "Local $id", 'email' => "local$id@example.test", 'promo' => null,
        ]);
        DB::table('classes')->insert(['id' => $id, 'central_id' => $centralId, 'name' => "Class $id"]);
    }
});

afterEach(function () {
    DB::purge('remap');
    @unlink($this->databasePath);
});

function remapMigrations(): Collection
{
    return collect(glob(database_path('migrations/*.php')));
}

function remapMigrate(Collection $files): void
{
    Artisan::call('migrate', ['--path' => $files->values()->all(), '--realpath' => true, '--force' => true]);
}

/**
 * Every column that points at a local user or class, read from the schema.
 *
 * @return Collection<int, array{table: string, column: string, parent: string}>
 */
function remapReferences(): Collection
{
    $dropped = ['user_roles', 'user_classes', 'user_class', 'socials', 'waka_times'];

    return collect(Schema::getTableListing(schemaQualified: false))
        ->diff($dropped)
        ->flatMap(fn (string $table) => collect(Schema::getForeignKeys($table))
            ->whereIn('foreign_table', ['users', 'classes'])
            ->map(fn (array $key) => [
                'table' => $table,
                'column' => $key['columns'][0],
                'parent' => $key['foreign_table'],
            ]))
        ->values();
}

/** Adds a row, filling the other required columns with placeholder values. */
function remapInsert(string $table, int $row, array $values): void
{
    foreach (Schema::getColumns($table) as $column) {
        if (array_key_exists($column['name'], $values) || $column['nullable'] || $column['default'] !== null) {
            continue;
        }

        $values[$column['name']] = match (true) {
            in_array($column['name'], ['id', 'order_index'], true) => $row,
            str_contains($column['type_name'], 'int') => 1,
            default => "$table-{$column['name']}-$row",
        };
    }

    DB::table($table)->insert($values);
}

function remapSeedReferences(): Collection
{
    $references = remapReferences();

    Schema::disableForeignKeyConstraints();
    foreach ($references->groupBy('table') as $table => $columns) {
        foreach ([1, 2, 3] as $row) {
            remapInsert($table, $row, $columns->mapWithKeys(fn ($reference) => [$reference['column'] => $row])->all());
        }
    }
    Schema::enableForeignKeyConstraints();

    return $references;
}

test('local user and class ids become central ids before the mapping is dropped', function () {
    $references = remapSeedReferences();

    expect($references->pluck('table')->unique()->count())->toBeGreaterThanOrEqual(16);

    foreach ([1, 2] as $id) {
        DB::table('classroom_sessions')->where('id', $id)->update([
            'external_group_id' => "academy-class-$id",
            'jitsi_room_name' => "academy-class-$id",
            'metadata' => json_encode(['academy_class_id' => $id, 'note' => 'kept']),
        ]);
    }
    DB::table('quizzes')->insert([
        'title' => 'Quiz', 'passing_score' => 70, 'order_index' => 1,
        'description' => json_encode(['question_reviews' => [
            '1' => ['status' => 'approved', 'reviewed_by' => 3],
            '2' => ['status' => 'approved', 'reviewed_by' => 99],
        ]]),
    ]);
    DB::table('sessions')->insert(['id' => 'old-session', 'user_id' => 1, 'payload' => '', 'last_activity' => time()]);

    remapMigrate(remapMigrations());

    foreach ($references as ['table' => $table, 'column' => $column]) {
        expect(DB::table($table)->orderBy('id')->pluck($column, 'id')->map(fn ($id) => (int) $id)->all())
            ->toBe([1 => 2, 2 => 1, 3 => 30], "$table.$column");
    }

    $session = DB::table('classroom_sessions')->find(1);
    expect($session->external_group_id)->toBe('academy-class-2')
        ->and($session->jitsi_room_name)->toBe('academy-class-2')
        ->and(json_decode($session->metadata, true))->toBe(['academy_class_id' => 2, 'note' => 'kept']);

    $reviews = json_decode(DB::table('quizzes')->value('description'), true)['question_reviews'];
    expect($reviews['1']['reviewed_by'])->toBe(30)
        ->and($reviews['2']['reviewed_by'])->toBeNull();

    expect(DB::table('sessions')->count())->toBe(0)
        ->and(Schema::hasTable('classes'))->toBeFalse();
});

test('rows without a central id stop the migration and nothing is changed or dropped', function (string $case) {
    remapSeedReferences();
    DB::table('sessions')->insert(['id' => 'old-session', 'user_id' => 1, 'payload' => '', 'last_activity' => time()]);

    $message = match ($case) {
        'user' => 'courses.created_by: no central id for local users 3',
        'room' => 'classroom_sessions row 1: no central id for local class 99',
    };
    $case === 'user'
        ? DB::table('users')->where('id', 3)->update(['central_id' => null])
        : DB::table('classroom_sessions')->where('id', 1)->update(['external_group_id' => 'academy-class-99']);

    expect(fn () => remapMigrate(remapMigrations()))->toThrow(RuntimeException::class, $message);

    expect(DB::table('courses')->orderBy('id')->pluck('created_by')->map(fn ($id) => (int) $id)->all())->toBe([1, 2, 3])
        ->and(DB::table('classes')->count())->toBe(3)
        ->and(Schema::getForeignKeys('courses'))->not->toBeEmpty()
        ->and(DB::table('sessions')->count())->toBe(0);

    // Fixing the row is enough to continue.
    DB::table('users')->where('id', 3)->update(['central_id' => 30]);
    DB::table('classroom_sessions')->where('id', 1)->update(['external_group_id' => null]);
    remapMigrate(remapMigrations());

    expect((int) DB::table('courses')->where('id', 3)->value('created_by'))->toBe(30);
})->with(['user', 'room']);

test('a database that already switched to central ids is left alone', function () {
    remapMigrate(remapMigrations()->reject(fn (string $file) => str_contains($file, 'remap_local_ids')));
    DB::table('courses')->insert(['created_by' => 1, 'title' => 'New', 'slug' => 'new']);

    remapMigrate(remapMigrations());

    expect((int) DB::table('courses')->value('created_by'))->toBe(1);
});

test('exercise attempts and exercise classes follow the central ids', function () {
    DB::table('users')->insert(['id' => 5, 'central_id' => 50, 'name' => 'Local 5', 'email' => 'local5@example.test', 'promo' => null]);
    DB::table('classes')->insert([
        ['id' => 5, 'central_id' => 50, 'name' => 'Class 5'],
        ['id' => 6, 'central_id' => 50, 'name' => 'Second copy of class 5'],
    ]);

    Schema::disableForeignKeyConstraints();
    remapInsert('exercise_attempts', 1, ['exercise_id' => 1, 'user_id' => 5]);
    remapInsert('exercise_classes', 1, ['exercise_id' => 1, 'classes_id' => 5]);
    remapInsert('exercise_classes', 2, ['exercise_id' => 1, 'classes_id' => 6]);
    remapInsert('exercise_classes', 3, ['exercise_id' => 2, 'classes_id' => 6]);
    Schema::enableForeignKeyConstraints();

    remapMigrate(remapMigrations());

    expect((int) DB::table('exercise_attempts')->value('user_id'))->toBe(50)
        ->and(DB::table('exercise_classes')->orderBy('id')->get(['exercise_id', 'classes_id'])->map(fn ($link) => [(int) $link->exercise_id, (int) $link->classes_id])->all())
        ->toBe([[1, 50], [2, 50]]);
});

test('exercise tables added after the switch accept central ids', function () {
    remapMigrate(remapMigrations()->reject(fn (string $file) => str_contains($file, '_150000_')));

    // Recreate the tables the way a database that switched earlier would get them.
    $late = remapMigrations()->filter(fn (string $file) => preg_match('/exercise_(classes|attempts)_table/', $file) === 1);
    Schema::drop('exercise_attempts');
    Schema::drop('exercise_classes');
    DB::table('migrations')->whereIn('migration', $late->map(fn (string $file) => basename($file, '.php')))->delete();

    remapMigrate(remapMigrations());

    $references = fn (string $table) => collect(Schema::getForeignKeys($table))->pluck('foreign_table')->all();
    expect($references('exercise_attempts'))->toBe(['exercises'])
        ->and($references('exercise_classes'))->toBe(['exercises']);

    Schema::disableForeignKeyConstraints();
    remapInsert('exercises', 1, ['topic_id' => 1]);
    Schema::enableForeignKeyConstraints();

    remapInsert('exercise_attempts', 1, ['exercise_id' => 1, 'user_id' => 999]);
    remapInsert('exercise_classes', 1, ['exercise_id' => 1, 'classes_id' => 999]);

    expect(DB::table('exercise_attempts')->count())->toBe(1)
        ->and(DB::table('exercise_classes')->count())->toBe(1);
});
