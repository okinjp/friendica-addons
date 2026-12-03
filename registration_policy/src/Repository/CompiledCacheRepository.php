<?php
declare(strict_types=1);

namespace RegistrationPolicy\Repository;

use Friendica\DI;
use Friendica\Database\DBA;
use RegistrationPolicy\Policy\CompiledRuleset;

/**
 * Read/write compiled rulesets to registration_policy_compiled_cache.
 *
 * Active ruleset hash is also cached in DI::cache() so the registration
 * hot path can avoid the DB on every call. Cache TTL is intentionally
 * short (60s) so admin edits propagate even without explicit reload.
 */
final class CompiledCacheRepository
{
    public const TABLE      = 'registration_policy_compiled_cache';
    public const CACHE_KEY  = 'regpol:active_compiled';
    public const CACHE_TTL  = 60;

    /**
     * Return the active CompiledRuleset, or null if no cache exists yet.
     */
    /**
     * Keep only the newest $keep rulesets (v1.5.0 retention). Each row
     * carries a full ruleset JSON, so unbounded history is the
     * addon's largest storage consumer. The active ruleset is always
     * the newest row, so pruning older rows cannot remove it.
     */
    public static function pruneKeep(int $keep): void
    {
        try {
            $keep = max(1, $keep);
            $rows = DBA::toArray(DBA::select(self::TABLE, ['id'], [], ['order' => ['id' => 'DESC'], 'limit' => $keep]));
            if (!is_array($rows) || $rows === []) {
                return;
            }
            $oldestKept = (int)$rows[count($rows) - 1]['id'];
            DBA::p('DELETE FROM `' . self::TABLE . '` WHERE id < ?', $oldestKept);
        } catch (\Throwable $e) {
            // best effort
        }
    }

    public static function loadActive(): ?CompiledRuleset
    {
        $cache = DI::cache();
        $hash  = $cache->get(self::CACHE_KEY);
        if (is_string($hash) && $hash !== '') {
            $cached = self::loadByHash($hash);
            if ($cached !== null) {
                return $cached;
            }
        }

        // 'order' is a query param, not a condition; passing it as a
        // condition made every call a SQL error (B95-4).
        // DBA order params are field => direction pairs; a 'field DESC'
        // string element is treated as a column name and SQL-errors (B97-1).
        $row = DBA::selectFirst(self::TABLE, [], [], ['order' => ['compiled_at' => 'DESC']]);
        if (!is_array($row)) {
            return null;
        }
        $cache->set(self::CACHE_KEY, (string)$row['hash'], self::CACHE_TTL);
        return self::decode($row);
    }

    public static function loadByHash(string $hash): ?CompiledRuleset
    {
        $row = DBA::selectFirst(self::TABLE, [], ['hash' => $hash]);
        return is_array($row) ? self::decode($row) : null;
    }

    /**
     * Persist a fresh ruleset and mark it as active.
     *
     * @return int Newly inserted cache row id.
     */
    public static function store(CompiledRuleset $ruleset): int
    {
        $payload = [
            'local'          => $ruleset->local(),
            'external'       => $ruleset->external(),
            'mx'             => $ruleset->mx(),
            'default_action' => $ruleset->defaultAction(),
            'mx_enabled'     => $ruleset->mxEnabled(),
            'hash'           => $ruleset->hash(),
        ];

        $row = [
            'hash'                 => $ruleset->hash(),
            'ruleset_json'         => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'source_versions_json' => '',
            'compiled_at'          => date('Y-m-d H:i:s'),
            'ttl_until'            => date('Y-m-d H:i:s', time() + 86400),
        ];
        DBA::insert(self::TABLE, $row);
        $id = DBA::lastInsertId();
        DI::cache()->set(self::CACHE_KEY, $ruleset->hash(), self::CACHE_TTL);
        return $id;
    }

    public static function invalidate(): void
    {
        DI::cache()->delete(self::CACHE_KEY);
    }

    /**
     * @param array<string,mixed> $row
     */
    private static function decode(array $row): CompiledRuleset
    {
        $payload = json_decode((string)($row['ruleset_json'] ?? '{}'), true);
        if (!is_array($payload)) {
            $payload = [];
        }
        return CompiledRuleset::fromArray($payload);
    }
}