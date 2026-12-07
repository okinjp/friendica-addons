<?php
/**
 * Name: Post Translate
 * Description: On-demand post translation via a LibreTranslate-compatible translation service. Adds a "Translate" entry to every post menu that opens a page with the post translated into the reader's language. Unofficial community addon; not affiliated with the LibreTranslate project. Web UI only; see README.md.
 * Version: 0.5.0
 * Author: てんぷろん
 * License: AGPL-3.0-or-later
 *
 * v0.5.0 (2026-12-07): Mastodon API translation_languages receiver.
 * When the core serves GET /api/v1/instance/translation_languages it
 * fires the translation_languages hook with an empty map; the addon
 * now fills it from the service's own /languages list (cached in
 * the node config for a day, refreshed with backoff), so Mastodon
 * clients can tell which languages this node translates between
 * and offer their translate UI. Nothing is declared while no
 * endpoint is configured. On cores without the endpoint the hook
 * simply never fires, so registering it is harmless there.
 *
 * v0.4.1 (2026-12-05): wording only — the Japanese label of the
 * waiting button now reads 「再試行を待機中…」 (at the admin's
 * request). No behaviour change.
 *
 * v0.4.0 (2026-12-05): failed translations are retried in the
 * background. A synchronous failure that looks temporary (network
 * unreachable / timeout, HTTP 429 or 5xx) is queued in the new
 * posttranslate_retry table and retried by an addon worker on a
 * widening ladder (+60s, +5min, +15min, at most 3 attempts) with a
 * longer timeout than the on-page call; other 4xx errors are not
 * retried. A successful retry lands in the normal cache, and the
 * page polls a few times ({"check": true} — cache only) so the
 * translation can still appear under the post. See "Async retry"
 * in the README and docs/TRANSLATION_DESIGN.md.
 *
 * v0.3.0 (2026-12-04): renamed from tenpu_translate to posttranslate
 * and generalised for use on any Friendica node.
 * - The default endpoint is now empty: the addon stays inactive
 *   until the admin configures their own LibreTranslate-compatible
 *   service. (Previously the default pointed at one specific node's
 *   instance, which would have sent other nodes' post text there.)
 * - On install, settings are migrated from a previous tenpu_translate
 *   installation when present: node config (endpoint, API key,
 *   timeout, max_chars, scope), per-user settings (enable, target)
 *   and the translation cache table are copied over, so an existing
 *   node can switch addons without losing its configuration.
 *
 * v0.2.6 (2026-12-04): i18n tables added (plan B, hand-maintained
 * strings.php like registration_policy). All UI strings were already
 * going through DI::l10n()->t(); what was missing is the translation
 * table itself. lang/C/strings.php holds the English source strings
 * and lang/ja/strings.php the Japanese translation (38 strings each),
 * so a Japanese UI now renders in Japanese instead of falling back to
 * English. No behaviour change.
 *
 * v0.2.3 (2026-12-02): language decisions are evidence-based.
 * - The button decision in posttranslate.js is now a small set of
 *   script-evidence rules (see "Language evidence" there): strong
 *   evidence beats frio's lang mark. New rule: Han-dominant text
 *   with no kana but several Chinese function characters
 *   (Simplified and Traditional in one set) is Chinese, so a
 *   Chinese post the detector marked "ja" gets a button after all.
 *   A Hangul rule covers the same failure shape for Korean.
 * - Server side: a stored source language equal to the target is
 *   no longer trusted on its own for Japanese targets — without
 *   kana evidence the source falls back to LibreTranslate
 *   auto-detection, so mislabelled posts translate instead of
 *   reporting "same language".
 *
 * v0.2.2 (2026-11-17): the kana heuristic from 0.2.1 now also
 * overrides a wrong language mark — Friendica's detector mislabels
 * short Japanese posts (observed lang="en"/"ro" on kana text), so
 * predominantly-kana posts never get a button for Japanese readers.
 *
 * v0.2.1 (2026-11-17): posts without a language mark (short posts
 * often have none) no longer get a button when their text is
 * predominantly kana and the reader's target is Japanese.
 *
 * v0.2.0 (2026-11-17): inline translation under posts.
 * - A footer script adds a small "Translate" button under every post
 *   (frio containers with data-uri-id); posts already in the reader's
 *   language (the lang attribute frio puts on the post content) do not
 *   get a button. Clicking calls the addon's JSON API
 *   (POST /posttranslate/api/translate) and expands the translation
 *   in place under the post body, with a "show original" toggle that
 *   removes it again. The v0.1 view page stays as a fallback.
 *
 * v0.1.0 (2026-11-17): first version.
 * - Entry point is the item_photo_menu hook: a "Translate" link to
 *   /posttranslate/view/{uri-id}. No inline (footer JS) UI yet; that
 *   is the v1 step in the design.
 * - The translation itself is done server-side: the addon fetches the
 *   item with the reader's permissions, extracts plain text, calls the
 *   configured LibreTranslate endpoint and caches the result in its own
 *   table (dbstructure_definition hook), keyed by uri-id + target +
 *   md5(title . body), so edits naturally miss the cache.
 * - The LibreTranslate API key lives only in the addon admin settings
 *   (config category "posttranslate") and is sent in the JSON body,
 *   which is where this LibreTranslate instance reads it. It is never
 *   rendered into a page and never logged.
 * - Scope guard: by default only public/unlisted posts are translated
 *   (admin setting "scope" = "public"), because the post text leaves
 *   Friendica for the translation service. An admin may widen it to
 *   "visible" (anything the requesting user may see).
 */

use Friendica\Content\Text\BBCode;
use Friendica\Core\Hook;
use Friendica\Core\Renderer;
use Friendica\Core\Worker;
use Friendica\Database\DBA;
use Friendica\Database\DBStructure;
use Friendica\DI;
use Friendica\Model\Post;
use Friendica\Model\User;
use Friendica\Network\HTTPClient\Client\HttpClientAccept;
use Friendica\Network\HTTPException\ForbiddenException;

/*
 * Lifecycle
 */

function posttranslate_install()
{
	Hook::register('item_photo_menu', __FILE__, 'posttranslate_item_photo_menu');
	Hook::register('footer', __FILE__, 'posttranslate_footer');
	Hook::register('addon_settings', __FILE__, 'posttranslate_addon_settings');
	Hook::register('addon_settings_post', __FILE__, 'posttranslate_addon_settings_post');
	Hook::register('cron', __FILE__, 'posttranslate_cron');
	Hook::register('dbstructure_definition', __FILE__, 'posttranslate_dbstructure_definition');
	Hook::register('translation_languages', __FILE__, 'posttranslate_translation_languages');

	Hook::add('dbstructure_definition', __FILE__, 'posttranslate_dbstructure_definition');
	DBStructure::performUpdate();

	posttranslate_migrate_from_tenpu_translate();

	DI::logger()->notice('installed posttranslate');
}

