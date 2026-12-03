<?php
declare(strict_types=1);

namespace RegistrationPolicy\Util;

use RegistrationPolicy\Policy\Action;
use RegistrationPolicy\Policy\RuleMatcher;

/**
 * Parses external source list payloads.
 *
 * Supported format (text, UTF-8):
 *
 *   # comments start with #
 *   example.com
 *   *.example.org
 *   @REJECT
 *   partner.example
 *   @APPROVE
 *   trusted.tld
 *
 * - Lines starting with `#` or empty/whitespace lines are ignored.
 * - Lines starting with `@` flip the *current* default action (OPEN/APPROVE/REJECT).
 *   The default at the start of the file is the source-level action provided
 *   to the parser.
 * - All other lines are domain patterns (exact or leading "*." wildcard).
 * - Each entry may carry an `action_override` that is used in place of the
 *   default action.
 *
 * Returns an array of entries ready for CompiledRuleset / ExternalRepository.
 */
final class ExternalListParser
{
    /**
     * @return array<int,array{domain:string,action:string,action_override:?string,raw_line:string}>
     */
    public static function parse(string $body, string $defaultAction = Action::REJECT): array
    {
        $defaultAction = Action::normalize($defaultAction);
        $entries = [];

        $lines = preg_split('/\r\n|\r|\n/', $body) ?: [];
        foreach ($lines as $raw) {
            $line = trim((string)$raw);
            if ($line === '' || substr($line, 0, 1) === '#') {
                continue;
            }

            if (substr($line, 0, 1) === '@') {
                $candidate = strtoupper(substr($line, 1));
                if (Action::isValid($candidate)) {
                    $defaultAction = Action::normalize($candidate);
                }
                continue;
            }

            // Optional trailing inline comment.
            $commentPos = strpos($line, '#');
            if ($commentPos !== false) {
                $line = trim(substr($line, 0, $commentPos));
                if ($line === '') {
                    continue;
                }
            }

            try {
                $pattern = RuleMatcher::normalisePattern($line);
            } catch (\InvalidArgumentException $e) {
                continue; // skip malformed line, never abort the parse
            }
            if ($pattern === '' || !DomainExtractor::isValid($pattern)) {
                continue;
            }

            $entries[] = [
                'domain'          => $pattern,
                'action'          => $defaultAction,
                'action_override' => null,
                'raw_line'        => $line,
            ];
        }

        return $entries;
    }
}