<?php

use App\Models\Central\Formation;
use App\Models\Concept;
use App\Models\Course;
use App\Models\Exercise;
use App\Models\Topic;
use App\Models\User;
use App\Services\Exercises\StudentExerciseVisibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function createStudentVisibilityUser(): User
{
    $student = centralUser([
        'name' => 'Exercise Visibility Student',
        'email' => 'exercise-visibility-student-'
            . Str::lower(Str::random(12))
            . '@example.test',
        'role' => 'student',
    ]);


    return $student;
}

function createStudentVisibilityClass(
    string $name,
    int $classNumber,
): Formation {
    return centralFormation([
        'name' => $name,
        'promo' => 6,
        'category' => 'coding',
        'start_time' => today()->subMonth()->toDateString(),
        'end_time' => today()->addMonth()->toDateString(),
    ]);
}

function assignStudentVisibilityStudentToClass(
    User $student,
    Formation $class,
): void {
    assignCentralStudent($student, $class);
}

function createStudentVisibilityTopic(): Topic
{
    $coach = centralUser([
        'name' => 'Exercise Visibility Coach',
        'email' => 'exercise-visibility-coach-'
            . Str::lower(Str::random(12))
            . '@example.test',
        'role' => 'coach',
    ]);

    $course = Course::query()->create([
        'created_by' => $coach->id,
        'title' => 'Exercise Visibility Course',
        'slug' => 'exercise-visibility-course-'
            . Str::lower(Str::random(8)),
        'status' => 'draft',
    ]);

    $concept = Concept::query()->create([
        'course_id' => $course->id,
        'title' => 'Exercise Visibility Concept',
        'order_index' => 1,
    ]);

    return Topic::query()->create([
        'concept_id' => $concept->id,
        'title' => 'Exercise Visibility Topic',
        'order_index' => 1,
    ]);
}

function createStudentVisibilityExercise(
    Topic $topic,
    int $orderIndex,
    string $status = 'published',
): Exercise {
    return Exercise::query()->create([
        'topic_id' => $topic->id,
        'title' => "Exercise Visibility {$orderIndex}",
        'description' => 'Build a semantic HTML page.',
        'difficulty' => 'beginner',
        'xp_reward' => 50,
        'order_index' => $orderIndex,
        'correction_engine' => 'browser',
        'exercise_type' => 'html',
        'correction_rules' => [
            'requiredFiles' => ['index.html'],
        ],
        'status' => $status,
        'passing_score' => 70,
        'published_at' => $status === 'published'
            ? now()
            : null,
    ]);
}

it('returns only published exercises targeted to the student class', function () {
    $student = createStudentVisibilityUser();

    $studentClass = createStudentVisibilityClass(
        'Promo 6 - Coding 1',
        1,
    );

    $otherClass = createStudentVisibilityClass(
        'Promo 6 - Coding 2',
        2,
    );

    assignStudentVisibilityStudentToClass($student, $studentClass);

    $topic = createStudentVisibilityTopic();

    $visibleExercise = createStudentVisibilityExercise($topic, 1);
    $otherClassExercise = createStudentVisibilityExercise($topic, 2);
    $draftExercise = createStudentVisibilityExercise($topic, 3, 'draft');
    $untargetedExercise = createStudentVisibilityExercise($topic, 4);

    $visibleExercise->syncClasses([$studentClass->id]);
    $otherClassExercise->syncClasses([$otherClass->id]);
    $draftExercise->syncClasses([$studentClass->id]);

    $exercises = app(StudentExerciseVisibilityService::class)
        ->visibleExercisesFor($student);

    expect($exercises->pluck('id')->all())
        ->toBe([$visibleExercise->id]);

    expect($exercises->first()->topic->concept->course->id)
        ->toBe($topic->concept->course->id);

    expect($exercises->pluck('id')->all())
        ->not->toContain($otherClassExercise->id)
        ->not->toContain($draftExercise->id)
        ->not->toContain($untargetedExercise->id);
});

it('returns an exercise only once when it targets several classes', function () {
    $student = createStudentVisibilityUser();

    $firstClass = createStudentVisibilityClass(
        'Promo 6 - Coding 1',
        1,
    );

    $secondClass = createStudentVisibilityClass(
        'Promo 6 - Coding 2',
        2,
    );

    assignStudentVisibilityStudentToClass($student, $firstClass);

    $topic = createStudentVisibilityTopic();

    $exercise = createStudentVisibilityExercise($topic, 1);

    $exercise->syncClasses([
        $firstClass->id,
        $secondClass->id,
    ]);

    $exercises = app(StudentExerciseVisibilityService::class)
        ->visibleExercisesFor($student);

    expect($exercises->pluck('id')->all())
        ->toBe([$exercise->id]);

    expect($exercises)->toHaveCount(1);
});

it('shows nothing to a class member who is not a student', function () {
    $coach = centralUser(['role' => 'coach']);
    $class = createStudentVisibilityClass('Promo 6 - Coding 1', 1);
    assignStudentVisibilityStudentToClass($coach, $class);

    $exercise = createStudentVisibilityExercise(createStudentVisibilityTopic(), 1);
    $exercise->syncClasses([$class->id]);

    expect(app(StudentExerciseVisibilityService::class)->visibleExercisesFor($coach))
        ->toBeEmpty();
});

it('shows nothing to a student without a class', function () {
    $exercise = createStudentVisibilityExercise(createStudentVisibilityTopic(), 1);
    $exercise->syncClasses([createStudentVisibilityClass('Promo 6 - Coding 1', 1)->id]);

    expect(app(StudentExerciseVisibilityService::class)->visibleExercisesFor(createStudentVisibilityUser()))
        ->toBeEmpty();
});
