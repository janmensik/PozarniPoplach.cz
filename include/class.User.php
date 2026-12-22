<?php

namespace PozarniPoplach;

use Janmensik\Jmlib\Modul;
use Janmensik\Jmlib\Database;
use Casbin\Enforcer;

class User extends Modul
{
    protected ?string $sql_base = 'SELECT SQL_CALC_FOUND_ROWS u.id, u.name, u.email, u.status, u.page_schema, u.password FROM user u GROUP BY u.id'; # zaklad SQL dotazu
    protected ?string $sql_update = 'UPDATE user u'; # zaklad SQL dotazu - UPDATE
    protected ?string $sql_insert = 'INSERT INTO user'; # zaklad SQL dotazu - INSERT
    protected ?string $sql_table = 'u';
    protected int|string $order = 2;
    protected $user = array();
    protected ?Enforcer $CASBIN = null;
    protected $page_schema = array('order' => 'p', 'status' => 'p', 'date_text' => 'g', 'date_range' => 'p', 'date_type' => 'p', 'currency' => 'g', 'history' => 'g', 'filter' => 'g', 'items_per_page' => 'g', 'q' => 'p', 'type' => 'p', 'stats' => 'p', 'newsletter' => 'p', 'important' => 'p', 'smart_status' => 'p'); # seznam co ukladam (hodnota 'g' pro globalni promenou, 'p' pro promenou pro stranku

    protected ?array $fulltext_columns = array('u.name', 'u.email', 'u.note');
    protected int $limit = -1;

    protected array $elements = [
        'name',
        'email',
        'note',
        'status',
        'password'
    ];

    public array $text = array(
        'cs' => array(
            'status' =>
            array('admin' => 'Administrátor', 'manager' => 'Správce', 'partner' => 'Partner', 'driver' => 'Řidič', 'disabled' => 'Zmražený', 'deleted' => 'Smazaný')
        ),
        'color' => array(
            'status' =>
            array(
                'admin' => 'warning',
                'manager' => 'secondary',
                'partner' => 'primary',
                'driver' => 'secondary',
                'disabled' => 'dark',
                'deleted' => 'light'
            )
        )
    );

    # ...................................................................
    # KONSTRUKTOR
    public function __construct(Database &$database, ?Enforcer &$casbin)
    {
        $this->CASBIN = &$casbin;
        parent::__construct($database);
    }

    # ...................................................................
    public function getWithLastLogin(array|string|null $where = null, string|null $order = null, int|null $limit = null, int|null $limit_from = null): array|bool|null
    {
        $temp = $this->sql_base;

        $this->sql_base = str_replace('FROM user u', ', temp1.last_login, temp1.ip FROM user u', $this->sql_base);
        $this->sql_base = str_replace('GROUP BY u.id', 'LEFT JOIN (SELECT UNIX_TIMESTAMP(MAX(upr.date)) AS last_login, upr.user_id, INET_NTOA(upr.ip) AS ip FROM user_login upr GROUP BY upr.user_id) temp1 ON temp1.user_id=u.id GROUP BY u.id', $this->sql_base);

        $data = $this->get($where, $order, $limit, $limit_from);

        $this->sql_base = $temp;

        return ($data);
    }

    # ...................................................................
    # vrati normalne + vsechny weby (ne deleted), atd.
    public function getComplete(array|string|null $where = null, string|null $order = null, int|null $limit = null, int|null $limit_from = null): array|bool|null
    {
        return ($this->get($where, $order, $limit, $limit_from));
    }

    # ...................................................................
    public function hasPermission(string|null $page = null, string|null $action = null): bool
    {
        if (!isset($this->user['status'])) {
            return false;
        }

        if (!isset($page) || !isset($action)) {
            return false;
        }

        return ($this->CASBIN->enforce($this->getUser('status'), $page, $action));
    }

    # ...................................................................
    public function generatePassword(?int $length = 8): string
    {
        $characters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $randomString = '';
        for ($i = 0; $i < $length; $i++) {
            $randomString .= $characters[random_int(0, strlen($characters) - 1)];
        }
        return $randomString;
    }

