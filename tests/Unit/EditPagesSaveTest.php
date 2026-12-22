<?php

use Janmensik\Jmlib\AppData;
use Janmensik\Jmlib\Database;
use PozarniPoplach\User;

uses(\Tests\TestCase::class);

require_once __DIR__ . '/../../include/class.Advertiser.php';
require_once __DIR__ . '/../../include/class.EventType.php';
require_once __DIR__ . '/../../include/class.Vehicle.php';
require_once __DIR__ . '/../../include/class.VehicleType.php';

/*
 * The edit pages share one save flow: load (when editing) -> map POST ->
 * validate -> save -> message + redirect, or show errors and keep the
 * typed values. Device edit has its own tests in DeviceEditPageTest.
 */

const EDIT_PAGES = [
    //  page                 variable        class                               message key     name field  list URL key
    'units' => ['unit-edit', 'Unit', \PozarniPoplach\Unit::class, 'unit', 'fullname', 'units_url'],
    'vehicles' => ['vehicle-edit', 'Vehicle', \PozarniPoplach\Vehicle::class, 'vehicle', 'name', 'vehicles_url'],
    'vehicle types' => ['vehicle-type-edit', 'VehicleType', \PozarniPoplach\VehicleType::class, 'vehicle_type', 'type', 'vehicle_types_url'],
    'event types' => ['event-type-edit', 'EventType', \PozarniPoplach\EventType::class, 'event_type', 'type', 'event_types_url'],
    'advertisers' => ['advertiser-edit', 'Advertiser', \PozarniPoplach\Advertiser::class, 'advertiser', 'name', 'advertisers_url'],
    'ads' => ['ad-edit', 'Ad', \PozarniPoplach\Ad::class, 'ad', 'title', 'ads_url'],
];

beforeEach(function () {
    $this->db = $this->createMock(Database::class);
    $this->db->db = $this->getMockBuilder('mysqli')->disableOriginalConstructor()->getMock();

    $this->appd = AppData::getInstance();
    $this->appd->setData('BASE_URL', 'http://localhost');
    $this->appd->setData('ERROR', null);
    $this->appd->setData('CONFIG', array_fill_keys(array_column(EDIT_PAGES, 5), 'list'));
    $this->appd->MESSAGES = [];

    $this->user = $this->createMock(User::class);
    $this->user->method('hasPermission')->willReturn(true);

    $this->assigned = [];
    $this->smarty = $this->createMock(\Smarty\Smarty::class);
    $this->smarty->method('assign')->willReturnCallback(function ($key, $value = null) {
        $this->assigned[$key] = $value;
    });

    $_POST = [];
    $_FILES = [];
});

afterEach(function () {
    $_POST = [];
    $this->appd->MESSAGES = [];
    $this->appd->setData('ERROR', null);
});

/** getMockBuilder() is protected, so build mocks through the test case. */
function mockOf($test, string $class, array $methods)
{
    return (fn () => $this->getMockBuilder($class)->disableOriginalConstructor()->onlyMethods($methods)->getMock())->call($test);
}

/** Model mock: mapFromPost copies POST into ->data, like the real Modul. */
function editModel($test, string $class, ?array $existing, array|false $validate, int|false $saveResult)
{
    $methods = array_values(array_filter(
        ['getId', 'fillData', 'mapFromPost', 'validate', 'setter', 'get', 'getRegions', 'delete'],
        fn ($m) => method_exists($class, $m)
    ));
    $model = mockOf($test, $class, $methods);
    $model->method('getId')->willReturn($existing);
    $model->method('mapFromPost')->willReturnCallback(function ($post) use ($model) {
        $model->data = array_merge($model->data, $post);
    });
    $model->method('validate')->willReturn($validate ?: []);
    if (in_array('get', $methods, true)) {
        $model->method('get')->willReturn([]);
    }
    if (in_array('getRegions', $methods, true)) {
        $model->method('getRegions')->willReturn([]);
    }
    return $model;
}

/** Runs an edit page with the model and the select-list helpers it needs. */
function runEditPage($test, string $page, string $var, $model, $id, array $post): void
{
    $_POST = $post;
    $helpers = [];
    foreach (['Unit' => \PozarniPoplach\Unit::class, 'VehicleType' => \PozarniPoplach\VehicleType::class, 'Advertiser' => \PozarniPoplach\Advertiser::class] as $name => $class) {
        if ($name !== $var) {
            $helper = mockOf($test, $class, ['get']);
            $helper->method('get')->willReturn([]);
            $helpers[$name] = $helper;
        }
    }

    (function () use ($test, $page, $var, $model, $id, $helpers) {
        extract($helpers);
        $$var = $model;
        $DB = $test->db;
        $User = $test->user;
        $Smarty = $test->smarty;
        $APPD = $test->appd;
        ob_start();
        try {
            include __DIR__ . '/../../view/page/' . $page . '.php';
        } finally {
            ob_end_clean();
        }
    })();
}

