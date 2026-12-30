<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * App\Models\User and Formation now read the central database, so every stored
 * user or class id must become a central id. This has to run before the next
 * migrations drop the foreign keys and the local classes, which hold the mapping.
 */
return new class extends Migration
{
    /** Moves ids out of the way so swapped ids never collide on a unique index. */
    private const OFFSET = 1_000_000_000_000;

    private const ROOM_PATTERN = '/^academy-class-(\d+)$/';

    /** @var array<string, string> */
    private array $userColumns = [
        'passkeys' => 'user_id',
        'courses' => 'created_by',
        'classroom_sessions' => 'host_id',
        'classroom_participants' => 'user_id',
        'classroom_messages' => 'sender_id',
        'classroom_resources' => 'uploaded_by',
        'classroom_attendance' => 'user_id',
        'lesson_completions' => 'student_id',
        'exercise_submissions' => 'student_id',
        'quiz_attempts' => 'student_id',
        'course_enrollments' => 'student_id',
        'promotion_students' => 'student_id',
        'quiz_questions' => 'reviewed_by',
        'classroom_recordings' => 'created_by',
        'classroom_recording_progresses' => 'user_id',
        'user_badges' => 'user_id',
        'exercise_attempts' => 'user_id',
    ];

    /** @var array<string, string> */
    private array $classColumns = [
        'classroom_recordings' => 'class_id',
        'exercise_classes' => 'classes_id',
    ];

    public function up(): void
    {
        // An old session holds a local id, which could now be someone else's
        // central id. Clear them first, even if the checks below stop.
        $this->clearSessions();

        if ($this->alreadyUsesCentralIds()) {
            return;
        }

        $classIds = DB::table('classes')->pluck('central_id', 'id');
        $sessions = $this->remappedClassroomSessions($classIds);
        $problems = [...$this->unmappedReferences(), ...$sessions['problems']];

        if ($problems !== []) {
            throw new RuntimeException(
                "Some rows cannot be matched to a central id. No id was changed. Fix or remove these rows, then run the migration again:\n- "
                .implode("\n- ", $problems)
            );
        }

        Schema::disableForeignKeyConstraints();

        try {
            DB::transaction(function () use ($sessions): void {
                foreach ($this->userColumns as $table => $column) {
                    $this->remapColumn($table, $column, 'users');
                }

                $this->mergeDuplicateExerciseClasses();

                foreach ($this->classColumns as $table => $column) {
                    $this->remapColumn($table, $column, 'classes');
                }

                $this->updateClassroomSessions($sessions['updates']);
                $this->remapQuizReviewers();
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        // Live flags are cached under the old class ids.
        $classIds->keys()->each(fn ($id) => Cache::forget('classroom_session_live_'.$id));
    }

    public function down(): void
    {
        // The application only understands central ids. Restore a backup instead.
    }

    private function clearSessions(): void
    {
        $connection = config('session.connection');
        $table = config('session.table', 'sessions');

        if (Schema::connection($connection)->hasTable($table)) {
            DB::connection($connection)->table($table)->delete();
        }
    }

    /**
     * Databases that ran the later migrations before this one existed have been
     * storing central ids since then.
     */
    private function alreadyUsesCentralIds(): bool
    {
        return ! Schema::hasTable('classes')
            || DB::table(config('database.migrations.table', 'migrations'))
                ->where('migration', '2026_12_07_120000_drop_local_user_and_class_foreign_keys')
                ->exists();
    }

    /**
     * @return list<string>
     */
    private function unmappedReferences(): array
    {
        $problems = [];

        foreach (['users' => $this->userColumns, 'classes' => $this->classColumns] as $parent => $columns) {
            foreach ($columns as $table => $column) {
                $ids = DB::table($table)
                    ->leftJoin($parent.' as parent', 'parent.id', '=', "$table.$column")
                    ->whereNotNull("$table.$column")
                    ->whereNull('parent.central_id')
                    ->distinct()
                    ->pluck("$table.$column");

                if ($ids->isNotEmpty()) {
                    $problems[] = "$table.$column: no central id for local $parent ".$ids->take(20)->implode(', ');
                }
            }
        }

        return $problems;
    }

    /**
     * Two local copies of one central class would give an exercise the same
     * class twice, which the unique index refuses. One link is enough.
     */
    private function mergeDuplicateExerciseClasses(): void
    {
        $links = DB::table('exercise_classes')
            ->join('classes', 'classes.id', '=', 'exercise_classes.classes_id')
            ->orderBy('exercise_classes.id')
            ->get(['exercise_classes.id', 'exercise_classes.exercise_id', 'classes.central_id']);

        $kept = $links->unique(fn ($link) => $link->exercise_id.'-'.$link->central_id);

        DB::table('exercise_classes')
            ->whereIn('id', $links->pluck('id')->diff($kept->pluck('id'))->all())
            ->delete();
    }

    private function remapColumn(string $table, string $column, string $parent): void
    {
        DB::table($table)->whereNotNull($column)->update([
            $column => DB::raw(self::OFFSET." + (select central_id from $parent where $parent.id = $table.$column)"),
        ]);

        DB::table($table)->whereNotNull($column)->update([
            $column => DB::raw("$column - ".self::OFFSET),
        ]);
    }

    /**
     * Classroom sessions keep the class id inside text and JSON.
     *
     * @param  Collection<int, int>  $classIds
     * @return array{updates: array<int, array<string, string>>, problems: list<string>}
     */
    private function remappedClassroomSessions(Collection $classIds): array
    {
        $updates = [];
        $problems = [];

        foreach (DB::table('classroom_sessions')->orderBy('id')->get() as $session) {
            $changes = [];
            $metadata = json_decode($session->metadata ?? '', true);
            $localIds = [];

            foreach (['external_group_id', 'jitsi_room_name'] as $column) {
                if (preg_match(self::ROOM_PATTERN, (string) $session->{$column}, $matches) === 1) {
                    $localIds[] = (int) $matches[1];
                    $changes[$column] = 'academy-class-'.$classIds->get((int) $matches[1]);
                }
            }

            if (is_array($metadata) && isset($metadata['academy_class_id'])) {
                $localIds[] = (int) $metadata['academy_class_id'];
                $metadata['academy_class_id'] = $classIds->get((int) $metadata['academy_class_id']);
                $changes['metadata'] = json_encode($metadata);
            }

            foreach (array_unique($localIds) as $localId) {
                if (! $classIds->get($localId)) {
                    $problems[] = "classroom_sessions row {$session->id}: no central id for local class $localId";
                }
            }

            $updates[$session->id] = $changes;
        }

        $duplicates = collect($updates)->pluck('external_group_id')->filter()->duplicates()->unique();

        if ($problems === [] && $duplicates->isNotEmpty()) {
            $problems[] = 'classroom_sessions: several rows would become the same class: '.$duplicates->implode(', ');
        }

        return ['updates' => array_filter($updates), 'problems' => $problems];
    }

    /**
     * @param  array<int, array<string, string>>  $updates
     */
    private function updateClassroomSessions(array $updates): void
    {
        foreach ($updates as $id => $changes) {
            if (isset($changes['jitsi_room_name'])) {
                DB::table('classroom_sessions')->where('id', $id)->update(['jitsi_room_name' => 'remapping-'.$id]);
            }
        }

        foreach ($updates as $id => $changes) {
            DB::table('classroom_sessions')->where('id', $id)->update($changes);
        }
    }

    /**
     * Quiz reviews are also copied as JSON in the description. The copy has no
     * foreign key, so a reviewer who no longer exists is cleared.
     */
    private function remapQuizReviewers(): void
    {
        $userIds = DB::table('users')->pluck('central_id', 'id');

        foreach (DB::table('quizzes')->whereNotNull('description')->get(['id', 'description']) as $quiz) {
            $data = json_decode($quiz->description, true);

            if (! is_array($data) || ! is_array($data['question_reviews'] ?? null)) {
                continue;
            }

            foreach ($data['question_reviews'] as $questionId => $review) {
                if (is_array($review) && isset($review['reviewed_by'])) {
                    $data['question_reviews'][$questionId]['reviewed_by'] = $userIds->get((int) $review['reviewed_by']);
                }
            }

            DB::table('quizzes')->where('id', $quiz->id)->update(['description' => json_encode($data)]);
        }
    }
};
