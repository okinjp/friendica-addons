<?php
declare(strict_types=1);

namespace RegistrationPolicy\Repository;

use Friendica\Database\DBA;
use RegistrationPolicy\Policy\Action;

/**
 * CRUD wrapper around registration_policy_external_sources + entries.
 *
 * Entries are owned by their source. Re-syncing a source wipes the entries
 * first; consumers should treat (source, raw_line) as the unique identifier.
 */
final class ExternalSourceRepository
{
    public const TABLE_SOURCES = 'registration_policy_external_sources';
    public const TABLE_ENTRIES = 'registration_policy_external_entries';

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function allSources(bool $onlyEnabled = false): array
    {
        $cond = $onlyEnabled ? ['enabled' => 1] : [];
        return DBA::toArray(DBA::select(self::TABLE_SOURCES, [], $cond));
    }

    public static function findSource(int $id): ?array
    {
        $row = DBA::selectFirst(self::TABLE_SOURCES, [], ['id' => $id]);
        return is_array($row) ? $row : null;
    }

    /**
     * @param array{name:string,url:string,action?:string,enabled?:bool,fetch_interval?:int} $input
     * @return array<string,mixed>
     */
    public static function createSource(array $input): array
    {
        $row = [
            'name'           => trim((string)($input['name'] ?? '')),
            'url'            => trim((string)($input['url']  ?? '')),
            'action'         => Action::normalize((string)($input['action'] ?? Action::REJECT)),
            'enabled'        => (int)!empty($input['enabled']),
            'fetch_interval' => (int)($input['fetch_interval'] ?? 3600),
            'etag'           => null,
            'last_modified'  => null,
            'last_fetched_at'=> '0000-00-00 00:00:00',
            'last_status'    => null,
            'last_error'     => null,
            'created_at'     => date('Y-m-d H:i:s'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ];
        DBA::insert(self::TABLE_SOURCES, $row);
        $row['id'] = DBA::lastInsertId();
        return $row;
    }

    /**
     * @param array<string,mixed> $input
     */
    public static function updateSource(int $id, array $input): bool
    {
        $update = ['updated_at' => date('Y-m-d H:i:s')];
        foreach (['name', 'url', 'etag', 'last_modified', 'last_error'] as $field) {
            if (array_key_exists($field, $input)) {
                $update[$field] = $input[$field];
            }
        }
        if (isset($input['action'])) {
            $update['action'] = Action::normalize((string)$input['action']);
        }
        if (isset($input['enabled'])) {
            $update['enabled'] = (int)!empty($input['enabled']);
        }
        if (isset($input['fetch_interval'])) {
            $update['fetch_interval'] = (int)$input['fetch_interval'];
        }
        if (isset($input['last_status'])) {
            $update['last_status'] = (int)$input['last_status'];
        }
        if (array_key_exists('last_fetched_at', $input)) {
            $update['last_fetched_at'] = (string)$input['last_fetched_at'];
        }
        return DBA::update(self::TABLE_SOURCES, $update, ['id' => $id]) !== false;
    }

    public static function deleteSource(int $id): bool
    {
        DBA::delete(self::TABLE_ENTRIES, ['source_id' => $id]);
        return DBA::delete(self::TABLE_SOURCES, ['id' => $id]) !== false;
    }

    /**
     * Wipe and replace entries for a source. Each entry must already be
     * normalised.
     *
     * @param array<int,array{domain:string,action:string,action_override?:?string,raw_line:string}> $entries
     */
    public static function replaceEntries(int $sourceId, array $entries): void
    {
        DBA::delete(self::TABLE_ENTRIES, ['source_id' => $sourceId]);
        $now = date('Y-m-d H:i:s');
        foreach ($entries as $entry) {
            DBA::insert(self::TABLE_ENTRIES, [
                'source_id'       => $sourceId,
                'domain'          => (string)$entry['domain'],
                'action_override' => isset($entry['action'])
                    ? Action::normalize((string)$entry['action'])
                    : (isset($entry['action_override']) ? Action::normalize((string)$entry['action_override']) : null),
                'raw_line'        => (string)$entry['raw_line'],
                'created_at'      => $now,
            ]);
        }
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function entriesForSource(int $sourceId): array
    {
        return DBA::toArray(DBA::select(self::TABLE_ENTRIES, [], ['source_id' => $sourceId]));
    }

    /**
     * Aggregate all entries across enabled sources into the array shape the
     * Evaluator consumes.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function flattenedEnabledEntries(): array
    {
        $out = [];
        $sources = self::allSources(true);
        foreach ($sources as $src) {
            $default = Action::normalize((string)($src['action'] ?? Action::REJECT));
            foreach (self::entriesForSource((int)$src['id']) as $entry) {
                $action = $entry['action_override']
                    ? Action::normalize((string)$entry['action_override'])
                    : $default;
                $out[] = [
                    'domain'   => (string)$entry['domain'],
                    'action'   => $action,
                    'priority' => 100,
                    'enabled'  => true,
                    'description' => (string)$src['name'],
                ];
            }
        }
        return $out;
    }
}