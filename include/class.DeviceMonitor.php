<?php

namespace PozarniPoplach;

use Janmensik\Jmlib\Database;

/**
 * Watches paired kiosks (alarm_device_authorized.last_seen) and emails the
 * unit when one stops checking in, and again when it comes back.
 *
 * The kiosk refreshes last_seen at most every 5 minutes, so the offline
 * threshold must be well above that (default 15 minutes).
 * One email per outage: offline_alert_sent_at remembers that it was sent.
 * Kiosks silent for longer than MAX_ALERT_AGE days are treated as retired:
 * they show on the dashboard but get no email.
 */
class DeviceMonitor
{
    public const DEFAULT_OFFLINE_MINUTES = 15;
    public const MAX_ALERT_AGE_DAYS = 7;

    public array $log = [];

    public function __construct(
        protected Database $DB,
        protected ?Mailer $Mailer = null,
        protected int $offlineMinutes = self::DEFAULT_OFFLINE_MINUTES,
        protected ?string $fallbackEmail = null,
        protected ?string $adminUrl = null,
        /** @var array{offline?: int, online?: int} Brevo template IDs; 0/missing = built-in email */
        protected array $templates = []
    ) {
        $this->offlineMinutes = max(6, $this->offlineMinutes);
    }

    # ...................................................................
    /** Kiosks not seen for offlineMinutes (for the dashboard and the cron). */
    public function getOfflineDevices(): array
    {
        $rows = $this->DB->getAllRows($this->DB->query(
            'SELECT dev.id, dev.unit_id, dev.device_name, dev.device_uuid, dev.last_seen, UNIX_TIMESTAMP(dev.last_seen) AS last_seen_ts, '
            . 'dev.offline_alert_sent_at, UNIX_TIMESTAMP(dev.offline_alert_sent_at) AS offline_alert_sent_at_ts, ut.fullname AS unit_fullname, '
            . 'TIMESTAMPDIFF(MINUTE, dev.last_seen, NOW()) AS offline_minutes, '
            . '(dev.last_seen < DATE_SUB(NOW(), INTERVAL ' . self::MAX_ALERT_AGE_DAYS . ' DAY)) AS is_retired '
            . 'FROM alarm_device_authorized dev JOIN unit ut ON dev.unit_id = ut.id '
            . 'WHERE dev.last_seen IS NOT NULL AND dev.last_seen < DATE_SUB(NOW(), INTERVAL ' . (int) $this->offlineMinutes . ' MINUTE) '
            . 'ORDER BY dev.last_seen DESC',
            __METHOD__
        )) ?: [];

        foreach ($rows as &$row) {
            $row['offline_for'] = self::formatDuration((int) ($row['offline_minutes'] ?? 0));
        }
        unset($row);

        return $rows;
    }

    # ...................................................................
    /** "45 min", "5 h", "3 dny", "9 dní" */
    public static function formatDuration(int $minutes): string
    {
        if ($minutes < 120) {
            return $minutes . ' min';
        }
        if ($minutes < 2 * 1440) {
            return intdiv($minutes, 60) . ' h';
        }
        $days = intdiv($minutes, 1440);
        return $days . ($days < 5 ? ' dny' : ' dní');
    }

    # ...................................................................
    /** Kiosks that had an offline alert and have checked in again since. */
    public function getRecoveredDevices(): array
    {
        $rows = $this->DB->getAllRows($this->DB->query(
            'SELECT dev.id, dev.unit_id, dev.device_name, dev.device_uuid, dev.last_seen, UNIX_TIMESTAMP(dev.last_seen) AS last_seen_ts, '
            . 'dev.offline_alert_sent_at, UNIX_TIMESTAMP(dev.offline_alert_sent_at) AS offline_alert_sent_at_ts, ut.fullname AS unit_fullname '
            . 'FROM alarm_device_authorized dev JOIN unit ut ON dev.unit_id = ut.id '
            . 'WHERE dev.offline_alert_sent_at IS NOT NULL AND dev.last_seen >= DATE_SUB(NOW(), INTERVAL ' . (int) $this->offlineMinutes . ' MINUTE)',
            __METHOD__
        ));

        return $rows ?: [];
    }

    # ...................................................................
    /** Active users assigned to the unit; falls back to MASTER_EMAIL. */
    public function getRecipients(int $unit_id): array
    {
        $rows = $this->DB->getAllRows($this->DB->query(
            'SELECT u.email, u.name FROM user u JOIN user2unit uu ON uu.user_id = u.id '
            . 'WHERE uu.unit_id = ' . (int) $unit_id . ' AND u.status NOT IN ("deleted","disabled") AND u.email <> ""',
            __METHOD__
        )) ?: [];

        $recipients = [];
        foreach ($rows as $row) {
            if (filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                $recipients[strtolower($row['email'])] = ['email' => $row['email'], 'name' => (string) ($row['name'] ?? '')];
            }
        }

        if (!$recipients && $this->fallbackEmail && filter_var($this->fallbackEmail, FILTER_VALIDATE_EMAIL)) {
            $recipients[strtolower($this->fallbackEmail)] = ['email' => $this->fallbackEmail];
        }

        return array_values($recipients);
    }

