<?php

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('profile.edit'));

    $response->assertOk();
});

test('staff cannot read or edit the Admin description through personal profile', function () {
    $user = completedStaffTestUser('manager');
    DB::table('iomdms.company_staff')->where('user_id', $user->user_id)->update(['description' => 'Admin notes']);
    $this->actingAs($user)->get(route('profile.edit'))
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('staff.description'));
    $this->patch(route('profile.update'), [
        'name' => $user->name, 'email' => $user->email, 'description' => 'Changed notes',
    ])->assertSessionHasErrors('description');
    $this->assertDatabaseHas('iomdms.company_staff', ['user_id' => $user->user_id, 'description' => 'Admin notes']);
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    expect($user->name)->toBe('Test User');
    expect($user->email)->toBe('test@example.com');
    expect($user->email_verified_at)->toBeNull();
});

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

test('profile deletion is not exposed to authenticated users', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->delete('/settings/profile', ['password' => 'password'])->assertMethodNotAllowed();
    expect($user->fresh())->not->toBeNull();
});

test('profile rejects database length violations and case-insensitive duplicate emails', function () {
    $user = User::factory()->create();
    User::factory()->create(['email' => 'Existing@Example.test']);

    $this->actingAs($user)->patch(route('profile.update'), [
        'name' => str_repeat('N', 161),
        'email' => 'EXISTING@example.test',
    ])->assertSessionHasErrors(['name', 'email']);

    $this->patch(route('profile.update'), [
        'name' => 'Valid Name',
        'email' => str_repeat('e', 250).'@example.test',
    ])->assertSessionHasErrors('email');

    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

test('profile email identity change clears verification and requests a new link', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'Original@Example.test']);

    $this->actingAs($user)->patch(route('profile.update'), [
        'name' => 'Updated Name',
        'email' => 'new@example.test',
    ])->assertSessionHasNoErrors();

    expect($user->fresh()->email_verified_at)->toBeNull();
    Notification::assertSentTo($user, VerifyEmail::class);
});

test('profile email case change keeps verification', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'Original@Example.test']);

    $this->actingAs($user)->patch(route('profile.update'), [
        'name' => $user->name,
        'email' => 'original@example.test',
    ])->assertSessionHasNoErrors();

    expect($user->fresh()->email_verified_at)->not->toBeNull();
    Notification::assertNothingSent();
});

test('profile reports a database email conflict after validation', function () {
    $user = User::factory()->create();
    $injected = false;
    DB::listen(function ($query) use (&$injected): void {
        if (! $injected && str_contains($query->sql, 'system_users') && str_contains($query->sql, 'for update')) {
            $injected = true;
            User::factory()->create(['email' => 'collision@example.test']);
        }
    });

    $this->actingAs($user)->patch(route('profile.update'), [
        'name' => 'Changed Name',
        'email' => 'collision@example.test',
    ])->assertSessionHasErrors('email');

    expect($injected)->toBeTrue()
        ->and($user->fresh()->email)->not->toBe('collision@example.test');
});
