<?php
declare(strict_types=1);

namespace RegistrationPolicy\Service;

use Friendica\Database\DBA;
use RegistrationPolicy\Policy\CompiledRuleset;
use RegistrationPolicy\Policy\Action;
use RegistrationPolicy\Policy\Decision;
use RegistrationPolicy\Util\DomainExtractor;

/**
 * Evaluate EXISTING users' email domains against the active ruleset
 * (v1.6.0). Report only: this class reads the user table and never
 * writes to it — no blocking, flagging or any other action is taken
 * on accounts. The point is moderation support: before (or after)
 * adding a REJECT rule, an admin can see which existing accounts
 * would match it.
 *
 * Full email addresses are not returned; nickname + uid + domain
 * identify the account and the reason.
 */
final class UserReport
{
    /**
     * @return array{
     *     rows: array<int,array{uid:int,nickname:string,domain:string,action:string,source:string,matched_rule:?string}>,
     *     total: int, reject: int, ruled: int
     * }
     */
    public static function run(CompiledRuleset $ruleset, bool $onlyMatched = true, bool $includeRemoved = false): array
    {
        // Removed accounts are excluded by default (v1.6.1, おき's
        // choice); the report page can include them on request.
        $removedClause = $includeRemoved ? '' : ' AND account_removed = 0';
        $users = DBA::toArray(DBA::p('SELECT uid, nickname, email FROM `user` WHERE email <> \'\'' . $removedClause));
        if (!is_array($users)) {
            $users = [];
        }

        $byDomain = [];
        $rows     = [];
        $reject   = 0;
        $ruled    = 0;

        foreach ($users as $user) {
            $email = (string)($user['email'] ?? '');
            try {
                $domain = DomainExtractor::fromEmail($email);
            } catch (\Throwable $e) {
                continue;
            }
            if (!isset($byDomain[$domain])) {
                $byDomain[$domain] = DomainTester::single($ruleset, 'report@' . $domain);
            }
            /** @var Decision $decision */
            $decision = $byDomain[$domain];
            if ($decision->getAction() === 'REJECT') {
                $reject++;
            }
            if ($decision->getSource() !== Decision::SOURCE_DEFAULT) {
                $ruled++;
            }
            $rows[] = [
                'uid'          => (int)$user['uid'],
                'nickname'     => (string)($user['nickname'] ?? ''),
                'domain'       => $domain,
                'action'       => $decision->getAction(),
                'action_class' => Action::labelClass($decision->getAction()),
                'source'       => $decision->getSource(),
                'matched_rule' => $decision->getMatchedRule(),
            ];
        }

        // REJECT first, then other rule matches, then default; nickname
        // order inside each group for a stable, scannable list.
        usort($rows, static function (array $a, array $b): int {
            $rank = static fn(array $r): int => $r['action'] === 'REJECT' ? 0 : ($r['source'] !== Decision::SOURCE_DEFAULT ? 1 : 2);
            return [$rank($a), $a['nickname']] <=> [$rank($b), $b['nickname']];
        });

        $total = count($rows);
        if ($onlyMatched) {
            // Default view (v1.6.0): only accounts a rule actually
            // matches; the full list is one click away (scope=all).
            $rows = array_values(array_filter($rows, static fn(array $r): bool => $r['source'] !== Decision::SOURCE_DEFAULT));
        }

        return [
            'rows'   => $rows,
            'total'  => $total,
            'reject' => $reject,
            'ruled'  => $ruled,
        ];
    }
}
