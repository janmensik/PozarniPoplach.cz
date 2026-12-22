<?php

use Janmensik\Jmlib\AppData;
use Janmensik\Jmlib\Database;
use PozarniPoplach\User;

uses(\Tests\TestCase::class);

beforeEach(function () {
    $this->db = $this->createMock(Database::class);
    $this->db->db = $this->getMockBuilder('mysqli')
                         ->disableOriginalConstructor()
                         ->getMock();

    $this->appd = AppData::getInstance();
    $this->appd->setData('BASE_URL', 'http://localhost');
    $this->appd->setData('CONFIG', ['settings_url' => 'nastaveni', 'users_url' => 'users']);
    $this->appd->setData('ERROR', null);
    $this->appd->MESSAGES = [];

    // logged-in user (change per test) and permissions
    $this->me = ['id' => 1, 'name' => 'Me', 'email' => 'me@example.com', 'status' => 'admin', 'password' => 'hash-me'];
    $this->denied = [];

    $this->user = $this->createMock(User::class);
    $this->user->method('hasPermission')->willReturnCallback(
        fn ($page, $action) => !in_array("$page:$action", $this->denied, true)
    );
    $this->user->method('getUser')->willReturnCallback(
        fn ($what = null) => $what ? ($this->me[$what] ?? null) : $this->me
    );
    $this->user->method('getPasswordHash')->willReturnCallback(fn ($p) => 'hashed:' . $p);
    $this->user->method('sanitize')->willReturnArgument(0);
    $this->user->data = ['email' => 'edited@example.com'];
    $this->user->method('mapFromPost')->willReturnCallback(function ($post) {
        $this->user->data = array_merge($this->user->data, $post);
    });

    $this->smarty = $this->createMock(\Smarty\Smarty::class);

    $_POST = [];
});

afterEach(function () {
    $_POST = [];
    $this->appd->MESSAGES = [];
    $this->appd->setData('ERROR', null);
});

/** Runs view/page/settings.php the way the router does ($id from the URL). */
function runSettings($test, $id = null, array $post = []): void
{
    $_POST = $post;
    $DB = $test->db;
    $User = $test->user;
    $Smarty = $test->smarty;
    $APPD = $test->appd;

    ob_start();
    include __DIR__ . '/../../view/page/settings.php';
    ob_end_clean();
}

// ----------------------------------------------------------------
// GET
// ----------------------------------------------------------------

test('settings.php handles GET for own settings', function () {
    $this->smarty->expects($this->atLeastOnce())->method('assign');

    runSettings($this);

    expect($this->appd->getData('PAGE'))->toBe('settings');
    expect($this->appd->getData('ERROR'))->toBeNull();
});

test('settings.php handles GET for other user settings', function () {
    $this->user->method('getId')->with(2)->willReturn(['id' => 2, 'name' => 'Other User', 'status' => 'manager']);

    runSettings($this, 2);

    expect($this->appd->getData('PAGE'))->toBe('settings');
});

test('settings.php returns 404 for an unknown user', function () {
    $this->user->method('getId')->willReturn(null);
    $this->user->expects($this->never())->method('setter');

    runSettings($this, 99, ['name' => 'X']);

    expect($this->appd->getData('ERROR'))->toBe('404');
});

// ----------------------------------------------------------------
// Access control
// ----------------------------------------------------------------

test('settings.php returns 403 without the needed permission', function ($id, string $denied) {
    $this->denied = [$denied];
    $this->user->expects($this->never())->method('setter');
    $this->smarty->expects($this->never())->method('assign');

    runSettings($this, $id, ['name' => 'X']);

    expect($this->appd->getData('ERROR'))->toBe('403');
})->with([
    'own settings, no read' => [null, 'settings:read'],
    'own settings, no write' => [null, 'settings:write'],
    'other user, no read' => [2, 'users:read'],
    'other user, no write' => [2, 'users:write'],
]);

test('a non-admin cannot edit an admin account', function () {
    $this->me['status'] = 'manager';
    $this->user->method('getId')->willReturn(['id' => 2, 'status' => 'admin', 'password' => 'hash-2']);
    $this->user->method('validate')->willReturn([]);
    $this->user->expects($this->never())->method('setter');

    runSettings($this, 2, ['name' => 'Hacked']);

    expect($this->appd->MESSAGES['error']['status'])->toBe('unauthorized');
});

test('a posted id that differs from the edited user is rejected', function () {
    $this->user->method('getId')->willReturn(['id' => 2, 'status' => 'manager', 'password' => 'hash-2']);
    $this->user->method('validate')->willReturn([]);
    $this->user->expects($this->never())->method('setter');

    runSettings($this, 2, ['id' => '3', 'name' => 'X']);

    expect($this->appd->MESSAGES['error']['settings'])->toBe('wrong');
});

// ----------------------------------------------------------------
// Password changes
// ----------------------------------------------------------------

test('mismatched new passwords are rejected', function () {
    $this->user->method('validate')->willReturn([]);
    $this->user->expects($this->never())->method('setter');

    runSettings($this, null, ['new_password' => 'secret-1', 'new_password2' => 'secret-2']);

    expect($this->appd->MESSAGES['error']['new_password'])->toBe('mismatch');
});

