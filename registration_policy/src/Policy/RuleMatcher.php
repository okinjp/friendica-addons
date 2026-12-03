<?php
declare(strict_types=1);

namespace RegistrationPolicy\Policy;

use InvalidArgumentException;

/**
 * Pure matching logic for the policy engine.
 *
 * Both inputs are normalised through DomainExtractor::normalize() so the
 * caller does not need to lowercase / IDN-encode ahead of time.
 *
 * Wildcards:
 *   - Leading "*." is supported (e.g. "*.spam.com" matches "a.spam.com"
 *     and "b.c.spam.com" but NOT "spam.com" itself).
 *   - Patterns without "*" are matched exactly.
 *
 * Priority within a single rule set:
 *   1. exact match
 *   2. wildcard match
 *
 * The caller is responsible for ordering between rule sets (local > external > mx > default).
 */
final class RuleMatcher
{
    /**
     * @param array<int,array{domain:string,action:string,description?:string,enabled?:bool,priority?:int}> $rules
     * @return array{domain:string,action:string,description?:string}|null
     */
    public static function matchExact(array $rules, string $domain): ?array
    {
        foreach ($rules as $rule) {
            if (empty($rule['enabled']) && array_key_exists('enabled', $rule)) {
                continue;
            }
            $pattern = self::normalisePattern((string)($rule['domain'] ?? ''));
            if ($pattern === '' || \RegistrationPolicy\Util\DomainExtractor::isWildcard($pattern)) {
                continue;
            }
            if ($pattern === $domain) {
                return $rule;
            }
        }
        return null;
    }

    /**
     * @param array<int,array{domain:string,action:string,description?:string,enabled?:bool,priority?:int}> $rules
     * @return array{domain:string,action:string,description?:string}|null
     */
    public static function matchWildcard(array $rules, string $domain): ?array
    {
        $best = null;
        $bestPriority = PHP_INT_MAX;

        foreach ($rules as $rule) {
            if (empty($rule['enabled']) && array_key_exists('enabled', $rule)) {
                continue;
            }
            $pattern = self::normalisePattern((string)($rule['domain'] ?? ''));
            if ($pattern === '' || !\RegistrationPolicy\Util\DomainExtractor::isWildcard($pattern)) {
                continue;
            }
            $suffix = substr($pattern, 2); // drop "*."
            if ($suffix === '') {
                continue;
            }
            // "*.foo.com" matches "bar.foo.com" / "x.bar.foo.com" but NOT
            // "foo.com" itself: the matched domain must have at least one
            // extra label before the suffix.
            if (strlen($domain) > strlen($suffix) + 1 && substr($domain, -strlen($suffix) - 1) === '.' . $suffix) {
                $priority = (int)($rule['priority'] ?? 100);
                if ($priority < $bestPriority) {
                    $bestPriority = $priority;
                    $best = $rule;
                }
            }
        }
        return $best;
    }

    /**
     * Convenience: exact first, then wildcard.
     *
     * @param array<int,array{domain:string,action:string,description?:string,enabled?:bool,priority?:int}> $rules
     * @return array{domain:string,action:string,description?:string}|null
     */
    public static function match(array $rules, string $domain): ?array
    {
        return self::matchExact($rules, $domain) ?? self::matchWildcard($rules, $domain);
    }

    /**
     * Lowercase + IDN normalisation.  Throws when the pattern is malformed.
     *
     * @throws InvalidArgumentException
     */
    public static function normalisePattern(string $pattern): string
    {
        $pattern = trim($pattern);
        if ($pattern === '') {
            return '';
        }
        if (\RegistrationPolicy\Util\DomainExtractor::isWildcard($pattern)) {
            $suffix = substr($pattern, 2);
            if ($suffix === '') {
                throw new InvalidArgumentException("Invalid wildcard pattern: {$pattern}");
            }
            return '*.' . \RegistrationPolicy\Util\DomainExtractor::normalize($suffix);
        }
        return \RegistrationPolicy\Util\DomainExtractor::normalize($pattern);
    }
}