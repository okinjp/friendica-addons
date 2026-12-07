<?php
/**
 * Name: Media Proxy
 * Description: Serves remote post image previews through a Misskey-compatible media proxy (e.g. media-proxy-rs) instead of fetching the original through this node on first view. Rewrites preview image URLs in the web UI only; see README.md.
 * Version: 0.1.0
 * Author: てんぷろん
 * License: AGPL-3.0-or-later
 *
 * v0.1.0 (2026-12-07): first prototype.
 * - Hooks prepare_body_final (the legacy hook name for the core
 *   ArrayFilterEvent::PREPARE_POST_END event) and rewrites
 *   /photo/preview/{size}/{id} image sources in the rendered post
 *   body to the configured Misskey-style media proxy:
 *   {proxy}/static.webp?url={original}&static=1 (first frame,
 *   498x422) or {proxy}/image.webp?url={original} (animation kept).
 *   Pointing the proxy URL at the same proxy a Misskey-family node
 *   uses means the CDN cache in front of the proxy is shared with
 *   that node, so an image already seen there displays immediately
 *   here and vice versa.
 * - Node-wide settings live in the admin addon page
 *   (mediaproxy_addon_admin), stored in the "mediaproxy" config
 *   category. An empty proxy URL disables the addon completely.
 * - Only public posts are rewritten by default, sensitive posts are
 *   excluded by default, and private posts are never rewritten:
 *   handing an attachment URL to a proxy leaves a copy in its CDN
 *   cache that post deletion or a visibility change cannot recall.
 * - Every rewritten image keeps an onerror fallback to the original
 *   preview URL, so a proxy outage or an origin that requires
 *   signed fetching degrades to the previous behaviour instead of
 *   broken images.
 * - Scope is deliberately the web UI post body only. The Mastodon
 *   API preview_url, avatars, custom emojis and link previews are
 *   not touched; those need core seams an addon does not have.
 */

use Friendica\Core\Hook;
use Friendica\Core\Renderer;
use Friendica\Database\DBA;
use Friendica\DI;

/*
 * Lifecycle
 */

function mediaproxy_install()
{
	Hook::register('prepare_body_final', __FILE__, 'mediaproxy_prepare_body_final');

	DI::logger()->notice('installed mediaproxy');
}

function mediaproxy_uninstall()
{
	Hook::unregister('prepare_body_final', __FILE__, 'mediaproxy_prepare_body_final');

	// The node configuration intentionally stays, so a reinstall
	// picks the previous settings up again.
	DI::logger()->notice('uninstalled mediaproxy');
}

/*
 * Settings (node configuration, category "mediaproxy")
 */

/**
 * All settings with defaults applied and values validated.
 *
 * @return array{proxy_url: string, mode: string, animated_max_bytes: int, include_sensitive: bool, public_only: bool}
 */
function mediaproxy_settings(): array
{
	$mode = (string) DI::config()->get('mediaproxy', 'mode', 'hybrid');
	if (!in_array($mode, ['static', 'image', 'hybrid'], true)) {
		$mode = 'hybrid';
	}

	return [
		'proxy_url'          => mediaproxy_normalize_proxy_url((string) DI::config()->get('mediaproxy', 'proxy_url', '')),
		'mode'               => $mode,
		'animated_max_bytes' => max(0, (int) DI::config()->get('mediaproxy', 'animated_max_bytes', 1048576)),
		'include_sensitive'  => (bool) DI::config()->get('mediaproxy', 'include_sensitive', false),
		'public_only'        => (bool) DI::config()->get('mediaproxy', 'public_only', true),
	];
}

/*
 * Admin settings (Admin > Addons > Media Proxy)
 */