test('a non-admin must give the current password', function (string $old, bool $correct, string $error) {
    $this->me['status'] = 'manager';
    $this->user->method('verifyPassword')->willReturn($correct);
    $this->user->method('validate')->willReturn([]);
    $this->user->expects($this->never())->method('setter');

    runSettings($this, null, ['new_password' => 'secret-1', 'new_password2' => 'secret-1', 'old_password' => $old]);

    expect($this->appd->MESSAGES['error']['old_password'])->toBe($error);
})->with([
    'missing' => ['', true, 'empty'],
    'wrong' => ['bad', false, 'wrong'],
]);

test('a non-admin with the right current password changes it and other devices are signed out', function () {
    $this->me['status'] = 'manager';
    $this->user->expects($this->once())->method('verifyPassword')->with('old-secret', 'hash-me')->willReturn(true);
    $this->user->method('validate')->willReturn([]);
    $this->user->expects($this->once())->method('setter')->with(1)->willReturn(1);
    $this->user->expects($this->once())->method('revokeAllLoginTokens')->with(1);

    runSettings($this, null, ['new_password' => 'secret-1', 'new_password2' => 'secret-1', 'old_password' => 'old-secret']);

    expect($this->user->data['password'])->toBe('hashed:secret-1');
    expect($this->appd->MESSAGES['saved']['id'])->toBe(1);
    expect($this->appd->MESSAGES)->not->toHaveKey('error');
});

test('an admin can set another user\'s password without the old one', function () {
    $this->user->method('getId')->willReturn(['id' => 2, 'status' => 'manager', 'password' => 'hash-2']);
    $this->user->expects($this->never())->method('verifyPassword');
    $this->user->method('validate')->willReturn([]);
    $this->user->expects($this->once())->method('setter')->with(2)->willReturn(2);
    $this->user->expects($this->once())->method('revokeAllLoginTokens')->with(2);

    runSettings($this, 2, ['new_password' => 'secret-1', 'new_password2' => 'secret-1']);

    expect($this->user->data['password'])->toBe('hashed:secret-1');
});

test('saving without a new password keeps the old one and keeps devices signed in', function () {
    $this->user->method('fillData')->willReturnCallback(function () {
        $this->user->data = ['name' => 'Me', 'email' => 'me@example.com', 'password' => 'hash-me'];
        return true;
    });
    $this->user->method('validate')->willReturn([]);
    $this->user->expects($this->once())->method('setter')->willReturn(1);
    $this->user->expects($this->never())->method('revokeAllLoginTokens');

    runSettings($this, null, ['name' => 'Me again']);

    expect($this->user->data)->not->toHaveKey('password');
});

test('a new user gets a generated password', function () {
    $this->user->method('generatePassword')->willReturn('Gen12345');
    $this->user->method('validate')->willReturn([]);
    $this->user->expects($this->never())->method('fillData');
    $this->user->expects($this->once())->method('setter')->with(null)->willReturn(5);
    $this->user->expects($this->never())->method('revokeAllLoginTokens');

    runSettings($this, 'new', ['name' => 'New', 'email' => 'new@example.com', 'status' => 'manager']);

    expect($this->user->data['password'])->toBe('hashed:Gen12345');
    expect($this->appd->MESSAGES['saved'])->toMatchArray(['id' => 5, 'password' => 'Gen12345']);
});

// ----------------------------------------------------------------
// Validation, save failure, reset
// ----------------------------------------------------------------

test('validation errors are shown and the form keeps the posted values', function () {
    $this->user->method('validate')->willReturn(['email' => 'empty']);
    $this->user->expects($this->never())->method('setter');
    $assigned = [];
    $this->smarty->method('assign')->willReturnCallback(function ($key, $value = null) use (&$assigned) {
        $assigned[$key] = $value;
    });

    runSettings($this, null, ['name' => 'Typed name', 'email' => '']);

    expect($this->appd->MESSAGES['error']['email'])->toBe('empty');
    expect($assigned['data']['name'])->toBe('Typed name');
});

test('a failed save shows "not saved"', function () {
    $this->user->method('validate')->willReturn([]);
    $this->user->method('setter')->willReturn(false);
    $this->user->expects($this->never())->method('revokeAllLoginTokens');

    runSettings($this, null, ['name' => 'Me']);

    expect($this->appd->MESSAGES['error']['settings'])->toBe('not saved');
});

test('reset clears the saved list filters without saving the form', function () {
    $this->user->expects($this->once())->method('clearPageSchema')->with(1);
    $this->user->expects($this->never())->method('setter');

    runSettings($this, null, ['reset' => '1', 'name' => 'ignored']);

    expect($this->appd->MESSAGES)->toBe([]);
});

test('the new-user form starts empty instead of showing the admin\'s own account', function () {
    $this->user->expects($this->never())->method('getId');
    $assigned = [];
    $this->smarty->method('assign')->willReturnCallback(function ($key, $value = null) use (&$assigned) {
        $assigned[$key] = $value;
    });

    runSettings($this, 'new');

    expect($assigned['data'])->toBe([]);
});
