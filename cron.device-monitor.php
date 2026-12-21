<?php
# *******************************************************************
# CRON: kiosk offline monitor
#
# Run every 5 minutes, e.g.
#   */5 * * * * php /path/to/admin/cron.device-monitor.php
# or call https://admin.pozarnipoplach.cz/cron.device-monitor.php
#
# Emails the unit's users (user2unit, fallback MASTER_EMAIL) once when a
# paired kiosk has not checked in for DEVICE_OFFLINE_MINUTES (default 15),
# and once more when it is back online.
#
# Brevo test (CLI only):
#   php cron.device-monitor.php --test-email=you@example.com
#   php cron.device-monitor.php --test-email=you@example.com --template=1
#     (sends Brevo template no. 1 with sample values)
# *******************************************************************

chdir(__DIR__); // inc.startup.php uses relative paths
require_once(__DIR__ . '/inc.startup.php');
require_once(__DIR__ . '/include/class.Mailer.php');
require_once(__DIR__ . '/include/class.DeviceMonitor.php');

use Janmensik\Jmlib\Database;

date_default_timezone_set('Europe/Prague');
mb_internal_encoding('UTF-8');

$is_cli = PHP_SAPI === 'cli';
if (!$is_cli) {
    header('Content-Type: text/plain; charset=utf-8');
}

$Mailer = new \PozarniPoplach\Mailer();

# ...................................................................
# Brevo test email (CLI only, so the URL can't be used to send mail)
if ($is_cli) {
    $test_template = 0;
    foreach ($argv ?? [] as $arg) {
        if (str_starts_with($arg, '--template=')) {
            $test_template = (int) substr($arg, strlen('--template='));
        }
    }
    foreach ($argv ?? [] as $arg) {
        if (str_starts_with($arg, '--test-email=')) {
            $to = substr($arg, strlen('--test-email='));
            $ok = $test_template > 0 ? $Mailer->sendTemplate(
                [['email' => $to]],
                $test_template,
                \PozarniPoplach\DeviceMonitor::templateParams(
                    ['id' => 1, 'device_name' => 'Testovací kiosk', 'unit_fullname' => 'JSDH Test', 'last_seen_ts' => time() - 1800],
                    time(),
                    $_ENV['ABSOLUTE_URL'] ?? null
                )
            ) : $Mailer->send(
                [['email' => $to]],
                'PožárníPoplach.cz – test e-mailu',
                '<p>Testovací e-mail z kontroly kiosků. Brevo funguje.</p>',
                'Testovací e-mail z kontroly kiosků. Brevo funguje.'
            );
            echo $ok ? "OK: test email sent to {$to}\n" : "FAILED: " . $Mailer->lastError . "\n";
            exit($ok ? 0 : 1);
        }
    }
}

# ...................................................................
# lock - skip if a previous run is still going
$lock = fopen(sys_get_temp_dir() . '/pozarnipoplach-device-monitor.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Another run is in progress, skipping.\n";
    exit(0);
}

$DB = new Database($_ENV['SQL_HOST'], $_ENV['SQL_DATABASE'], $_ENV['SQL_USER'], $_ENV['SQL_PASSWORD']);
$DB->query('SET CHARACTER SET utf8;');

$offline_minutes = (int) ($_ENV['DEVICE_OFFLINE_MINUTES'] ?? \PozarniPoplach\DeviceMonitor::DEFAULT_OFFLINE_MINUTES);

$Monitor = new \PozarniPoplach\DeviceMonitor(
    $DB,
    $Mailer,
    $offline_minutes ?: \PozarniPoplach\DeviceMonitor::DEFAULT_OFFLINE_MINUTES,
    $_ENV['MASTER_EMAIL'] ?? null,
    $_ENV['ABSOLUTE_URL'] ?? null,
    [
        'offline' => (int) ($_ENV['BREVO_TEMPLATE_KIOSK_OFFLINE'] ?? 0),
        'online' => (int) ($_ENV['BREVO_TEMPLATE_KIOSK_ONLINE'] ?? 0),
    ]
);

if (!$Mailer->isConfigured()) {
    echo "WARNING: Brevo is not configured (BREVO_API_KEY / BREVO_SENDER_EMAIL), no emails will be sent.\n";
}

$stats = $Monitor->run();

foreach ($Monitor->log as $line) {
    echo $line . "\n";
}

echo sprintf(
    "Offline kiosks: %d, offline alerts sent: %d, back-online emails: %d, skipped (silent > %d days): %d, errors: %d\n",
    $stats['offline'],
    $stats['alerted'],
    $stats['recovered'],
    \PozarniPoplach\DeviceMonitor::MAX_ALERT_AGE_DAYS,
    $stats['skipped_old'],
    $stats['errors']
);

flock($lock, LOCK_UN);
fclose($lock);