/**
 * One-way migration from the predecessor addon tenpu_translate
 * (the ien-internal name of this addon before v0.3.0). Copies node
 * config, per-user settings and cached translations that are not
 * set on the posttranslate side yet. Idempotent: values already
 * present under posttranslate always win, and the old data is left
 * untouched, so re-running install changes nothing the second time.
 */
function posttranslate_migrate_from_tenpu_translate()
{
	try {
		foreach (['endpoint', 'api_key', 'timeout', 'max_chars', 'scope'] as $key) {
			$new = DI::config()->get('posttranslate', $key);
			$old = DI::config()->get('tenpu_translate', $key);
			if (($new === null || $new === '') && $old !== null && $old !== '') {
				DI::config()->set('posttranslate', $key, $old);
			}
		}

		if (DBStructure::existsTable('pconfig')) {
			$rows = DBA::select('pconfig', ['uid', 'k', 'v'], ['cat' => 'tenpu_translate']);
			while ($row = DBA::fetch($rows)) {
				$existing = DI::pConfig()->get((int) $row['uid'], 'posttranslate', (string) $row['k']);
				if ($existing === null) {
					DI::pConfig()->set((int) $row['uid'], 'posttranslate', (string) $row['k'], $row['v']);
				}
			}
			DBA::close($rows);
		}

		if (DBStructure::existsTable('tenpu_translate_cache') && DBStructure::existsTable('posttranslate_cache')
			&& DBA::count('posttranslate_cache') === 0) {
			DBA::e('INSERT IGNORE INTO `posttranslate_cache` (`id`, `uri-id`, `target`, `source`, `hash`, `title`, `body`, `created`)
				SELECT `id`, `uri-id`, `target`, `source`, `hash`, `title`, `body`, `created` FROM `tenpu_translate_cache`');
		}
	} catch (\Throwable $e) {
		// Migration must never block the install itself.
		DI::logger()->warning('posttranslate: migration from tenpu_translate failed', ['error' => $e->getMessage()]);
	}
}

function posttranslate_uninstall()
{
	Hook::unregister('item_photo_menu', __FILE__, 'posttranslate_item_photo_menu');
	Hook::unregister('footer', __FILE__, 'posttranslate_footer');
	Hook::unregister('addon_settings', __FILE__, 'posttranslate_addon_settings');
	Hook::unregister('addon_settings_post', __FILE__, 'posttranslate_addon_settings_post');
	Hook::unregister('cron', __FILE__, 'posttranslate_cron');
	Hook::unregister('dbstructure_definition', __FILE__, 'posttranslate_dbstructure_definition');
	Hook::unregister('translation_languages', __FILE__, 'posttranslate_translation_languages');

	// The cache table intentionally stays: uninstalling must not destroy
	// data silently, and a reinstall picks the cache up again.
	DI::logger()->notice('uninstalled posttranslate');
}

function posttranslate_dbstructure_definition(array &$database)
{
	$database['posttranslate_cache'] = [
		'comment' => 'Cached post translations of the posttranslate addon',
		'fields'  => [
			'id'      => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1', 'comment' => 'Auto incremented cache id'],
			'uri-id'  => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0', 'comment' => 'Uri-Id of the translated post'],
			'target'  => ['type' => 'varchar(10)', 'not null' => '1', 'default' => '', 'comment' => 'Target language (ISO 639-1)'],
			'source'  => ['type' => 'varchar(10)', 'not null' => '1', 'default' => '', 'comment' => 'Source language actually used (detected or from the item)'],
			'hash'    => ['type' => 'char(32)', 'not null' => '1', 'default' => '', 'comment' => 'md5 of title + body at translation time'],
			'title'   => ['type' => 'mediumtext', 'comment' => 'Translated title (null when the post has none)'],
			'body'    => ['type' => 'mediumtext', 'comment' => 'Translated body, paragraphs separated by blank lines'],
			'created' => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME, 'comment' => 'Creation date'],
		],
		'indexes' => [
			'PRIMARY'        => ['id'],
			'uri_target_hash' => ['UNIQUE', 'uri-id', 'target', 'hash'],
		],
	];

	$database['posttranslate_retry'] = [
		'comment' => 'Background retry queue for failed translations of the posttranslate addon',
		'fields'  => [
			'id'         => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1', 'comment' => 'Auto incremented queue id'],
			'uri-id'     => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0', 'comment' => 'Uri-Id of the post to translate'],
			'target'     => ['type' => 'varchar(10)', 'not null' => '1', 'default' => '', 'comment' => 'Target language (ISO 639-1)'],
			'uid'        => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0', 'comment' => 'User who requested the translation (the worker fetches the post with their permissions)'],
			'attempts'   => ['type' => 'tinyint unsigned', 'not null' => '1', 'default' => '0', 'comment' => 'Background attempts already made'],
			'next_try'   => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME, 'comment' => 'When the next attempt is due (UTC)'],
			'last_error' => ['type' => 'varchar(64)', 'not null' => '1', 'default' => '', 'comment' => 'Last failure kind (unreachable / http_<code> / short_response)'],
			'created'    => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME, 'comment' => 'Creation date'],
			'updated'    => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME, 'comment' => 'Last update'],
		],
		'indexes' => [
			'PRIMARY'       => ['id'],
			'uri_target'    => ['UNIQUE', 'uri-id', 'target'],
			'next_try'      => ['next_try'],
		],
	];
}

/*
 * Configuration helpers
 */

/** Base URL of the LibreTranslate instance, without a trailing slash. */
function posttranslate_endpoint(): string
{
	return rtrim((string) DI::config()->get('posttranslate', 'endpoint', ''), '/');
}

function posttranslate_api_key(): string
{
	return (string) DI::config()->get('posttranslate', 'api_key', '');
}

function posttranslate_timeout(): int
{
	$timeout = (int) DI::config()->get('posttranslate', 'timeout', 15);
	return ($timeout > 0 && $timeout <= 120) ? $timeout : 15;
}

