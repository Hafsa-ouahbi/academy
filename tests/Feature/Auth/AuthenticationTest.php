<?php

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

test('a central password does not log in directly on academy', function () {
    $user = centralUser();

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertStatus(405);

    $this->assertGuest();
});

test('a suspended account cannot log in through the central callback', function () {
    $user = centralUser(['account_state' => 1]);

    \Illuminate\Support\Facades\Http::fake([
        'http://central.test/api/academy/token' => \Illuminate\Support\Facades\Http::response(['central_id' => $user->id]),
    ]);

    $this->get('/callback/test-code')
        ->assertForbidden()
        ->assertSee('Your account is suspended.');

    $this->assertGuest();
});

test('suspending an account ends its existing session', function () {
    $user = centralUser();

    \Illuminate\Support\Facades\Http::fake([
        'http://central.test/api/academy/token' => \Illuminate\Support\Facades\Http::response(['central_id' => $user->id]),
        '*' => \Illuminate\Support\Facades\Http::response('', 404),
    ]);

    $this->get('/callback/test-code')->assertRedirect('/dashboard');
    $this->get('/dashboard')->assertOk();

    \Illuminate\Support\Facades\DB::connection('central')->table('users')
        ->where('id', $user->id)
        ->update(['account_state' => 1]);
    auth()->forgetGuards();

    $this->get('/dashboard')->assertForbidden();
    $this->assertGuest();

    auth()->forgetGuards();
    $this->get('/dashboard')->assertRedirect('/login');
});
