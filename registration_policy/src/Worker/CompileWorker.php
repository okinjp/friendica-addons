<?php
declare(strict_types=1);

namespace RegistrationPolicy\Worker;

use RegistrationPolicy\Service\Compiler;

/**
 * Worker entrypoint: rebuild the compiled ruleset.
 *
 * Enqueued by file path (registration_policy_compile.php in the addon
 * root, which defines registration_policy_compile_run()); this class
 * holds the actual logic.
 */
final class CompileWorker
{
    /**
     * @param int|null $arg0  Reserved (e.g. for future triggers).
     */
    public static function execute(?int $arg0 = null): void
    {
        Compiler::compileAndStore();
    }
}