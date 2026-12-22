<?php

require_once __DIR__ . '/../../lib/functions/class.url_parameters.php';
require_once __DIR__ . '/../../lib/functions/function.getip.php';
require_once __DIR__ . '/../../lib/functions/function.utf2ascii.php';
require_once __DIR__ . '/../../lib/smarty-plugins/function.agots.php';
require_once __DIR__ . '/../../lib/smarty-plugins/function.ppurl.php';
require_once __DIR__ . '/../../lib/smarty-plugins/modifier.czech_num_items.php';

/*
 * Small helpers used by the templates and login logging.
 */

beforeEach(function () {
    $this->server = $_SERVER;
});

afterEach(function () {
    $_SERVER = $this->server;
});

// ----------------------------------------------------------------
// {agots} - "time ago" in the lists
// ----------------------------------------------------------------

test('agots shows the largest unit in Czech, as the templates call it', function (array $params, string $expected) {
    $smarty = null;
    expect(smarty_function_agots($params + ['ts' => null, 'period' => null, 'empty' => null], $smarty))->toBe($expected);
})->with([
    'sticky ad, 90 minutes' => [['period' => 90 * 60, 'lang' => 'cs', 'justone' => true], '1 hodina'],
    'sticky ad, 3 days' => [['period' => 3 * 86400, 'lang' => 'cs', 'justone' => true], '3 dny'],
    'sticky ad, 5 days' => [['period' => 5 * 86400, 'lang' => 'cs', 'justone' => true], '5 dnů'],
    'last seen 2 minutes ago' => [['ts' => time() - 125, 'lang' => 'cs2', 'justone' => true], '2 minutami'],
    'both units when not justone' => [['period' => 3600 + 120, 'lang' => 'cs', 'justone' => false], '1 hodina 2 minuty'],
]);

test('agots returns the empty text for zero and nothing without a time', function () {
    $smarty = null;
    expect(smarty_function_agots(['period' => 0, 'ts' => null, 'lang' => 'cs', 'empty' => '—'], $smarty))->toBe('—');
    expect(smarty_function_agots(['lang' => 'cs'], $smarty))->toBeNull();
});

// ----------------------------------------------------------------
// {ppurl} - sorting and pagination links
// ----------------------------------------------------------------

test('ppurl builds sorting and pagination links from the current address', function (array $params, string $expected) {
    $_SERVER['REQUEST_URI'] = '/units?order=2&p=3&link=x';
    $_SERVER['QUERY_STRING'] = 'order=2&p=3&link=x';
    $smarty = null;

    expect(smarty_function_ppurl($params + ['cooluri' => true], $smarty))->toBe($expected);
})->with([
    'sort link resets the page' => [['key' => 'order', 'value' => '-5', 'remove' => 'page&link&p'], '/units?order=-5'],
    'next page keeps the sorting' => [['key' => 'p', 'value' => 4, 'remove' => 'page&link'], '/units?order=2&p=4'],
    'first page drops p' => [['remove' => 'page&link&p'], '/units?order=2'],
]);

// ----------------------------------------------------------------
// getip() - IP stored with each login
// ----------------------------------------------------------------

test('getip picks the first valid forwarded address, else the connection address', function (array $server, string $expected) {
    unset($_SERVER['HTTP_CLIENT_IP'], $_SERVER['HTTP_X_FORWARDED_FOR']);
    $_SERVER = array_merge($_SERVER, ['REMOTE_ADDR' => '10.0.0.1'], $server);

    expect(getip())->toBe($expected);
})->with([
    'no proxy' => [[], '10.0.0.1'],
    'forwarded list' => [['HTTP_X_FORWARDED_FOR' => 'junk, 203.0.113.7, 198.51.100.1'], '203.0.113.7'],
    'only junk forwarded' => [['HTTP_X_FORWARDED_FOR' => 'junk'], '10.0.0.1'],
    'invalid client ip header' => [['HTTP_CLIENT_IP' => '"); DROP TABLE x; --'], '10.0.0.1'],
]);

// ----------------------------------------------------------------
// utf2ascii()
// ----------------------------------------------------------------

test('utf2ascii removes Czech diacritics', function () {
    expect(utf2ascii('Žluťoučký kůň úpěl ďábelské ódy'))->toBe('Zlutoucky kun upel dabelske ody');
    expect(utf2ascii('JSDH Libčice nad Vltavou'))->toBe('JSDH Libcice nad Vltavou');
});
