<?php

require_once __DIR__ . '/../../include/class.Mailer.php';
require_once __DIR__ . '/../../include/class.DeviceMonitor.php';

use Janmensik\Jmlib\Database;
use PozarniPoplach\DeviceMonitor;
use PozarniPoplach\Mailer;

beforeEach(function () {
    $this->db = $this->createMock(Database::class);
    $this->queries = [];
    $this->db->method('query')->willReturnCallback(function ($sql) {
        $this->queries[] = $sql;
        return $sql; // getAllRows receives the SQL so the stub can answer by query
    });

    $this->sent = [];
    $this->mailer = new Mailer('key', 'robot@example.com', 'Robot', function ($url, $headers, $body) {
        $this->sent[] = json_decode($body, true);
        return ['status' => 201, 'body' => '{}'];
    });
});

function stubRows($test, array $offline, array $recovered, array $recipients): void
{
    $test->db->method('getAllRows')->willReturnCallback(function ($sql) use ($offline, $recovered, $recipients) {
        if (str_contains($sql, 'user2unit')) {
            return $recipients;
        }
        if (str_contains($sql, 'offline_alert_sent_at IS NOT NULL')) {
            return $recovered;
        }
        return $offline;
    });
}

test('alerts once for a newly offline kiosk and marks it', function () {
    $now = time();
    stubRows($this, [
        ['id' => 3, 'unit_id' => 9, 'device_name' => 'Garáž', 'last_seen_ts' => $now - 1800, 'offline_alert_sent_at' => null, 'unit_fullname' => 'JSDH Test', 'offline_minutes' => 30],
        ['id' => 4, 'unit_id' => 9, 'device_name' => 'Už hlášeno', 'last_seen_ts' => $now - 3600, 'offline_alert_sent_at' => '2026-01-01 00:00:00', 'unit_fullname' => 'JSDH Test', 'offline_minutes' => 60],
    ], [], [['email' => 'velitel@example.com', 'name' => 'Velitel']]);

    $monitor = new DeviceMonitor($this->db, $this->mailer, 15, 'master@example.com', 'https://admin.test');
    $stats = $monitor->run($now);

    expect($stats)->toMatchArray(['offline' => 2, 'alerted' => 1, 'recovered' => 0, 'errors' => 0]);
    expect($this->sent)->toHaveCount(1);
    expect($this->sent[0]['to'][0]['email'])->toBe('velitel@example.com');
    expect($this->sent[0]['subject'])->toContain('offline')->toContain('Garáž');
    expect($this->sent[0]['textContent'])->toContain('https://admin.test/devices/3');
    expect(implode("\n", $this->queries))->toContain('SET offline_alert_sent_at = NOW() WHERE id = 3');
});

test('sends back-online email and clears the flag', function () {
    $now = time();
    stubRows($this, [], [
        ['id' => 5, 'unit_id' => 2, 'device_name' => 'TV', 'last_seen_ts' => $now - 60, 'offline_alert_sent_at' => '2026-01-01 00:00:00', 'unit_fullname' => 'JSDH B'],
    ], [['email' => 'a@example.com', 'name' => 'A']]);

    $stats = (new DeviceMonitor($this->db, $this->mailer))->run($now);

    expect($stats['recovered'])->toBe(1);
    expect($this->sent[0]['subject'])->toContain('online');
    expect(implode("\n", $this->queries))->toContain('SET offline_alert_sent_at = NULL WHERE id = 5');
});

test('skips kiosks silent for longer than the retirement limit', function () {
    $now = time();
    stubRows($this, [
        ['id' => 6, 'unit_id' => 2, 'device_name' => 'Old', 'last_seen_ts' => $now - 30 * 86400, 'offline_alert_sent_at' => null, 'unit_fullname' => 'JSDH B', 'offline_minutes' => 43200],
    ], [], [['email' => 'a@example.com']]);

    $stats = (new DeviceMonitor($this->db, $this->mailer))->run($now);

    expect($stats['skipped_old'])->toBe(1);
    expect($this->sent)->toBeEmpty();
});

