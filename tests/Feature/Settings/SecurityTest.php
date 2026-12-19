<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

test('current password is checked without changing credentials', function () {
    $user = User::factory()->create();
    $hash = $user->password_hash;
    $this->actingAs($user)->post(route('user-password.verify'), ['current_password' => 'incorrect'])
        ->assertSessionHasErrors('current_password');
    $this->post(route('user-password.verify'), ['current_password' => 'password'])
        ->assertRedirect()->assertSessionHasNoErrors();
    expect($user->fresh()->password_hash)->toBe($hash);
});

test('password changes require twelve characters and every character category', function (string $password) {
    $user = User::factory()->create();
    $this->actingAs($user)->put(route('user-password.update'), [
        'current_password' => 'password', 'password' => $password, 'password_confirmation' => $password,
    ])->assertSessionHasErrors('password');
    expect(Hash::check('password', $user->fresh()->password_hash))->toBeTrue();
})->with(['Ab1!', 'Short123!', 'lowercase12!', 'UPPERCASE12!', 'MissingNumbers!', 'MissingSymbol123']);
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

test('two factor changes require successful password confirmation', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('two-factor.enable'))->assertStatus(423);
    $this->postJson(route('password.confirm.store'), ['password' => 'incorrect'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->postJson(route('two-factor.enable'))->assertStatus(423);
    $this->postJson(route('password.confirm.store'), ['password' => 'password'])
        ->assertCreated()->assertSessionHas('auth.password_confirmed_at');
    $this->postJson(route('two-factor.enable'))->assertSuccessful();

    expect($user->fresh()->two_factor_secret)->not->toBeNull();
    $this->getJson(route('two-factor.qr-code'))->assertOk()->assertJsonStructure(['svg']);
});

test('security page is displayed', function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->create();

    $this
        ->actingAs($user)
        ->get(route('security.edit'))
        ->assertInertia(
            fn (Assert $page) => $page
                ->component('settings/security')
                ->where('twoFactorStatus', 'disabled'),
        );
});

test('security page renders without two factor when feature is disabled', function () {
    config(['fortify.features' => []]);

    $user = User::factory()->create();

    $this
        ->actingAs($user)
        ->get(route('security.edit'))
        ->assertOk()
        ->assertInertia(
            fn (Assert $page) => $page
                ->component('settings/security')
                ->where('twoFactorStatus', null),
        );
});

test('password can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('security.edit'));

    expect(Hash::check('NewPassword123!', $user->refresh()->getAuthPassword()))->toBeTrue();
});

test('correct password must be provided to update password', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ]);

    $response
        ->assertSessionHasErrors('current_password')
        ->assertRedirect(route('security.edit'));
});

test('deactivated account cannot change two factor settings', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $user->forceFill(['account_status' => 'deactivated'])->saveOrFail();

    $this->postJson(route('two-factor.enable'))->assertUnauthorized();
    expect($user->fresh()->two_factor_secret)->toBeNull();
});
