<?php
declare(strict_types=1);

namespace RegistrationPolicy\Hook;

use Friendica\DI;
use RegistrationPolicy\Repository\AuditRepository;
use RegistrationPolicy\Repository\CompiledCacheRepository;
use RegistrationPolicy\Service\DomainTester;

/**
 * Handler for the legacy `register_post` hook, which the core's
 * HookEventBridge feeds from ArrayFilterEvent::ACCOUNT_REGISTER_POST.
 *
 * The bridge passes ['post' => $_POST] by reference, so the handler
 * signature must be handle(array &$data) and edits must land in
 * $data['post'] directly. (The previous implementation took the event
 * by value and tried to write back through a helper, so its edits were
 * silently discarded — part of B95-4.)
 *
 * The real email address travels in $post['field1']: the form's
 * `email` field is a tarpit decoy, and Register::post() only overwrites
 * $post['email'] with $post['field1'] AFTER this hook runs. Reading or
 * clearing `email` alone therefore never touches the address that
 * User::create() will use.
 *
 * On REJECT we clear field1/repeat/email so the address that reaches
 * User::create() is empty and create() throws, which Register::post()
 * converts into a user-facing notice. The decision is also written to
 * the audit table here, because a rejected registration never reaches
 * the post-create ACCOUNT_REGISTER hook.
 */
final class RegisterPostHook
{
    /**
     * @param array{post?:array<string,mixed>} $data Hook payload (by ref).
     */
    public static function handle(array &$data): void
    {
        $post = $data['post'] ?? null;
        if (!is_array($post)) {
            return;
        }

        $email = (string)($post['field1'] ?? '');
        if ($email === '') {
            $email = (string)($post['email'] ?? '');
        }
        if ($email === '') {
            return;
        }

        $ruleset = CompiledCacheRepository::loadActive();
        if ($ruleset === null) {
            return; // fail-open: no compiled ruleset, no opinion
        }

        try {
            $decision = DomainTester::single($ruleset, $email);
        } catch (\Throwable $e) {
            return; // never block registration on a malformed email
        }

        if (!$decision->isReject()) {
            return;
        }

        try {
            AuditRepository::record($email, $decision);
        } catch (\Throwable $e) {
            DI::logger()->warning('[registration_policy] audit (reject) failed: ' . $e->getMessage());
        }

        $_SESSION['regpol']['reject_reason'] = 'This email domain is not accepted.';
        DI::sysmsg()->addNotice(
            DI::l10n()->t('Registration rejected: %s', $_SESSION['regpol']['reject_reason'])
        );

        $post['field1'] = '';
        $post['repeat'] = '';
        $post['email']  = '';
        $data['post']   = $post;
    }
}
