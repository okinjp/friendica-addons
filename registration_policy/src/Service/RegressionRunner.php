<?php
declare(strict_types=1);

namespace RegistrationPolicy\Service;

use Friendica\Database\DBA;
use RegistrationPolicy\Policy\Action;
use RegistrationPolicy\Policy\CompiledRuleset;
use RegistrationPolicy\Policy\Decision;
use RegistrationPolicy\Util\DomainExtractor;

/**
 * Compare current vs proposed rulesets over a fixed set of test fixtures.
 *
 * Fixtures are stored in registration_policy_regression_tests.  Each row
 * records the previous decision so the runner can highlight regressions.
 */
final class RegressionRunner
{
    /**
     * @return array<int,array{domain:string,old:Decision,new:Decision,changed:bool}>
     */
    public static function run(CompiledRuleset $current, CompiledRuleset $proposed): array
    {
        $rows      = self::fixtures();
        $evaluator = $proposed->newEvaluator();
        $out       = [];
        foreach ($rows as $row) {
            $email = 'regression+' . $row['domain'] . '@example.test';
            $domain = DomainExtractor::normalize((string)$row['domain']);
            $new    = $evaluator->evaluate($email);
            $old    = self::decisionFromRow($row);
            $out[]  = [
                'domain'  => $domain,
                'old'     => $old,
                'new'     => $new,
                'changed' => $old->getAction() !== $new->getAction()
                          || $old->getSource() !== $new->getSource(),
            ];
        }
        self::persistResults($out);
        return $out;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function fixtures(): array
    {
        return DBA::toArray(DBA::select('registration_policy_regression_tests', []));
    }

    public static function addFixture(string $domain): bool
    {
        $domain = DomainExtractor::normalize($domain);
        if ($domain === '' || !DomainExtractor::isValid($domain)) {
            return false;
        }
        DBA::insert('registration_policy_regression_tests', [
            'domain'        => $domain,
            'updated_at'    => date('Y-m-d H:i:s'),
            'last_decision' => '',
            'last_matched_rule' => '',
        ]);
        return true;
    }

    public static function removeFixture(int $id): bool
    {
        return DBA::delete('registration_policy_regression_tests', ['id' => $id]) !== false;
    }

    /**
     * @param array<int,array{domain:string,old:Decision,new:Decision,changed:bool}> $results
     */
    private static function persistResults(array $results): void
    {
        $now = date('Y-m-d H:i:s');
        foreach ($results as $r) {
            DBA::update('registration_policy_regression_tests', [
                'last_decision'     => (string)$r['new']->getAction(),
                'last_matched_rule' => (string)($r['new']->getMatchedRule() ?? ''),
                'updated_at'        => $now,
            ], ['domain' => $r['domain']]);
        }
    }

    /**
     * @param array<string,mixed> $row
     */
    private static function decisionFromRow(array $row): Decision
    {
        $action = Action::normalize((string)($row['last_decision'] ?? Action::APPROVE));
        return new Decision(
            $action,
            'regression-fixture',
            (string)($row['last_matched_rule'] ?? ''),
            'regression fixture',
            []
        );
    }
}