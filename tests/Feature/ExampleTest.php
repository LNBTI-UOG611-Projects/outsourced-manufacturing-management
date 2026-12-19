<?php

test('the application entry redirects to the custom login page', function () {
    $response = $this->get(route('home'));

    $response->assertRedirect(route('login'));
});
