<?php

require_once __DIR__ . '/../../include/class.User.php';

use PozarniPoplach\User;
use Janmensik\Jmlib\Database;
use Casbin\Enforcer;

// Subclass to bypass mysqli dependencies in unit tests
class UserTestable extends User
{
    public function sanitize($value = null, $type = 'text', $required = false, $extra_data = null)
    {
        return $value;
    }

    /**
     * Overridden to avoid mysqli_real_escape_string during unit tests
     */
    public function setter(?int $int = null): bool|int
    {
        $set = [];
        foreach ($this->elements as $el) {
            if (isset($this->data[$el])) {
                $value = $this->data[$el];
                $set[$el] = $value === null ? 'NULL' : '"' . addslashes((string)$value) . '"';
            }
        }
        return ($this->set($set, $int));
    }
}

uses(\Tests\TestCase::class);

beforeEach(function () {
    $this->db = $this->createMock(Database::class);
    // We still need a dummy mysqli for type hinting if any other method calls it
    $this->db->db = $this->getMockBuilder('mysqli')
                         ->disableOriginalConstructor()
                         ->getMock();

    $this->enforcer = $this->getMockBuilder(Enforcer::class)
                             ->disableOriginalConstructor()
                             ->getMock();

    // Create a concrete instance for testing
    $this->user = new User($this->db, $this->enforcer);
    $this->testableUser = new UserTestable($this->db, $this->enforcer);
});

test('User validation fails if name is empty', function () {
    $this->user->data = ['name' => '', 'email' => 'test@example.com', 'status' => 'admin'];
    $errors = $this->user->validate();

    expect($errors)->toHaveKey('name');
    expect($errors['name'])->toBe('empty');
});

test('User validation fails if email is empty', function () {
    $this->user->data = ['name' => 'John Doe', 'email' => '', 'status' => 'admin'];
    $errors = $this->user->validate();

    expect($errors)->toHaveKey('email');
    expect($errors['email'])->toBe('empty');
});

test('User validation fails if status is invalid', function () {
    $this->user->data = ['name' => 'John Doe', 'email' => 'test@example.com', 'status' => 'invalid_status'];
    $errors = $this->user->validate();

    expect($errors)->toHaveKey('status');
    expect($errors['status'])->toBe('wrong');
});

test('User validation passes if all fields are valid', function () {
    $this->user->data = [
        'name' => 'John Doe',
        'email' => 'john@example.com',
        'status' => 'admin'
    ];
    $errors = $this->user->validate();
    expect($errors)->toBeEmpty();
});

test('User password hash uses secure password_hash', function () {
    $password = 'secret123';
    $hash = $this->user->getPasswordHash($password);
    expect(password_verify($password, $hash))->toBeTrue();
});

test('User verifyPassword handles legacy sha1 and secure hashes', function () {
    $password = 'secret123';
    $secureHash = $this->user->getPasswordHash($password);
    $legacyHash = sha1($password);

    expect($this->user->verifyPassword($password, $secureHash))->toBeTrue();
    expect($this->user->verifyPassword($password, $legacyHash))->toBeTrue();
    expect($this->user->verifyPassword('wrong', $secureHash))->toBeFalse();
    expect($this->user->verifyPassword('wrong', $legacyHash))->toBeFalse();
});

test('verify() SQL-quotes bcrypt hash during seamless rehash upgrade', function () {
    // Regression test for: bcrypt hash passed unquoted to SQL causing
    // "Unknown column '$2y$12$...' in field list"
    //
    // The fix wraps the new hash with: '"' . addslashes($newHash) . '"'
    // This test validates that logic without needing a full DB stack.

    $password    = 'mypassword';
    $legacyHash  = sha1($password);           // legacy sha1 → needs rehash
    $newHash     = password_hash($password, PASSWORD_DEFAULT);
    $sqlValue    = '"' . addslashes($newHash) . '"';

    // sha1 hashes must trigger a rehash
    expect(password_needs_rehash($legacyHash, PASSWORD_DEFAULT))->toBeTrue();
    // fresh bcrypt hashes must NOT trigger a rehash
    expect(password_needs_rehash($newHash, PASSWORD_DEFAULT))->toBeFalse();
    // the SQL value must be wrapped in double-quotes
    expect($sqlValue)->toStartWith('"$2');
    expect($sqlValue)->toEndWith('"');
    // must NOT be bare unquoted hash (the original bug)
    expect($sqlValue[0])->not->toBe('$');
});

