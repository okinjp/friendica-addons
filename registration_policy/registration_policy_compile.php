<?php
/**
 * Worker include for ruleset compilation.
 *
 * Friendica's worker queue runs addon workers by file path: the entry
 * must live under addon/ and define a <basename>_run() function.
 * Enqueued from Compiler::enqueueAsync() as
 * 'addon/registration_policy/registration_policy_compile.php'.
 * (A bare class name like 'RegistrationPolicyCompile' is neither a core
 * Friendica\Worker class nor a valid include, so such queue entries
 * were silently discarded — B99-1.)
 *
 * @param array $argv Worker arguments (unused).
 * @param int   $argc Argument count.
 */
function registration_policy_compile_run(array $argv, int $argc): void
{
    \RegistrationPolicy\Worker\CompileWorker::execute();
}
