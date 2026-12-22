<?php

use Janmensik\Jmlib\AppData;
use Janmensik\Jmlib\Database;
use PozarniPoplach\User;

uses(\Tests\TestCase::class);

/*
 * Every admin page must stop with 403 before it reads or changes anything
 * when the user lacks the page's read permission. (settings.php has its own
 * tests in SettingsPageTest; login, logout and activate are public.)
 */

beforeEach(function () {
    $this->appd = AppData::getInstance();
    $this->appd->setData('ERROR', null);
    $this->appd->setData('BASE_URL', 'http://localhost');
    $this->appd->setData('APP', ['DEFAULT_ITEMS_PER_PAGE' => 20, 'DEFAULT_ITEMS_PER_PAGE_DOTS' => 3]);
    $this->appd->MESSAGES = [];
    $_GET = [];
    $_POST = [];
});

afterEach(function () {
    $this->appd->setData('ERROR', null);
    $_GET = [];
    $_POST = [];
});

test('page returns 403 and touches nothing without read permission', function (string $page, string $object) {
    $db = $this->createMock(Database::class);
    $db->db = $this->getMockBuilder('mysqli')->disableOriginalConstructor()->getMock();
    $db->expects($this->never())->method('query');

    $asked = [];
    $user = $this->createMock(User::class);
    $user->method('hasPermission')->willReturnCallback(function ($o, $a) use (&$asked) {
        $asked[] = "$o:$a";
        return false;
    });
    $user->expects($this->never())->method('setPageSchema');

    $smarty = $this->createMock(\Smarty\Smarty::class);
    $smarty->expects($this->never())->method('assign');

    // a POST must not get through either
    $_POST = ['name' => 'x', 'delete' => '1'];

    (function () use ($page, $db, $user, $smarty) {
        $DB = $db;
        $User = $user;
        $Smarty = $smarty;
        $APPD = AppData::getInstance();
        $CASBIN = null;
        $id = 5;
        ob_start();
        try {
            include __DIR__ . '/../../view/page/' . $page . '.php';
        } finally {
            ob_end_clean();
        }
    })();

    expect($this->appd->getData('ERROR'))->toBe('403');
    expect($asked[0])->toBe("$object:read");
})->with([
    ['ad-edit', 'ads'],
    ['ads', 'ads'],
    ['advertiser-edit', 'advertisers'],
    ['advertisers', 'advertisers'],
    ['dashboard', 'dashboard'],
    ['device-edit', 'devices'],
    ['devices', 'devices'],
    ['dispatch', 'dispatches'],
    ['dispatches', 'dispatches'],
    ['event-type-edit', 'event-types'],
    ['event-types', 'event-types'],
    ['import-log', 'import-log'],
    ['unit-edit', 'units'],
    ['units', 'units'],
    ['users', 'users'],
    ['vehicle-edit', 'vehicles'],
    ['vehicle-type-edit', 'vehicle-types'],
    ['vehicle-types', 'vehicle-types'],
    ['vehicles', 'vehicles'],
    ['version-history', 'version-history'],
]);

test('every protected page is in the access test list', function () {
    $public = ['activate', 'login', 'logout', 'settings'];
    $pages = array_map(fn ($f) => basename($f, '.php'), glob(__DIR__ . '/../../view/page/*.php'));
    $source = file_get_contents(__FILE__);

    foreach (array_diff($pages, $public) as $page) {
        expect($source)->toContain("['$page', '");
    }
});
