<?php
/**
 * Worker job: probe one host with fediprobe and store the record,
 * then queue the next sweep candidate if the sweep is enabled.
 * Queued as 'addon/custom_emojis/probe_worker.php' with the host
 * as the first argument.
 */

function probe_worker_run($argv, $argc)
{
	require_once 'addon/custom_emojis/custom_emojis.php';

	if ($argc < 2) {
		return;
	}

	custom_emojis_probe_host((string) $argv[1]);
	custom_emojis_probe_sweep_next();
}
