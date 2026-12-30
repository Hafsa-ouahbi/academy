<?php

use App\Models\Concept;
use App\Models\Course;
use App\Models\Exercise;
use App\Models\Topic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->coach = centralUser(['role' => 'coach']);
    $this->class = centralFormation(['name' => 'Coding 1', 'user_id' => (string) $this->coach->id]);
    $this->student = centralUser(['role' => 'student', 'formation_id' => $this->class->id]);

    $course = Course::query()->create(['created_by' => $this->coach->id, 'title' => 'HTML', 'slug' => 'html', 'status' => 'published']);
    $concept = Concept::query()->create(['course_id' => $course->id, 'title' => 'Basics', 'order_index' => 1]);
    $topic = Topic::query()->create(['concept_id' => $concept->id, 'title' => 'Pages', 'order_index' => 1]);

    $this->exercise = Exercise::query()->create([
        'topic_id' => $topic->id, 'title' => 'Build a page', 'difficulty' => 'beginner', 'xp_reward' => 50, 'order_index' => 1,
        'correction_engine' => 'browser', 'exercise_type' => 'html', 'status' => 'published', 'passing_score' => 70,
    ]);
    $this->exercise->syncClasses([$this->class->id]);
});

it('opens the exercises page and lists the exercises of the student class', function () {
    $this->actingAs($this->student)
        ->get('/student/exercises')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('student/exercises/index'));

    $this->actingAs($this->student)
        ->getJson('/student/exercises')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->exercise->id);
});

it('opens one exercise and the exercise lab', function () {
    $this->actingAs($this->student)
        ->get("/student/exercises/{$this->exercise->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('student/exercises/show')
            ->where('exercise.id', $this->exercise->id));

    $this->actingAs($this->student)->get('/student/exercise-lab')->assertOk();
});

it('hides the exercise from a student of another class', function () {
    $other = centralUser(['role' => 'student', 'formation_id' => centralFormation(['name' => 'Coding 2'])->id]);

    $this->actingAs($other)->getJson('/student/exercises')->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($other)->get("/student/exercises/{$this->exercise->id}")->assertNotFound();
});

it('refuses users who are not students', function (string $path) {
    $this->actingAs($this->coach)->get($path)->assertForbidden();
})->with(['/student/exercises', '/student/exercise-lab']);
