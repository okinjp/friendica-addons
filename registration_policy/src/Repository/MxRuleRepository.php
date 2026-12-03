<?php
declare(strict_types=1);

namespace RegistrationPolicy\Repository;

use Friendica\Database\DBA;
use RegistrationPolicy\Util\DomainExtractor;

/**
 * CRUD wrapper around registration_policy_mx_rules.
 *
 * Each row is one blocked MX host pattern (exact, or "*.suffix"
 * wildcard). The list is REJECT-only by design, mirroring Mastodon's
 * email domain blocks: at evaluation time the applicant domain's MX
 * hosts are resolved and matched against these patterns, so a spam
 * operation that rotates domains but keeps one mail provider is
 * stopped at the infrastructure level.
 */
final class MxRuleRepository
{
    public const TABLE = 'registration_policy_mx_rules';

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function all(bool $onlyEnabled = false): array
    {
        $cond = $onlyEnabled ? ['enabled' => 1] : [];
        return DBA::toArray(DBA::select(self::TABLE, [], $cond));
    }

    /**
     * @param array{host:string,description?:string,enabled?:bool} $input
     * @return array<string,mixed>  Persisted row.
     */
    public static function create(array $input): array
    {
        $host = DomainExtractor::normalize((string)($input['host'] ?? ''));
        if (str_starts_with($host, '*.')) {
            $host = '*.' . DomainExtractor::normalize(substr($host, 2));
        }
        if (!DomainExtractor::isValid($host)) {
            throw new \InvalidArgumentException("Invalid MX host pattern: {$host}");
        }
        $row = [
            'host'        => $host,
            'description' => (string)($input['description'] ?? ''),
            'enabled'     => (int)!empty($input['enabled']),
            'created_at'  => date('Y-m-d H:i:s'),
            'updated_at'  => date('Y-m-d H:i:s'),
        ];
        DBA::insert(self::TABLE, $row);
        $row['id'] = DBA::lastInsertId();
        return $row;
    }

    public static function delete(int $id): bool
    {
        return DBA::delete(self::TABLE, ['id' => $id]) !== false;
    }

    public static function toggle(int $id): ?bool
    {
        $row = DBA::selectFirst(self::TABLE, [], ['id' => $id]);
        if (!is_array($row)) {
            return null;
        }
        $new = empty($row['enabled']) ? 1 : 0;
        return DBA::update(self::TABLE, ['enabled' => $new, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $id]) !== false ? (bool)$new : null;
    }
}