    # ...................................................................
    public function getPasswordHash(?string $password = null): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    # ...................................................................
    public function verifyPassword(?string $password = null, ?string $hash = null): bool
    {
        if ($password === null || $password === '' || $hash === null || $hash === '') {
            return false;
        }
        return password_verify($password, $hash) || sha1($password) === $hash;
    }

    # ...................................................................
    public function verify(?string $user = null, ?string $password = null): int|false|null
    {
        $user = $this->getComplete(array($this->sql_table . '.email = "' . mysqli_real_escape_string($this->DB->db, $user) . '"', $this->sql_table . '.status NOT IN( "deleted","disabled")'), null, 1);


        if (is_array($user)) {
            $this->user = reset($user);
            $this->processUser();
        } else {
            return (null);
        }

        if (!$this->verifyPassword($password, $this->user['password'])) {
            unset($this->user);
            return (false);
        }

        // Seamless migration and automatic rehash for weak hashes
        if (password_needs_rehash($this->user['password'], PASSWORD_DEFAULT)) {
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $this->set(['password' => '"' . addslashes($newHash) . '"'], $this->user['id']);
            $this->user['password'] = $newHash;
        }

        # overeni, pak predelat
        if ($this->user['status'] != 'deleted') {
            # aktualizace posledniho prihlaseni
            $this->updateLastLogin();

            return ($this->user['id']);
        } else {
            unset($this->user);
            return (false);
        }
    }

    # ...................................................................
    # PERMANENT LOGIN ("remember me")
    # Cookie value is "<selector>:<validator>". Only sha256(validator) is
    # stored and each login gets its own row, so a token can expire, be
    # revoked on logout, or be dropped on all devices when the password changes.
    public const LOGIN_TOKEN_COOKIE = 'permanent_login';
    public const LOGIN_TOKEN_DAYS = 30;

    # ...................................................................
    public function createLoginToken(?int $user_id = null, int $days = self::LOGIN_TOKEN_DAYS): string|false
    {
        if (!$user_id) {
            return false;
        }

        $selector = bin2hex(random_bytes(12));  // 24 hex chars, lookup key
        $validator = bin2hex(random_bytes(32)); // 64 hex chars, secret

        # housekeeping - drop expired tokens
        $this->DB->query('DELETE FROM user_login_token WHERE expires_at < NOW();');

        $result = $this->DB->query('INSERT INTO user_login_token (user_id, selector, token_hash, created_at, expires_at) VALUES ('
            . (int) $user_id . ', "' . $selector . '", "' . hash('sha256', $validator) . '", NOW(), DATE_ADD(NOW(), INTERVAL ' . max(1, $days) . ' DAY));');

        if (!$result) {
            return false;
        }

        return $selector . ':' . $validator;
    }

    # ...................................................................
    /** @return array{0: string, 1: string}|null [selector, validator] */
    protected function parseLoginToken(mixed $cookie): ?array
    {
        if (!is_string($cookie) || !preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $cookie, $match)) {
            return null;
        }

