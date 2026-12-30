<?php

use App\Models\Central\Formation;
use App\Models\User;
use App\Services\Exercises\ExerciseClassEligibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function createEligibilityServiceUser(string $role): User
{
    $user = centralUser([
        'name' => "Eligibility Service {$role}",
        'email' => 'eligibility-service-'
            . $role
            . '-'
            . Str::lower(Str::random(12))
            . '@example.test',
        'role' => $role,
    ]);


    return $user;
}

function createEligibilityServiceClass(array $overrides = []): Formation
{
    return centralFormation(array_merge([
        'name' => 'Promo 6 - Coding 1',
        'promo' => 6,
        'category' => 'coding',
        'start_time' => today()->subMonth()->toDateString(),
        'end_time' => today()->addMonth()->toDateString(),
    ], $overrides));
}

function assignEligibilityServiceCoachToClass(
    User $coach,
    Formation $class,
): void {
    assignCentralCoach($coach, $class);
}

it('returns only the coach assigned classes from the highest running promo', function () {
    $coach = createEligibilityServiceUser('coach');

    $olderPromoClass = createEligibilityServiceClass([
        'promo' => 5,
        'name' => 'Promo 5 - Coding 1',
    ]);

    $assignedCurrentClass = createEligibilityServiceClass([
        'promo' => 6,
        'name' => 'Promo 6 - Coding 1',
        'category' => 'coding',
    ]);

    $unassignedCurrentClass = createEligibilityServiceClass([
        'promo' => 6,
        'name' => 'Promo 6 - Media 1',
        'category' => 'media',
    ]);

    $futurePromoClass = createEligibilityServiceClass([
        'promo' => 7,
        'name' => 'Promo 7 - Coding 1',
        'start_time' => today()->addDay()->toDateString(),
        'end_time' => today()->addMonths(6)->toDateString(),
    ]);

    assignEligibilityServiceCoachToClass($coach, $olderPromoClass);
    assignEligibilityServiceCoachToClass($coach, $assignedCurrentClass);
    assignEligibilityServiceCoachToClass($coach, $futurePromoClass);

    $classes = app(ExerciseClassEligibilityService::class)
        ->currentClassesFor($coach);

    expect($classes->pluck('id')->all())
        ->toBe([$assignedCurrentClass->id]);

    expect($classes->first()->promo)->toBe('6')
        ->and($classes->first()->type)->toBe('coding')
        ->and($classes->first()->class)->toBe('1');

    expect($classes->pluck('id')->all())
        ->not->toContain($olderPromoClass->id)
        ->not->toContain($unassignedCurrentClass->id)
        ->not->toContain($futurePromoClass->id);
});

it('allows an admin to target every class from the highest running promo', function () {
    $admin = createEligibilityServiceUser('admin');

    $codingClass = createEligibilityServiceClass([
        'promo' => 6,
        'name' => 'Promo 6 - Coding 1',
        'category' => 'coding',
    ]);

    $mediaClass = createEligibilityServiceClass([
        'promo' => 6,
        'name' => 'Promo 6 - Media 1',
        'category' => 'media',
    ]);

    createEligibilityServiceClass([
        'promo' => 5,
        'name' => 'Promo 5 - Coding 1',
        'category' => 'coding',
    ]);

    $classes = app(ExerciseClassEligibilityService::class)
        ->currentClassesFor($admin);

    expect($classes->pluck('id')->sort()->values()->all())
        ->toBe([
            $codingClass->id,
            $mediaClass->id,
        ]);
});

it('ignores classes that are finished or not started', function () {
    $admin = createEligibilityServiceUser('admin');

    createEligibilityServiceClass([
        'promo' => 8,
        'name' => 'Promo 8 - Finished',
        'end_time' => today()->subDay()->toDateString(),
    ]);

    createEligibilityServiceClass([
        'promo' => 9,
        'name' => 'Promo 9 - Future',
        'start_time' => today()->addDay()->toDateString(),
        'end_time' => today()->addMonths(6)->toDateString(),
    ]);

    $classes = app(ExerciseClassEligibilityService::class)
        ->currentClassesFor($admin);

    expect($classes)->toBeEmpty();
});

it('treats a class without an end date as still running', function (?string $endTime) {
    $coach = createEligibilityServiceUser('coach');

    $class = createEligibilityServiceClass(['end_time' => $endTime]);
    assignEligibilityServiceCoachToClass($coach, $class);

    expect(app(ExerciseClassEligibilityService::class)->currentClassIdsFor($coach)->all())
        ->toBe([$class->id]);
})->with([null, '', 'NULL']);

it('compares promos as numbers', function () {
    $admin = createEligibilityServiceUser('admin');

    createEligibilityServiceClass(['promo' => '9', 'name' => 'Promo 9 - Coding 1']);
    $newest = createEligibilityServiceClass(['promo' => '10', 'name' => 'Promo 10 - Coding 1']);

    expect(app(ExerciseClassEligibilityService::class)->currentClassIdsFor($admin)->all())
        ->toBe([$newest->id]);
});

it('gives no class to a user who is neither an admin nor a coach', function () {
    $student = createEligibilityServiceUser('student');

    assignEligibilityServiceCoachToClass($student, createEligibilityServiceClass());

    expect(app(ExerciseClassEligibilityService::class)->currentClassesFor($student))->toBeEmpty();
});
