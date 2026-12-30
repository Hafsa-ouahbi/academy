<?php

test('fortify pages are not available', function (string $method, string $path) {
    $status = $this->call($method, $path)->getStatusCode();

    expect($status)->toBeIn([404, 405]);
})->with([
    ['GET', '/register'],
    ['POST', '/register'],
    ['POST', '/login'],
    ['GET', '/forgot-password'],
    ['POST', '/forgot-password'],
    ['GET', '/two-factor-challenge'],
    ['GET', '/user/confirm-password'],
    ['GET', '/passkeys/login/options'],
]);
