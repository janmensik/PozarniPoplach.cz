<?php

use Janmensik\Jmlib\AppData;
use Janmensik\Jmlib\Database;
use PozarniPoplach\User;

uses(\Tests\TestCase::class);

require_once __DIR__ . '/../../include/class.Advertiser.php';
require_once __DIR__ . '/../../include/class.Device.php';
require_once __DIR__ . '/../../include/class.EventType.php';
require_once __DIR__ . '/../../include/class.ImportLog.php';
require_once __DIR__ . '/../../include/class.Vehicle.php';
require_once __DIR__ . '/../../include/class.VehicleType.php';

/*
 * List pages: sorting and page number from the URL reach the model,
 * remembered filters (page schema) are applied, and the "New" button
 * follows the create permission.
 */

const LIST_PAGES = [
    //  page            variable       class                                 load method          remembers filters  create permission
    'ads' => ['ads', 'Ad', \PozarniPoplach\Ad::class, 'get', true, 'ads'],
    'advertisers' => ['advertisers', 'Advertiser', \PozarniPoplach\Advertiser::class, 'get', true, 'advertisers'],
    'devices' => ['devices', 'Device', \PozarniPoplach\Device::class, 'get', true, 'devices'],
    'dispatches' => ['dispatches', 'Dispatch', \PozarniPoplach\Dispatch::class, 'get', true, null],
    'event types' => ['event-types', 'EventType', \PozarniPoplach\EventType::class, 'get', true, 'event-types'],
    'import log' => ['import-log', 'ImportLog', \PozarniPoplach\ImportLog::class, 'get', true, null],
    'units' => ['units', 'Unit', \PozarniPoplach\Unit::class, 'get', true, 'units'],
    'users' => ['users', 'User', User::class, 'getWithLastLogin', true, 'users'],
    'vehicles' => ['vehicles', 'Vehicle', \PozarniPoplach\Vehicle::class, 'get', true, 'vehicles'],
    'vehicle types' => ['vehicle-types', 'VehicleType', \PozarniPoplach\VehicleType::class, 'get', true, 'vehicle-types'],
];

beforeEach(function () {
    $this->db = $this->createMock(Database::class);
    $this->db->db = $this->getMockBuilder('mysqli')->disableOriginalConstructor()->getMock();

    $this->appd = AppData::getInstance();
    $this->appd->setData('ERROR', null);
    $this->appd->setData('APP', ['DEFAULT_ITEMS_PER_PAGE' => 20, 'DEFAULT_ITEMS_PER_PAGE_DOTS' => 3]);

    $this->assigned = [];
    $this->smarty = $this->createMock(\Smarty\Smarty::class);
    $this->smarty->method('assign')->willReturnCallback(function ($key, $value = null) {
        $this->assigned[$key] = $value;
    });

    $_GET = [];
});

afterEach(function () {
    $_GET = [];
});

/**
 * Runs a list page. $remembered is what the user's saved page schema adds
 * to the URL parameters; $canCreate is the create permission.
 * Returns the arguments the load method was called with.
 */
function runListPage($test, string $page, string $var, string $class, string $load, array $get, array $remembered = [], bool $canCreate = true): array
{
    $_GET = $get;
    $calls = [];

    $methods = [$load, 'getGroupTotal', 'getTotal', 'getRowsCount', 'getExtra'];
    if ($class === User::class) {
        $methods = array_merge($methods, ['hasPermission', 'setPageSchema']);
    }
    $model = (fn () => $this->getMockBuilder($class)->disableOriginalConstructor()->onlyMethods($methods)->getMock())->call($test);
    $model->method($load)->willReturnCallback(function (...$args) use (&$calls) {
        $calls[] = $args;
        return [['id' => 1]];
    });
    $model->method('getRowsCount')->willReturn(1);
    $model->method('getGroupTotal')->willReturn([]);
    $model->method('getTotal')->willReturn([]);
    $model->method('getExtra')->willReturnCallback(fn ($order) => ['order' => $order]);

    $user = $class === User::class ? $model : (fn () => $this->createMock(User::class))->call($test);
    $user->method('hasPermission')->willReturnCallback(fn ($o, $a) => $a === 'read' || $canCreate);
    $user->method('setPageSchema')->willReturnCallback(fn ($p, $data) => array_merge($remembered, $data));

    (function () use ($test, $page, $var, $model, $user) {
        $$var = $model;
        $User = $user;
        $DB = $test->db;
        $Smarty = $test->smarty;
        $APPD = $test->appd;
        ob_start();
        try {
            include __DIR__ . '/../../view/page/' . $page . '.php';
        } finally {
            ob_end_clean();
        }
    })();

    return $calls[0];
}

test('sorting and page number from the URL reach the model', function (string $page, string $var, string $class, string $load) {
    $args = runListPage($this, $page, $var, $class, $load, ['order' => '-3', 'p' => '4']);

    expect(array_slice($args, 1, 3))->toBe(['-3', 20, 4]);
    expect($this->assigned['data'])->toBe([['id' => 1]]);
    expect($this->assigned['data_count'])->toBe(1);
    expect($this->assigned['data_extra'])->toBe(['order' => '-3']);
})->with(LIST_PAGES);

test('a missing or invalid page number loads the first page', function (string $page, string $var, string $class, string $load) {
    foreach ([[], ['p' => 'abc'], ['p' => '0']] as $get) {
        $args = runListPage($this, $page, $var, $class, $load, $get);
        expect($args[3])->toBeNull();
    }
})->with(LIST_PAGES);

test('remembered sorting is used when the URL has none', function (string $page, string $var, string $class, string $load, bool $remembers) {
    $args = runListPage($this, $page, $var, $class, $load, [], ['order' => '5']);

    expect($args[1])->toBe($remembers ? '5' : null);
})->with(LIST_PAGES);

test('the "New" button follows the create permission', function (string $page, string $var, string $class, string $load, bool $remembers, ?string $object) {
    runListPage($this, $page, $var, $class, $load, [], [], true);
    expect($this->assigned['create_new'])->toBeTrue();

    runListPage($this, $page, $var, $class, $load, [], [], false);
    expect($this->assigned['create_new'])->toBeFalse();
})->with(array_filter(LIST_PAGES, fn ($p) => $p[5] !== null));

test('list pages ask for the create permission under the same name as read', function () {
    foreach (LIST_PAGES as [$page, , , , , $object]) {
        if ($object !== null) {
            expect(file_get_contents(__DIR__ . "/../../view/page/$page.php"))->toContain("hasPermission('$object', 'create')");
        }
    }
});

test('import log ignores an unknown status filter', function () {
    $args = runListPage($this, 'import-log', 'ImportLog', \PozarniPoplach\ImportLog::class, 'get', ['status' => 'x" OR 1=1 --']);

    expect($args[0])->toBeNull();
});