function mediaproxy_addon_admin(string &$o)
{
	if (!DI::userSession()->isSiteAdmin()) {
		return;
	}

	$settings = mediaproxy_settings();

	$t = Renderer::getMarkupTemplate('admin.tpl', 'addon/mediaproxy/');
	$o = Renderer::replaceMacros($t, [
		'$submit'    => DI::l10n()->t('Save Settings'),
		'$proxy_url' => ['proxy_url', DI::l10n()->t('Media proxy URL'), $settings['proxy_url'], DI::l10n()->t('Base URL of a Misskey-compatible media proxy, e.g. https://media.example.com/proxy. Must use https. Leave empty to disable the addon.')],
		'$mode'      => ['mode', DI::l10n()->t('Preview form'), $settings['mode'], DI::l10n()->t('Which proxy form timeline previews use. "Static" is the first frame at 498x422 (the Misskey thumbnail form). "Image" keeps animation and dimensions. "Hybrid" keeps animation only for animated images up to the size limit below and uses the static form for everything else.'), [
			'hybrid' => DI::l10n()->t('Hybrid (recommended)'),
			'static' => DI::l10n()->t('Static thumbnails only'),
			'image'  => DI::l10n()->t('Full image form only'),
		]],
		'$animated_max_bytes' => ['animated_max_bytes', DI::l10n()->t('Hybrid animation size limit (bytes)'), $settings['animated_max_bytes'], DI::l10n()->t('In hybrid mode, animated images whose original is at most this many bytes keep their animation; larger ones become static thumbnails. 1048576 = 1 MiB.')],
		'$include_sensitive'  => ['include_sensitive', DI::l10n()->t('Also rewrite sensitive posts'), $settings['include_sensitive'], DI::l10n()->t('Off by default. A rewritten URL leaves a copy of the image in the proxy cache that deleting the post cannot recall.')],
		'$public_only'        => ['public_only', DI::l10n()->t('Public posts only'), $settings['public_only'], DI::l10n()->t('On by default. Turning this off also rewrites unlisted posts. Private (followers-only and direct) posts are never rewritten.')],
	]);
}

function mediaproxy_addon_admin_post()
{
	if (!DI::userSession()->isSiteAdmin()) {
		return;
	}

	if (empty($_POST['mediaproxy-submit'])) {
		return;
	}

	$mode = (string) ($_POST['mode'] ?? 'hybrid');
	if (!in_array($mode, ['static', 'image', 'hybrid'], true)) {
		$mode = 'hybrid';
	}

	DI::config()->set('mediaproxy', 'proxy_url', mediaproxy_normalize_proxy_url((string) ($_POST['proxy_url'] ?? '')));
	DI::config()->set('mediaproxy', 'mode', $mode);
	DI::config()->set('mediaproxy', 'animated_max_bytes', max(0, (int) ($_POST['animated_max_bytes'] ?? 1048576)));
	DI::config()->set('mediaproxy', 'include_sensitive', !empty($_POST['include_sensitive']));
	DI::config()->set('mediaproxy', 'public_only', !empty($_POST['public_only']));
}

/*
 * Hook handler
 */

/**
 * prepare_body_final: rewrite preview image sources in the rendered
 * post body. $b is ['item' => item array, 'html' => string].
 */
function mediaproxy_prepare_body_final(array &$b)
{
	$settings = mediaproxy_settings();
	if ($settings['proxy_url'] === '' || empty($b['html']) || empty($b['item'])) {
		return;
	}

	if (!mediaproxy_item_eligible((array) $b['item'], $settings)) {
		return;
	}

	$base_url = rtrim((string) DI::baseUrl(), '/');
	$ids      = mediaproxy_extract_preview_ids((string) $b['html'], $base_url);
	if ($ids === []) {
		return;
	}

	$media_by_id = [];
	$rows        = DBA::select('post-media', ['id', 'type', 'url', 'preview', 'mimetype', 'size'], ['id' => $ids]);
	while ($row = DBA::fetch($rows)) {
		$media_by_id[(int) $row['id']] = $row;
	}
	DBA::close($rows);

	if ($media_by_id === []) {
		return;
	}

	$settings['base_url'] = $base_url;
	$b['html']            = mediaproxy_rewrite_html((string) $b['html'], $media_by_id, $settings);
}

/*
 * Pure helpers (unit-tested in tests/)
 */

/**
 * Validate and normalise a proxy base URL. Returns '' for anything
 * unusable: the addon then stays inactive. https is required
 * because every viewer's browser will talk to this host and the
 * original image URLs travel in its query string.
 */
function mediaproxy_normalize_proxy_url(string $url): string
{
	$url = rtrim(trim($url), '/');
	if ($url === '') {
		return '';
	}

	$parts = parse_url($url);
	if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
		return '';
	}

	// Credentials or a query/fragment in the base URL would break
	// the {proxy}/static.webp?url=... shape; refuse them outright.
	if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
		return '';
	}

	return $url;
}