function posttranslate_max_chars(): int
{
	$max = (int) DI::config()->get('posttranslate', 'max_chars', 5000);
	return ($max >= 100 && $max <= 50000) ? $max : 5000;
}

/** "public" (default) or "visible". */
function posttranslate_scope(): string
{
	return DI::config()->get('posttranslate', 'scope', 'public') === 'visible' ? 'visible' : 'public';
}

/** Whether the feature is usable at all (endpoint configured). */
function posttranslate_configured(): bool
{
	return posttranslate_endpoint() !== '';
}

/** The target language for a user: personal override, else account language. */
function posttranslate_target_for(int $uid): string
{
	$target = (string) DI::pConfig()->get($uid, 'posttranslate', 'target', '');
	if ($target === '') {
		$target = User::getLanguageCode($uid);
	}
	return DI::l10n()->toISO6391($target);
}

/*
 * Mastodon API translation_languages declaration
 *
 * The core endpoint GET /api/v1/instance/translation_languages
 * fires the translation_languages hook with a map of source
 * language code -> array of target language codes (the Mastodon
 * shape); filling it tells Mastodon clients which languages this
 * node can translate between, so they can offer their translate
 * UI. On cores without the endpoint the hook never fires.
 *
 * The map comes from the service's own /languages list, cached in
 * the node config: instance endpoints are polled often, so the
 * hook answers from cache and only refreshes when the cache is
 * older than a day (or the configured endpoint changed). A failed
 * refresh keeps the stale map and backs off for an hour, so a down
 * service cannot add latency to every poll.
 *
 * Nothing is declared while no endpoint is configured: claiming
 * languages the node cannot actually translate would make clients
 * offer a button that only fails.
 */

function posttranslate_translation_languages(array &$data)
{
	if (!posttranslate_configured()) {
		return;
	}

	foreach (posttranslate_languages_map_cached() as $source => $targets) {
		$existing = isset($data[$source]) && is_array($data[$source]) ? $data[$source] : [];
		$data[$source] = array_values(array_unique(array_merge($existing, $targets)));
	}
}

/** Cached source -> targets map, refreshed from the service when stale. */
function posttranslate_languages_map_cached(): array
{
	$cached = json_decode((string) DI::config()->get('posttranslate', 'languages_cache', ''), true);
	$cached = is_array($cached) ? $cached : [];
	$fetched = (int) DI::config()->get('posttranslate', 'languages_fetched', 0);
	$attempted = (int) DI::config()->get('posttranslate', 'languages_attempted', 0);
	$cachedEndpoint = (string) DI::config()->get('posttranslate', 'languages_endpoint', '');
	$now = time();

	if ($cached !== [] && $cachedEndpoint === posttranslate_endpoint() && $now - $fetched < 86400) {
		return $cached;
	}
	if ($attempted > 0 && $now - $attempted < 3600) {
		// A refresh failed recently; serve what we have (possibly
		// nothing) instead of slowing every poll down.
		return $cachedEndpoint === posttranslate_endpoint() ? $cached : [];
	}

	DI::config()->set('posttranslate', 'languages_attempted', $now);
	$map = posttranslate_fetch_languages_map();
	if ($map !== []) {
		DI::config()->set('posttranslate', 'languages_cache', json_encode($map));
		DI::config()->set('posttranslate', 'languages_fetched', $now);
		DI::config()->set('posttranslate', 'languages_endpoint', posttranslate_endpoint());
		return $map;
	}

	return $cachedEndpoint === posttranslate_endpoint() ? $cached : [];
}

/** Ask the service which languages it speaks; [] on any failure. */
function posttranslate_fetch_languages_map(): array
{
	$endpoint = posttranslate_endpoint();
	if ($endpoint === '') {
		return [];
	}

	$url = $endpoint . '/languages';
	$key = posttranslate_api_key();
	if ($key !== '') {
		// /languages is a GET, so the key rides in the query string
		// (the JSON-body placement only exists on POSTs).
		$url .= '?api_key=' . urlencode($key);
	}

	try {
		$response = DI::httpClient()->get($url, HttpClientAccept::JSON, [
			'timeout' => min(posttranslate_timeout(), 10),
		]);
	} catch (\Throwable $e) {
		DI::logger()->warning('posttranslate: /languages request failed', ['error' => $e->getMessage()]);
		return [];
	}

	if ((int) $response->getReturnCode() !== 200) {
		DI::logger()->warning('posttranslate: /languages answered an error', [
			'code' => (int) $response->getReturnCode(),
		]);
		return [];
	}

	$data = json_decode((string) $response->getBodyString(), true);
	return posttranslate_languages_map(is_array($data) ? $data : []);
}

/**
 * Turn a LibreTranslate /languages list into the Mastodon
 * translation_languages map: source code -> target codes.
 *
 * Codes are reduced to their primary subtag ("zh-Hans" and
 * "zh-Hant" both become "zh", merging their targets): Mastodon
 * clients match the map against ISO 639-1 status and account
 * language codes, so declaring script variants no client looks
 * up would hide the support that exists. Self-pairs are dropped.
 * Pure function, unit-tested.
 */
function posttranslate_languages_map(array $languages): array
{
	$primary = static function ($code): string {
		return strtolower(trim(explode('-', trim((string) $code))[0]));
	};

	$map = [];
	foreach ($languages as $language) {
		if (!is_array($language)) {
			continue;
		}
		$source = $primary($language['code'] ?? '');
		$targets = $language['targets'] ?? null;
		if ($source === '' || !is_array($targets)) {
			continue;
		}
		foreach ($targets as $target) {
			$target = $primary($target);
			if ($target !== '' && $target !== $source) {
				$map[$source][$target] = true;
			}
		}
	}

	foreach ($map as $source => $targets) {
		$map[$source] = array_keys($targets);
		sort($map[$source]);
	}
	ksort($map);
	return $map;
}

/*
 * Post menu entry
 */

function posttranslate_item_photo_menu(array &$data)
{
	$uid = (int) (DI::userSession()->getLocalUserId() ?: 0);
	if (!$uid || !posttranslate_configured()) {
		return;
	}

	if (!DI::pConfig()->get($uid, 'posttranslate', 'enable', true)) {
		return;
	}

	$item = $data['item'] ?? [];
	if (empty($item['uri-id']) || empty($item['network']) || $item['network'] === 'feed') {
		return;
	}

	// With the default scope, do not offer translation for posts the
	// translation service must not see (followers-only / direct).
	if (posttranslate_scope() === 'public' && !empty($item['private'])) {
		return;
	}

	$data['menu'][DI::l10n()->t('Translate')] = 'posttranslate/view/' . (int) $item['uri-id'];
}

