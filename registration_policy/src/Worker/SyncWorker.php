<?php
declare(strict_types=1);

namespace RegistrationPolicy\Worker;

use RegistrationPolicy\Service\Synchronizer;

/**
 * Worker entrypoint: sync every due external source.
 */
final class SyncWorker
{
    public static function execute(?int $sourceId = null): void
    {
        if ($sourceId !== null && $sourceId > 0) {
            Synchronizer::syncSource($sourceId);
            return;
        }
        $results = Synchronizer::syncDueSources();
        foreach ($results as $sourceId => $result) {
            $status = (string)($result['status'] ?? '');
            if ($status === 'ok' || $status === 'error') {
                \RegistrationPolicy\Repository\AdminLogRepository::record(
                    \RegistrationPolicy\Repository\AdminLogRepository::ORIGIN_SYNC,
                    'system',
                    'external.sync',
                    'source ' . (int)$sourceId . ': ' . $status . ' (' . (int)($result['count'] ?? 0) . ' entries)'
                );
            }
        }
    }
}