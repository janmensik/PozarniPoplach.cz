<?php

/*
 * MySQL does not allow a table alias in "INSERT INTO table (...)", so
 * every model's sql_insert must name the table only. (Vehicle and
 * EventType had "INSERT INTO unit_vehicle uv": creating one crashed.)
 */

foreach (glob(__DIR__ . '/../../include/class.*.php') as $file) {
    require_once $file;
}

test('sql_insert has no table alias', function (string $class) {
    $insert = (new ReflectionClass($class))->getProperty('sql_insert')->getDefaultValue();

    expect($insert)->toMatch('/^INSERT INTO [a-z_0-9]+$/');
})->with([
    \PozarniPoplach\Advertiser::class,
    \PozarniPoplach\Device::class,
    \PozarniPoplach\EventType::class,
    \PozarniPoplach\ImportLog::class,
    \PozarniPoplach\LoginHistory::class,
    \PozarniPoplach\User::class,
    \PozarniPoplach\Vehicle::class,
    \PozarniPoplach\VehicleType::class,
    \PozarniPoplach\Ad::class,
    \PozarniPoplach\Dispatch::class,
    \PozarniPoplach\Unit::class,
]);