/*
 * Inline UI (footer script)
 *
 * Injects a small config object plus posttranslate.js on every page
 * for logged-in users who enabled the feature. The script adds a
 * "Translate" button under each frio post and expands the translation
 * in place via the JSON API below. All post text is inserted with
 * textContent on the JS side, never as HTML.
 */

function posttranslate_footer(string &$html)
{
	$uid = (int) (DI::userSession()->getLocalUserId() ?: 0);
	if (!$uid || !posttranslate_configured()) {
		return;
	}
	if (!DI::pConfig()->get($uid, 'posttranslate', 'enable', true)) {
		return;
	}

	$base   = (string) DI::baseUrl();
	$config = [
		'base'   => $base,
		'target' => posttranslate_target_for($uid),
		'labels' => [
			'translate' => DI::l10n()->t('Translate'),
			'working'   => DI::l10n()->t('Translating…'),
			'failed'    => DI::l10n()->t('Translation failed.'),
			'queued'    => DI::l10n()->t('Retrying in the background…'),
			'check'     => DI::l10n()->t('Check the result'),
			'by'        => DI::l10n()->t('Translated by LibreTranslate'),
			'hide'      => DI::l10n()->t('Hide translation'),
		],
	];

	$html .= '<script>window.POSTTRANSLATE = ' . json_encode($config) . ';</script>'
		. '<script src="' . $base . '/addon/posttranslate/posttranslate.js?v=0.4.0" defer></script>';
}

/*
 * User settings (Settings > Addons)
 */

function posttranslate_addon_settings(array &$data)
{
	$uid = (int) (DI::userSession()->getLocalUserId() ?: 0);
	if (!$uid) {
		return;
	}

	$enabled = (bool) DI::pConfig()->get($uid, 'posttranslate', 'enable', true);
	$target  = (string) DI::pConfig()->get($uid, 'posttranslate', 'target', '');

	$t    = Renderer::getMarkupTemplate('settings.tpl', 'addon/posttranslate/');
	$html = Renderer::replaceMacros($t, [
		'$intro'   => DI::l10n()->t('Adds a "Translate" entry to post menus. The translation is provided by this node\'s LibreTranslate service; by default only public posts are translated.'),
		'$enabled' => ['posttranslate_enable', DI::l10n()->t('Show the Translate entry'), $enabled],
		'$target'  => ['posttranslate_target', DI::l10n()->t('Translate into'), $target, DI::l10n()->t('Language code (e.g. ja, en, de). Leave empty to use your account language.')],
	]);

	$data = [
		'addon'  => 'posttranslate',
		'title'  => DI::l10n()->t('Post Translate'),
		'html'   => $html,
		'submit' => ['posttranslate-settings-submit' => DI::l10n()->t('Save Settings')],
	];
}

function posttranslate_addon_settings_post(array &$b)
{
	$uid = (int) (DI::userSession()->getLocalUserId() ?: 0);
	if (!$uid || empty($_POST['posttranslate-settings-submit'])) {
		return;
	}

	$target = strtolower(trim((string) ($_POST['posttranslate_target'] ?? '')));
	if ($target !== '' && !preg_match('/^[a-z]{2,3}(-[a-z0-9]+)?$/i', $target)) {
		$target = '';
	}

	DI::pConfig()->set($uid, 'posttranslate', 'enable', !empty($_POST['posttranslate_enable']));
	DI::pConfig()->set($uid, 'posttranslate', 'target', $target);
}

/*
 * Admin settings (Admin > Addons > Post Translate)
 */

function posttranslate_addon_admin(string &$o)
{
	if (!DI::userSession()->isSiteAdmin()) {
		return;
	}

	$t = Renderer::getMarkupTemplate('admin.tpl', 'addon/posttranslate/');
	$o = Renderer::replaceMacros($t, [
		'$submit'    => DI::l10n()->t('Save Settings'),
		'$clear'     => DI::l10n()->t('Clear translation cache'),
		'$endpoint'  => ['endpoint', DI::l10n()->t('LibreTranslate endpoint'), posttranslate_endpoint(), DI::l10n()->t('Base URL of the LibreTranslate instance, without a trailing slash. Leave empty to disable the feature.')],
		'$api_key'   => ['api_key', DI::l10n()->t('API key'), '', DI::l10n()->t('API key of the LibreTranslate instance, if it uses one. Stored in the node configuration and never displayed; leave empty to keep the current key, enter "-" to remove it.')],
		'$key_state' => posttranslate_api_key() !== ''
			? DI::l10n()->t('An API key is currently set.')
			: DI::l10n()->t('No API key is currently set.'),
		'$timeout'   => ['timeout', DI::l10n()->t('Timeout (seconds)'), posttranslate_timeout(), DI::l10n()->t('How long to wait for LibreTranslate to answer.')],
		'$max_chars' => ['max_chars', DI::l10n()->t('Characters per request'), posttranslate_max_chars(), DI::l10n()->t('Longer posts are split into chunks of at most this many characters per LibreTranslate request. Must stay within the limit of the API key in use.')],
		'$scope'     => ['scope', DI::l10n()->t('Posts that may be translated'), posttranslate_scope(), DI::l10n()->t('The post text is sent to the translation service.'), [
			'public'  => DI::l10n()->t('Public and unlisted posts only'),
			'visible' => DI::l10n()->t('Any post the requesting user may see'),
		]],
	]);

	if (DBStructure::existsTable('posttranslate_cache')) {
		$count = DBA::count('posttranslate_cache');
		$o .= '<p>' . DI::l10n()->t('Cached translations: %d', (int) $count) . '</p>';
	}
}

function posttranslate_addon_admin_post()
{
	if (!DI::userSession()->isSiteAdmin()) {
		return;
	}

	if (!empty($_POST['posttranslate-clear-cache'])) {
		if (DBStructure::existsTable('posttranslate_cache')) {
			DBA::e('DELETE FROM `posttranslate_cache`');
			DI::logger()->notice('posttranslate cache cleared by admin');
		}
		return;
	}

	if (empty($_POST['posttranslate-submit'])) {
		return;
	}

	DI::config()->set('posttranslate', 'endpoint', rtrim(trim((string) ($_POST['endpoint'] ?? '')), '/'));
	DI::config()->set('posttranslate', 'timeout', max(1, (int) ($_POST['timeout'] ?? 15)));
	DI::config()->set('posttranslate', 'max_chars', max(100, (int) ($_POST['max_chars'] ?? 5000)));
	DI::config()->set('posttranslate', 'scope', ($_POST['scope'] ?? 'public') === 'visible' ? 'visible' : 'public');

	$key = trim((string) ($_POST['api_key'] ?? ''));
	if ($key === '-') {
		DI::config()->delete('posttranslate', 'api_key');
	} elseif ($key !== '') {
		DI::config()->set('posttranslate', 'api_key', $key);
	}
	// An empty key field keeps the stored key untouched (it is never
	// rendered back into the form).
}

