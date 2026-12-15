<?php
/**
 * Emoji reaction form probing, backed by a bundled copy of fediprobe
 * (custom_emojis/fediprobe/, see VERSION there; update by copying
 * php/src from the fediprobe repository, running its vector tests
 * `php tests/run.php`, and updating VERSION).
 *
 * The core asks through the emoji_reaction_form hook which form an
 * outgoing emoji reaction should take for a target host. This file
 * answers from the custom_emojis_probe cache table only — probing
 * never happens in the delivery path. Unknown or expired hosts are
 * queued for a background worker job and answered as unknown, so
 * the core falls back to its platform list for that delivery.
 */

use Friendica\Core\Worker;
use Friendica\Database\DBA;
use Friendica\DI;

spl_autoload_register(function (string $class): void {
	if (str_starts_with($class, 'Fediprobe\\')) {
		$file = __DIR__ . '/fediprobe/' . substr($class, strlen('Fediprobe\\')) . '.php';
		if (is_file($file)) {
			require_once $file;
		}
	}
});

/** fediprobe Store backed by the custom_emojis_probe table. */
class CustomEmojisProbeStore implements Fediprobe\Store
{
	public function get(string $host): ?Fediprobe\Record
	{
		$row = DBA::selectFirst('custom_emojis_probe', ['record'], ['host' => strtolower($host)]);
		if (empty($row['record'])) {
			return null;
		}
		try {
			return Fediprobe\Record::fromArray(json_decode($row['record'], true, 512, JSON_THROW_ON_ERROR));
		} catch (\Throwable $e) {
			DI::logger()->warning('custom_emojis: unreadable probe record', ['host' => $host, 'error' => $e->getMessage()]);
			return null;
		}
	}

	public function put(Fediprobe\Record $rec): void
	{
		$host = strtolower($rec->server->host);
		$fields = [
			'record'     => json_encode($rec->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
			'api'        => $rec->server->api,
			'checked_at' => $rec->server->checkedAt?->format('Y-m-d H:i:s') ?? DBA::NULL_DATETIME,
		];
		if (DBA::exists('custom_emojis_probe', ['host' => $host])) {
			DBA::update('custom_emojis_probe', $fields, ['host' => $host]);
		} else {
			DBA::insert('custom_emojis_probe', array_merge(['host' => $host], $fields));
		}
	}

	public function list(): array
	{
		$records = [];
		$rows = DBA::select('custom_emojis_probe', ['record'], [], ['order' => ['host']]);
		while ($row = DBA::fetch($rows)) {
			try {
				$records[] = Fediprobe\Record::fromArray(json_decode($row['record'], true, 512, JSON_THROW_ON_ERROR));
			} catch (\Throwable $e) {
				continue;
			}
		}
		DBA::close($rows);
		return $records;
	}
}

/**
 * Hook handler: answer 'misskey' / 'emojireact' from the cache,
 * or leave form null (unknown) and queue a background probe.
 */
function custom_emojis_emoji_reaction_form(array &$b): void
{
	try {
		if (!DI::config()->get('custom_emojis', 'probe_enabled', true)) {
			return;
		}
		$host = strtolower((string) ($b['host'] ?? ''));
		if ($host === '') {
			return;
		}

		$store = new CustomEmojisProbeStore();
		$record = $store->get($host);
		$policy = new Fediprobe\Policy();
		[$due] = $policy->due($record, new DateTimeImmutable());

		if ($record !== null && !$due) {
			if ($record->server->api === 'misskey') {
				$b['form'] = 'misskey';
			} elseif ($record->server->api === 'mastodon') {
				$b['form'] = 'emojireact';
			}
			return;
		}

		// Unknown or expired: answer unknown for this delivery and
		// probe in the background. Worker::add de-duplicates the
		// same command and parameter while a job is pending.
		Worker::add(Worker::PRIORITY_LOW, 'addon/custom_emojis/probe_worker.php', $host);
	} catch (\Throwable $e) {
		DI::logger()->warning('custom_emojis: probe hook failed', ['error' => $e->getMessage()]);
	}
}

/** Probe one host and store the record. Called from the worker job. */
function custom_emojis_probe_host(string $host): void
{
	$resolver = new Fediprobe\Resolver(
		new Fediprobe\Prober(new Fediprobe\CurlTransport(10.0, null, (bool) DI::config()->get('custom_emojis', 'probe_allow_private', false)), 'Friendica custom_emojis addon (fediprobe)'),
		new CustomEmojisProbeStore()
	);
	try {
		$server = $resolver->resolve($host);
		DI::logger()->notice('custom_emojis: probed host', ['host' => $host, 'api' => $server->api]);
	} catch (\Throwable $e) {
		DI::logger()->warning('custom_emojis: probe failed', ['host' => $host, 'error' => $e->getMessage()]);
	}
}

/**
 * Queue the next sweep candidate, if the sweep is enabled. One host
 * at a time, delayed, so known servers fill the table gradually:
 * hosts with contacts first, then hosts whose platform is unknown,
 * then the rest. Called after each probe job finishes.
 */
function custom_emojis_probe_sweep_next(): void
{
	try {
		if (!DI::config()->get('custom_emojis', 'probe_sweep', false)) {
			return;
		}
		$host = custom_emojis_probe_next_candidate();
		if ($host === null) {
			return;
		}
		$delayed = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+5 minutes')->format('Y-m-d H:i:s');
		Worker::add(['priority' => Worker::PRIORITY_LOW, 'delayed' => $delayed], 'addon/custom_emojis/probe_worker.php', $host);
	} catch (\Throwable $e) {
		DI::logger()->warning('custom_emojis: probe sweep failed', ['error' => $e->getMessage()]);
	}
}

function custom_emojis_probe_next_candidate(): ?string
{
	// Hosts already in the cache are skipped here; expiry re-probing
	// happens through the delivery hook.
	$queries = [
		// Servers we have contacts on.
		"SELECT DISTINCT SUBSTRING_INDEX(SUBSTRING_INDEX(c.`url`, '/', 3), '//', -1) AS host
		   FROM `contact` c
		  WHERE c.`uid` != 0 AND c.`network` = 'apub'
		    AND SUBSTRING_INDEX(SUBSTRING_INDEX(c.`url`, '/', 3), '//', -1) NOT IN (SELECT `host` FROM `custom_emojis_probe`)
		  LIMIT 1",
		// Servers whose platform is unknown to the name list.
		"SELECT SUBSTRING_INDEX(SUBSTRING_INDEX(g.`url`, '/', 3), '//', -1) AS host
		   FROM `gserver` g
		  WHERE (g.`platform` = '' OR g.`platform` IS NULL)
		    AND SUBSTRING_INDEX(SUBSTRING_INDEX(g.`url`, '/', 3), '//', -1) NOT IN (SELECT `host` FROM `custom_emojis_probe`)
		  LIMIT 1",
		// Everything else we know about.
		"SELECT SUBSTRING_INDEX(SUBSTRING_INDEX(g.`url`, '/', 3), '//', -1) AS host
		   FROM `gserver` g
		  WHERE SUBSTRING_INDEX(SUBSTRING_INDEX(g.`url`, '/', 3), '//', -1) NOT IN (SELECT `host` FROM `custom_emojis_probe`)
		  LIMIT 1",
	];
	foreach ($queries as $sql) {
		$row = DBA::fetchFirst($sql);
		if (!empty($row['host'])) {
			return strtolower($row['host']);
		}
	}
	return null;
}