test('a new record is saved and a success message is kept for the next page', function (string $page, string $var, string $class, string $key, string $nameField) {
    $model = editModel($this, $class, null, [], 42);
    $model->expects($this->never())->method('fillData');
    $model->expects($this->once())->method('setter')->with(null)->willReturn(42);

    runEditPage($this, $page, $var, $model, 'new', [$nameField => 'Nový záznam']);

    expect($this->appd->MESSAGES['saved'])->toBe([$key => 'Nový záznam', 'id' => 42]);
    expect($_SESSION['messages']['saved']['id'])->toBe(42);
})->with(EDIT_PAGES);

test('an existing record is loaded and saved under its id', function (string $page, string $var, string $class, string $key, string $nameField) {
    $model = editModel($this, $class, ['id' => 7, $nameField => 'Old'], [], 7);
    $model->expects($this->once())->method('fillData')->with(7);
    $model->expects($this->once())->method('setter')->with(7)->willReturn(7);

    runEditPage($this, $page, $var, $model, 7, [$nameField => 'Renamed']);

    expect($this->appd->MESSAGES['saved'][$key])->toBe('Renamed');
})->with(EDIT_PAGES);

test('validation errors stop the save and the form keeps the typed values', function (string $page, string $var, string $class, string $key, string $nameField) {
    $model = editModel($this, $class, null, [$nameField => 'empty'], 1);
    $model->expects($this->never())->method('setter');

    runEditPage($this, $page, $var, $model, 'new', [$nameField => '', 'note' => 'typed']);

    expect($this->appd->MESSAGES['error'])->toBe([$nameField => 'empty']);
    expect($this->assigned['data'])->toMatchArray(['note' => 'typed']);
})->with(EDIT_PAGES);

test('a failed save shows "not saved"', function (string $page, string $var, string $class, string $key, string $nameField) {
    $model = editModel($this, $class, null, [], false);
    $model->method('setter')->willReturn(false);

    runEditPage($this, $page, $var, $model, 'new', [$nameField => 'X']);

    expect($this->appd->MESSAGES['error'][$key])->toBe('not saved');
    expect($this->appd->MESSAGES)->not->toHaveKey('saved');
})->with(EDIT_PAGES);

test('an unknown id returns 404 without saving', function (string $page, string $var, string $class, string $key, string $nameField) {
    $model = editModel($this, $class, null, [], 1);
    $model->expects($this->never())->method('setter');

    runEditPage($this, $page, $var, $model, 999, [$nameField => 'X']);

    expect($this->appd->getData('ERROR'))->toBe('404');
})->with(EDIT_PAGES);

test('opening a form without POST saves nothing', function (string $page, string $var, string $class) {
    $model = editModel($this, $class, ['id' => 7], [], 1);
    $model->expects($this->never())->method('setter');
    $model->expects($this->never())->method('validate');

    runEditPage($this, $page, $var, $model, 7, []);

    expect($this->assigned['data'])->toBe(['id' => 7]);
})->with(EDIT_PAGES);

// ----------------------------------------------------------------
// page-specific actions
// ----------------------------------------------------------------

test('vehicle delete needs the delete permission', function (bool $canDelete) {
    $this->user = $this->createMock(User::class);
    $this->user->method('hasPermission')->willReturnCallback(fn ($o, $a) => $a !== 'delete' || $canDelete);
    $model = editModel($this, \PozarniPoplach\Vehicle::class, ['id' => 7, 'name' => 'CAS 20'], [], 7);
    $model->expects($canDelete ? $this->once() : $this->never())->method('delete')->with(7)->willReturn(true);
    // without the right, the POST falls through to a normal save
    $model->expects($canDelete ? $this->never() : $this->once())->method('setter')->willReturn(7);

    runEditPage($this, 'vehicle-edit', 'Vehicle', $model, 7, ['delete' => '1', 'name' => 'CAS 20']);

    if ($canDelete) {
        expect($this->appd->MESSAGES['deleted']['vehicle'])->toBe('CAS 20');
    }
})->with(['allowed' => [true], 'not allowed' => [false]]);

test('ad upload rejects files that are not images', function () {
    $tmp = tempnam(sys_get_temp_dir(), 'ad');
    file_put_contents($tmp, '<?php echo "x";');
    $_FILES = ['banner_image' => ['name' => 'evil.php', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK]];
    $model = editModel($this, \PozarniPoplach\Ad::class, null, [], 1);
    $model->expects($this->never())->method('setter');

    try {
        runEditPage($this, 'ad-edit', 'Ad', $model, 'new', ['title' => 'Banner']);
    } finally {
        unlink($tmp);
        $_FILES = [];
    }

    expect($this->appd->MESSAGES['error']['banner_image'])->toBe('Nepodporovaný formát souboru.');
});