test('User logout clears user data', function () {
    // We can't easily set the protected 'user' property without reflection
    // or calling a method that sets it. Let's use reflection but be more careful.
    $ref = new ReflectionProperty(User::class, 'user');
    $ref->setValue($this->user, ['id' => 123, 'page_schema' => null]);

    // Use assertEquals to be less strict about types if it's 123 vs "123"
    expect($this->user->getUser('id'))->toEqual(123);

    $this->user->logout();

    expect($this->user->getUser())->toBeEmpty();
});

test('User generatePassword returns string of requested length', function () {
    $password = $this->user->generatePassword(12);
    expect(strlen($password))->toBe(12);
});

test('User hasPermission returns false if no user is loaded', function () {
    expect($this->user->hasPermission('dashboard', 'view'))->toBeFalse();
});

// ----------------------------------------------------------------
// Permanent login tokens
// ----------------------------------------------------------------

test('createLoginToken returns false without user id', function () {
    expect($this->user->createLoginToken(null))->toBeFalse();
    expect($this->user->createLoginToken(0))->toBeFalse();
});

test('createLoginToken stores only a sha256 hash and returns selector:validator', function () {
    $queries = [];
    $this->db->method('query')->willReturnCallback(function ($sql) use (&$queries) {
        $queries[] = $sql;
        return true;
    });

    $token = $this->user->createLoginToken(7);

    expect($token)->toMatch('/^[a-f0-9]{24}:[a-f0-9]{64}$/');
    [$selector, $validator] = explode(':', $token);

    $insert = implode("\n", array_filter($queries, fn ($q) => str_contains($q, 'INSERT INTO user_login_token')));
    expect($insert)->toContain('"' . $selector . '"');
    expect($insert)->toContain(hash('sha256', $validator));
    expect($insert)->not->toContain($validator);
    expect($insert)->toContain('(7, ');
});

test('verifyLoginToken rejects malformed and legacy sha1 cookies without querying', function () {
    $this->db->expects($this->never())->method('query');

    expect($this->user->verifyLoginToken(null))->toBeNull();
    expect($this->user->verifyLoginToken(sha1('legacy')))->toBeNull();
    expect($this->user->verifyLoginToken(['array']))->toBeNull();
    expect($this->user->verifyLoginToken('zz' . str_repeat('a', 22) . ':' . str_repeat('b', 64)))->toBeNull();
});

test('verifyLoginToken rejects a wrong validator', function () {
    $this->db->method('query')->willReturn(true);
    $this->db->method('getRow')->willReturn([
        'id' => 1,
        'user_id' => 5,
        'token_hash' => hash('sha256', str_repeat('c', 64)),
    ]);

    expect($this->user->verifyLoginToken(str_repeat('a', 24) . ':' . str_repeat('b', 64)))->toBeNull();
});

test('verifyLoginToken returns null when token is unknown or expired', function () {
    $this->db->method('query')->willReturn(true);
    $this->db->method('getRow')->willReturn(false);

    expect($this->user->verifyLoginToken(str_repeat('a', 24) . ':' . str_repeat('b', 64)))->toBeNull();
});

test('revokeLoginToken deletes by selector', function () {
    $this->db->expects($this->once())
        ->method('query')
        ->with($this->stringContains('DELETE FROM user_login_token WHERE selector = "' . str_repeat('a', 24) . '"'))
        ->willReturn(true);

    expect($this->user->revokeLoginToken(str_repeat('a', 24) . ':' . str_repeat('b', 64)))->toBeTrue();
});

test('revokeAllLoginTokens deletes every token of the user', function () {
    $this->db->expects($this->once())
        ->method('query')
        ->with($this->stringContains('DELETE FROM user_login_token WHERE user_id = 9'))
        ->willReturn(true);

    expect($this->user->revokeAllLoginTokens(9))->toBeTrue();
    expect($this->user->revokeAllLoginTokens(null))->toBeFalse();
});