        return [$match[1], $match[2]];
    }

    # ...................................................................
    public function verifyLoginToken(mixed $cookie = null): int|bool|null
    {
        $parts = $this->parseLoginToken($cookie);
        if (!$parts) {
            return null;
        }
        [$selector, $validator] = $parts;

        $token = $this->DB->getRow($this->DB->query('SELECT id, user_id, token_hash FROM user_login_token WHERE selector = "' . $selector . '" AND expires_at > NOW() LIMIT 1;'));
        if (!is_array($token) || !hash_equals((string) $token['token_hash'], hash('sha256', $validator))) {
            return null;
        }

        $user = $this->getComplete(array($this->sql_table . '.id = "' . (int) $token['user_id'] . '"', $this->sql_table . '.status NOT IN("deleted","disabled")'), null, 1);
        if (!is_array($user)) {
            return null;
        }

        $this->user = reset($user);
        $this->processUser();

        $this->DB->query('UPDATE user_login_token SET last_used_at = NOW() WHERE id = ' . (int) $token['id'] . ';');
        $this->updateLastLogin();

        return $this->user['id'];
    }

    # ...................................................................
    public function revokeLoginToken(mixed $cookie = null): bool
    {
        $parts = $this->parseLoginToken($cookie);
        if (!$parts) {
            return false;
        }

        return (bool) $this->DB->query('DELETE FROM user_login_token WHERE selector = "' . $parts[0] . '";');
    }

    # ...................................................................
    public function revokeAllLoginTokens(?int $user_id = null): bool
    {
        if (!$user_id) {
            return false;
        }

        return (bool) $this->DB->query('DELETE FROM user_login_token WHERE user_id = ' . (int) $user_id . ';');
    }

    # ...................................................................
    /** Set (value) or clear (null) the permanent login cookie with safe flags. */
    public static function setLoginTokenCookie(?string $value, bool $secure): void
    {
        $expires = $value ? time() + 60 * 60 * 24 * self::LOGIN_TOKEN_DAYS : time() - 3600;
        setcookie(self::LOGIN_TOKEN_COOKIE, (string) $value, [
            'expires' => $expires,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    # ...................................................................
    public function updateLastLogin(?int $id = null, ?string $ip = null): bool
    {
        # aktualizace posledniho prihlaseni
        $ipToUse = $ip ? $ip : getip();

        // Ensure the IP address is strictly valid before passing to INET_ATON
        if (!filter_var($ipToUse, FILTER_VALIDATE_IP)) {
            $ipToUse = '127.0.0.1'; // Fallback for safety
        }

        # IGNORE: two logins of one user in the same second share the primary key
        $this->DB->query('INSERT IGNORE INTO user_login (user_id, date, ip) VALUES (' . ((int) $id ? (int) $id : $this->user['id']) . ', NOW(), INET_ATON("' . $ipToUse . '"));');

        return (true);
    }

    # ...................................................................
    public function load(?int $user_id = null): array|bool|null
    {
        unset($this->cache);

        $user = $this->getComplete(array($this->sql_table . '.id = "' . ($user_id ? $user_id : $this->user['id']) . '"'), null, 1);
        if (is_array($user)) {
            $this->user = reset($user);
            $this->processUser();
        } else {
            unset($this->user);
        }

        return ($this->user ?? null);
    }

    # ...................................................................
    private function processUser(): void
    {
        if (isset($this->user['page_schema']) && is_string($this->user['page_schema'])) {
            $schema_str = $this->user['page_schema'];
            // Backward compatibility for previously serialized data
            if (strpos($schema_str, 'a:') === 0 || strpos(stripslashes($schema_str), 'a:') === 0) {
                $this->user['page_schema'] = @unserialize(stripslashes($schema_str), ['allowed_classes' => false]);
            } else {
                $this->user['page_schema'] = @json_decode($schema_str, true);
            }
        }
        if (!isset($this->user['page_schema']) || !is_array($this->user['page_schema'])) {
            $this->user['page_schema'] = array('global' => array(), 'pages' => array());
        }
    }

    # ...................................................................
    public function validate(?int $id = null): array
    {
        $errors = [];

        # name
        if (empty($this->data['name'])) {
            $errors['name'] = 'empty';
        }

        # email
        if (empty($this->data['email'])) {
            $errors['email'] = 'empty';
        }

        # status
        if (empty($this->data['status']) || !isset($this->text['cs']['status'][$this->data['status']])) {
            $errors['status'] = 'wrong';
        }

        return $errors;
    }

    # ...................................................................
    public function set(array|false|null $set = null, array|int|null $ids = null, string|null $special = null): int|false
    {
        # vycistim cache
        unset($this->cache);


        # ulozeni normalnich udaju
        $temp = parent::set($set, $ids, $special);
        $ids = $temp ? $temp : $ids;

        $this->load();

        return ($ids);
    }

    # ...................................................................
    public function getUser(?string $what = null): mixed
    {
        if (!isset($this->user)) {
            return ($what ? null : []);
        }

        if (isset($this->user) && count($this->user) == 1 && $this->user['page_schema']) {
            return (null);
        }

        if ($what) {
            return ($this->user[$what]);
        } else {
            return ($this->user);
        }
    }

    # ...................................................................
    public function logout(): bool
    {
        unset($this->user);
        return (true);
    }

    # ...................................................................
    public function setPageSchema(?string $page = null, ?array $data = null): array|bool|null
    {
        if (!$page) {
            return (false);
        }

        # zajisteni pole
        if (!isset($this->user['page_schema']) || !is_array($this->user['page_schema'])) {
            $this->processUser();
        }

        foreach ($this->page_schema as $value => $type) {
            if (isset($data[$value])) {
                # globalni
                if ($type == 'g') {
                    $this->user['page_schema']['global'][$value] = $data[$value];
                } else {
                    # lokalni (pages) 'p'
                    $this->user['page_schema']['pages'][$page][$value] = $data[$value];
                }
                $save2sql = true;
            } else {
                if ($type == 'g' && isset($this->user['page_schema']['global'][$value])) {
                    $data[$value] = $this->user['page_schema']['global'][$value];
                } elseif ($type == 'p' && isset($page) && isset($this->user['page_schema']['pages'][$page][$value])) {
                    $data[$value] = $this->user['page_schema']['pages'][$page][$value];
                }

                //$data[$value] = ($type == 'g' ? $this->user['page_schema']['global'][$value] : $this->user['page_schema']['pages'][$page][$value]);
            }
        }
        # ulozeni do sql
        if ($this->user['id'] && isset($save2sql)) {
            $this->set(array('page_schema' => '"' . addslashes(json_encode($this->user['page_schema'])) . '"'), $this->user['id']);
        }

        return ($data);
    }

    # ...................................................................
    public function clearPageSchema(?int $user_id = null): bool
    {
        if ((int) $user_id && !($this->user['id'] ?? null)) {
            return (false);
        }

        $this->set(array('page_schema' => 'null'), ((int) $user_id ? (int) $user_id : $this->user['id']));

        return (true);
    }

    # ...................................................................
    public function getPageSchema(?string $page = null): array|bool|null
    {
        if (!$page) {
            return (false);
        }

        # zajisteni pole
        if (!isset($this->user['page_schema']) || !is_array($this->user['page_schema'])) {
            $this->processUser();
        }

        if (is_array($this->user['page_schema']['global']) && is_array($this->user['page_schema']['pages'])) {
            if (is_array($this->user['page_schema']['pages'][$page])) {
                return (array_merge($this->user['page_schema']['pages'][$page], $this->user['page_schema']['global']));
            } else {
                return ($this->user['page_schema']['global']);
            }
        } elseif (is_array($this->user['page_schema']['pages'][$page])) {
            return ($this->user['page_schema']['pages'][$page]);
        } elseif (is_array($this->user['page_schema']['global'])) {
            return ($this->user['page_schema']['global']);
        } else {
            return (null);
        }
    }

    # ...................................................................
    /**
     * Returns units available to this user for device assignment.
     * Users with status='admin' see all active units.
     * All other users see only units assigned via the user2unit table.
     *
     * @return array List of ['id', 'fullname'] rows.
     */
    public function getUnitsForUser(): array
    {
        $userId     = (int)($this->user['id'] ?? 0);
        $userStatus = $this->user['status'] ?? '';

        if ($userStatus === 'admin') {
            $result = $this->DB->getAllRows($this->DB->query(
                "SELECT id, fullname FROM unit WHERE status = 'ok' ORDER BY fullname ASC",
                __METHOD__
            ));
        } else {
            $result = $this->DB->getAllRows($this->DB->query(
                "SELECT u.id, u.fullname FROM unit u
                 JOIN user2unit uu ON uu.unit_id = u.id
                 WHERE uu.user_id = " . $userId . " AND u.status = 'ok'
                 ORDER BY u.fullname ASC",
                __METHOD__
            ));
        }

        return $result ?: [];
    }
}
