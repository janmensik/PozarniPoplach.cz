<?php

namespace PozarniPoplach;

/**
 * Session-bound CSRF protection for every state-changing (POST) request.
 *
 * One token per session. index.php verifies it before the router runs, and a
 * Smarty output filter adds the hidden field to every <form method="post">,
 * so new forms are protected without any template change.
 */
class Csrf
{
    public const FIELD = 'csrf_token';
    protected const SESSION_KEY = 'csrf_token';

    # ...................................................................
    public static function getToken(): string
    {
        if (empty($_SESSION[self::SESSION_KEY]) || !is_string($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::SESSION_KEY];
    }

    # ...................................................................
    public static function verify(mixed $token): bool
    {
        if (!is_string($token) || $token === '') {
            return false;
        }

        $expected = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_string($expected) || $expected === '') {
            return false;
        }

        return hash_equals($expected, $token);
    }

    # ...................................................................
    /** Start a fresh token (e.g. after login, against session fixation). */
    public static function rotate(): string
    {
        unset($_SESSION[self::SESSION_KEY]);
        return self::getToken();
    }

    # ...................................................................
    /** Smarty output filter: inject the hidden token field into every POST form. */
    public static function injectIntoForms(string $html): string
    {
        if (stripos($html, '<form') === false) {
            return $html;
        }

        $field = '<input type="hidden" name="' . self::FIELD . '" value="' . htmlspecialchars(self::getToken(), ENT_QUOTES) . '">';

        return preg_replace_callback(
            '/<form\b[^>]*>/i',
            static function (array $match) use ($field): string {
                if (!preg_match('/\bmethod\s*=\s*["\']?post\b/i', $match[0])) {
                    return $match[0];
                }
                return $match[0] . $field;
            },
            $html
        ) ?? $html;
    }
}
