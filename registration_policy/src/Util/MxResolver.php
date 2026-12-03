<?php
declare(strict_types=1);

namespace RegistrationPolicy\Util;

use Friendica\DI;
use Psr\Log\LoggerInterface;

/**
 * Resolve MX records for a domain with caching and bounded retry.
 *
 * Behaviour:
 *   - Caches results in DI::cache() for $ttl (default 24h) when running
 *     inside Friendica.
 *   - Falls back to a plain dns_get_record() call when DI is unavailable
 *     (e.g. CLI smoke tests) so the resolver stays self-contained.
 *   - DNS lookup uses dns_get_record with DNS_MX. The "@" suppress operator
 *     prevents PHP from emitting warnings for transient resolver failures.
 *   - Negative results (no MX) are NOT cached when running outside Friendica
 *     so repeated CLI runs can retry.
 *
 * Failures always return an empty array rather than throw, so the registration
 * flow can fall through to the default policy.
 */
final class MxResolver
{
    public const DEFAULT_TTL_SECONDS = 86400;

    /**
     * @return array<int,string>  Sorted MX host list (lower preference first).
     */
    public static function resolve(string $domain, int $ttl = self::DEFAULT_TTL_SECONDS): array
    {
        $domain = DomainExtractor::normalize($domain);
        if ($domain === '' || !self::looksLikeDomain($domain)) {
            return [];
        }

        if (self::hasFriendica()) {
            try {
                return self::resolveWithDi($domain, $ttl);
            } catch (\Throwable $e) {
                self::log("MX resolution via DI failed for {$domain}: {$e->getMessage()}");
            }
        }

        return self::resolveDirect($domain);
    }

    /**
     * @return array<int,string>
     */
    private static function resolveWithDi(string $domain, int $ttl): array
    {
        $cacheKey = 'regpol:mx:' . md5($domain);
        $cache    = DI::cache();
        $cached   = $cache->get($cacheKey);
        if (is_array($cached)) {
            if (count($cached) === 1 && ($cached[0] ?? null) === '') {
                return [];
            }
            return array_values(array_map('strval', $cached));
        }
        $hosts = self::resolveDirect($domain);
        $cache->set($cacheKey, empty($hosts) ? [''] : $hosts, $ttl);
        return $hosts;
    }

    /**
     * @return array<int,string>
     */
    private static function resolveDirect(string $domain): array
    {
        $records = @dns_get_record($domain, DNS_MX);
        $hosts   = [];
        if (is_array($records)) {
            foreach ($records as $record) {
                if (!empty($record['target'])) {
                    $hosts[(string)$record['pri']] = (string)$record['target'];
                }
            }
            ksort($hosts);
            $hosts = array_values($hosts);
        }
        return $hosts;
    }

    /**
     * Quick sanity check: is this a syntactically valid domain?
     */
    public static function looksLikeDomain(string $domain): bool
    {
        return (bool)preg_match('/^[a-z0-9.\-]{1,253}$/', $domain)
            && strpos($domain, '.') !== false
            && substr($domain, 0, 1) !== '.'
            && substr($domain, -1) !== '.';
    }

    private static function hasFriendica(): bool
    {
        return class_exists('Friendica\\DI', false) || class_exists('Friendica\\DI');
    }

    private static function log(string $message): void
    {
        if (!class_exists('Friendica\\DI', false)) {
            return;
        }
        try {
            $logger = DI::logger();
            if (is_object($logger) && method_exists($logger, 'warning')) {
                $logger->warning("[registration_policy] {$message}");
            }
        } catch (\Throwable $e) {
            // Never let logging take down registration.
        }
    }
}