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
        ->where('external_group_id', 'academy-class-'.$formation->id)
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

test('the video room name is private and changes for each live session', function () {
    [$coach, $student, $formation] = makeClassroomFixture();
    $this->withoutVite();

    $start = fn () => $this->actingAs($coach)
        ->postJson(route('classroom.sessions.start', $formation->id))
        ->assertOk()
        ->json('room_access.room_name');
    $studentStatus = fn () => $this->actingAs($student)
        ->getJson(route('classroom.sessions.status', $formation->id))
        ->assertOk();

    $this->actingAs($student)
        ->postJson(route('classroom.sessions.participants.join', $formation->id))
        ->assertOk()
        ->assertJsonPath('room_is_live', false)
        ->assertJsonPath('room_access.room_name', null);

    $this->actingAs($student)
        ->get(route('classroom.sessions.show', $formation->id))
        ->assertOk()
        ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->where('jitsiAccess.room_name', null)
            ->where('jitsiAccess.jwt', null));

    $first = $start();

    expect($first)->toMatch('/^lionsgeek-[a-z0-9]{40}$/')
        ->and($start())->toBe($first);
    $studentStatus()->assertJsonPath('room_access.room_name', $first);

    $this->actingAs($coach)
        ->postJson(route('classroom.sessions.stop', $formation->id))
        ->assertOk();
    $studentStatus()->assertJsonPath('room_access.room_name', null);

    expect($start())->not->toBe($first)
        ->and(ClassroomSession::query()->count())->toBe(1);
});

test('a person is only connected from the page they joined last', function () {
    [$coach, $student, $formation] = makeClassroomFixture();

    $this->actingAs($coach)
        ->postJson(route('classroom.sessions.start', $formation->id), ['connection_id' => 'coach-page'])
        ->assertOk();

    $join = fn (string $page) => $this->actingAs($student)
        ->postJson(route('classroom.sessions.participants.join', $formation->id), ['connection_id' => $page])
        ->assertOk();
    $leave = fn (string $page) => $this->actingAs($student)
        ->postJson(route('classroom.sessions.participants.leave', $formation->id), ['connection_id' => $page])
        ->assertOk();
    $status = fn ($user) => $this->actingAs($user)
        ->getJson(route('classroom.sessions.status', $formation->id))
        ->assertOk();

    $join('first-page');
    $status($student)->assertJsonPath('active_connection_id', 'first-page');

    $join('second-page');
    $status($student)->assertJsonPath('active_connection_id', 'second-page');
    $status($coach)->assertJsonPath('active_connection_id', 'coach-page');

    $leave('first-page')->assertJsonPath('participant.is_online', true);
    $leave('second-page')->assertJsonPath('participant.is_online', false);
});

test('a class started by an admin stays live while the admin is connected', function () {
    [$coach, $student, $formation] = makeClassroomFixture();
    $admin = centralUser(['name' => 'Admin', 'role' => ['admin']]);
    $post = fn ($user, string $route) => $this->actingAs($user)
        ->postJson(route('classroom.sessions.'.$route, $formation->id));
    $assertLive = fn (bool $live) => $this->actingAs($student)
        ->getJson(route('classroom.sessions.status', $formation->id))
        ->assertOk()
        ->assertJsonPath('room_is_live', $live);

    $post($admin, 'start')->assertOk();
    $post($student, 'participants.join')->assertOk()->assertJsonCount(3, 'participants');

    foreach (range(1, 4) as $ignored) {
        $this->travel(30)->seconds();
        $post($admin, 'heartbeat')->assertOk()->assertJsonPath('participant.is_online', true);
    }

    $assertLive(true);

    // Even without a participant row, the heartbeat renews the room.
    ClassroomParticipant::query()->where('user_id', $admin->id)->delete();
    $this->travel(60)->seconds();
    $post($admin, 'heartbeat')->assertOk();
    $this->travel(60)->seconds();
    $assertLive(true);

    // Once the admin is gone, the next refresh removes them and the class ends.
    $this->travel(100)->seconds();
    $post($student, 'participants.join')->assertOk()->assertJsonCount(2, 'participants');
    $assertLive(false);
});