/**
 * Whether a post may have its preview URLs handed to the proxy.
 * Item visibility values mirror Friendica\Model\Item::PUBLIC (0),
 * ::PRIVATE (1) and ::UNLISTED (2); they are spelled out here so
 * this helper stays free of core classes for the unit tests.
 */
function mediaproxy_item_eligible(array $item, array $settings): bool
{
	$private = (int) ($item['private'] ?? 1);

	if ($private === 1) {
		return false;
	}

	if (!empty($settings['public_only']) && $private !== 0) {
		return false;
	}

	if ($private !== 0 && $private !== 2) {
		return false;
	}

	if (!empty($item['sensitive']) && empty($settings['include_sensitive'])) {
		return false;
	}

	return true;
}

/**
 * Mimetypes that may carry animation. A still WebP or GIF also
 * matches; treating it as animated only affects the hybrid size
 * check, where a small still image taking the image form is
 * harmless. APNG usually arrives as image/png and cannot be told
 * apart from a still PNG here, so it is not listed.
 */
function mediaproxy_is_animated_mimetype(?string $mimetype): bool
{
	return in_array(strtolower(trim((string) $mimetype)), ['image/gif', 'image/webp', 'image/apng'], true);
}

/**
 * Decide the proxy form for one post-media row, or null when the
 * row must not be rewritten at all.
 *
 * Still images take the static form in hybrid mode: it is the
 * Misskey thumbnail form (498x422), so the cache is shared with
 * Misskey-family nodes, and it is the smallest response. The cost
 * is resolution: Friendica's own preview is 640px wide, so on wide
 * or high-density displays the static form is slightly softer.
 * Admins who prefer sharpness over size can pick the image form
 * for everything with mode=image.
 */
function mediaproxy_choose_form(array $media, array $settings): ?string
{
	// PostMedia::TYPE_IMAGE is 1; spelled out for the unit tests.
	if ((int) ($media['type'] ?? 0) !== 1) {
		return null;
	}

	$url = (string) ($media['url'] ?? '');
	if (!preg_match('#^https?://#i', $url)) {
		return null;
	}

	// A locally stored preview means this node already holds a
	// copy (local upload or an imported thumbnail); proxying the
	// remote original would be a step backwards. A remote preview
	// URL (e.g. a Mastodon thumbnail) does not block rewriting:
	// the proxy form is built from the original, which is also
	// what Misskey-family nodes cache.
	$preview  = trim((string) ($media['preview'] ?? ''));
	$base_url = rtrim((string) ($settings['base_url'] ?? ''), '/');
	if ($preview !== '' && ($base_url === '' || str_starts_with($preview, $base_url . '/') || str_starts_with($preview, '/'))) {
		return null;
	}

	$mode = (string) ($settings['mode'] ?? 'hybrid');
	if ($mode === 'static') {
		return 'static';
	}
	if ($mode === 'image') {
		return 'image';
	}

	// Hybrid: keep animation only while the original is small
	// enough that converting and serving it animated stays cheap.
	// An unknown size (0) is treated as large.
	if (mediaproxy_is_animated_mimetype($media['mimetype'] ?? null)) {
		$size = (int) ($media['size'] ?? 0);
		if ($size > 0 && $size <= (int) ($settings['animated_max_bytes'] ?? 1048576)) {
			return 'image';
		}
	}

	return 'static';
}

function mediaproxy_proxy_url_for(string $proxy_url, string $form, string $original_url): string
{
	if ($form === 'image') {
		return $proxy_url . '/image.webp?url=' . rawurlencode($original_url);
	}

	return $proxy_url . '/static.webp?url=' . rawurlencode($original_url) . '&static=1';
}

/**
 * Collect post-media ids from preview image sources in rendered
 * HTML. Only this node's own preview URLs count: relative paths,
 * or absolute URLs under $base_url. Blurred previews (?blur=1,
 * used for sensitive content) are never collected.
 *
 * @return int[]
 */
function mediaproxy_extract_preview_ids(string $html, string $base_url): array
{
	$ids = [];
	foreach (mediaproxy_preview_images($html, $base_url) as $image) {
		$ids[$image['id']] = true;
	}

	return array_keys($ids);
}

