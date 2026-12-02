<?php
declare(strict_types=1);

namespace RegistrationPolicy\Service;

use Friendica\Core\Worker;
use Friendica\DI;
use RegistrationPolicy\Policy\Action;
use RegistrationPolicy\Policy\CompiledRuleset;
use RegistrationPolicy\Repository\CompiledCacheRepository;
use RegistrationPolicy\Repository\ExternalSourceRepository;
use RegistrationPolicy\Repository\LocalRuleRepository;
use RegistrationPolicy\Repository\MxRuleRepository;

/**
 * Combine local + external + mx rules into a single CompiledRuleset.
 *
 * The compilation is intentionally synchronous; callers should dispatch it
 * from a Worker queue (PRIORITY_LOW) to avoid blocking the registration path.
 */
final class Compiler
{
    /**
     * @param string $defaultAction  OPEN/APPROVE/REJECT.
     * @param bool   $mxEnabled
     */
    public static function compile(
        string $defaultAction,
        bool $mxEnabled
    ): CompiledRuleset {
        $local    = self::shapeLocal();
        $external = self::shapeExternal();
        $mx       = $mxEnabled ? self::shapeMx() : [];

        $hash = self::hashFor($local, $external, $mx, $defaultAction, $mxEnabled);

        return new CompiledRuleset(
            $local,
            $external,
            $mx,
            Action::normalize($defaultAction),
            $mxEnabled,
            $hash
        );
    }

    /**
     * Compile and persist the result, then return the stored id.
     */
    public static function compileAndStore(): int
    {
        $default = (string)DI::config()->get('registration_policy', 'default_action', Action::APPROVE);
        $mxOn    = (bool)DI::config()->get('registration_policy', 'mx_enabled', true);
        $ruleset = self::compile($default, $mxOn);
        $id = CompiledCacheRepository::store($ruleset);
        DI::keyValue()->set('registration_policy.last_compile', time());
        return $id;
    }

    /**
     * Enqueue async compilation via Worker.
     */
    public static function enqueueAsync(): void
    {
        try {
            Worker::add(Worker::PRIORITY_LOW, 'addon/registration_policy/registration_policy_compile.php');
        } catch (\Throwable $e) {
            // Worker may be unavailable in CLI: fall back to synchronous compile.
            self::compileAndStore();
        }
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function shapeLocal(): array
    {
        $rules = LocalRuleRepository::all();
        return array_map(static function (array $row): array {
            return [
                'domain'      => (string)$row['domain'],
                'action'      => (string)$row['action'],
                'description' => (string)($row['description'] ?? ''),
                'enabled'     => (bool)$row['enabled'],
                'priority'    => (int)($row['priority'] ?? 100),
            ];
        }, $rules);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function shapeExternal(): array
    {
        return ExternalSourceRepository::flattenedEnabledEntries();
    }

    /**
     * Shape the blocked-MX-host list into evaluator rules.
     *
     * The list is REJECT-only (Mastodon-style): patterns are MX host
     * names, matched at evaluation time against the MX hosts resolved
     * for the applicant's domain. The previous design — a hidden "MX:"
     * prefix convention in local-rule descriptions, resolved at
     * compile time for already-listed domains only — was removed in
     * v1.4.0 in favour of this explicit table.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function shapeMx(): array
    {
        $out = [];
        foreach (MxRuleRepository::all(true) as $rule) {
            $out[] = [
                'domain'      => (string)$rule['host'],
                'action'      => Action::REJECT,
                'description' => (string)($rule['description'] ?? ''),
                'enabled'     => true,
                'priority'    => 50,
            ];
        }
        return $out;
    }

    /**
     * @param array<int,array<string,mixed>> $local
     * @param array<int,array<string,mixed>> $external
     * @param array<int,array<string,mixed>> $mx
     */
    private static function hashFor(array $local, array $external, array $mx, string $default, bool $mxEnabled): string
    {
        $payload = json_encode([
            'local'    => $local,
            'external' => $external,
            'mx'       => $mx,
            'default'  => Action::normalize($default),
            'mx_on'    => $mxEnabled,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return hash('sha256', (string)$payload);
    }
}