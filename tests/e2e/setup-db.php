<?php
/*
 * Prepares the LOCAL development database for the Playwright tests:
 *  - creates or resets the test account E2E_UNIT_EMAIL (status "unit")
 *  - deletes vehicles left over from failed runs (callsign "E2E-...")
 * Refuses to run against anything but the local .env.localhost database.
 */

$root = dirname(__DIR__, 2);
chdir($root);
$_SERVER['SERVER_NAME'] = 'adminpp.localhost'; // makes inc.startup.php load .env.localhost
require $root . '/inc.startup.php';

$base = getenv('E2E_BASE_URL') ?: 'http://adminpp.localhost';
if (($_ENV['SYSTEM'] ?? '') !== 'win' || !in_array($_ENV['SQL_HOST'] ?? '', ['localhost', '127.0.0.1'], true) || !str_contains($base, 'localhost')) {
    fwrite(STDERR, "setup-db.php: not a local development setup, refusing to touch the database.\n");
    exit(1);
}

$email = getenv('E2E_UNIT_EMAIL') ?: 'e2e-unit@example.test';
$password = getenv('E2E_UNIT_PASSWORD') ?: '';
if (!str_ends_with($email, '@example.test') || strlen($password) < 8) {
    fwrite(STDERR, "setup-db.php: E2E_UNIT_EMAIL must end with @example.test and E2E_UNIT_PASSWORD needs 8+ characters.\n");
    exit(1);
}

$db = new mysqli($_ENV['SQL_HOST'], $_ENV['SQL_USER'], $_ENV['SQL_PASSWORD'], $_ENV['SQL_DATABASE']);
$db->set_charset('utf8mb4');

$hash = password_hash($password, PASSWORD_DEFAULT);
$stmt = $db->prepare('SELECT id FROM user WHERE email = ?');
$stmt->bind_param('s', $email);
$stmt->execute();
$id = $stmt->get_result()->fetch_column();

if ($id) {
    $stmt = $db->prepare('UPDATE user SET status = "unit", password = ?, name = "E2E Jednotka", page_schema = NULL WHERE id = ?');
    $stmt->bind_param('si', $hash, $id);
    $stmt->execute();
    $db->query('DELETE FROM user_login_token WHERE user_id = ' . (int) $id);
} else {
    $stmt = $db->prepare('INSERT INTO user (status, email, password, name, note) VALUES ("unit", ?, ?, "E2E Jednotka", "Playwright test account")');
    $stmt->bind_param('ss', $email, $hash);
    $stmt->execute();
    $id = $db->insert_id;
}

$db->query('DELETE FROM unit_vehicle WHERE callsign LIKE "E2E-%"');
$leftovers = $db->affected_rows;

echo "E2E setup: test account #{$id} ready, {$leftovers} leftover test vehicles removed.\n";
