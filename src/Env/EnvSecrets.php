<?php

namespace LaraKube\AppSchema\Env;

/**
 * Whether an env key is a secret, from its name or its value alone. The LaraKube CLI's classifier and
 * LaraKube Cloud's store form both ask these, so they can't disagree (CLI ADR 0042).
 */
final class EnvSecrets
{
    /** @var list<string> */
    public const array NAME_PATTERNS = [
        'PASS',
        'SECRET',
        'KEY',
        'TOKEN',
        'PRIVATE',
        'CREDENTIAL',
        'DSN',
    ];

    /** The pattern a key's name matches, if it names a secret. */
    public static function nameMatch(string $key): ?string
    {
        foreach (self::NAME_PATTERNS as $pattern) {
            if (stripos($key, $pattern) !== false) {
                return $pattern;
            }
        }

        return null;
    }

    /** Why a value holds credentials, if it does: `value:url-credentials`, `value:service-account` or `value:pem`. */
    public static function valueReason(string $value): ?string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://[^/@\s]*:[^/@\s]+@#i', trim($value, " \t\"'")) === 1) {
            return 'value:url-credentials';
        }

        if (str_contains($value, '"private_key"')) {
            return 'value:service-account';
        }

        if (str_contains($value, '-----BEGIN')) {
            return 'value:pem';
        }

        return null;
    }
}
