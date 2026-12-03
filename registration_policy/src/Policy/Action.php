<?php
declare(strict_types=1);

namespace RegistrationPolicy\Policy;

/**
 * Final registration decision values.
 *
 * Mirrors Friendica's Register module constants:
 *   - OPEN    = Register::OPEN  (2)
 *   - APPROVE = Register::APPROVE (1)
 *   - REJECT  = not native to Friendica; simulated by aborting User::create
 *
 * Implemented as a final class with constants rather than PHP enum to remain
 * compatible with PHP 7.4+.
 */
final class Action
{
    public const OPEN    = 'OPEN';
    public const APPROVE = 'APPROVE';
    public const REJECT  = 'REJECT';

    public const ALL = [self::OPEN, self::APPROVE, self::REJECT];

    /**
     * Options in the shape Friendica's field_select.tpl expects
     * (value => label). Passing ALL (a flat list) renders option values
     * 0/1/2, which normalize() then silently maps to APPROVE (B95-1).
     *
     * @return array<string,string>
     */
    public static function options(): array
    {
        return [self::OPEN => self::OPEN, self::APPROVE => self::APPROVE, self::REJECT => self::REJECT];
    }

    /**
     * Bootstrap label class used to badge this action in the admin UI
     * (UI refresh, v1.7.0).
     */
    public static function labelClass(string $value): string
    {
        return match (self::normalize($value)) {
            self::REJECT  => 'label-danger',
            self::APPROVE => 'label-success',
            self::OPEN    => 'label-primary',
            default       => 'label-default',
        };
    }

    /**
     * Normalise a string to a known Action constant.
     */
    public static function normalize(string $value): string
    {
        $value = strtoupper(trim($value));
        if (in_array($value, self::ALL, true)) {
            return $value;
        }
        return self::APPROVE;
    }

    /**
     * Validate that the supplied string is a known Action.
     */
    public static function isValid(string $value): bool
    {
        return in_array(strtoupper(trim($value)), self::ALL, true);
    }
}