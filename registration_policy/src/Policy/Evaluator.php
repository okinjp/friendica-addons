<?php
declare(strict_types=1);

namespace RegistrationPolicy\Policy;

use RegistrationPolicy\Util\DomainExtractor;
use InvalidArgumentException;

/**
 * Pure logic that maps an email address to a registration Decision.
 *
 * The evaluator is deliberately side-effect free: no DB, no DI, no I/O.
 * All rule data is injected via the constructor so it can be unit-tested
 * with arrays of arrays.
 *
 * Precedence:
 *   1. exact local rule
 *   2. wildcard local rule
 *   3. exact external rule
 *   4. wildcard external rule
 *   5. MX rule (if MX lookups enabled at construction time)
 *   6. default policy
 *
 * A "$trace" step records what the evaluator considered at each stage so
 * the Domain Tester UI can render the path taken.
 */
final class Evaluator
{
    /** @var array<int,array<string,mixed>> */
    private array $localRules;

    /** @var array<int,array<string,mixed>> */
    private array $externalRules;

    /** @var array<int,array<string,mixed>> */
    private array $mxRules;

    private string $defaultAction;

    private bool $mxEnabled;

    /**
     * @param array<int,array<string,mixed>> $localRules
     * @param array<int,array<string,mixed>> $externalRules
     * @param array<int,array<string,mixed>> $mxRules
     * @param string                        $defaultAction
     * @param bool                          $mxEnabled
     */
    public function __construct(
        array $localRules = [],
        array $externalRules = [],
        array $mxRules = [],
        string $defaultAction = Action::APPROVE,
        bool $mxEnabled = true
    ) {
        $this->localRules     = $localRules;
        $this->externalRules  = $externalRules;
        $this->mxRules        = $mxRules;
        $this->defaultAction  = Action::normalize($defaultAction);
        $this->mxEnabled      = $mxEnabled;
    }

    /**
     * @param string        $email
     * @param array<int,string> $mxHosts  MX hosts resolved for the email's
     *                                    domain by the caller (empty when
     *                                    MX evaluation is off or resolution
     *                                    found nothing). The evaluator
     *                                    itself stays I/O-free.
     * @throws InvalidArgumentException When the email cannot be parsed.
     */
    public function evaluate(string $email, array $mxHosts = []): Decision
    {
        $trace   = [];
        $domain  = DomainExtractor::fromEmail($email);

        $exactLocal = RuleMatcher::matchExact($this->localRules, $domain);
        if ($exactLocal !== null) {
            $trace[] = ['source' => Decision::SOURCE_LOCAL, 'match' => 'exact', 'pattern' => (string)$exactLocal['domain']];
            return $this->decisionFrom($exactLocal, Decision::SOURCE_LOCAL, $trace);
        }

        $wildcardLocal = RuleMatcher::matchWildcard($this->localRules, $domain);
        if ($wildcardLocal !== null) {
            $trace[] = ['source' => Decision::SOURCE_LOCAL, 'match' => 'wildcard', 'pattern' => (string)$wildcardLocal['domain']];
            return $this->decisionFrom($wildcardLocal, Decision::SOURCE_LOCAL, $trace);
        }

        $exactExternal = RuleMatcher::matchExact($this->externalRules, $domain);
        if ($exactExternal !== null) {
            $trace[] = ['source' => Decision::SOURCE_EXTERNAL, 'match' => 'exact', 'pattern' => (string)$exactExternal['domain']];
            return $this->decisionFrom($exactExternal, Decision::SOURCE_EXTERNAL, $trace);
        }

        $wildcardExternal = RuleMatcher::matchWildcard($this->externalRules, $domain);
        if ($wildcardExternal !== null) {
            $trace[] = ['source' => Decision::SOURCE_EXTERNAL, 'match' => 'wildcard', 'pattern' => (string)$wildcardExternal['domain']];
            return $this->decisionFrom($wildcardExternal, Decision::SOURCE_EXTERNAL, $trace);
        }

        if ($this->mxEnabled && $mxHosts !== []) {
            // Mastodon-style MX block: the applicant domain's own MX
            // hosts are matched against the blocked-host patterns.
            foreach ($mxHosts as $host) {
                $host = DomainExtractor::normalize((string)$host);
                if ($host === '') {
                    continue;
                }
                $mx = RuleMatcher::matchExact($this->mxRules, $host)
                    ?? RuleMatcher::matchWildcard($this->mxRules, $host);
                if ($mx !== null) {
                    $trace[] = ['source' => Decision::SOURCE_MX, 'match' => 'mx', 'pattern' => (string)$mx['domain']];
                    return $this->decisionFrom($mx, Decision::SOURCE_MX, $trace);
                }
            }
        }

        $trace[] = ['source' => Decision::SOURCE_DEFAULT, 'match' => 'default', 'pattern' => $this->defaultAction];
        return new Decision($this->defaultAction, Decision::SOURCE_DEFAULT, null, null, $trace);
    }

    /**
     * @param array<string,mixed> $rule
     */
    private function decisionFrom(array $rule, string $source, array $trace): Decision
    {
        return new Decision(
            Action::normalize((string)($rule['action'] ?? Action::APPROVE)),
            $source,
            (string)($rule['domain'] ?? ''),
            isset($rule['description']) ? (string)$rule['description'] : null,
            $trace
        );
    }
}