test('falls back to master email when the unit has no users', function () {
    stubRows($this, [], [], []);
    $monitor = new DeviceMonitor($this->db, $this->mailer, 15, 'master@example.com');

    expect($monitor->getRecipients(1))->toBe([['email' => 'master@example.com']]);
});

test('counts an error and does not mark the kiosk when Brevo fails', function () {
    $now = time();
    stubRows($this, [
        ['id' => 7, 'unit_id' => 2, 'device_name' => 'TV', 'last_seen_ts' => $now - 1800, 'offline_alert_sent_at' => null, 'unit_fullname' => 'JSDH B', 'offline_minutes' => 30],
    ], [], [['email' => 'a@example.com']]);
    $failing = new Mailer('key', 'robot@example.com', 'Robot', fn () => ['status' => 500, 'body' => 'down']);

    $stats = (new DeviceMonitor($this->db, $failing))->run($now);

    expect($stats['errors'])->toBe(1);
    expect(implode("\n", $this->queries))->not->toContain('SET offline_alert_sent_at = NOW()');
});

test('formatDuration', function () {
    expect(DeviceMonitor::formatDuration(45))->toBe('45 min');
    expect(DeviceMonitor::formatDuration(300))->toBe('5 h');
    expect(DeviceMonitor::formatDuration(3 * 1440))->toBe('3 dny');
    expect(DeviceMonitor::formatDuration(9 * 1440))->toBe('9 dní');
});

test('uses the Brevo template when configured, built-in email when it fails', function (int $status, int $calls) {
    $now = time();
    stubRows($this, [
        ['id' => 8, 'unit_id' => 2, 'device_name' => 'TV', 'last_seen_ts' => $now - 1800, 'offline_alert_sent_at' => null, 'unit_fullname' => 'JSDH B', 'offline_minutes' => 30],
    ], [], [['email' => 'a@example.com']]);
    $sent = [];
    $mailer = new Mailer('key', 'robot@example.com', 'Robot', function ($url, $headers, $body) use (&$sent, $status) {
        $sent[] = $payload = json_decode($body, true);
        return ['status' => isset($payload['templateId']) ? $status : 201, 'body' => '{}'];
    });

    $stats = (new DeviceMonitor($this->db, $mailer, 15, null, 'https://admin.test/', ['offline' => 4]))->run($now);

    expect($stats)->toMatchArray(['alerted' => 1, 'errors' => 0]);
    expect($sent)->toHaveCount($calls);
    expect($sent[0]['templateId'])->toBe(4);
    expect($sent[0]['params'])->toMatchArray([
        'DEVICE_NAME' => 'TV', 'UNIT_NAME' => 'JSDH B', 'OFFLINE_FOR' => '30 min', 'DETAIL_URL' => 'https://admin.test/devices/8',
    ]);
    expect(end($sent))->toHaveKey($calls === 1 ? 'templateId' : 'htmlContent');
})->with(['template ok' => [201, 1], 'template missing' => [404, 2]]);

test('a failed back-online email still clears the flag and counts an error', function () {
    $now = time();
    stubRows($this, [], [
        ['id' => 11, 'unit_id' => 2, 'device_name' => 'TV', 'last_seen_ts' => $now - 60, 'offline_alert_sent_at' => '2026-01-01 00:00:00', 'unit_fullname' => 'JSDH B'],
    ], [['email' => 'a@example.com']]);
    $failing = new Mailer('key', 'robot@example.com', 'Robot', fn () => ['status' => 500, 'body' => 'down']);

    $stats = (new DeviceMonitor($this->db, $failing))->run($now);

    expect($stats)->toMatchArray(['recovered' => 0, 'errors' => 1]);
    expect(implode("\n", $this->queries))->toContain('SET offline_alert_sent_at = NULL WHERE id = 11');
});

