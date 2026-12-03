<?php
declare(strict_types=1);

namespace RegistrationPolicy\Service;

use Friendica\Database\DBA;
use RegistrationPolicy\Policy\Action;
use RegistrationPolicy\Policy\CompiledRuleset;
use RegistrationPolicy\Policy\Decision;
use RegistrationPolicy\Util\DomainExtractor;

/**
 * Impact analysis: replay recently registered domains through a candidate
 * ruleset and report per-domain transitions.
 *
 * Source of "recently registered domains" is the friendica user table (last
 * 30 days), with email hashes removed for privacy.
 */
final class ImpactAnalyzer
{
    public const LOOKBACK_DAYS = 30;

    /**
     * @return array<int,array{domain:string,old:Decision,new:Decision,transition:string}>
     */
    public static function run(CompiledRuleset $current, CompiledRuleset $proposed, int $days = self::LOOKBACK_DAYS): array
    {
        $domains = self::historicalDomains($days);
        if (empty($domains)) {
            return [];
        }

        $oldEval = $current->newEvaluator();
        $newEval = $proposed->newEvaluator();
        $out     = [];

        foreach ($domains as $domain) {
            // The domain under test must be the part after '@';
            // an earlier shape ('impact+<domain>@example.test') made
            // every row evaluate example.test instead.
            $placeholder = 'impact@' . $domain;
            $old = $oldEval->evaluate($placeholder);
            $new = $newEval->evaluate($placeholder);
            $out[] = [
                'domain'     => $domain,
                'old'        => $old,
                'new'        => $new,
                'transition' => self::transitionLabel($old, $new),
            ];
        }
        return $out;
    }

    /**
     * @return array<int,string>  Lower-case domain strings.
     */
    public static function historicalDomains(int $days): array
    {
        try {
            $rows = DBA::p('SELECT email FROM `user` WHERE register_date >= ?', date('Y-m-d H:i:s', time() - $days * 86400));
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        if (is_object($rows)) {
            $rows = DBA::toArray($rows);
        }
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $email = (string)($row['email'] ?? '');
                if ($email === '') {
                    continue;
                }
                try {
                    $out[] = DomainExtractor::fromEmail($email);
                } catch (\InvalidArgumentException $e) {
                    // skip
                }
            }
        }
        return array_values(array_unique($out));
    }

    private static function transitionLabel(Decision $old, Decision $new): string
    {
        if ($old->getAction() === $new->getAction() && $old->getSource() === $new->getSource()) {
            return 'unchanged';
        }
        return $old->getAction() . '→' . $new->getAction();
    }
}