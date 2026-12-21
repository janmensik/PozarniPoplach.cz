/* v0.10.0 */
-- ALTER TABLE `unit` ADD `calendar_url` VARCHAR(255) NULL DEFAULT NULL AFTER `base_longitude`;

/* 0.13.0 */
-- ALTER TABLE `alarm_device_authorized` ADD `calendar_show` TINYINT(1) UNSIGNED NOT NULL DEFAULT '0' AFTER `ad_expires_at`;

/* 0.19.1 — bcrypt password migration */
-- Password column must hold bcrypt hashes (60 chars) instead of SHA1 (40 chars).
-- VARCHAR(255) is the safe recommended size for any future hash algorithm upgrade.
ALTER TABLE `user` MODIFY `password` VARCHAR(255) NOT NULL;

/* 0.20.0 — device session tracking */
/* device-login — authenticated device pairing */
-- Tracks which admin user activated each device session.
-- ALTER TABLE `alarm_device_session` ADD `activated_by_user_id` INT(10) UNSIGNED NULL DEFAULT NULL AFTER `device_name`;

-- ALTER TABLE `alarm_device_authorized`
    ADD `activated_by_user_id` INT(10) UNSIGNED NULL DEFAULT NULL
        AFTER `device_name`;

/* 0.27.0 — device session tracking */
/* security — revocable "remember me" tokens (replaces sha1 permanent_login cookie) */
-- Existing permanent_login cookies stop working; affected users log in once more.
CREATE TABLE IF NOT EXISTS `user_login_token` (
    `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT(10) UNSIGNED NOT NULL,
    `selector` CHAR(24) NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `created_at` DATETIME NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `last_used_at` DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `selector` (`selector`),
    KEY `user_id` (`user_id`),
    KEY `expires_at` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* kiosk offline monitor (cron.device-monitor.php) */
-- Remembers that an "offline" email was sent for the current outage.
ALTER TABLE `alarm_device_authorized`
    ADD `offline_alert_sent_at` DATETIME NULL DEFAULT NULL AFTER `last_seen`,
    ADD KEY `last_seen` (`last_seen`);