/*
 * Text extraction
 */

/**
 * Extract the translatable plain text of an item: title plus body with
 * paragraphs preserved as blank-line-separated blocks.
 *
 * @return array{title: string, paragraphs: string[]}
 */
function posttranslate_extract(array $item): array
{
	$title = trim((string) ($item['title'] ?? ''));

	$html = BBCode::convert((string) ($item['body'] ?? ''));
	// Turn block boundaries into paragraph breaks before stripping tags.
	$html = preg_replace('#</(p|div|li|blockquote|h[1-6])\s*>#i', "\n\n", $html);
	$html = preg_replace('#<br\s*/?>#i', "\n", $html);
	$text = html_entity_decode(strip_tags((string) $html), ENT_QUOTES, 'UTF-8');

	$paragraphs = [];
	foreach (preg_split('/\n{2,}/', $text) as $block) {
		$block = trim(preg_replace('/[ \t]+/', ' ', str_replace("\n", ' ', $block)));
		if ($block !== '') {
			$paragraphs[] = $block;
		}
	}

	return ['title' => $title, 'paragraphs' => $paragraphs];
}

/** The primary detected language of an item, or '' when unknown. */
function posttranslate_item_source(array $item): string
{
	$languages = json_decode((string) ($item['language'] ?? ''), true);
	if (is_array($languages) && !empty($languages)) {
		return DI::l10n()->toISO6391((string) array_key_first($languages));
	}
	return '';
}

/**
 * Script evidence for Japanese: the extracted text carries kana at
 * least as much as Latin letters. Mirrors the kana rule in
 * posttranslate.js (isReaderLanguage).
 */
function posttranslate_kana_dominant(array $extracted): bool
{
	$text = $extracted['title'] . "\n" . implode("\n", $extracted['paragraphs']);
	// Strip tokens without language signal (URLs, emoji shortcodes,
	// mentions) before counting — mirror of evidenceText() in the JS.
	$text  = (string) preg_replace(['#https?://\S+#', '/:[a-zA-Z0-9_+-]+:/', '/@\S+/'], ' ', $text);
	$kana  = (int) preg_match_all('/[぀-ヿ]/u', $text);
	$latin = (int) preg_match_all('/[A-Za-z]/', $text);
	$han   = (int) preg_match_all('/[一-鿿]/u', $text);
	// Kana must be a substantial share of the CJK text, not a few
	// stray characters — mirror of the kana rule in the JS.
	return $kana > 0 && $kana >= $latin && $kana * 4 >= $han;
}

/*
 * LibreTranslate call
 */

/**
 * Split paragraphs into request chunks of at most $max characters.
 * A single paragraph longer than $max is hard-split at sentence ends
 * where possible.
 *
 * @param string[] $paragraphs
 * @return string[]
 */
function posttranslate_chunks(array $paragraphs, int $max): array
{
	$chunks  = [];
	$current = '';
	foreach ($paragraphs as $paragraph) {
		if (mb_strlen($paragraph) > $max) {
			if ($current !== '') {
				$chunks[] = $current;
				$current  = '';
			}
			// Split an over-long paragraph into <= $max pieces, preferring
			// sentence boundaries.
			$rest = $paragraph;
			while (mb_strlen($rest) > $max) {
				$cut   = mb_substr($rest, 0, $max);
				$split = max(mb_strrpos($cut, '。'), mb_strrpos($cut, '. '), mb_strrpos($cut, ' '));
				$split = ($split !== false && $split > $max / 2) ? $split + 1 : $max;
				$chunks[] = trim(mb_substr($rest, 0, $split));
				$rest     = trim(mb_substr($rest, $split));
			}
			if ($rest !== '') {
				$chunks[] = $rest;
			}
			continue;
		}
		$candidate = $current === '' ? $paragraph : $current . "\n\n" . $paragraph;
		if (mb_strlen($candidate) > $max) {
			$chunks[] = $current;
			$current  = $paragraph;
		} else {
			$current = $candidate;
		}
	}
	if ($current !== '') {
		$chunks[] = $current;
	}
	return $chunks;
}

/**
 * Translate a list of strings in one LibreTranslate batch request.
 *
 * On failure the result carries the HTTP status in 'code' (0 when
 * the request never got an answer), which the retry logic uses to
 * tell temporary failures from permanent ones.
 *
 * @param string[] $texts
 * @return array{ok: bool, texts?: string[], detected?: string, error?: string, code?: int}
 */
function posttranslate_call(array $texts, string $source, string $target, ?int $timeout = null): array
{
	$endpoint = posttranslate_endpoint();
	if ($endpoint === '') {
		return ['ok' => false, 'error' => 'not_configured', 'code' => 0];
	}

	$payload = [
		'q'      => array_values($texts),
		'source' => $source !== '' ? $source : 'auto',
		'target' => $target,
		'format' => 'text',
	];
	$key = posttranslate_api_key();
	if ($key !== '') {
		$payload['api_key'] = $key;
	}

	try {
		$response = DI::httpClient()->post(
			$endpoint . '/translate',
			json_encode($payload),
			['Content-Type' => 'application/json'],
			$timeout ?? posttranslate_timeout()
		);
	} catch (\Throwable $e) {
		DI::logger()->warning('posttranslate: LibreTranslate request failed', ['error' => $e->getMessage()]);
		return ['ok' => false, 'error' => 'unreachable', 'code' => 0];
	}

	$code = (int) $response->getReturnCode();
	$data = json_decode((string) $response->getBodyString(), true);

	if ($code !== 200 || !is_array($data) || !isset($data['translatedText'])) {
		DI::logger()->warning('posttranslate: LibreTranslate answered an error', [
			'code'  => $code,
			'error' => is_array($data) ? (string) ($data['error'] ?? '') : '',
		]);
		return ['ok' => false, 'error' => 'http_' . $code, 'code' => $code];
	}

	$translated = $data['translatedText'];
	if (is_string($translated)) {
		$translated = [$translated];
	}

	$detected = '';
	if (!empty($data['detectedLanguage']['language'])) {
		$detected = DI::l10n()->toISO6391((string) $data['detectedLanguage']['language']);
	}

	return ['ok' => true, 'texts' => array_values((array) $translated), 'detected' => $detected];
}

