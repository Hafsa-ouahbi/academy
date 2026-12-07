<?php

use App\Models\User;
use Laravel\Fortify\Features;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

test('login screen can be rendered', function () {
    $response = $this->get(route('login'));

    $response->assertRedirect();
});

test('central callback logs in the matching user without changing central data', function () {
    $user = centralUser([
        'name' => 'Amina',
        'role' => ['student'],
    ]);

    \Illuminate\Support\Facades\Http::fake([
        'http://central.test/api/academy/token' => \Illuminate\Support\Facades\Http::response([
            'central_id' => $user->id,
            'name' => 'Changed Name',
            'email' => 'changed@example.test',
            'roles' => ['admin'],
            'avatar' => 'pdp.png',
        ]),
    ]);

    $response = $this->get('/callback/test-code');

    $response->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->name)->toBe('Amina');
    expect($user->fresh()->hasRole('student'))->toBeTrue();
    expect($user->fresh()->hasRole('admin'))->toBeFalse();
});

test('users with two factor enabled are redirected to two factor challenge', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = centralUser([
        'two_factor_secret' => encrypt('secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
        'two_factor_confirmed_at' => now(),
    ]);

    $response = $this->post(route('login'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $response->assertRedirect(route('two-factor.login'));
    $response->assertSessionHas('login.id', $user->id);
    $this->assertGuest();
});

test('users can not authenticate with invalid password', function () {
    $user = centralUser();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function () {
    $user = centralUser();

    $response = $this->actingAs($user)->post(route('logout'));

    $response->assertRedirect(route('home'));

    $this->assertGuest();
});

test('an unknown central user is not logged in', function () {
    \Illuminate\Support\Facades\Http::fake([
        'http://central.test/api/academy/token' => \Illuminate\Support\Facades\Http::response([
            'central_id' => 99999,
            'name' => 'Missing',
        ]),
    ]);

    $this->get('/callback/missing')->assertRedirect('/');
    $this->assertGuest();
});