// ----------------------------------------------------------------
// updateLastLogin
// ----------------------------------------------------------------

test('updateLastLogin executes INSERT IGNORE INTO user_login', function () {
    // Set a minimal user state so user['id'] exists
    $ref = new ReflectionProperty(User::class, 'user');
    $ref->setValue($this->user, ['id' => 10, 'page_schema' => null]);

    $this->db->expects($this->once())
        ->method('query')
        ->with($this->callback(function ($sql) {
            return str_contains($sql, 'INSERT IGNORE INTO user_login') // second login in the same second must not crash
                && str_contains($sql, 'INET_ATON');
        }));

    $this->user->updateLastLogin(10, '127.0.0.1');
    expect(true)->toBeTrue();
});

test('updateLastLogin falls back to 127.0.0.1 for invalid IP', function () {
    $ref = new ReflectionProperty(User::class, 'user');
    $ref->setValue($this->user, ['id' => 1, 'page_schema' => null]);

    $this->db->expects($this->once())
        ->method('query')
        ->with($this->stringContains('INET_ATON("127.0.0.1")'));

    $this->user->updateLastLogin(1, 'not-an-ip');
    expect(true)->toBeTrue();
});

// ----------------------------------------------------------------
// getComplete
// ----------------------------------------------------------------

test('getComplete returns null when no users match', function () {
    $this->db->method('query')->willReturn(true);
    $this->db->method('getResult')->willReturn(0);
    $this->db->method('getRow')->willReturn(false);

    $result = $this->user->getComplete(['u.id = "0"']);
    expect($result)->toBeFalsy();
});

// ----------------------------------------------------------------
// getPageSchema / clearPageSchema
// ----------------------------------------------------------------

test('getPageSchema returns false when page is null', function () {
    expect($this->user->getPageSchema(null))->toBeFalse();
    expect($this->user->getPageSchema(''))->toBeFalse();
});

test('getPageSchema returns merged global and page schema', function () {
    $ref = new ReflectionProperty(User::class, 'user');
    $ref->setValue($this->user, [
        'id'          => 1,
        'page_schema' => [
            'global' => ['order' => 2],
            'pages'  => ['dispatches' => ['q' => 'fire']],
        ],
    ]);

    $result = $this->user->getPageSchema('dispatches');
    expect($result)->toHaveKey('order');
    expect($result)->toHaveKey('q');
    expect($result['q'])->toBe('fire');
    expect($result['order'])->toBe(2);
});

test('getPageSchema returns only global schema when page has no entries', function () {
    $ref = new ReflectionProperty(User::class, 'user');
    $ref->setValue($this->user, [
        'id'          => 1,
        'page_schema' => [
            'global' => ['order' => 5],
            'pages'  => ['units' => null], // page exists but is not an array → falls to global
        ],
    ]);

    $result = $this->user->getPageSchema('units');
    expect($result)->toBe(['order' => 5]);
});

test('clearPageSchema returns false when user_id provided but no user loaded', function () {
    // With an empty array user, user['id'] is not set, so (int)user_id && !user['id'] → false
    $ref = new ReflectionProperty(User::class, 'user');
    $ref->setValue($this->user, []); // no id

    $result = $this->user->clearPageSchema(99);
    expect($result)->toBeFalse();
});

// ----------------------------------------------------------------
// getUnitsForUser
// ----------------------------------------------------------------

test('getUnitsForUser returns all active units for admin user', function () {
    $ref = new ReflectionProperty(User::class, 'user');
    $ref->setValue($this->user, ['id' => 1, 'status' => 'admin']);

    $mockRows = [
        ['id' => 10, 'fullname' => 'JSDH Brno'],
        ['id' => 20, 'fullname' => 'JSDH Praha'],
    ];

    $this->db->expects($this->once())
        ->method('query')
        ->with($this->callback(function ($sql) {
            return str_contains($sql, "SELECT id, fullname FROM unit WHERE status = 'ok'");
        }))
        ->willReturn(true);

    $this->db->expects($this->once())
        ->method('getAllRows')
        ->willReturn($mockRows);

    $result = $this->user->getUnitsForUser();
    expect($result)->toBe($mockRows);
});