/*
 * Translation orchestration (cache + chunking)
 */

/** Whether a failed LibreTranslate call is worth retrying later. */
function posttranslate_failure_retryable(array $result): bool
{
	if (($result['error'] ?? '') === 'unreachable') {
		// Network failure or timeout: the service may answer later.
		return true;
	}
	if (($result['error'] ?? '') === 'short_response') {
		return true;
	}
	$code = (int) ($result['code'] ?? 0);
	return $code === 429 || $code >= 500;
}

/** The cache key of an extracted text: md5 of title + body. */
function posttranslate_text_hash(array $extracted): string
{
	return md5($extracted['title'] . "\n" . implode("\n\n", $extracted['paragraphs']));
}

/**
 * Look up a finished translation in the cache.
 *
 * @return array{status: string, source: string, target: string,
 *               title: ?string, body: string, cached: bool}|null
 */
function posttranslate_cache_lookup(int $uri_id, string $target, array $extracted): ?array
{
	$cache = DBA::selectFirst('posttranslate_cache', ['source', 'title', 'body'], [
		'uri-id' => $uri_id,
		'target' => $target,
		'hash'   => posttranslate_text_hash($extracted),
	]);
	if (!DBA::isResult($cache)) {
		return null;
	}
	return [
		'status' => 'ok',
		'source' => (string) $cache['source'],
		'target' => $target,
		'title'  => $cache['title'],
		'body'   => (string) $cache['body'],
		'cached' => true,
	];
}

/**
 * Translate one item for one user.
 *
 * @return array{status: string, source?: string, target?: string,
 *               title?: ?string, body?: string, cached?: bool,
 *               retryable?: bool, error?: string}
 * status: ok | same_language | empty | out_of_scope | not_configured | service_error
 */
function posttranslate_item(int $uid, array $item, string $target, ?int $timeout = null): array
{
	if (!posttranslate_configured()) {
		return ['status' => 'not_configured'];
	}

	if (posttranslate_scope() === 'public' && !empty($item['private'])) {
		return ['status' => 'out_of_scope'];
	}

	$extracted  = posttranslate_extract($item);
	$paragraphs = $extracted['paragraphs'];
	if ($extracted['title'] === '' && empty($paragraphs)) {
		return ['status' => 'empty'];
	}

	$source = posttranslate_item_source($item);
	if ($source !== '' && $source === $target) {
		// A stored language equal to the target is not trusted on
		// its own: the detector mislabels script-sharing text
		// (observed in production: a Simplified Chinese post stored
		// as "ja"). Keep the early return only when the text itself
		// supports it; otherwise clear the source and let
		// LibreTranslate's auto-detection decide below — its result
		// is checked against the target after the call, which is
		// where genuine same-language posts land. This mirrors the
		// evidence rules in posttranslate.js; when another
		// language needs the same distrust, add its evidence here.
		if ($target !== 'ja' || posttranslate_kana_dominant($extracted)) {
			return ['status' => 'same_language', 'source' => $source, 'target' => $target];
		}
		$source = '';
	}

	$hash = posttranslate_text_hash($extracted);

	$cached = posttranslate_cache_lookup((int) $item['uri-id'], $target, $extracted);
	if ($cached !== null) {
		return $cached;
	}

	// One batch: title first (when present), then body chunks.
	$requests = [];
	if ($extracted['title'] !== '') {
		$requests[] = $extracted['title'];
	}
	foreach (posttranslate_chunks($paragraphs, posttranslate_max_chars()) as $chunk) {
		$requests[] = $chunk;
	}

	$result = posttranslate_call($requests, $source, $target, $timeout);
	if (!$result['ok']) {
		return [
			'status'    => 'service_error',
			'retryable' => posttranslate_failure_retryable($result),
			'error'     => (string) ($result['error'] ?? 'service_error'),
		];
	}

	$texts = $result['texts'];
	if (count($texts) < count($requests)) {
		DI::logger()->warning('posttranslate: LibreTranslate returned fewer texts than requested', [
			'uri-id' => (int) $item['uri-id'],
		]);
		return ['status' => 'service_error', 'retryable' => true, 'error' => 'short_response'];
	}

	$title = null;
	if ($extracted['title'] !== '') {
		$title = (string) array_shift($texts);
	}
	$body = implode("\n\n", array_map('strval', $texts));

	$usedSource = $source !== '' ? $source : (string) ($result['detected'] ?? '');
	if ($source === '' && $usedSource !== '' && $usedSource === $target) {
		// Auto-detection says the post already is in the target language.
		return ['status' => 'same_language', 'source' => $usedSource, 'target' => $target];
	}

	DBA::insert('posttranslate_cache', [
		'uri-id'  => (int) $item['uri-id'],
		'target'  => $target,
		'source'  => $usedSource,
		'hash'    => $hash,
		'title'   => $title,
		'body'    => $body,
		'created' => \Friendica\Util\DateTimeFormat::utcNow(),
	], \Friendica\Database\Database::INSERT_IGNORE);

	return [
		'status' => 'ok',
		'source' => $usedSource,
		'target' => $target,
		'title'  => $title,
		'body'   => $body,
		'cached' => false,
	];
}

/*
 * Background retry of failed translations
 *
 * A translation service can be temporarily slow or unreachable
 * (on ien the self-hosted backend's latency swings with host
 * load, and long posts can hit the on-page timeout). When the
 * synchronous call fails in a way that may heal — network failure
 * or timeout, HTTP 429 or 5xx — the request is queued in
 * posttranslate_retry and an addon worker retries it on a widening
 * ladder (+60s, +5min, +15min; at most 3 attempts) with a longer
 * timeout, since nobody is waiting on a page. Success lands in the
 * normal cache table. Other 4xx errors are permanent (the request
 * itself is rejected) and are never queued.
 */

/** Seconds to wait before background attempt 1, 2 and 3. */
function posttranslate_retry_ladder(): array
{
	return [60, 300, 900];
}

function posttranslate_utc_now(): string
{
	return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
}

