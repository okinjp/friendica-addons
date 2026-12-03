<?php
declare(strict_types=1);

namespace RegistrationPolicy\Service;

use RegistrationPolicy\Policy\CompiledRuleset;
use RegistrationPolicy\Policy\Decision;
use RegistrationPolicy\Util\DomainExtractor;
use RegistrationPolicy\Util\MxResolver;

/**
 * Test a domain (or a list of domains) against a CompiledRuleset without
 * touching the database.
 */
final class DomainTester
{
    /**
     * @return Decision
     */
    public static function single(CompiledRuleset $ruleset, string $email): Decision
    {
        $mxHosts = [];
        if ($ruleset->mxEnabled()) {
            try {
                $mxHosts = MxResolver::resolve(DomainExtractor::fromEmail($email));
            } catch (\Throwable $e) {
                $mxHosts = []; // resolution failure must not break evaluation
            }
        }
        return $ruleset->newEvaluator()->evaluate($email, $mxHosts);
    }

    /**
     * @param array<int,string> $emails
     * @return array<int,array{email:string,domain:string,decision:Decision,mx:array<int,string>}>
     */
    public static function batch(CompiledRuleset $ruleset, array $emails): array
    {
        $evaluator = $ruleset->newEvaluator();
        $out       = [];
        foreach ($emails as $email) {
            try {
                $domain = DomainExtractor::fromEmail($email);
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            $mxHosts   = $ruleset->mxEnabled() ? MxResolver::resolve($domain) : [];
            $out[] = [
                'email'    => $email,
                'domain'   => $domain,
                'decision' => $evaluator->evaluate($email, $mxHosts),
                'mx'       => $mxHosts,
            ];
        }
        return $out;
    }

    /**
     * @return array{domain:string, mx:array<int,string>, mx_enabled:bool}
     */
    public static function mxOnly(string $domain, bool $mxEnabled): array
    {
        return [
            'domain'     => DomainExtractor::normalize($domain),
            'mx'         => $mxEnabled ? MxResolver::resolve($domain) : [],
            'mx_enabled' => $mxEnabled,
        ];
    }
}