/**
 * Rewrite eligible preview image sources to proxy URLs, keeping an
 * onerror fallback to the original source. Link targets (the
 * full-size view) are not touched.
 *
 * @param array<int, array> $media_by_id post-media rows by id
 */
function mediaproxy_rewrite_html(string $html, array $media_by_id, array $settings): string
{
	$proxy_url = (string) ($settings['proxy_url'] ?? '');
	if ($proxy_url === '') {
		return $html;
	}

	$base_url = rtrim((string) ($settings['base_url'] ?? ''), '/');

	return (string) preg_replace_callback(
		'#<img\b[^>]*>#i',
		static function (array $matches) use ($media_by_id, $settings, $proxy_url, $base_url): string {
			$tag = $matches[0];

			// Already rewritten (cached bodies can pass through
			// the hook more than once).
			if (str_contains($tag, 'data-mediaproxy')) {
				return $tag;
			}

			$parsed = mediaproxy_parse_preview_src($tag, $base_url);
			if ($parsed === null) {
				return $tag;
			}

			$media = $media_by_id[$parsed['id']] ?? null;
			if ($media === null) {
				return $tag;
			}

			$form = mediaproxy_choose_form($media, $settings);
			if ($form === null) {
				return $tag;
			}

			$proxy_src = mediaproxy_proxy_url_for($proxy_url, $form, (string) $media['url']);

			$new_tag = str_replace($parsed['attr'], 'src="' . htmlspecialchars($proxy_src, ENT_COMPAT, 'UTF-8') . '"', $tag);

			// Fall back to this node's own preview endpoint when
			// the proxy cannot serve the image (proxy outage, or
			// an origin that requires signed fetching). An
			// existing onerror is left alone.
			if (!preg_match('#\bonerror\s*=#i', $new_tag)) {
				$fallback  = str_replace(['\\', "'"], ['\\\\', "\\'"], $parsed['src']);
				$onerror   = "this.onerror=null;this.src='" . $fallback . "';";
				$new_tag   = preg_replace(
					'#\s*/?>$#',
					' onerror="' . htmlspecialchars($onerror, ENT_COMPAT, 'UTF-8') . '" data-mediaproxy="1" />',
					$new_tag,
					1
				);
			} else {
				$new_tag = preg_replace('#\s*/?>$#', ' data-mediaproxy="1" />', $new_tag, 1);
			}

			return (string) $new_tag;
		},
		$html
	);
}

/**
 * All preview images in the HTML, as [id, src, attr] rows.
 *
 * @return array<int, array{id: int, src: string, attr: string}>
 */
function mediaproxy_preview_images(string $html, string $base_url): array
{
	$images = [];
	if (!preg_match_all('#<img\b[^>]*>#i', $html, $tags)) {
		return $images;
	}

	foreach ($tags[0] as $tag) {
		$parsed = mediaproxy_parse_preview_src($tag, $base_url);
		if ($parsed !== null) {
			$images[] = $parsed;
		}
	}

	return $images;
}

/**
 * Parse one img tag's src as this node's preview URL.
 *
 * @return array{id: int, src: string, attr: string}|null
 */
function mediaproxy_parse_preview_src(string $tag, string $base_url): ?array
{
	if (!preg_match('#\bsrc\s*=\s*("([^"]*)"|\'([^\']*)\')#i', $tag, $m)) {
		return null;
	}

	$src = html_entity_decode($m[2] !== '' ? $m[2] : ($m[3] ?? ''), ENT_QUOTES, 'UTF-8');

	// Blurred previews exist to hide sensitive content; never
	// replace them with a clear proxy image.
	if (str_contains($src, 'blur=')) {
		return null;
	}

	$path = $src;
	if (preg_match('#^https?://#i', $src)) {
		$base_url = rtrim($base_url, '/');
		if ($base_url === '' || !str_starts_with($src, $base_url . '/')) {
			return null;
		}
		$path = substr($src, strlen($base_url));
	}

	if (!preg_match('#^/photo/preview/(?:\d+/)?(\d+)(?:\?.*)?$#', $path, $id_match)) {
		return null;
	}

	return ['id' => (int) $id_match[1], 'src' => $src, 'attr' => $m[0]];
}