/** UTC datetime string $seconds from now, for datetime fields. */
function posttranslate_utc_after(int $seconds): string
{
	return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
		->modify('+' . $seconds . ' seconds')
		->format('Y-m-d H:i:s');
}

/** Schedule the retry worker for the given UTC datetime. */
function posttranslate_retry_schedule(string $whenUtc)
{
	Worker::add(
		['priority' => Worker::PRIORITY_LOW, 'delayed' => $whenUtc],
		'addon/posttranslate/posttranslate_retry_worker.php'
	);
}

/**
 * Queue a background retry after a retryable synchronous failure.
 * A cycle that is already running is left alone (its worker is
 * re-scheduled defensively); an exhausted cycle starts over, since
 * a fresh user request is a new expression of interest.
 */
function posttranslate_retry_enqueue(int $uid, int $uri_id, string $target, string $error)
{
	$existing = DBA::selectFirst('posttranslate_retry', ['id', 'attempts', 'next_try'], [
		'uri-id' => $uri_id,
		'target' => $target,
	]);

	if (DBA::isResult($existing) && (int) $existing['attempts'] < count(posttranslate_retry_ladder())) {
		posttranslate_retry_schedule((string) $existing['next_try']);
		return;
	}

	$fields = [
		'uid'        => $uid,
		'attempts'   => 0,
		'next_try'   => posttranslate_utc_after(posttranslate_retry_ladder()[0]),
		'last_error' => $error,
		'updated'    => posttranslate_utc_now(),
	];
	if (DBA::isResult($existing)) {
		DBA::update('posttranslate_retry', $fields, ['id' => (int) $existing['id']]);
	} else {
		DBA::insert('posttranslate_retry', $fields + [
			'uri-id'  => $uri_id,
			'target'  => $target,
			'created' => posttranslate_utc_now(),
		]);
	}

	DI::logger()->info('posttranslate: queued a background translation retry', [
		'uri-id' => $uri_id, 'target' => $target, 'error' => $error,
	]);
	posttranslate_retry_schedule($fields['next_try']);
}

/** Whether a background retry for this post + target is queued. */
function posttranslate_retry_pending(int $uri_id, string $target): bool
{
	return DBA::exists('posttranslate_retry', ['uri-id' => $uri_id, 'target' => $target]);
}

/** One background attempt for one queue row. */
function posttranslate_retry_attempt(array $row)
{
	$id     = (int) $row['id'];
	$uri_id = (int) $row['uri-id'];
	$target = (string) $row['target'];
	$uid    = (int) $row['uid'];

	$item = Post::selectOriginalForUser($uid, [], ['uri-id' => $uri_id, 'uid' => [$uid, 0]]);
	if (empty($item)) {
		// The post is gone (or no longer visible to the requester):
		// give up quietly.
		DBA::delete('posttranslate_retry', ['id' => $id]);
		DI::logger()->info('posttranslate: dropping a translation retry, post not found', ['uri-id' => $uri_id]);
		return;
	}

	// Nobody waits on a page in the background: allow a long timeout.
	$result = posttranslate_item($uid, $item, $target, 120);

	if ($result['status'] !== 'service_error') {
		DBA::delete('posttranslate_retry', ['id' => $id]);
		DI::logger()->info('posttranslate: background translation retry finished', [
			'uri-id' => $uri_id, 'target' => $target, 'status' => $result['status'],
		]);
		return;
	}

	if (empty($result['retryable'])) {
		DBA::delete('posttranslate_retry', ['id' => $id]);
		DI::logger()->warning('posttranslate: background translation retry hit a permanent error, dropping it', [
			'uri-id' => $uri_id, 'target' => $target, 'error' => $result['error'] ?? '',
		]);
		return;
	}

	$attempts = (int) $row['attempts'] + 1;
	$ladder   = posttranslate_retry_ladder();
	if ($attempts >= count($ladder)) {
		DBA::delete('posttranslate_retry', ['id' => $id]);
		DI::logger()->warning('posttranslate: background translation retry gave up', [
			'uri-id' => $uri_id, 'target' => $target, 'attempts' => $attempts, 'error' => $result['error'] ?? '',
		]);
		return;
	}

	DBA::update('posttranslate_retry', [
		'attempts'   => $attempts,
		'next_try'   => posttranslate_utc_after($ladder[$attempts]),
		'last_error' => (string) ($result['error'] ?? 'service_error'),
		'updated'    => posttranslate_utc_now(),
	], ['id' => $id]);
}

/**
 * Process every retry whose time has come (at most a small batch),
 * then schedule the worker for the next pending one. Entry point of
 * the addon worker; also safe to call at any other time.
 */
function posttranslate_retry_process()
{
	$rows = DBA::select('posttranslate_retry', ['id', 'uri-id', 'target', 'uid', 'attempts'],
		['next_try <= ?', posttranslate_utc_now()],
		['order' => ['next_try' => true], 'limit' => 5]
	);
	while ($row = DBA::fetch($rows)) {
		posttranslate_retry_attempt($row);
	}
	DBA::close($rows);

	$next = DBA::selectFirst('posttranslate_retry', ['next_try'], [], ['order' => ['next_try' => true]]);
	if (DBA::isResult($next)) {
		posttranslate_retry_schedule((string) $next['next_try']);
	}
}

/** Safety net: if retries are due but no worker is queued, wake one. */
function posttranslate_cron()
{
	if (DBA::exists('posttranslate_retry', ['next_try <= ?', posttranslate_utc_now()])) {
		posttranslate_retry_schedule(posttranslate_utc_now());
	}
}

/*
 * JSON API: POST /posttranslate/api/translate
 *
 * Body (JSON): {"uri_id": 12345, "target": "ja"} — target is optional
 * and defaults to the user's configured target language.
 * With {"check": true} the endpoint only reports state: a finished
 * translation from the cache ("ok"), a queued background retry
 * ("pending"), or neither ("failed") — it never calls the service.
 * The X-PostTranslate: 1 header is required as a lightweight CSRF
 * guard (a cross-site form cannot set custom headers).
 *
 * Responses:
 *   200 {"status": "ok", "source", "target", "title", "body", "cached"}
 *   200 {"status": "same_language" | "empty" | "out_of_scope" |
 *         "pending" | "failed", ...}
 *   202 {"status": "retry_queued"} — a temporary failure was queued
 *        for a background retry
 *   401 not logged in / 404 post not found / 502 service error /
 *   503 not configured
 */

function posttranslate_json(int $status, array $payload)
{
	http_response_code($status);
	header('Content-Type: application/json; charset=utf-8');
	echo json_encode($payload);
	exit;
}