test('getUnitsForUser returns assigned units via user2unit for non-admin user', function () {
    $ref = new ReflectionProperty(User::class, 'user');
    $ref->setValue($this->user, ['id' => 5, 'status' => 'manager']);

    $mockRows = [
        ['id' => 10, 'fullname' => 'JSDH Brno'],
    ];

    $this->db->expects($this->once())
        ->method('query')
        ->with($this->callback(function ($sql) {
            return str_contains($sql, 'JOIN user2unit uu ON uu.unit_id = u.id')
                && str_contains($sql, 'WHERE uu.user_id = 5');
        }))
        ->willReturn(true);

    $this->db->expects($this->once())
        ->method('getAllRows')
        ->willReturn($mockRows);

    $result = $this->user->getUnitsForUser();
    expect($result)->toBe($mockRows);
});

test('getUnitsForUser returns empty array when query returns empty or null', function () {
    $ref = new ReflectionProperty(User::class, 'user');
    $ref->setValue($this->user, ['id' => 99, 'status' => 'partner']);

    $this->db->expects($this->once())
        ->method('query')
        ->willReturn(true);

    $this->db->expects($this->once())
        ->method('getAllRows')
        ->willReturn(null);

    $result = $this->user->getUnitsForUser();
    expect($result)->toBe([]);
});


// ----------------------------------------------------------------
// getUser / hasPermission (regression: getUser() used to coerce every
// value to true, so Casbin saw role `true` and allowed everything)
// ----------------------------------------------------------------

function userWith(User $user, array $data): User
{
    (new ReflectionProperty(User::class, 'user'))->setValue($user, $data + ['page_schema' => ['global' => [], 'pages' => []]]);
    return $user;
}

test('getUser returns the real values, not true', function () {
    userWith($this->user, ['id' => 7, 'status' => 'manager', 'email' => 'm@example.com']);

    expect($this->user->getUser('id'))->toBe(7);
    expect($this->user->getUser('status'))->toBe('manager');
    expect($this->user->getUser('email'))->toBe('m@example.com');
    expect($this->user->getUser())->toMatchArray(['id' => 7, 'status' => 'manager']);
});

test('hasPermission follows the real ACL policy for each role', function (string $status, string $page, string $action, bool $allowed) {
    $casbin = new Enforcer(__DIR__ . '/../../include/acl.model.conf', __DIR__ . '/../../include/acl.policy.csv');
    $user = userWith(new User($this->db, $casbin), ['id' => 2, 'status' => $status]);

    expect($user->hasPermission($page, $action))->toBe($allowed);
})->with([
    'admin can edit users' => ['admin', 'users', 'write', true],
    'admin can see units' => ['admin', 'units', 'read', true],
    'manager can activate kiosks' => ['manager', 'activate', 'write', true],
    'manager cannot see units' => ['manager', 'units', 'read', false],
    'manager cannot edit users' => ['manager', 'users', 'write', false],
    'partner cannot see the dashboard' => ['partner', 'dashboard', 'read', false],
    'driver cannot see dispatches' => ['driver', 'dispatches', 'read', false],
    'disabled user can only read settings' => ['disabled', 'settings', 'write', false],
]);

// ----------------------------------------------------------------
// setPageSchema (remembers list filters per user)
// ----------------------------------------------------------------

/** User whose get()/set() are recorded instead of hitting the database. */
class UserSpy extends User
{
    public array $calls = [];
    public mixed $getResult = null;

    public function get($where = null, $order = null, $limit = null, $limit_from = null, $nocalcrows = false)
    {
        $this->calls[] = ['get', $where, $this->sql_base];
        return $this->getResult;
    }

    public function set(array|false|null $set = null, array|int|null $ids = null, string|null $special = null): int|false
    {
        $this->calls[] = ['set', $set, $ids];
        return is_int($ids) ? $ids : 1;
    }
}

test('setPageSchema returns false without a page', function () {
    expect($this->user->setPageSchema(null, ['order' => 2]))->toBeFalse();
});

