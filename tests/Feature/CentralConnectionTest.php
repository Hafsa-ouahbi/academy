<?php

use App\Models\Central\Formation;
use App\Models\Central\User as CentralUser;
use App\Models\Course;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

test('central models read students coaches and classes', function () {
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
    DB::connection('central')->table('user_social_links')->insert([
        'user_id' => $student->id,
        'title' => 'GitHub',
        'url' => 'https://github.com/student',
        'sort_order' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $loaded = Formation::query()->with(['coach', 'students.socialLinks'])->find($formation->id);

    expect($loaded)->not->toBeNull()
        ->and($loaded->coach?->id)->toBe($coach->id)
        ->and($loaded->type)->toBe('media')
        ->and($loaded->class)->toBe('2')
        ->and($loaded->students)->toHaveCount(1)
        ->and($loaded->students->first()->name)->toBe('Student')
        ->and($loaded->students->first()->hasRole('student'))->toBeTrue()
        ->and($loaded->students->first()->socialLinks->first()->url)->toBe('https://github.com/student');
});

test('cached formation list can be read back from the cache', function () {
    config(['cache.default' => 'database']);
    Cache::forgetDriver();
    Cache::forget('central.formations.rows');

    $formation = centralFormation([
        'name' => 'Code 1',
        'category' => 'coding',
        'promo' => '2026',
    ]);

    expect(Formation::cachedList())->toHaveCount(1);

    $cached = Formation::cachedList();

    expect($cached->first())->toBeInstanceOf(Formation::class)
        ->and($cached->first()->id)->toBe($formation->id)
        ->and($cached->first()->type)->toBe('coding')
        ->and($cached->first()->class)->toBe('1')
        ->and($cached->filter(fn (Formation $class): bool => (int) $class->id === (int) $formation->id))->toHaveCount(1);
});

test('central models reject writes', function () {
    $user = centralUser();

    expect(fn () => User::query()->create([
        'name' => 'Nope',
        'email' => 'nope@example.test',
        'password' => 'secret',
    ]))->toThrow(\LogicException::class);

    expect(fn () => $user->update(['name' => 'Changed']))->toThrow(\LogicException::class);
    expect(fn () => User::query()->delete())->toThrow(\LogicException::class);
    expect(fn () => CentralUser::query()->whereKey($user->id)->update(['name' => 'Changed']))->toThrow(\LogicException::class);
    expect(fn () => Formation::query()->delete())->toThrow(\LogicException::class);

    expect($user->fresh()->name)->toBe('Test User');
});

test('central login resolves the central profile and academy courses still save', function () {
    $coach = centralUser([
        'name' => 'Course Coach',
        'role' => ['coach'],
    ]);

    \Illuminate\Support\Facades\Http::fake([
        'http://central.test/api/academy/token' => \Illuminate\Support\Facades\Http::response([
            'central_id' => $coach->id,
            'name' => 'Other Name',
            'roles' => ['student'],
        ]),
    ]);

    $this->get('/callback/code')->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($coach);

    $this->actingAs($coach)->post(route('courses.store'), [
        'title' => 'Laravel',
        'slug' => 'laravel',
        'description' => 'A course',
        'status' => 'draft',
    ])->assertRedirect(route('courses.index'));

    $course = Course::query()->where('title', 'Laravel')->first();

    expect($course)->not->toBeNull()
        ->and($course->created_by)->toBe($coach->id)
        ->and($coach->fresh()->hasRole('coach'))->toBeTrue();
});
