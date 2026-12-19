<?php

use App\Models\User;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password as PasswordRule;

test('setup reset and authenticated changes reject passwords shorter than twelve characters', function () {
    $user = User::factory()->create();
    $token = Password::broker()->createToken($user);
    $weak = 'Short123!';
    $this->post(route('password.update'), [
        'email' => $user->email, 'token' => $token, 'password' => $weak, 'password_confirmation' => $weak,
    ])->assertSessionHasErrors('password');
    $this->actingAs($user)->put(route('user-password.update'), [
        'current_password' => 'password', 'password' => $weak, 'password_confirmation' => $weak,
    ])->assertSessionHasErrors('password');
    expect(Hash::check('password', $user->fresh()->password_hash))->toBeTrue();
    expect(Password::broker()->tokenExists($user, $token))->toBeTrue();
});

test('production password rules reject a compromised password through the configured verifier', function () {
    app()->instance('env', 'production');
    $verifier = Mockery::mock(UncompromisedVerifier::class);
    $verifier->expects('verify')->once()->andReturnFalse();
    app()->instance(UncompromisedVerifier::class, $verifier);
    $validator = Validator::make(['password' => 'ProductionPassword123!'], ['password' => PasswordRule::defaults()]);
    expect($validator->fails())->toBeTrue()->and($validator->errors()->has('password'))->toBeTrue();
});
