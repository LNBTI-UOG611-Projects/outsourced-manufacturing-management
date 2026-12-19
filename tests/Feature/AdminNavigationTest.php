<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

dataset('admin destinations', [
    ['admin.dashboard', 'admin/dashboard'],
    ['admin.accounts', 'admin/user-accounts'],
    ['admin.roles', 'admin/roles-access'],
    ['admin.settings', 'admin/system-settings'],
    ['admin.audit', 'admin/audit-history'],
    ['admin.notifications', 'admin/notifications'],
]);

test('admins can open each administrative destination', function (string $route, string $component) {
    $user = User::factory()->create(['role' => 'admin']);
    $this->actingAs($user)->get(route($route))->assertOk()->assertInertia(fn (Assert $page) => $page->component($component));
})->with('admin destinations');

test('other roles are forbidden from every administrative destination', function (string $route) {
    foreach (['manager', 'supervisor', 'delivery_staff', 'outside_worker'] as $role) {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user)->get(route($route))->assertForbidden();
    }
})->with(['admin.dashboard', 'admin.accounts', 'admin.roles', 'admin.settings', 'admin.audit', 'admin.notifications']);

test('administrative destinations require login', function (string $route) {
    $this->get(route($route))->assertRedirect(route('login'));
})->with(['admin.accounts', 'admin.roles', 'admin.settings', 'admin.audit', 'admin.notifications']);

test('administrative destinations require verified email', function (string $route) {
    $user = User::factory()->unverified()->create(['role' => 'admin']);
    $this->actingAs($user)->get(route($route))->assertRedirect(route('verification.notice'));
})->with(['admin.accounts', 'admin.roles', 'admin.settings', 'admin.audit', 'admin.notifications']);

test('admins retain functional personal account destinations and logout', function () {
    $user = User::factory()->create(['role' => 'admin']);
    $this->actingAs($user)->get(route('profile.edit'))->assertOk();
    $this->get(route('security.edit'))->assertOk();
    $this->post(route('logout'))->assertRedirect(route('login'));
    $this->assertGuest();
});