test('without recipients or mailer no email is sent and the kiosk stays unflagged', function (bool $withMailer) {
    $now = time();
    stubRows($this, [
        ['id' => 12, 'unit_id' => 2, 'device_name' => 'TV', 'last_seen_ts' => $now - 1800, 'offline_alert_sent_at' => null, 'unit_fullname' => 'JSDH B', 'offline_minutes' => 30],
    ], [], $withMailer ? [] : [['email' => 'a@example.com']]);

    $monitor = new DeviceMonitor($this->db, $withMailer ? $this->mailer : null);
    $stats = $monitor->run($now);

    expect($stats['errors'])->toBe(1);
    expect($this->sent)->toBeEmpty();
    expect($monitor->log[0])->toContain('No mailer or recipient')->toContain('TV (JSDH B)');
    expect(implode("\n", $this->queries))->not->toContain('SET offline_alert_sent_at = NOW()');
})->with(['no recipient, no master email' => [true], 'no mailer' => [false]]);

test('counts an error when both the template and the built-in email fail', function () {
    $now = time();
    stubRows($this, [
        ['id' => 13, 'unit_id' => 2, 'device_name' => 'TV', 'last_seen_ts' => $now - 1800, 'offline_alert_sent_at' => null, 'unit_fullname' => 'JSDH B', 'offline_minutes' => 30],
    ], [], [['email' => 'a@example.com']]);
    $calls = 0;
    $failing = new Mailer('key', 'robot@example.com', 'Robot', function () use (&$calls) {
        $calls++;
        return ['status' => 500, 'body' => 'down'];
    });

    $monitor = new DeviceMonitor($this->db, $failing, 15, null, null, ['offline' => 4]);
    $stats = $monitor->run($now);

    expect($stats)->toMatchArray(['alerted' => 0, 'errors' => 1]);
    expect($calls)->toBe(2);
    expect(implode("\n", $monitor->log))->toContain('Template 4 failed')->toContain('Email failed');
    expect(implode("\n", $this->queries))->not->toContain('SET offline_alert_sent_at = NOW()');
});

test('the back-online email uses the online template, not the offline one', function () {
    $now = time();
    stubRows($this, [], [
        ['id' => 14, 'unit_id' => 2, 'device_name' => 'TV', 'last_seen_ts' => $now - 60, 'offline_alert_sent_at' => '2026-01-01 00:00:00', 'unit_fullname' => 'JSDH B'],
    ], [['email' => 'a@example.com']]);

    (new DeviceMonitor($this->db, $this->mailer, 15, null, null, ['offline' => 4, 'online' => 5]))->run($now);

    expect($this->sent)->toHaveCount(1);
    expect($this->sent[0]['templateId'])->toBe(5);
});

test('offline threshold is used in the query and never drops below 6 minutes', function (int $given, int $used) {
    stubRows($this, [], [], []);

    (new DeviceMonitor($this->db, null, $given))->getOfflineDevices();

    expect($this->queries[0])->toContain('INTERVAL ' . $used . ' MINUTE');
})->with([[30, 30], [2, 6], [0, 6]]);

test('getOfflineDevices adds a readable duration and handles no rows', function () {
    $db = $this->createMock(Database::class);
    $db->method('getAllRows')->willReturnOnConsecutiveCalls(
        [['id' => 1, 'offline_minutes' => 150], ['id' => 2, 'offline_minutes' => null]],
        null
    );
    $monitor = new DeviceMonitor($db);

    $rows = $monitor->getOfflineDevices();
    expect(array_column($rows, 'offline_for'))->toBe(['2 h', '0 min']);
    expect($monitor->getOfflineDevices())->toBe([]);
});

