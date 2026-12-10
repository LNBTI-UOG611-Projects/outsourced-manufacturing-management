<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;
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
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('security.edit'));

    expect(Hash::check('new-password', $user->refresh()->getAuthPassword()))->toBeTrue();
});

test('correct password must be provided to update password', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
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
