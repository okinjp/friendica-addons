<?php
declare(strict_types=1);

namespace RegistrationPolicy\Hook;

use Friendica\Database\DBA;
use Friendica\DI;
use RegistrationPolicy\Repository\AuditRepository;
use RegistrationPolicy\Repository\CompiledCacheRepository;
use RegistrationPolicy\Service\DomainTester;

/**
 * Handler for the legacy `register_account` hook, which the core's
 * HookEventBridge feeds from ArrayFilterEvent::ACCOUNT_REGISTER.
 *
 * The bridge's onAccountRegisterEvent() passes the new user's uid as a
 * plain int (not an array or event object), so the handler accepts the
 * uid directly. (The previous implementation only understood array /
 * object payloads and therefore always extracted uid 0 and returned —
 * one reason the audit table stayed empty, B95-5.)
 *
 * Fired right after User::create() succeeds. We record the decision
 * that applies to the created account's email domain so the audit log
 * shows what the policy thought of registrations that went through.
 * REJECT decisions are recorded by RegisterPostHook instead, since a
 * rejected registration never reaches this hook.
 */
final class AccountRegisterHook
{
    /**
     * @param mixed $data Uid (int) from the bridge; array/object payloads
     *                    with a 'uid' key are also accepted defensively.
     */
    public static function handle($data): void
    {
        $uid = self::extractUid($data);
        if ($uid <= 0) {
            return;
        }

        $email = self::extractEmail($uid);
        if ($email === '') {
            return;
        }

        $ruleset = CompiledCacheRepository::loadActive();
        if ($ruleset === null) {
            return;
        }

        try {
            $decision = DomainTester::single($ruleset, $email);
            AuditRepository::record($email, $decision);
        } catch (\Throwable $e) {
            DI::logger()->warning('[registration_policy] audit failed: ' . $e->getMessage());
        }
    }

    /**
     * @param mixed $data
     */
    private static function extractUid($data): int
    {
        if (is_int($data)) {
            return $data;
        }
        if (is_object($data) && method_exists($data, 'getArray')) {
            $payload = (array)$data->getArray();
            return (int)($payload['uid'] ?? 0);
        }
        if (is_array($data)) {
            return (int)($data['uid'] ?? 0);
        }
        if (is_numeric($data)) {
            return (int)$data;
        }
        return 0;
    }

    private static function extractEmail(int $uid): string
    {
        try {
            $row = DBA::selectFirst('user', ['email'], ['uid' => $uid]);
            if (is_array($row) && !empty($row['email'])) {
                return (string)$row['email'];
            }
        } catch (\Throwable $e) {
            // best-effort lookup
        }
        return '';
    }
}
