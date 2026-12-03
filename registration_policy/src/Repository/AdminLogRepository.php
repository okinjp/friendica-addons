<?php
declare(strict_types=1);

namespace RegistrationPolicy\Repository;

use Friendica\Database\DBA;
use Friendica\DI;

/**
 * Administrative change log (v1.5.0).
 *
 * Records WHO/WHAT changed the policy configuration, distinguishing
 * changes a human admin made in the UI (origin "manual") from changes
 * that arrived through external-list synchronisation (origin "sync"
 * for cron-driven runs, "manual" for an admin pressing "Sync now").
 * The registration *decision* audit lives in AuditRepository; this log
 * is about configuration changes only.
 *
 * Recording is best-effort by design: every public method swallows
 * throwables so a logging failure can never break the admin action it
 * describes.
 */
final class AdminLogRepository
{
    public const TABLE = 'registration_policy_admin_log';

    public const ORIGIN_MANUAL = 'manual';
    public const ORIGIN_SYNC   = 'sync';
    public const ORIGIN_SYSTEM = 'system';

    public static function record(string $origin, string $actor, string $event, string $detail = ''): void
    {
        try {
            DBA::insert(self::TABLE, [
                'origin'     => substr($origin, 0, 16),
                'actor'      => substr($actor, 0, 190),
                'event'      => substr($event, 0, 64),
                'detail'     => substr($detail, 0, 512),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // Never break the action being logged.
        }
    }

    /** Record an action performed by the currently signed-in admin. */
    public static function recordManual(string $event, string $detail = ''): void
    {
        self::record(self::ORIGIN_MANUAL, self::currentActor(), $event, $detail);
    }

    /** Best-effort identification of the current admin ("nickname (uid N)"). */
    public static function currentActor(): string
    {
        try {
            $uid = 0;
            try {
                $uid = (int)DI::userSession()->getID();
            } catch (\Throwable $e) {
                $uid = (int)($_SESSION['uid'] ?? 0);
            }
            if ($uid > 0) {
                $user = \Friendica\Model\User::getById($uid);
                $nick = is_array($user) ? (string)($user['nickname'] ?? '') : '';
                return $nick !== '' ? $nick . ' (uid ' . $uid . ')' : 'uid ' . $uid;
            }
        } catch (\Throwable $e) {
            // fall through
        }
        return 'admin';
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function recent(int $limit = 100): array
    {
        return DBA::toArray(DBA::select(self::TABLE, [], [], ['order' => ['id' => 'DESC'], 'limit' => $limit]));
    }

    /** Delete rows older than $days, in bounded batches. */

    /**
     * Server-side paged listing (v1.6.0), same shape as the audit log.
     *
     * @param array{q?:string,origin?:string} $filters
     * @return array{rows: array<int,array<string,mixed>>, total: int}
     */
    public static function page(array $filters, string $sort, string $dir, int $page, int $perPage = 50): array
    {
        $sorts = ['created_at' => 'created_at', 'origin' => 'origin', 'event' => 'event'];
        $sort  = $sorts[$sort] ?? 'created_at';
        $dir   = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
        $where = '1=1';
        $args  = [];
        if (!empty($filters['q'])) {
            $where .= ' AND (event LIKE ? OR detail LIKE ?)';
            $args[] = '%' . $filters['q'] . '%';
            $args[] = '%' . $filters['q'] . '%';
        }
        if (!empty($filters['origin'])) {
            $where .= ' AND origin = ?';
            $args[] = $filters['origin'];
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
            $rows = DBA::toArray(DBA::p('SELECT id FROM `' . self::TABLE . '` WHERE created_at < ? LIMIT ' . (int)$batch, $cutoff));
            if (is_array($rows) && $rows !== []) {
                DBA::delete(self::TABLE, ['id' => array_map(static fn(array $r): int => (int)$r['id'], $rows)]);
            }
        } catch (\Throwable $e) {
            // best effort
        }
    }
}
