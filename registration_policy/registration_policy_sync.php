<?php
/**
 * Worker include for external-source synchronisation.
 *
 * Friendica's worker queue runs addon workers by file path: the entry
 * must live under addon/ and define a <basename>_run() function.
 * Enqueued from registration_policy_cron() as
 * 'addon/registration_policy/registration_policy_sync.php'.
 * (A bare class name like 'RegistrationPolicySync' is neither a core
 * Friendica\Worker class nor a valid include, so such queue entries
 * were silently discarded — B99-1.)
 *
 * @param array $argv Worker arguments; $argv[1] may carry a source id.
 * @param int   $argc Argument count.
 */
function registration_policy_sync_run(array $argv, int $argc): void
{
    $sourceId = isset($argv[1]) ? (int)$argv[1] : null;
    \RegistrationPolicy\Worker\SyncWorker::execute($sourceId ?: null);
}
