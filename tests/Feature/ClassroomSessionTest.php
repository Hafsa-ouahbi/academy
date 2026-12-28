<?php

use App\Models\ClassroomParticipant;
use App\Models\ClassroomSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

function makeClassroomFixture(): array
{
    $coach = centralUser([
        'name' => 'Coach',
        'role' => ['coach'],
    ]);
    $student = centralUser([
        'name' => 'Student',
        'role' => ['student'],
    ]);
    $formation = centralFormation([
        'name' => 'Media 2',
        'category' => 'media',
        'promo' => '2026',
        'user_id' => (string) $coach->id,
    ]);
    DB::connection('central')->table('users')->where('id', $student->id)->update([
        'formation_id' => $formation->id,
    ]);

    return [
        $coach,
        User::query()->findOrFail($student->id),
        $formation,
    ];
}

test('classroom status reads the room without creating a session', function () {
    [, $student, $formation] = makeClassroomFixture();

    $this->actingAs($student)
        ->getJson(route('classroom.sessions.status', $formation->id))
        ->assertOk()
        ->assertJsonPath('room_is_live', false)
        ->assertJsonPath('can_start_room', false);

    expect(ClassroomSession::query()->count())->toBe(0);

    $this->actingAs($student)
        ->postJson(route('classroom.sessions.start', $formation->id))
        ->assertForbidden();
});

test('an outsider cannot read a classroom', function () {
    [, , $formation] = makeClassroomFixture();
    $outsider = centralUser(['role' => ['student']]);

    $this->actingAs($outsider)
        ->getJson(route('classroom.sessions.status', $formation->id))
        ->assertForbidden();
});

test('leaving the page keeps the class live and ending it does not', function () {
    [$coach, $student, $formation] = makeClassroomFixture();

    $this->actingAs($coach)
        ->postJson(route('classroom.sessions.start', $formation->id))
        ->assertOk()
        ->assertJsonPath('room_is_live', true);

    expect(ClassroomSession::query()->count())->toBe(1);

    $this->actingAs($student)
        ->getJson(route('classroom.sessions.status', $formation->id))
        ->assertOk()
        ->assertJsonPath('room_is_live', true)
        ->assertJsonPath('can_start_room', false);

    expect(ClassroomSession::query()->count())->toBe(1);

    $this->actingAs($coach)
        ->postJson(route('classroom.sessions.participants.leave', $formation->id))
        ->assertOk();

    $this->actingAs($student)
        ->getJson(route('classroom.sessions.status', $formation->id))
        ->assertOk()
        ->assertJsonPath('room_is_live', true);

    $this->actingAs($coach)
        ->postJson(route('classroom.sessions.stop', $formation->id))
        ->assertOk()
        ->assertJsonPath('room_is_live', false);

    $this->actingAs($coach)
        ->postJson(route('classroom.sessions.heartbeat', $formation->id))
        ->assertOk();

    $this->actingAs($student)
        ->getJson(route('classroom.sessions.status', $formation->id))
        ->assertOk()
        ->assertJsonPath('room_is_live', false);
});

test('only a host heartbeat keeps the class live', function () {
    [$coach, $student, $formation] = makeClassroomFixture();

    $this->actingAs($coach)
        ->postJson(route('classroom.sessions.start', $formation->id))
        ->assertOk();

    $this->actingAs($student)
        ->postJson(route('classroom.sessions.participants.join', $formation->id))
        ->assertOk();

    $this->travel(70)->seconds();

    $this->actingAs($student)
        ->postJson(route('classroom.sessions.heartbeat', $formation->id))
        ->assertOk();

    $this->travel(30)->seconds();

    $this->actingAs($student)
        ->getJson(route('classroom.sessions.status', $formation->id))
        ->assertOk()
        ->assertJsonPath('room_is_live', false);

    $this->actingAs($coach)
        ->postJson(route('classroom.sessions.start', $formation->id))
        ->assertOk();

    $this->travel(70)->seconds();

    $this->actingAs($coach)
        ->postJson(route('classroom.sessions.heartbeat', $formation->id))
        ->assertOk();

    $this->travel(30)->seconds();

    $this->actingAs($student)
        ->getJson(route('classroom.sessions.status', $formation->id))
        ->assertOk()
        ->assertJsonPath('room_is_live', true);

    $this->travel(70)->seconds();

    $this->actingAs($student)
        ->getJson(route('classroom.sessions.status', $formation->id))
        ->assertOk()
        ->assertJsonPath('room_is_live', false);
});

test('a class roster keeps one profile per member', function () {
    [$coach, $student, $formation] = makeClassroomFixture();
    DB::connection('central')->table('users')->where('id', $coach->id)->update([
        'formation_id' => $formation->id,
        'role' => json_encode(['coach', 'student']),
    ]);
    $visitor = centralUser([
        'name' => 'Visitor',
        'role' => ['admin'],
    ]);

    $this->actingAs($coach)
        ->postJson(route('classroom.sessions.start', $formation->id))
        ->assertOk();

    $session = ClassroomSession::query()
        ->where('jitsi_room_name', 'academy-class-'.$formation->id)
        ->first();

    ClassroomParticipant::query()->create([
        'classroom_session_id' => $session->id,
        'user_id' => $visitor->id,
        'role' => 'host',
    ]);

    $this->actingAs($coach)
        ->postJson(route('classroom.sessions.start', $formation->id))
        ->assertOk()
        ->assertJsonCount(2, 'participants');

    $userIds = ClassroomParticipant::query()
        ->where('classroom_session_id', $session->id)
        ->pluck('user_id')
        ->map(fn ($id) => (int) $id)
        ->sort()
        ->values()
        ->all();

    expect($userIds)->toBe([(int) $coach->id, (int) $student->id])
        ->and(ClassroomParticipant::query()->where('user_id', $coach->id)->count())->toBe(1);
});
