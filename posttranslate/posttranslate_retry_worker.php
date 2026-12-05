<?php
/**
 * Worker entry point for the posttranslate addon's background
 * translation retries. Enqueued via Worker::add() with this file
 * as the command; Friendica calls posttranslate_retry_worker_run()
 * when the entry becomes due.
 */

function posttranslate_retry_worker_run($argv, $argc)
{
	require_once 'addon/posttranslate/posttranslate.php';

	posttranslate_retry_process();
}
