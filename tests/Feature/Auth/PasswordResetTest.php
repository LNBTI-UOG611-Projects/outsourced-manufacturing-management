<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
});

test('reset password link screen can be rendered', function () {
    $response = $this->get(route('password.request'));

    $response->assertOk();
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get(route('password.reset', $notification->token));

        $response->assertOk();

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        return true;
    });
});

test('initial setup rejects a weak password without consuming the setup token or verifying email', function () {
    $user = User::factory()->unverified()->create(['password_set_at' => null]);
    $token = Password::broker()->createToken($user);
    $this->post(route('password.update'), [
        'email' => $user->email, 'token' => $token,
        'password' => 'lowercase123', 'password_confirmation' => 'lowercase123',
    ])->assertSessionHasErrors('password');
    expect($user->fresh()->password_set_at)->toBeNull()
        ->and($user->fresh()->email_verified_at)->toBeNull()
        ->and(Password::broker()->tokenExists($user, $token))->toBeTrue();
});

test('password cannot be reset with invalid token', function () {
    $user = User::factory()->create();

    $response = $this->post(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertSessionHasErrors('email');
});

test('password reset token is single use and revokes the previous session', function () {
    $user = User::factory()->create(['role' => 'manager']);
    $this->actingAs($user);
    $oldFingerprint = session('account_session_fingerprint');
    $this->post(route('logout'));
    $token = Password::broker()->createToken($user);

    $payload = [
        'token' => $token,
        'email' => $user->email,
        'password' => 'NewStrongPassword123!',
        'password_confirmation' => 'NewStrongPassword123!',
    ];
    $this->post(route('password.update'), $payload)->assertSessionHasNoErrors();
    $this->post(route('password.update'), $payload)->assertSessionHasErrors('email');

    $this->actingAs($user)->withSession(['account_session_fingerprint' => $oldFingerprint])
        ->get(route('manager.dashboard'))->assertRedirect(route('login'));
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'NewStrongPassword123!'])
        ->assertRedirect('/dashboard');
});

test('deactivated account cannot use a valid password reset token', function () {
    $user = User::factory()->create(['account_status' => 'deactivated']);
    $originalPasswordHash = $user->password_hash;
    $token = Password::broker()->createToken($user);

    $this->post(route('password.update'), [
        'token' => $token,
        'email' => $user->email,
        'password' => 'NewStrongPassword123!',
        'password_confirmation' => 'NewStrongPassword123!',
    ])->assertSessionHasErrors('email');

    expect($user->fresh()->password_hash)->toBe($originalPasswordHash);
});

test('expired password reset token is rejected', function () {
    $user = User::factory()->create();
    $token = Password::broker()->createToken($user);
    $this->travel(61)->minutes();

    $this->post(route('password.update'), [
        'token' => $token,
        'email' => $user->email,
        'password' => 'NewStrongPassword123!',
        'password_confirmation' => 'NewStrongPassword123!',
    ])->assertSessionHasErrors('email');
});
