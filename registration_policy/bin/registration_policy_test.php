<?php
/**
 * CLI utility for registration_policy addon.
 *
 * Usage:
 *   php bin/registration_policy_test.php evaluate <email>
 *   php bin/registration_policy_test.php compile
 *   php bin/registration_policy_test.php mx <domain>
 *   php bin/registration_policy_test.php parse-file <file>
 *
 * Designed to run from the addon directory:
 *   cd addon/registration_policy
 *   php bin/registration_policy_test.php evaluate user@example.org
 *
 * The script is intentionally self-contained: it only uses the pure parts of
 * the policy engine (Action, RuleMatcher, Evaluator, DomainExtractor,
 * ExternalListParser, CompiledRuleset). Anything that touches DB / DI is
 * guarded behind a small bootstrap block that can be enabled by setting the
 * REGPOL_BOOTSTRAP env var to a Friendica bootstrap file.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be invoked from the command line.\n");
    exit(2);
}

$addonRoot = dirname(__DIR__);
require $addonRoot . '/src/Policy/Action.php';
require $addonRoot . '/src/Policy/Decision.php';
require $addonRoot . '/src/Util/DomainExtractor.php';
require $addonRoot . '/src/Util/ExternalListParser.php';
require $addonRoot . '/src/Util/MxResolver.php';
require $addonRoot . '/src/Policy/RuleMatcher.php';
require $addonRoot . '/src/Policy/Evaluator.php';
require $addonRoot . '/src/Policy/CompiledRuleset.php';

use RegistrationPolicy\Policy\Action;
use RegistrationPolicy\Policy\Evaluator;
use RegistrationPolicy\Util\DomainExtractor;
use RegistrationPolicy\Util\ExternalListParser;

$argv = $_SERVER['argv'] ?? [];
array_shift($argv); // drop script name

$command = array_shift($argv);
if ($command === null) {
    printHelp();
    exit(1);
}

try {
    switch ($command) {
        case 'evaluate':
            $email = $argv[0] ?? '';
            if ($email === '') {
                throw new InvalidArgumentException('evaluate requires an email argument');
            }
            evaluateInteractive($email);
            break;
        case 'compile':
            echo json_encode([
                'status'  => 'ok',
                'message' => 'CLI compile requires Friendica bootstrap; use Admin → Compile now in production.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
            break;
        case 'mx':
            $domain = $argv[0] ?? '';
            if ($domain === '') {
                throw new InvalidArgumentException('mx requires a domain argument');
            }
            mxInteractive($domain);
            break;
        case 'parse-file':
            $file = $argv[0] ?? '';
            if ($file === '' || !is_readable($file)) {
                throw new InvalidArgumentException("parse-file requires a readable file path");
            }
            parseFileInteractive($file);
            break;
        case 'help':
        case '--help':
        case '-h':
            printHelp();
            break;
        default:
            throw new InvalidArgumentException("Unknown command: {$command}");
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Error: {$e->getMessage()}\n");
    exit(1);
}

function printHelp(): void
{
    fwrite(STDOUT, <<<HELP
registration_policy CLI

Usage:
  evaluate <email>       Evaluate a single email against an in-memory default ruleset.
  mx <domain>            Resolve MX records (best-effort, may fail offline).
  parse-file <file>      Parse an external list file with the default parser.
  compile                Report that compile requires a running Friendica.
  help                   Show this help.

HELP
    );
}

function evaluateInteractive(string $email): void
{
    $local = [
        ['domain' => 'example.org', 'action' => 'APPROVE', 'description' => 'Partner', 'enabled' => true, 'priority' => 100],
        ['domain' => '*.spam.com',  'action' => 'REJECT',  'description' => 'spam',    'enabled' => true, 'priority' => 100],
    ];
    $external = [
        ['domain' => '*.ru', 'action' => 'REJECT', 'enabled' => true, 'priority' => 100],
    ];
    $evaluator = new Evaluator($local, $external, [], Action::APPROVE, false);
    $decision  = $evaluator->evaluate($email);

    echo json_encode([
        'email'        => $email,
        'domain'       => DomainExtractor::fromEmail($email),
        'action'       => $decision->getAction(),
        'source'       => $decision->getSource(),
        'matched_rule' => $decision->getMatchedRule(),
        'description'  => $decision->getDescription(),
        'trace'        => $decision->getTrace(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
}

function mxInteractive(string $domain): void
{
    $hosts = RegistrationPolicy\Util\MxResolver::resolve($domain);
    echo json_encode([
        'domain' => $domain,
        'mx'     => $hosts,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
}

function parseFileInteractive(string $file): void
{
    $body    = (string)file_get_contents($file);
    $entries = ExternalListParser::parse($body, Action::REJECT);
    echo json_encode([
        'file'    => $file,
        'count'   => count($entries),
        'entries' => $entries,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
}