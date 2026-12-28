<?php

use App\Models\ClassroomRecording;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

function productionClassroom(): array
{
    $coach = centralUser([
        'name' => 'Coach',
        'role' => ['coach'],
    ]);
    $student = centralUser([
        'name' => 'Student',
        'role' => ['student'],
        'wakatime_api_key' => 'waka-secret-key',
    ]);
    $formation = centralFormation([
        'name' => 'Media 2',
        'category' => 'media',
        'promo' => '2026',
        'user_id' => (string) $coach->id,
    ]);
    DB::connection('central')->table('users')->where('id', $student->id)->update([
        'formation_id' => $formation->id,
        'wakatime_api_key' => 'waka-secret-key',
    ]);

    return [
        $coach,
        User::query()->findOrFail($student->id),
        $formation,
    ];
}

function enableJitsiTokens(): void
{
    config([
        'services.jitsi.auth_enabled' => true,
        'services.jitsi.app_id' => 'academy-app',
        'services.jitsi.jwt_secret' => 'test-jitsi-secret',
        'services.jitsi.domain' => 'meet.example.test',
        'services.jitsi.jwt_audience' => 'jitsi',
        'services.jitsi.token_ttl_seconds' => 1200,
    ]);
}

function jitsiPayload(string $jwt): array
{
    $parts = explode('.', $jwt);
    $json = base64_decode(strtr($parts[1], '-_', '+/'));

    return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
}

test('class pages do not expose wakatime keys and the live entry follows the role', function () {
    [$coach, $student, $formation] = productionClassroom();
    $this->withoutVite();

    $this->actingAs($student)
        ->get('/classes/'.$formation->id)
        ->assertOk()
        ->assertDontSee('waka-secret-key', false)
        ->assertInertia(fn (Assert $page) => $page
            ->where('data.permissions.can_start_classroom', false)
            ->where('data.is_live', false)
            ->missing('data.students.0.wakaKey'));

    $this->actingAs($coach)
        ->get('/classes/'.$formation->id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('data.permissions.can_start_classroom', true)
            ->where('data.is_live', false));

    $this->actingAs($coach)
        ->postJson(route('classroom.sessions.start', $formation->id))
        ->assertOk();

    $this->actingAs($student)
        ->get('/classes/'.$formation->id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('data.is_live', true)
            ->where('data.permissions.can_start_classroom', false));
});

test('jitsi tokens make the coach a moderator and the student a member', function () {
    [$coach, $student, $formation] = productionClassroom();
    $this->withoutVite();
    enableJitsiTokens();

    $roomName = $this->actingAs($coach)
        ->postJson(route('classroom.sessions.start', $formation->id))
        ->assertOk()
        ->json('room_access.room_name');

    $coachPage = $this->actingAs($coach)
        ->get(route('classroom.sessions.show', $formation->id))
        ->assertOk()
        ->assertDontSee('waka-secret-key', false);

    $coachToken = null;
    $coachPage->assertInertia(function (Assert $page) use (&$coachToken, $roomName) {
        $coachToken = $page->toArray()['props']['jitsiAccess']['jwt'];

        return $page
            ->where('jitsiAccess.auth_enabled', true)
            ->where('jitsiAccess.room_name', $roomName);
    });

    $coachClaim = jitsiPayload($coachToken);
    expect($coachClaim['room'])->toBe($roomName)
        ->and($coachClaim['iss'])->toBe('academy-app')
        ->and($coachClaim['sub'])->toBe('meet.example.test')
        ->and($coachClaim['aud'])->toBe('jitsi')
        ->and($coachClaim['context']['user']['moderator'])->toBeTrue()
        ->and($coachClaim['context']['user']['affiliation'])->toBe('owner')
        ->and($coachClaim['exp'])->toBeGreaterThan(now()->getTimestamp());

    $parts = explode('.', $coachToken);
    $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $parts[0].'.'.$parts[1], 'test-jitsi-secret', true)), '+/', '-_'), '=');
    expect($parts[2])->toBe($expected);

    $studentToken = null;
    $this->actingAs($student)
        ->get(route('classroom.sessions.show', $formation->id))
        ->assertOk()
        ->assertInertia(function (Assert $page) use (&$studentToken) {
            $studentToken = $page->toArray()['props']['jitsiAccess']['jwt'];

            return $page->where('jitsiAccess.auth_enabled', true);
        });

    $studentClaim = jitsiPayload($studentToken);
    expect($studentClaim['context']['user']['moderator'])->toBeFalse()
        ->and($studentClaim['context']['user']['affiliation'])->toBe('member')
        ->and($studentClaim['room'])->toBe($roomName);
});

test('jitsi stays closed when token auth is enabled without a secret', function () {
    [$coach, , $formation] = productionClassroom();
    $this->withoutVite();
    config([
        'services.jitsi.auth_enabled' => true,
        'services.jitsi.jwt_secret' => '',
    ]);

    $this->actingAs($coach)
        ->postJson(route('classroom.sessions.start', $formation->id))
        ->assertOk()
        ->assertJsonPath('room_access.jwt', null);

    $this->actingAs($coach)
        ->get(route('classroom.sessions.show', $formation->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('jitsiAccess.auth_enabled', true)
            ->where('jitsiAccess.jwt', null));
});

test('a student cannot open another class recording and deletion removes the file', function () {
    [$coach, $student, $formation] = productionClassroom();
    $otherStudent = centralUser([
        'name' => 'Other Student',
        'role' => ['student'],
    ]);
    $otherFormation = centralFormation([
        'name' => 'Code 1',
        'category' => 'code',
        'promo' => '2026',
        'user_id' => (string) $coach->id,
    ]);
    DB::connection('central')->table('users')->where('id', $otherStudent->id)->update([
        'formation_id' => $otherFormation->id,
    ]);
    $otherStudent = User::query()->findOrFail($otherStudent->id);

    Storage::fake('local');
    Storage::fake('public');
    Storage::disk('local')->put('classroom/recordings/'.$formation->id.'/lesson.mp4', 'video');
    Storage::disk('public')->put('classroom/recording-thumbnails/'.$formation->id.'/lesson.jpg', 'image');

    $recording = ClassroomRecording::create([
        'class_id' => $formation->id,
        'title' => 'Lesson',
        'status' => 'ready',
        'provider' => 'manual_upload',
        'storage_disk' => 'local',
        'storage_path' => 'classroom/recordings/'.$formation->id.'/lesson.mp4',
        'thumbnail_path' => 'classroom/recording-thumbnails/'.$formation->id.'/lesson.jpg',
        'visibility' => 'class_students',
        'created_by' => $coach->id,
    ]);

    $this->actingAs($otherStudent)
        ->get(route('recordings.stream', $recording))
        ->assertForbidden();

    $this->actingAs($student)
        ->get(route('recordings.stream', $recording))
        ->assertOk();

    $this->actingAs($student)
        ->deleteJson(route('recordings.destroy', $recording))
        ->assertForbidden();

    Storage::disk('local')->assertExists($recording->storage_path);

    $this->actingAs($coach)
        ->deleteJson(route('recordings.destroy', $recording))
        ->assertOk();

    Storage::disk('local')->assertMissing($recording->storage_path);
    Storage::disk('public')->assertMissing($recording->thumbnail_path);
    expect(ClassroomRecording::query()->find($recording->id))->toBeNull();
});