function posttranslate_api_translate()
{
	$uid = (int) (DI::userSession()->getLocalUserId() ?: 0);
	if (!$uid) {
		posttranslate_json(401, ['status' => 'unauthorized']);
	}

	if (empty($_SERVER['HTTP_X_POSTTRANSLATE'])) {
		posttranslate_json(400, ['status' => 'bad_request']);
	}

	$input = json_decode((string) file_get_contents('php://input'), true);
	$uri_id = is_array($input) ? (int) ($input['uri_id'] ?? 0) : 0;
	if (!$uri_id) {
		posttranslate_json(400, ['status' => 'bad_request']);
	}

	$target = posttranslate_target_for($uid);
	if (is_array($input) && !empty($input['target']) && is_string($input['target'])) {
		$candidate = DI::l10n()->toISO6391(strtolower(trim($input['target'])));
		if (in_array($candidate, array_keys(DI::l10n()->getLanguageCodes()))) {
			$target = $candidate;
		}
	}

	$item = Post::selectOriginalForUser($uid, [], ['uri-id' => $uri_id, 'uid' => [$uid, 0]]);
	if (empty($item)) {
		posttranslate_json(404, ['status' => 'not_found']);
	}

	if (!empty($input['check'])) {
		// State probe for the page's polling: cache or queue only,
		// never a live call to the translation service.
		$cached = posttranslate_cache_lookup($uri_id, $target, posttranslate_extract($item));
		if ($cached !== null) {
			posttranslate_json(200, [
				'status' => 'ok',
				'source' => $cached['source'],
				'target' => $target,
				'title'  => $cached['title'],
				'body'   => $cached['body'],
				'cached' => true,
			]);
		}
		posttranslate_json(200, [
			'status' => posttranslate_retry_pending($uri_id, $target) ? 'pending' : 'failed',
			'target' => $target,
		]);
	}

	$result = posttranslate_item($uid, $item, $target);

	switch ($result['status']) {
		case 'ok':
			posttranslate_json(200, [
				'status' => 'ok',
				'source' => $result['source'] ?? '',
				'target' => $result['target'] ?? $target,
				'title'  => $result['title'] ?? null,
				'body'   => $result['body'] ?? '',
				'cached' => !empty($result['cached']),
			]);
			break;
		case 'not_configured':
			posttranslate_json(503, ['status' => 'not_configured']);
			break;
		case 'service_error':
			if (!empty($result['retryable'])) {
				posttranslate_retry_enqueue($uid, $uri_id, $target, (string) ($result['error'] ?? 'service_error'));
				posttranslate_json(202, ['status' => 'retry_queued', 'target' => $target]);
			}
			posttranslate_json(502, ['status' => 'service_error']);
			break;
		default:
			posttranslate_json(200, [
				'status' => $result['status'],
				'source' => $result['source'] ?? '',
				'target' => $result['target'] ?? $target,
			]);
	}
}

/*
 * Module: /posttranslate/view/{uri-id} and /posttranslate/api/...
 */

function posttranslate_module()
{
}

function posttranslate_init()
{
	$argv = DI::args()->getArgv();
	if (count($argv) > 1 && $argv[1] === 'api') {
		if (($argv[2] ?? '') === 'translate' && strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
			posttranslate_api_translate();
		}
		posttranslate_json(404, ['status' => 'not_found']);
	}
}

function posttranslate_content(): string
{
	$uid = (int) (DI::userSession()->getLocalUserId() ?: 0);
	if (!$uid) {
		throw new ForbiddenException();
	}

	$argv = DI::args()->getArgv();
	if (($argv[1] ?? '') !== 'view' || empty($argv[2])) {
		return '<p>' . DI::l10n()->t('No post selected.') . '</p>';
	}
	$uri_id = (int) $argv[2];

	$item = Post::selectOriginalForUser($uid, [], ['uri-id' => $uri_id, 'uid' => [$uid, 0]]);
	if (empty($item)) {
		return '<p>' . DI::l10n()->t('Post not found.') . '</p>';
	}

	$target = posttranslate_target_for($uid);
	$result = posttranslate_item($uid, $item, $target);
	if ($result['status'] === 'service_error' && !empty($result['retryable'])) {
		posttranslate_retry_enqueue($uid, $uri_id, $target, (string) ($result['error'] ?? 'service_error'));
		$result['status'] = 'retry_queued';
	}

	$original = posttranslate_extract($item);

	$t = Renderer::getMarkupTemplate('view.tpl', 'addon/posttranslate/');
	return Renderer::replaceMacros($t, [
		'$title'       => DI::l10n()->t('Translation'),
		'$back'        => DI::l10n()->t('Back to the post'),
		'$plink'       => (string) ($item['plink'] ?? ''),
		'$author'      => (string) ($item['author-name'] ?? ''),
		'$status'      => $result['status'],
		'$msg_ok'      => DI::l10n()->t('Translated by LibreTranslate (%s → %s).', $result['source'] ?? '', $result['target'] ?? $target),
		'$msg_same'    => DI::l10n()->t('This post is already in your language (%s).', $target),
		'$msg_empty'   => DI::l10n()->t('This post has no text to translate.'),
		'$msg_scope'   => DI::l10n()->t('This post cannot be translated.'),
		'$msg_config'  => DI::l10n()->t('Translation is not configured on this node.'),
		'$msg_error'   => DI::l10n()->t('The translation service did not answer. Please try again later.'),
		'$msg_queued'  => DI::l10n()->t('The translation service did not answer. A retry is running in the background; please reload in a little while.'),
		'$orig_title'  => $original['title'],
		'$orig_body'   => posttranslate_paragraphs_html(implode("\n\n", $original['paragraphs'])),
		'$trans_title' => $result['title'] ?? null,
		'$trans_body'  => posttranslate_paragraphs_html((string) ($result['body'] ?? '')),
		'$orig_head'   => DI::l10n()->t('Original'),
		'$trans_head'  => DI::l10n()->t('Translation'),
	]);
}

/** Render blank-line-separated plain text as escaped HTML paragraphs. */
function posttranslate_paragraphs_html(string $text): string
{
	$html = '';
	foreach (preg_split('/\n{2,}/', $text) as $block) {
		$block = trim($block);
		if ($block === '') {
			continue;
		}
		$html .= '<p>' . nl2br(htmlspecialchars($block, ENT_QUOTES, 'UTF-8')) . '</p>';
	}
	return $html;
}
