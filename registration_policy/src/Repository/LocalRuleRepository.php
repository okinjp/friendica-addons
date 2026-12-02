<?php
declare(strict_types=1);

namespace RegistrationPolicy\Repository;

use Friendica\Database\DBA;
use RegistrationPolicy\Policy\Action;
use RegistrationPolicy\Util\DomainExtractor;
use RegistrationPolicy\Policy\RuleMatcher;

/**
 * CRUD wrapper around registration_policy_local_rules.
 *
 * Every write goes through the central normalisation pipeline so callers do
 * not need to think about casing / IDN encoding.
 */
final class LocalRuleRepository
{
    public const TABLE = 'registration_policy_local_rules';

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function all(bool $onlyEnabled = false): array
    {
        $cond = $onlyEnabled ? ['enabled' => 1] : [];
        // DBA::select returns a statement object, not an array; the
        // original is_array() guard made this always return [] (B95-2).
        return DBA::toArray(DBA::select(self::TABLE, [], $cond));
    }

    public static function find(int $id): ?array
    {
        $row = DBA::selectFirst(self::TABLE, [], ['id' => $id]);
        return is_array($row) ? $row : null;
    }

    /**
     * @param array{domain:string,action:string,description?:string,enabled?:bool,priority?:int} $input
     * @return array<string,mixed>  Persisted row.
     */
    public static function create(array $input): array
    {
        $domain = DomainExtractor::normalize((string)($input['domain'] ?? ''));
        if (!DomainExtractor::isValid($domain) && !DomainExtractor::isWildcard($domain)) {
            throw new \InvalidArgumentException("Invalid domain: {$domain}");
        }
        $row = [
            'domain'      => $domain,
            'action'      => Action::normalize((string)($input['action'] ?? Action::APPROVE)),
            'description' => (string)($input['description'] ?? ''),
            'enabled'     => (int)!empty($input['enabled']),
            'priority'    => (int)($input['priority'] ?? 100),
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ];
        DBA::insert(self::TABLE, $row);
        $row['id'] = DBA::lastInsertId();
        return $row;
    }

    /**
     * @param array<string,mixed> $input
     * @return bool
     */
    public static function update(int $id, array $input): bool
    {
        $update = ['updated_at' => date('Y-m-d H:i:s')];
        if (isset($input['domain'])) {
            $update['domain'] = DomainExtractor::normalize((string)$input['domain']);
        }
        if (isset($input['action'])) {
            $update['action'] = Action::normalize((string)$input['action']);
        }
        if (array_key_exists('description', $input)) {
            $update['description'] = (string)$input['description'];
        }
        if (isset($input['enabled'])) {
            $update['enabled'] = (int)!empty($input['enabled']);
        }
        if (isset($input['priority'])) {
            $update['priority'] = (int)$input['priority'];
        }
        return DBA::update(self::TABLE, $update, ['id' => $id]) !== false;
    }

    public static function delete(int $id): bool
    {
        return DBA::delete(self::TABLE, ['id' => $id]) !== false;
    }

    public static function toggle(int $id): ?bool
    {
        $row = self::find($id);
        if ($row === null) {
            return null;
        }
        $new = empty($row['enabled']) ? 1 : 0;
        return self::update($id, ['enabled' => $new]) ? $new : null;
    }
}