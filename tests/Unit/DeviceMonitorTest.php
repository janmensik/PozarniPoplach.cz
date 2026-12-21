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
