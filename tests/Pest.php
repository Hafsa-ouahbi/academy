<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function centralUser(array $attributes = []): \App\Models\User
{
    $role = $attributes['role'] ?? ['student'];
    unset($attributes['role']);

    if (is_string($role)) {
        $role = array_values(array_filter(array_map('trim', explode(',', $role))));
    }

    $id = $attributes['id'] ?? null;
    unset($attributes['id']);

    $row = array_merge([
        'name' => 'Test User',
        'email' => 'user-'.uniqid('', true).'@example.test',
        'password' => \Illuminate\Support\Facades\Hash::make('password'),
        'status' => 'active',
        'image' => 'pdp.png',
        'email_verified_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes, [
        'role' => json_encode(array_values($role)),
    ]);

    if ($id !== null) {
        $row['id'] = $id;
    }

    $newId = \Illuminate\Support\Facades\DB::connection('central')->table('users')->insertGetId($row);

    return \App\Models\User::query()->findOrFail($newId);
}

function centralFormation(array $attributes = []): \App\Models\Central\Formation
{
    $id = \Illuminate\Support\Facades\DB::connection('central')->table('formations')->insertGetId(array_merge([
        'name' => 'Web 1',
        'category' => 'Web',
        'promo' => '2026',
        'user_id' => null,
        'is_active' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));

    return \App\Models\Central\Formation::query()->findOrFail($id);
}

/** A central student belongs to one class, stored on the student. */
function assignCentralStudent(\App\Models\User $student, \App\Models\Central\Formation $class): void
{
    \Illuminate\Support\Facades\DB::connection('central')->table('users')
        ->where('id', $student->id)
        ->update(['formation_id' => $class->id]);

    $student->refresh();
}

/** A central class has one coach, stored on the class. */
function assignCentralCoach(\App\Models\User $coach, \App\Models\Central\Formation $class): void
{
    \Illuminate\Support\Facades\DB::connection('central')->table('formations')
        ->where('id', $class->id)
        ->update(['user_id' => (string) $coach->id]);

    $class->refresh();
}
