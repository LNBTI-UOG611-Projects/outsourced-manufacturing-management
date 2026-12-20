<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->user = completedStaffTestUser('manager');
    $this->actingAs($this->user);
});

test('photos over four MB return a validation error without replacing the current picture', function () {
    $oldPath = $this->user->profile_pic;
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC0lEQVR42mP8/x8AAwMCAO+jR6kAAAAASUVORK5CYII=');
    $file = UploadedFile::fake()->createWithContent('oversized.png', $png.str_repeat("\0", 4 * 1024 * 1024 + 1 - strlen($png)));
    $this->from(route('profile.edit'))->post(route('onboarding.upload'), ['photo' => $file])
        ->assertRedirect(route('profile.edit'))->assertSessionHasErrors(['photo' => 'Choose a profile photo of 4 MB or smaller.']);
    expect($this->user->fresh()->profile_pic)->toBe($oldPath);
    Storage::disk('local')->assertExists($oldPath);
    expect(Storage::disk('local')->allFiles('staff-photos/'.$this->user->getKey()))->toHaveCount(1);
});

test('PHP upload failures return a photo validation error and preserve the existing picture', function () {
    $oldPath = $this->user->profile_pic;
    $file = new UploadedFile('', 'failed.png', 'image/png', UPLOAD_ERR_INI_SIZE, true);
    $this->postJson(route('onboarding.upload'), ['photo' => $file])->assertUnprocessable()
        ->assertJsonValidationErrors('photo');
    expect($this->user->fresh()->profile_pic)->toBe($oldPath);
    Storage::disk('local')->assertExists($oldPath);
});

test('valid images within the advertised limit remain uploadable', function (int $bytes) {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC0lEQVR42mP8/x8AAwMCAO+jR6kAAAAASUVORK5CYII=');
    $file = UploadedFile::fake()->createWithContent('valid.png', $png.str_repeat("\0", $bytes - strlen($png)));
    $this->from(route('profile.edit'))->post(route('onboarding.upload'), ['photo' => $file])
        ->assertRedirect(route('profile.edit'))->assertSessionHasNoErrors();
    Storage::disk('local')->assertExists($this->user->fresh()->profile_pic);
})->with([3 * 1024 * 1024, 4 * 1024 * 1024]);