test('offline query only looks at paired kiosks, recovered query only at alerted ones', function () {
    stubRows($this, [], [], []);
    $monitor = new DeviceMonitor($this->db);

    $monitor->getOfflineDevices();
    $monitor->getRecoveredDevices();

    expect($this->queries[0])->toContain('dev.last_seen IS NOT NULL')->toContain('JOIN unit');
    expect($this->queries[1])->toContain('offline_alert_sent_at IS NOT NULL')->toContain('last_seen >=');
});

test('recipients skip invalid emails, keep one per address (last wins) and exclude disabled users', function () {
    stubRows($this, [], [], [
        ['email' => 'Velitel@Example.com', 'name' => 'Velitel'],
        ['email' => 'velitel@example.com', 'name' => 'Duplicate'],
        ['email' => 'not-an-email', 'name' => 'Bad'],
        ['email' => 'b@example.com', 'name' => null],
    ]);
    $monitor = new DeviceMonitor($this->db, null, 15, 'master@example.com');

    expect($monitor->getRecipients(3))->toBe([
        ['email' => 'velitel@example.com', 'name' => 'Duplicate'],
        ['email' => 'b@example.com', 'name' => ''],
    ]);
    expect($this->queries[0])->toContain('uu.unit_id = 3')->toContain('NOT IN ("deleted","disabled")');
});

test('no recipients when the unit has no users and the master email is invalid', function () {
    stubRows($this, [], [], []);

    expect((new DeviceMonitor($this->db, null, 15, 'nonsense'))->getRecipients(1))->toBe([]);
});

test('deviceLabel falls back to the kiosk id', function () {
    $monitor = new DeviceMonitor($this->db);

    expect($monitor->deviceLabel(['id' => 9, 'device_name' => '  ', 'unit_fullname' => 'JSDH A']))->toBe('Kiosk #9 (JSDH A)');
    expect($monitor->deviceLabel(['id' => 9, 'device_name' => 'Garáž', 'unit_fullname' => 'JSDH A']))->toBe('Garáž (JSDH A)');
});

test('buildMessage escapes HTML and links the detail page only when the admin URL is known', function () {
    $now = time();
    $device = ['id' => 3, 'device_name' => '<b>Garáž</b>', 'unit_fullname' => 'JSDH A', 'last_seen_ts' => $now - 1800];

    [$subject, $html, $text] = (new DeviceMonitor($this->db, null, 15, null, 'https://admin.test/'))->buildMessage($device, 'offline', $now);
    expect($subject)->toStartWith('⚠️ Kiosk offline');
    expect($text)->toContain('30 minut')->toContain('Detail: https://admin.test/devices/3');
    expect($html)->toContain('&lt;b&gt;Garáž&lt;/b&gt;')->not->toContain('<b>Garáž')
        ->toContain('<a href="https://admin.test/devices/3">');

    [, $html, $text] = (new DeviceMonitor($this->db))->buildMessage($device, 'online', $now);
    expect($text)->toContain('znovu online')->not->toContain('Detail');
    expect($html)->not->toContain('<a ');
});

test('templateParams fills every value and has safe fallbacks', function () {
    $now = time();

    expect(DeviceMonitor::templateParams(['id' => 3, 'device_name' => 'TV', 'unit_fullname' => 'JSDH A', 'last_seen_ts' => $now - 7200], $now, 'https://admin.test/'))
        ->toBe([
            'DEVICE_NAME' => 'TV',
            'UNIT_NAME' => 'JSDH A',
            'LAST_SEEN' => date('j. n. Y H:i', $now - 7200),
            'OFFLINE_FOR' => '2 h',
            'DETAIL_URL' => 'https://admin.test/devices/3',
        ]);

    expect(DeviceMonitor::templateParams(['id' => 4], $now))->toBe([
        'DEVICE_NAME' => 'Kiosk #4', 'UNIT_NAME' => '', 'LAST_SEEN' => '?', 'OFFLINE_FOR' => '?', 'DETAIL_URL' => '',
    ]);
});