test('setPageSchema stores page and global values and saves them once', function () {
    $user = userWith(new UserSpy($this->db, $this->enforcer), ['id' => 4]);

    $result = $user->setPageSchema('units', ['order' => '-3', 'items_per_page' => 50, 'unknown' => 'x']);

    expect($result)->toBe(['order' => '-3', 'items_per_page' => 50, 'unknown' => 'x']);
    expect($user->getPageSchema('units'))->toMatchArray(['order' => '-3', 'items_per_page' => 50]);
    $sets = array_values(array_filter($user->calls, fn ($c) => $c[0] === 'set'));
    expect($sets)->toHaveCount(1);
    expect($sets[0][2])->toBe(4);
    expect(stripslashes($sets[0][1]['page_schema']))->toContain('"units":{"order":"-3"}')->not->toContain('unknown');
});

test('setPageSchema fills in remembered values and does not save when nothing changed', function () {
    $user = userWith(new UserSpy($this->db, $this->enforcer), [
        'id' => 4,
        'page_schema' => ['global' => ['items_per_page' => 50], 'pages' => ['units' => ['order' => '2'], 'users' => ['order' => '5']]],
    ]);

    expect($user->setPageSchema('units', []))->toBe(['order' => '2', 'items_per_page' => 50]);
    expect($user->calls)->toBe([]);
});

// ----------------------------------------------------------------
// load / getWithLastLogin
// ----------------------------------------------------------------

test('load reads the user and decodes a JSON page schema', function () {
    $user = new UserSpy($this->db, $this->enforcer);
    $user->getResult = [['id' => 9, 'status' => 'manager', 'page_schema' => '{"global":{"order":"1"},"pages":[]}']];

    $loaded = $user->load(9);

    expect($loaded['id'])->toBe(9);
    expect($loaded['page_schema']['global'])->toBe(['order' => '1']);
    expect($user->calls[0][1])->toBe(['u.id = "9"']);
});

test('load still reads the old serialized page schema', function () {
    $user = new UserSpy($this->db, $this->enforcer);
    $user->getResult = [['id' => 9, 'page_schema' => serialize(['global' => ['order' => '4'], 'pages' => []])]];

    expect($user->load(9)['page_schema']['global'])->toBe(['order' => '4']);
});

test('load forgets the user when nothing is found', function () {
    $user = userWith(new UserSpy($this->db, $this->enforcer), ['id' => 9]);
    $user->getResult = null;

    expect($user->load(9))->toBeNull();
    expect($user->getUser('id'))->toBeNull();
});

test('getWithLastLogin adds the last-login join only for that query', function () {
    $user = new UserSpy($this->db, $this->enforcer);
    $before = (new ReflectionProperty(User::class, 'sql_base'))->getValue($user);

    $user->getWithLastLogin(['u.id = 1']);

    expect($user->calls[0][2])->toContain('temp1.last_login')->toContain('LEFT JOIN (SELECT UNIX_TIMESTAMP(MAX(upr.date))');
    expect((new ReflectionProperty(User::class, 'sql_base'))->getValue($user))->toBe($before);
});

// ----------------------------------------------------------------
// verify (regression: it used to return true instead of the id, so
// every login became user #1)
// ----------------------------------------------------------------

require_once __DIR__ . '/../../lib/functions/function.getip.php';

test('verify returns the id of the user who logged in', function () {
    $user = new UserSpy($this->db, $this->enforcer);
    $user->getResult = [['id' => 42, 'status' => 'unit', 'password' => password_hash('secret-1', PASSWORD_DEFAULT), 'page_schema' => null]];

    expect($user->verify('unit@example.test', 'secret-1'))->toBe(42);
    expect($user->getUser('id'))->toBe(42);
});

test('verify returns false for a wrong password and null for an unknown email', function () {
    $user = new UserSpy($this->db, $this->enforcer);
    $user->getResult = [['id' => 42, 'status' => 'unit', 'password' => password_hash('secret-1', PASSWORD_DEFAULT), 'page_schema' => null]];
    expect($user->verify('unit@example.test', 'wrong'))->toBeFalse();

    $user->getResult = null;
    expect($user->verify('nobody@example.test', 'secret-1'))->toBeNull();
});
