<?php

require_once __DIR__ . '/../../include/class.Csrf.php';

use PozarniPoplach\Csrf;

beforeEach(function () {
    $_SESSION = [];
});

test('getToken creates a 64 char token and keeps it for the session', function () {
    $token = Csrf::getToken();
    expect($token)->toMatch('/^[a-f0-9]{64}$/');
    expect(Csrf::getToken())->toBe($token);
});

test('verify accepts only the session token', function () {
    $token = Csrf::getToken();

    expect(Csrf::verify($token))->toBeTrue();
    expect(Csrf::verify('wrong'))->toBeFalse();
    expect(Csrf::verify(''))->toBeFalse();
    expect(Csrf::verify(null))->toBeFalse();
    expect(Csrf::verify([$token]))->toBeFalse();
});

test('verify fails when the session has no token', function () {
    expect(Csrf::verify('anything'))->toBeFalse();
});

test('rotate replaces the token', function () {
    $old = Csrf::getToken();
    $new = Csrf::rotate();
    expect($new)->not->toBe($old);
    expect(Csrf::verify($old))->toBeFalse();
});

test('injectIntoForms adds the field to POST forms only', function () {
    $html = '<form method="post" action="/a"><input name="x"></form>'
        . '<form method="get" action="/s"></form>'
        . "<FORM action='/b' METHOD='POST' class=\"x\"></FORM>"
        . '<form action="/c"></form>';

    $out = Csrf::injectIntoForms($html);
    $field = '<input type="hidden" name="csrf_token" value="' . Csrf::getToken() . '">';

    expect(substr_count($out, $field))->toBe(2);
    expect($out)->toContain('<form method="post" action="/a">' . $field);
    expect($out)->toContain("<FORM action='/b' METHOD='POST' class=\"x\">" . $field);
    expect($out)->toContain('<form method="get" action="/s"></form>');
});

test('injectIntoForms leaves html without forms untouched', function () {
    expect(Csrf::injectIntoForms('<p>hello</p>'))->toBe('<p>hello</p>');
});
