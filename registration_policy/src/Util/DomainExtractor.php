<?php
declare(strict_types=1);

namespace RegistrationPolicy\Util;

use InvalidArgumentException;

/**
 * Extract the ASCII domain from an email address.
 *
 * Friendica already does its own normalisation upstream, but we re-do it
 * here so the policy logic stays pure (no DI, no I/O) and unit-testable.
 */
final class DomainExtractor
{
    /**
     * Strict syntactic check for a parsed pattern:
     *   - exact: only [a-z0-9.\-], length 1-253, contains at least one ".",
     *     does not start or end with "."
     *   - wildcard: starts with "*." followed by an exact pattern
     */
    public static function isValid(string $pattern): bool
    {
        $pattern = trim(strtolower($pattern));
        if ($pattern === '') {
            return false;
        }
        if (self::isWildcard($pattern)) {
            $suffix = substr($pattern, 2);
            return $suffix !== '' && self::isValid($suffix);
        }
        return (bool)preg_match('/^[a-z0-9.\-]{1,253}$/', $pattern)
            && strpos($pattern, '.') !== false
            && substr($pattern, 0, 1) !== '.'
            && substr($pattern, -1) !== '.';
    }

    /**
     * @throws InvalidArgumentException When the email is malformed.
     */
    public static function fromEmail(string $email): string
    {
        $email = trim($email);
        $at    = strrpos($email, '@');
        if ($at === false || $at === strlen($email) - 1) {
            throw new InvalidArgumentException("Invalid email address: {$email}");
        }
        return self::normalize(substr($email, $at + 1));
    }

    /**
     * Lowercase + IDN -> ASCII.  Falls back to the raw value when idn_to_ascii
     * is unavailable (e.g. ext/intl not installed).
     */
    public static function normalize(string $domain): string
    {
        $domain = trim(strtolower($domain));
        if ($domain === '') {
            return '';
        }
        if (function_exists('idn_to_ascii')) {
            // suppress nagling idn_to_ascii warnings
            $ascii = @idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                return $ascii;
            }
        }
        return $domain;
    }

    /**
     * Whether the supplied domain pattern is a wildcard form
     * (e.g. "*.example.com").
     */
    public static function isWildcard(string $pattern): bool
    {
        return substr($pattern, 0, 2) === '*.';
    }
}