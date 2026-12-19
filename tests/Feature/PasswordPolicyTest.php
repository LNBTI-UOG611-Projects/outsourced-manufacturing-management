<?php

use App\Models\User;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password as PasswordRule;

test('setup reset and authenticated changes reject passwords shorter than eight characters', function () {
    $user = User::factory()->create();
    $token = Password::broker()->createToken($user);
    $weak = 'Short1!';
    $this->post(route('password.update'), [
        'email' => $user->email, 'token' => $token, 'password' => $weak, 'password_confirmation' => $weak,
    ])->assertSessionHasErrors('password');
    $this->actingAs($user)->put(route('user-password.update'), [
        'current_password' => 'password', 'password' => $weak, 'password_confirmation' => $weak,
    ])->assertSessionHasErrors('password');
    expect(Hash::check('password', $user->fresh()->password_hash))->toBeTrue();
    expect(Password::broker()->tokenExists($user, $token))->toBeTrue();
});

test('the eight character boundary is accepted for setup reset and authenticated changes', function (string $flow) {
    $user = User::factory()->create($flow === 'setup'
        ? ['email_verified_at' => null, 'password_set_at' => null]
        : []);
    $password = 'Nets123!';
    $input = ['password' => $password, 'password_confirmation' => $password];

    if ($flow === 'change') {
        $this->actingAs($user)->put(route('user-password.update'), [
            ...$input, 'current_password' => 'password',
        ])->assertRedirect()->assertSessionHasNoErrors();
    } else {
        $token = Password::broker()->createToken($user);
        $this->post(route('password.update'), [
            ...$input, 'email' => $user->email, 'token' => $token,
        ])->assertRedirect(route('login'))->assertSessionHasNoErrors();
        expect(Password::broker()->tokenExists($user->fresh(), $token))->toBeFalse();
    }

    $user->refresh();
    expect(Hash::check($password, $user->password_hash))->toBeTrue()
        ->and($user->password_set_at)->not->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeTrue();
})->with(['setup', 'reset', 'change']);

test('production password rules reject a compromised password through the configured verifier', function () {
    app()->instance('env', 'production');
    $verifier = Mockery::mock(UncompromisedVerifier::class);
    $verifier->expects('verify')->once()->andReturnFalse();
    app()->instance(UncompromisedVerifier::class, $verifier);
    $validator = Validator::make(['password' => 'ProductionPassword123!'], ['password' => PasswordRule::defaults()]);
    expect($validator->fails())->toBeTrue()->and($validator->errors()->has('password'))->toBeTrue();
});
