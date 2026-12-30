<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

test('coding activity is only visible to the student their coach and admins', function () {
    Http::fake(['wakatime.com/*' => Http::response(['data' => []])]);

    $coach = centralUser(['role' => ['coach']]);
    $formation = centralFormation(['user_id' => (string) $coach->id]);
    $student = centralUser();
    $classmate = centralUser();
    DB::connection('central')->table('users')
        ->whereIn('id', [$student->id, $classmate->id])
        ->update(['formation_id' => $formation->id]);
    DB::connection('central')->table('users')
        ->where('id', $student->id)
        ->update(['wakatime_api_key' => 'waka-secret-key']);
    $url = '/wakatime/'.$student->id;

    $this->getJson($url)->assertRedirect('/login');
    $this->actingAs($classmate->fresh())->getJson($url)->assertForbidden();
    $this->actingAs(centralUser(['role' => ['coach']]))->getJson($url)->assertForbidden();
    Http::assertNothingSent();

    foreach ([$student->fresh(), $coach, centralUser(['role' => ['admin']])] as $viewer) {
        $this->actingAs($viewer)->getJson($url)->assertOk();
    }
});
