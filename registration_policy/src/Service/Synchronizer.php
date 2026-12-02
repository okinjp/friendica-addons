<?php
declare(strict_types=1);

namespace RegistrationPolicy\Service;

use Friendica\DI;
use RegistrationPolicy\Policy\Action;
use RegistrationPolicy\Repository\ExternalSourceRepository;
use RegistrationPolicy\Util\ExternalListParser;

/**
 * Fetch external source bodies with ETag / Last-Modified support, then hand
 * the parsed entries to the repository for storage.
 *
 * 304 responses are treated as "no change" and skip the DB write, but the
 * last_fetched_at timestamp is bumped so admins see that the sync ran.
 */
final class Synchronizer
{
    /**
     * Sync a single source.
     *
     * @return array{status:string,message:string,count:int}
     */
    public static function syncSource(int $sourceId): array
    {
        $source = ExternalSourceRepository::findSource($sourceId);
        if ($source === null) {
            return ['status' => 'error', 'message' => 'Source not found', 'count' => 0];
        }
        if (empty($source['enabled'])) {
            return ['status' => 'skipped', 'message' => 'Source disabled', 'count' => 0];
        }

        try {
            $opts = [];
            $headers = [];
            if (!empty($source['etag'])) {
                $headers['If-None-Match'] = (string)$source['etag'];
            }
            if (!empty($source['last_modified'])) {
                $headers['If-Modified-Since'] = (string)$source['last_modified'];
            }
            if (!empty($headers)) {
                $opts['headers'] = $headers;
            }
            if (isset($opts['headers']) && is_array($opts['headers'])) {
                $opts['headers'] = array_merge($opts['headers'], ['User-Agent' => 'Friendica RegistrationPolicy/1.0']);
            }

            $response = self::httpGet((string)$source['url'], $opts);
            $code     = (int)$response->getReturnCode();

            if ($code === 304) {
                ExternalSourceRepository::updateSource($sourceId, [
                    'last_fetched_at' => date('Y-m-d H:i:s'),
                    'last_status'     => $code,
                    'last_error'      => null,
                ]);
                return ['status' => 'not_modified', 'message' => '304 Not Modified', 'count' => 0];
            }
            if ($code < 200 || $code >= 300) {
                ExternalSourceRepository::updateSource($sourceId, [
                    'last_fetched_at' => date('Y-m-d H:i:s'),
                    'last_status'     => $code,
                    'last_error'      => 'HTTP ' . $code,
                ]);
                return ['status' => 'error', 'message' => "HTTP {$code}", 'count' => 0];
            }

            $body = (string)$response->getBodyString();
            $entries = ExternalListParser::parse($body, Action::normalize((string)$source['action']));

            ExternalSourceRepository::replaceEntries($sourceId, $entries);
            ExternalSourceRepository::updateSource($sourceId, [
                'last_fetched_at' => date('Y-m-d H:i:s'),
                'last_status'     => $code,
                'last_error'      => null,
                'etag'            => self::responseHeader($response, 'ETag'),
                'last_modified'   => self::responseHeader($response, 'Last-Modified'),
            ]);

            return ['status' => 'ok', 'message' => 'Fetched', 'count' => count($entries)];
        } catch (\Throwable $e) {
            self::logFailure($sourceId, $source['url'] ?? null, $e);
            ExternalSourceRepository::updateSource($sourceId, [
                'last_fetched_at' => date('Y-m-d H:i:s'),
                'last_status'     => 0,
                'last_error'      => $e->getMessage(),
            ]);
            return ['status' => 'error', 'message' => $e->getMessage(), 'count' => 0];
        }
    }

    /**
     * Sync every enabled source whose fetch_interval has elapsed.
     *
     * @return array<int,array{status:string,message:string,count:int}>
     */
    public static function syncDueSources(): array
    {
        $now    = time();
        $out    = [];
        $kv     = self::keyValueStore();
        if ($kv === null) {
            return [];
        }

        foreach (ExternalSourceRepository::allSources(true) as $source) {
            $interval = (int)($source['fetch_interval'] ?? 3600);
            $lastKey  = 'regpol:last_sync.' . (int)$source['id'];
            $last     = (int)$kv->get($lastKey);
            if ($last > 0 && $now - $last < $interval) {
                continue;
            }
            $result = self::syncSource((int)$source['id']);
            if (($result['status'] ?? 'error') === 'ok' || ($result['status'] ?? 'error') === 'not_modified') {
                $kv->set($lastKey, $now);
            }
            $out[(int)$source['id']] = $result;
        }
        return $out;
    }

    /**
     * Read one response header. getHeader($name) returns an array of
     * values on this core's HTTP client; the first value wins.
     */
    private static function responseHeader(object $response, string $name): ?string
    {
        try {
            $values = $response->getHeader($name);
        } catch (\Throwable $e) {
            return null;
        }
        if (is_array($values)) {
            $first = reset($values);
            return $first === false ? null : (string)$first;
        }
        return $values === null ? null : (string)$values;
    }

    /**
     * @param array<string,mixed> $opts
     */
    private static function httpGet(string $url, array $opts): object
    {
        $client = self::httpClient();
        if (method_exists($client, 'get')) {
            return $client->get($url, '', $opts);
        }

        throw new \RuntimeException('HTTP client does not expose get()');
    }

    private static function logFailure(int $sourceId, ?string $url, \Throwable $exception): void
    {
        $logger = self::logger();
        if ($logger === null || !method_exists($logger, 'warning')) {
            return;
        }

        $logger->warning(
            'registration_policy sync failed',
            [
                'source_id' => $sourceId,
                'url' => $url,
                'exception' => $exception->getMessage(),
            ]
        );
    }

    private static function httpClient(): object
    {
        if (!class_exists('Friendica\\DI')) {
            throw new \RuntimeException('Friendica DI is not available');
        }

        return DI::httpClient();
    }

    private static function logger(): ?object
    {
        if (!class_exists('Friendica\\DI')) {
            return null;
        }

        try {
            return DI::logger();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function keyValueStore(): ?object
    {
        if (!class_exists('Friendica\\DI')) {
            return null;
        }

        try {
            return DI::keyValue();
        } catch (\Throwable $e) {
            return null;
        }
    }
}