<?php

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

test('guest qualification requests stop at authentication without opening a database connection', function (string $method, string $uri) {
    DB::shouldReceive('connection')->never();

    $this->json($method, $uri)->assertUnauthorized();
})->with([
    ['GET', '/supervisor/zone-staff/00000000-0000-4000-8000-000000000001/qualifications'],
    ['POST', '/supervisor/qualifications-capacity/00000000-0000-4000-8000-000000000001/qualifications'],
    ['PATCH', '/supervisor/qualifications-capacity/00000000-0000-4000-8000-000000000001/qualifications'],
]);

test('retired qualification bookmarks still require authentication without opening a database', function () {
    DB::shouldReceive('connection')->never();

    $this->get('/supervisor/qualifications-capacity')->assertRedirect(route('login'));
});

test('qualification deletion is not exposed even as a direct API request', function () {
    DB::shouldReceive('connection')->never();

    $this->deleteJson('/supervisor/zone-staff/00000000-0000-4000-8000-000000000001/qualifications/00000000-0000-4000-8000-000000000002', ['confirmed' => true])
        ->assertNotFound();
});
