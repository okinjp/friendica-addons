<?php
declare(strict_types=1);

namespace RegistrationPolicy\Policy;

use RegistrationPolicy\Util\DomainExtractor;

/**
 * Immutable ruleset reconstructed from a serialized compiled cache payload.
 *
 * Holds the normalised arrays of local / external / mx rules plus the default
 * action and the MX-enabled flag.  The Evaluator takes these as plain arrays,
 * but having an explicit type makes the call sites obvious and gives us a
 * place to attach helper methods (e.g. size, byPattern).
 */
final class CompiledRuleset
{
    /** @var array<int,array<string,mixed>> */
    private array $local;

    /** @var array<int,array<string,mixed>> */
    private array $external;

    /** @var array<int,array<string,mixed>> */
    private array $mx;

    private string $defaultAction;

    private bool $mxEnabled;

    private string $hash;

    /**
     * @param array<int,array<string,mixed>> $local
     * @param array<int,array<string,mixed>> $external
     * @param array<int,array<string,mixed>> $mx
     */
    public function __construct(
        array $local,
        array $external,
        array $mx,
        string $defaultAction,
        bool $mxEnabled,
        string $hash = ''
    ) {
        $this->local         = self::normaliseList($local);
        $this->external      = self::normaliseList($external);
        $this->mx            = self::normaliseList($mx);
        $this->defaultAction = Action::normalize($defaultAction);
        $this->mxEnabled     = $mxEnabled;
        $this->hash          = $hash;
    }

    public function defaultAction(): string
    {
        return $this->defaultAction;
    }

    public function mxEnabled(): bool
    {
        return $this->mxEnabled;
    }

    public function hash(): string
    {
        return $this->hash;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function local(): array
    {
        return $this->local;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function external(): array
    {
        return $this->external;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function mx(): array
    {
        return $this->mx;
    }

    public function totalCount(): int
    {
        return count($this->local) + count($this->external) + count($this->mx);
    }

    /**
     * Build the Evaluator bound to this ruleset.
     */
    public function newEvaluator(): Evaluator
    {
        return new Evaluator(
            $this->local,
            $this->external,
            $this->mx,
            $this->defaultAction,
            $this->mxEnabled
        );
    }

    /**
     * Decode a cached JSON payload into a CompiledRuleset.
     *
     * @param array<string,mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            $payload['local']    ?? [],
            $payload['external'] ?? [],
            $payload['mx']       ?? [],
            (string)($payload['default_action'] ?? Action::APPROVE),
            (bool)($payload['mx_enabled']       ?? true),
            (string)($payload['hash']           ?? '')
        );
    }

    /**
     * @param array<int,array<string,mixed>> $rules
     * @return array<int,array<string,mixed>>
     */
    private static function normaliseList(array $rules): array
    {
        $out = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $pattern = (string)($rule['domain'] ?? '');
            if ($pattern === '') {
                continue;
            }
            try {
                $normalised = RuleMatcher::normalisePattern($pattern);
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            $rule['domain'] = $normalised;
            $rule['action'] = Action::normalize((string)($rule['action'] ?? Action::APPROVE));
            $out[] = $rule;
        }
        return $out;
    }
}