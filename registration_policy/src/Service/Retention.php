<?php
declare(strict_types=1);

namespace RegistrationPolicy\Service;

use Friendica\DI;
use RegistrationPolicy\Repository\AdminLogRepository;
use RegistrationPolicy\Repository\AuditRepository;
use RegistrationPolicy\Repository\CompiledCacheRepository;

/**
 * Log/cache retention (v1.5.0).
 *
 * Keeps the addon's own tables from growing without bound:
 *  - audit (registration decisions): detail rows kept for
 *    `audit_retention_days` (default 90). There is deliberately NO
 *    permanent aggregate table — admins generate and download an
 *    aggregate CSV from the audit page while the detail rows exist.
 *  - admin log (configuration changes): kept for
 *    `admin_log_retention_days` (default 180).
 *  - compiled cache: only the newest `compiled_keep` rulesets are
 *    kept (default 30); each row carries a full ruleset JSON, so this
 *    is the largest per-row consumer.
 *
 * All three periods are admin-configurable on the settings page.
 * Pruning runs at most once a day, from the cron entrypoint, with
 * bounded delete batches.
 */
final class Retention
{
    public static function auditDays(): int
    {
        return self::clampDays((int)DI::config()->get('registration_policy', 'audit_retention_days', 90));
    }

    public static function adminLogDays(): int
    {
        return self::clampDays((int)DI::config()->get('registration_policy', 'admin_log_retention_days', 180));
    }

    public static function compiledKeep(): int
    {
        $keep = (int)DI::config()->get('registration_policy', 'compiled_keep', 30);
        return max(1, min(1000, $keep));
    }

    public static function clampDays(int $days): int
    {
        return max(7, min(3650, $days));
    }

    /** Run pruning if the last run was more than a day ago. */
    public static function maybePrune(): void
    {
        try {
            $last = (int)DI::keyValue()->get('registration_policy.last_prune');
            if ($last > 0 && (time() - $last) < 86400) {
                return;
            }
            self::pruneNow();
            DI::keyValue()->set('registration_policy.last_prune', (string)time());
        } catch (\Throwable $e) {
            // Retention must never break cron.
        }
    }

    public static function pruneNow(): void
    {
        foreach (['audit', 'admin_log', 'compiled'] as $path) {
            try {
                if ($path === 'audit') {
                    AuditRepository::pruneOlderThan(self::auditDays());
                } elseif ($path === 'admin_log') {
                    AdminLogRepository::pruneOlderThan(self::adminLogDays());
                } else {
                    CompiledCacheRepository::pruneKeep(self::compiledKeep());
                }
            } catch (\Throwable $e) {
                // One failing path must not block the others.
            }
        }
    }
}
