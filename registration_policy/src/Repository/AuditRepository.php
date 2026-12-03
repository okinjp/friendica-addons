<?php
declare(strict_types=1);

namespace RegistrationPolicy\Repository;

use Friendica\DI;
use Friendica\Database\DBA;
use RegistrationPolicy\Policy\Action;
use RegistrationPolicy\Policy\Decision;
use RegistrationPolicy\Util\DomainExtractor;

/**
 * Audit log for evaluate() calls.
 *
 * We store only the SHA-256 hash of the email so the table never holds
 * personally-identifiable data. The hash is keyed by a per-install salt
 * so it cannot be reversed against an external rainbow table either.
 */
final class AuditRepository
{
    public const TABLE = 'registration_policy_audit';

    public static function record(string $email, Decision $decision): void
    {
        $domain = DomainExtractor::fromEmail($email);
        $salt   = self::salt();
        $hash   = hash('sha256', $salt . '|' . strtolower($email));

        DBA::insert(self::TABLE, [
            // The column is varbinary(32): store the raw hash bytes,
            // not the 64-char hex form (which overflowed it, B98-1).
            'email_hash'   => hex2bin($hash),
            'domain'       => $domain,
            'action'       => $decision->getAction(),
            'matched_rule' => $decision->getMatchedRule(),
            'source'       => $decision->getSource(),
            'evaluated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param int $days  Lookback window in days.
     * @return array<int,array<string,mixed>>
     */
    public static function recentDomains(int $days = 30): array
    {
        $since = date('Y-m-d H:i:s', time() - $days * 86400);
        return DBA::toArray(DBA::p('SELECT DISTINCT domain FROM `' . self::TABLE . '` WHERE evaluated_at >= ?', $since));
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function recent(int $limit = 100): array
    {
        return DBA::toArray(DBA::select(self::TABLE, [], [], ['order' => ['evaluated_at' => 'DESC'], 'limit' => $limit]));
    }

    /**
     * Aggregate counts over the rows currently retained, for the
     * on-demand CSV download on the audit page. Grouped by day,
     * domain, action and source. There is no permanent aggregate
     * table by design (v1.5.0): aggregates are generated from the
     * live detail rows when an admin asks for them.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function aggregate(): array
    {
        $rows = DBA::toArray(DBA::p(
            'SELECT DATE(`evaluated_at`) AS `day`, `domain`, `action`, `source`, COUNT(*) AS `count`
               FROM `' . self::TABLE . '`
              GROUP BY DATE(`evaluated_at`), `domain`, `action`, `source`
              ORDER BY `day` ASC, `domain` ASC'
        ));
        return is_array($rows) ? $rows : [];
    }

    /** Delete detail rows older than $days, in bounded batches. */

    /**
     * Server-side paged listing (v1.6.0): filters and sort run in SQL
     * so log pages stay light no matter how large the table grows.
     *
     * @param array{q?:string,action?:string,source?:string} $filters
     * @return array{rows: array<int,array<string,mixed>>, total: int}
     */
    public static function page(array $filters, string $sort, string $dir, int $page, int $perPage = 50): array
    {
        $sorts = ['evaluated_at' => 'evaluated_at', 'domain' => 'domain', 'action' => 'action', 'source' => 'source'];
        $sort  = $sorts[$sort] ?? 'evaluated_at';
        $dir   = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
        $where = '1=1';
        $args  = [];
        if (!empty($filters['q'])) {
            $where .= ' AND domain LIKE ?';
            $args[] = '%' . $filters['q'] . '%';
        }
        if (!empty($filters['action'])) {
            $where .= ' AND action = ?';
            $args[] = $filters['action'];
        }
        if (!empty($filters['source'])) {
            $where .= ' AND source = ?';
            $args[] = $filters['source'];
        }
        $countRows = DBA::toArray(DBA::p('SELECT COUNT(*) AS c FROM `' . self::TABLE . '` WHERE ' . $where, ...$args));
        $total = (int)($countRows[0]['c'] ?? 0);
        $offset = max(0, ($page - 1) * $perPage);
        $rows = DBA::toArray(DBA::p(
            'SELECT * FROM `' . self::TABLE . '` WHERE ' . $where
            . ' ORDER BY ' . $sort . ' ' . $dir . ' LIMIT ' . (int)$perPage . ' OFFSET ' . (int)$offset,
            ...$args
        ));
        return ['rows' => is_array($rows) ? $rows : [], 'total' => $total];
    }

    public static function pruneOlderThan(int $days, int $batch = 1000): void
    {
        try {
            $cutoff = date('Y-m-d H:i:s', time() - max(1, $days) * 86400);
            $rows = DBA::toArray(DBA::p('SELECT id FROM `' . self::TABLE . '` WHERE evaluated_at < ? LIMIT ' . (int)$batch, $cutoff));
            if (is_array($rows) && $rows !== []) {
                DBA::delete(self::TABLE, ['id' => array_map(static fn(array $r): int => (int)$r['id'], $rows)]);
            }
        } catch (\Throwable $e) {
            // best effort
        }
    }

    /**
     * Returns the per-install audit salt, generating and persisting one
     * on first use (B917). Before v1.7.2 the salt was read-only with a
     * fixed public fallback, so a fresh install that never set one via
     * the console silently hashed with a known string. The fallback is
     * now only a last resort if generation itself fails.
     */
    public static function ensureSalt(): string
    {
        static $cached = null;
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        try {
            $salt = DI::config()->get('registration_policy', 'audit_salt');
        } catch (\Throwable $e) {
            $salt = null;
        }
        if (!is_string($salt) || $salt === '') {
            try {
                $salt = bin2hex(random_bytes(32));
                DI::config()->set('registration_policy', 'audit_salt', $salt);
            } catch (\Throwable $e) {
                $salt = 'registration_policy_default_salt';
            }
        }
        $cached = $salt;
        return $salt;
    }

    private static function salt(): string
    {
        return self::ensureSalt();
    }
}