    # ...................................................................
    /**
     * One monitoring pass. Returns counts for the cron output.
     * @return array{offline: int, alerted: int, recovered: int, skipped_old: int, errors: int}
     */
    public function run(?int $now = null): array
    {
        $now ??= time();
        $stats = ['offline' => 0, 'alerted' => 0, 'recovered' => 0, 'skipped_old' => 0, 'errors' => 0];

        foreach ($this->getOfflineDevices() as $device) {
            $stats['offline']++;

            if (!empty($device['offline_alert_sent_at'])) {
                continue; // already alerted for this outage
            }
            if ($now - (int) $device['last_seen_ts'] > self::MAX_ALERT_AGE_DAYS * 86400) {
                $stats['skipped_old']++;
                continue;
            }

            if ($this->notify($device, 'offline', $now)) {
                $this->DB->query('UPDATE alarm_device_authorized SET offline_alert_sent_at = NOW() WHERE id = ' . (int) $device['id'], __METHOD__);
                $stats['alerted']++;
            } else {
                $stats['errors']++;
            }
        }

        foreach ($this->getRecoveredDevices() as $device) {
            # clear the flag even if the email fails, so a later outage alerts again
            $this->DB->query('UPDATE alarm_device_authorized SET offline_alert_sent_at = NULL WHERE id = ' . (int) $device['id'], __METHOD__);
            if ($this->notify($device, 'online', $now)) {
                $stats['recovered']++;
            } else {
                $stats['errors']++;
            }
        }

        return $stats;
    }

    # ...................................................................
    protected function notify(array $device, string $type, int $now): bool
    {
        $recipients = $this->getRecipients((int) $device['unit_id']);
        $label = $this->deviceLabel($device);

        if (!$this->Mailer || !$recipients) {
            $this->log[] = 'No mailer or recipient for ' . $label;
            return false;
        }

        [$subject, $html, $text] = $this->buildMessage($device, $type, $now);

        $template_id = (int) ($this->templates[$type] ?? 0);
        $sent = $template_id > 0
            && $this->Mailer->sendTemplate($recipients, $template_id, self::templateParams($device, $now, $this->adminUrl));
        if ($template_id > 0 && !$sent) {
            # a broken template must not silence the alert
            $this->log[] = 'Template ' . $template_id . ' failed for ' . $label . ', using built-in email: ' . $this->Mailer->lastError;
        }

        if (!$sent && !$this->Mailer->send($recipients, $subject, $html, $text)) {
            $this->log[] = 'Email failed for ' . $label . ': ' . $this->Mailer->lastError;
            return false;
        }

        $this->log[] = ucfirst($type) . ' email sent for ' . $label . ' to ' . implode(', ', array_column($recipients, 'email'));
        return true;
    }

    # ...................................................................
    /** Values available in Brevo templates as {{ params.NAME }}. */
    public static function templateParams(array $device, int $now, ?string $adminUrl = null): array
    {
        $name = trim((string) ($device['device_name'] ?? ''));
        $last_seen = (int) ($device['last_seen_ts'] ?? 0);

        return [
            'DEVICE_NAME' => $name !== '' ? $name : 'Kiosk #' . (int) $device['id'],
            'UNIT_NAME' => (string) ($device['unit_fullname'] ?? ''),
            'LAST_SEEN' => $last_seen ? date('j. n. Y H:i', $last_seen) : '?',
            'OFFLINE_FOR' => $last_seen ? self::formatDuration(max(0, intdiv($now - $last_seen, 60))) : '?',
            'DETAIL_URL' => $adminUrl ? rtrim($adminUrl, '/') . '/devices/' . (int) $device['id'] : '',
        ];
    }

    # ...................................................................
    public function deviceLabel(array $device): string
    {
        $name = trim((string) ($device['device_name'] ?? ''));
        return ($name !== '' ? $name : 'Kiosk #' . (int) $device['id']) . ' (' . ($device['unit_fullname'] ?? '') . ')';
    }

    # ...................................................................
    /** @return array{0: string, 1: string, 2: string} subject, html, text */
    public function buildMessage(array $device, string $type, int $now): array
    {
        $label = $this->deviceLabel($device);
        $last_seen = !empty($device['last_seen_ts']) ? date('j. n. Y H:i', (int) $device['last_seen_ts']) : '?';
        $link = $this->adminUrl ? rtrim($this->adminUrl, '/') . '/devices/' . (int) $device['id'] : null;

        if ($type === 'offline') {
            $minutes = max(0, intdiv($now - (int) $device['last_seen_ts'], 60));
            $subject = '⚠️ Kiosk offline: ' . $label;
            $text = "Kiosk {$label} se neozval {$minutes} minut (naposledy {$last_seen}).\n"
                . "Při poplachu se na něm nemusí nic zobrazit. Zkontrolujte prosím napájení, internet a prohlížeč.\n"
                . "Až se kiosk znovu připojí, pošleme další e-mail."
                . ($link ? "\n\nDetail: {$link}" : '');
        } else {
            $subject = '✅ Kiosk znovu online: ' . $label;
            $text = "Kiosk {$label} je znovu online (naposledy viděn {$last_seen})."
                . ($link ? "\n\nDetail: {$link}" : '');
        }

        $html = '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES)) . '</p>'
            . '<p style="color:#888;font-size:12px">PožárníPoplach.cz — automatická kontrola kiosků</p>';
        if ($link) {
            $safe = htmlspecialchars($link, ENT_QUOTES);
            $html = str_replace($safe, '<a href="' . $safe . '">' . $safe . '</a>', $html);
        }

        return [$subject, $html, $text];
    }
}
