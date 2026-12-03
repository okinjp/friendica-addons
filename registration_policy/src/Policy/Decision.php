<?php
declare(strict_types=1);

namespace RegistrationPolicy\Policy;

/**
 * Immutable value object describing the result of evaluating a single email
 * against the active ruleset.
 *
 * Carries enough context to render a Domain Tester trace and to drive
 * audit logging.
 */
final class Decision
{
    public const SOURCE_LOCAL    = 'local';
    public const SOURCE_EXTERNAL = 'external';
    public const SOURCE_MX       = 'mx';
    public const SOURCE_DEFAULT  = 'default';

    /** @var string One of Action::OPEN / Action::APPROVE / Action::REJECT */
    private string $action;

    /** @var string One of SOURCE_* constants */
    private string $source;

    /** @var string|null Domain pattern that matched, or null for default. */
    private ?string $matchedRule;

    /** @var string|null Human-readable description for the matched rule. */
    private ?string $description;

    /** @var array<int,array<string,string>> Ordered evaluation trace. */
    private array $trace;

    /**
     * @param string      $action
     * @param string      $source
     * @param string|null $matchedRule
     * @param string|null $description
     * @param array       $trace
     */
    public function __construct(
        string $action,
        string $source,
        ?string $matchedRule = null,
        ?string $description = null,
        array $trace = []
    ) {
        $this->action       = Action::normalize($action);
        $this->source       = $source;
        $this->matchedRule  = $matchedRule;
        $this->description  = $description;
        $this->trace        = $trace;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getMatchedRule(): ?string
    {
        return $this->matchedRule;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * @return array<int,array<string,string>>
     */
    public function getTrace(): array
    {
        return $this->trace;
    }

    public function isReject(): bool
    {
        return $this->action === Action::REJECT;
    }

    public function isApprove(): bool
    {
        return $this->action === Action::APPROVE;
    }

    public function isOpen(): bool
    {
        return $this->action === Action::OPEN;
    }

    /**
     * Serialise for audit log storage.
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return [
            'action'       => $this->action,
            'source'       => $this->source,
            'matched_rule' => $this->matchedRule,
            'description'  => $this->description,
            'trace'        => $this->trace,
        ];
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $trace = $data['trace'] ?? [];
        if (!is_array($trace)) {
            $trace = [];
        }
        return new self(
            (string)($data['action']       ?? Action::APPROVE),
            (string)($data['source']       ?? self::SOURCE_DEFAULT),
            isset($data['matched_rule']) ? (string)$data['matched_rule'] : null,
            isset($data['description'])  ? (string)$data['description']  : null,
            $trace
        );
    }
}