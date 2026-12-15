<?php
/**
 * Name: Custom Emojis
 * Description: Custom emoji management: DB-backed smilies with a manager ACL, a management page and a small addon API. Managers are designated by the site admin; emoji images live in the Photo storage so they survive addon updates.
 * Version: 2.4.0
 * Author: okinjp <okin@ip1.info>
 * License: AGPL-3.0-or-later
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * v2.4.0 (2026-12-15): emoji reaction form probing. The core
 * emoji_reaction_form hook is answered from a cache table
 * (custom_emojis_probe) filled in the background by a bundled
 * copy of fediprobe (custom_emojis/fediprobe/, see VERSION).
 * Unknown hosts are probed by a worker job; delivery never waits.
 * Config: custom_emojis.probe_enabled (default on),
 * custom_emojis.probe_sweep (default off; gradually probes known
 * servers one at a time).
 * custom_emojis.probe_allow_private (default off; lab use only).
 *
 * v2.3.1 (2026-12-14): picker recents no longer show broken
 * images after an emoji image is replaced — recent entries keep
 * a snapshot URL in localStorage, and image replacement deletes
 * the old Photo, so the snapshot 404s. Recents are refreshed
 * from the palette's current URLs when a picker opens, and an
 * entry whose image still fails to load is pruned.
 *
 * v2.3.0 (2026-12-06): internationalisation — lang/C and lang/ja
 * tables (63 strings); management-page template labels now come
 * from PHP through l10n, and the JS UI reads a translated
 * dictionary embedded by PHP (data-i18n), English fallback.
 *
 * v2.2.4 (2026-12-01): reaction summary fallback — posts that
 * exist only as per-user copies (no uid 0 master, measured in
 * the lab on an API-created followers-only post) now aggregate
 * from the viewer's own copy instead of returning empty; the
 * core lists answer 404 for everyone there, and the fallback
 * only ever reads rows that were distributed to the viewer.
 *
 * v2.2.3 (2026-12-01): guests now get the emoji presentation for
 * the heart in frio's display-only reaction row (emoji font stack
 * plus a variation selector after bare U+2764), injected by the
 * footer hook only while this addon is enabled. Logged-in pages
 * are unchanged (the row stays hidden there in favour of chips).
 *
 * v2.2.2 (2026-12-01): reaction summary now aggregates from the
 * uid 0 master copies (gated on the parent post's visibility for
 * the viewer), like the core API reaction lists. The per-viewer
 * rows it used before only exist for the local users an inbound
 * reaction was distributed to, so other viewers silently missed
 * remote reactions in the chip row.
 *
 * v2.2.1 (2026-11-30): fix a fatal in the reactions API on the
 * fork core: the reaction summary and resolver called
 * Item::parseCustomEmojiReactionBody() /
 * Item::customEmojiHomeHost(), which the fork core moved to
 * Model\Post\EmojiReaction during its extraction refactor, so
 * POST /custom_emojis/api/react toggled the reaction and then
 * answered 500 while building the summary. The addon now goes
 * through small wrappers that prefer the fork location and fall
 * back to the Item methods. Found in lab phase 9.
 *
 * v2.2.0 (2026-11-30): item_reaction_button hook (ported from
 * the ien tenpu_emojis v1.9.0 change; requires the fork core
 * v2.20, harmless without it). The hook answers core's
 * ITEM_REACTION_BUTTON event with a "React" button descriptor;
 * core then renders the button where the dislike button used to
 * be and drops dislike from the row. The footer script binds
 * that core-rendered button to this addon's palette and stops
 * making its own add button in the reactions row (chips stay).
 * On a stock core the event never fires and the row keeps its
 * own add button, exactly as before.
 *
 * v2.1.0 (2026-11-30): addon_settings hook (ported from the ien
 * tenpu_emojis v1.10.0 change): the user addon settings page
 * (/settings/addons) gains a link to the management page, shown to
 * emoji managers only. Core renders its link template when the hook
 * answers with a link descriptor (title + href to /custom_emojis)
 * and renders nothing at all when the hook leaves $data empty, so
 * non-managers never see this addon listed there.
 *
 * v2.0.0 (2026-11-28): renamed from tenpu_emojis to custom_emojis
 * for publication as a generic addon. Tables, the config namespace,
 * cache keys and the management route follow the new name; on
 * install, a registry left behind by tenpu_emojis (tables and the
 * managers config) is adopted automatically, so existing data and
 * Photo references carry over unchanged.
 *
 * v1.7.1 (2026-11-23): fix the posts branch of name_emojis — public
 * posts by a remote contact are stored in post-user-view under
 * uid 0, not under the viewer's uid, so the v1.7.0 lookup (viewer
 * uid only) found no author and post author names never resolved.
 * The lookup now accepts uid 0 or the viewer's uid, viewer's first.
 *
 * v1.7.0 (2026-11-23): custom emoji inside display names, web only.
 * Core renders contact names as raw text, so a name like
 * ":icon_short_short_mewlme:" (a Misskey-family user whose whole
 * name is one emoji icon at home) shows as that literal string in
 * every web view, and the Mastodon API cannot help (Account hardcodes
 * emojis=[] — "No custom emojis per account in Friendica"). Per
 * おき's decision only the web display is upgraded: a login-only
 * endpoint (GET /custom_emojis/api/name_emojis?contacts=&posts=)
 * resolves the shortcodes in a contact's stored name — local
 * registry first, then the emoji list published by the contact's
 * home instance (Misskey family POST /api/emojis, Mastodon family
 * GET /api/v1/custom_emojis), cached per host for an hour — and the
 * footer script swaps the resolved parts of visible names (post
 * author/owner links, /contact/{id} links, the contact-page vcard
 * header) for inline <img> icons. Unresolvable names stay exactly
 * as they are; stored names, federation and API output do not change.
 *
 * v1.6.3 (2026-11-22): display consistency for unicode emoji. The
 * palette stores bare single codepoints (a storage constraint), so
 * characters with text default presentation — U+2764 ❤ above all —
 * rendered as black text glyphs on some users' fonts while showing
 * red elsewhere. Picker buttons (reaction + compose, incl. recents)
 * and reaction chips now render with a display-only variation
 * selector appended plus an emoji-first font stack. Sent, inserted
 * and stored values are unchanged.
 *
 * v1.6.2 (2026-11-21): reaction resolver fix. A custom emoji picked
 * from "recently used" carries the host of wherever it was first
 * picked; for an emoji that arrived from another server that is the
 * foreign home host, and the resolver only tried the local registry
 * when the host was this server's own — so the click failed silently
 * (422, swallowed by the JS) on any post where the emoji had not
 * already arrived. The local registry is now tried by name whatever
 * host was supplied.
 * v1.6.1 (2026-11-15): security fix (static audit F-1). The management
 * UI's esc() now also escapes quotes so a remote-controlled ride-along
 * icon URL cannot break out of the img src attribute, and icon URLs
 * containing quotes/spaces/angle brackets are refused as ainori
 * candidates and at import time.
 *
 * History / design notes
 * ----------------------
 * v0.1.x was a file-based prototype following the official "Smiley Pack"
 * addon (Hook::register('smilie', ...)): a fixed list of 7 emojis whose
 * icons shipped in icons/. v1.0.0 turns the registry into database rows
 * (dbstructure_definition hook, tables "custom_emojis" / "custom_emojis_log")
 * with the images stored through Friendica's Photo storage
 * (Model\Photo::store, so the S3 backend used on ien applies).
 *
 * The file-based list is KEPT as a fallback: when the tables do not exist
 * yet or hold no rows (fresh install before seeding, broken DB state), the
 * smilie hook serves the bundled 7 icons exactly like v0.1.x did, so posts
 * never lose their emojis. Once rows exist, the DB is authoritative.
 *
 * Shortcode naming (measured on ien 2026-11-11): Smilies::extractUsedSmilies()
 * normalises names for ActivityPub / the Mastodon API by stripping [-:#~ ];
 * a name that is still not pure alphanumeric (e.g. contains "_") falls back
 * to "smileyN" AND collides with other fallback names in the same post.
 * The management API therefore only accepts alphanumeric shortcodes
 * (/^[A-Za-z0-9]+$/). Underscore names from みおきー are registered without
 * underscores (chocomint_ice -> chocomintice, etc.).
 *
 * Display size: Friendica core smilies are tiny GIFs and frio has no size
 * constraint for .smiley, so PNG icons would render at natural size inline.
 * The img therefore carries a width="32" ATTRIBUTE. A style attribute does
 * not work: ien's HTMLPurifier strips relative units (em/rem) from style
 * entirely, while width/height attributes survive (measured 2026-11-11).
 * The src= extraction used for federation only reads src, so the extra
 * attribute is safe.
 *
 * Management model (decided 2026-11-11, see docs/MANAGEMENT_CACHE.md):
 * - Only the site admin designates emoji managers (Admin > Addons settings
 *   page of this addon; the field accepts usernames like "tenpuron" or
 *   numeric ids and stores the resolved uid list in config key
 *   custom_emojis.managers). Site admins can always manage.
 * - Managers get exactly one surface: the module page /custom_emojis and
 *   the addon API below it. Everyone else gets a bare 403 and no menu
 *   entry / link is ever rendered for them.
 * - The API is the single source of truth; the page is a thin JS UI over
 *   it, and the ACL check lives in the API layer only.
 * - Authentication is the Friendica web session (logged-in user).
 *   TODO: also accept Mastodon API OAuth bearer tokens whose owner is a
 *   manager, so external tools can manage emojis without a browser
 *   session. Not implemented yet (token verification path in core still
 *   to be confirmed).
 * - State-changing API calls require the "X-Custom-Emojis: 1" header as a
 *   lightweight CSRF guard (a cross-site form cannot set custom headers).
 *
 * v1.3.0 (2026-11-12): chip-style reaction UI + custom-emoji reactions.
 * - The footer script now renders a reactions row under each post
 *   (emoji+count chips, your own highlighted) with a single smiley-plus
 *   button that opens an in-place palette, instead of the old text link.
 * - Reaction endpoints (/custom_emojis/api/reactions/{uri-id} and
 *   /custom_emojis/api/react) are open to every logged-in user; only the
 *   management endpoints stay manager-only.
 * - Custom emojis (this server's registry, and remote emojis that
 *   arrived on the post) can be used as reactions. They are stored in
 *   the core-supported body form "[emoji=<icon url>]:name:[/emoji]"
 *   and sent with the original icon URL, so the emoji's home server
 *   recognizes its own emoji ("ride-along" reaction). Aggregation is
 *   done here from the stored reaction items, because post-counts
 *   cannot hold custom emojis (its reaction column is varchar(4)).
 *   See docs/AINORI_AND_UI_DESIGN.md in the repository.
 * - TODO: Misskey-format zip import/export and "import from another
 *   instance" are deliberately postponed (decided 2026-11-11).
 */

use Friendica\Content\Smilies;
use Friendica\Core\Cache\Enum\Duration;
use Friendica\Core\Hook;
use Friendica\Core\Renderer;
use Friendica\Database\DBA;
use Friendica\Database\DBStructure;
use Friendica\DI;
use Friendica\BaseModule;
use Friendica\Model\Item;
use Friendica\Model\Photo;
use Friendica\Model\Post;
use Friendica\Model\User;
use Friendica\Model\Verb;
use Friendica\Protocol\Activity;
use Friendica\Network\HTTPException\ForbiddenException;
use Friendica\Object\Image;
use Friendica\Util\DateTimeFormat;
use Friendica\Util\Images;

require_once __DIR__ . '/probe.php';

/** Album name used for all emoji photos in the Photo storage. */
const CUSTOM_EMOJIS_ALBUM = 'custom-emojis';

/** Maximum accepted upload size for one emoji image (bytes). */
const CUSTOM_EMOJIS_MAX_BYTES = 1048576;

/** Maximum width/height an uploaded emoji image is scaled down to. */
const CUSTOM_EMOJIS_MAX_DIMENSION = 512;

/*
 * Lifecycle
 */

/**
 * Adopt a registry left behind by this addon's former name
 * (tenpu_emojis): rename its tables into place and copy the
 * managers config, so an in-place rename loses no data. Runs
 * before the structure update; every step is best-effort and
 * guarded, and a fresh install simply finds nothing to adopt.
 */
function custom_emojis_adopt_legacy()
{
	try {
		if (DBStructure::existsTable('tenpu_emojis') && !DBStructure::existsTable('custom_emojis')) {
			DBA::e('RENAME TABLE `tenpu_emojis` TO `custom_emojis`');
		}
		if (DBStructure::existsTable('tenpu_emojis_log') && !DBStructure::existsTable('custom_emojis_log')) {
			DBA::e('RENAME TABLE `tenpu_emojis_log` TO `custom_emojis_log`');
		}
		$managers = DI::config()->get('tenpu_emojis', 'managers');
		if ($managers !== null && DI::config()->get('custom_emojis', 'managers') === null) {
			DI::config()->set('custom_emojis', 'managers', $managers);
		}
	} catch (\Throwable $e) {
		DI::logger()->warning('custom_emojis: legacy adoption failed', ['error' => $e->getMessage()]);
	}
}

function custom_emojis_install()
{
	custom_emojis_adopt_legacy();
	Hook::register('smilie', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_smilies');
	Hook::register('item_photo_menu', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_item_photo_menu');
	Hook::register('item_reaction_button', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_item_reaction_button');
	Hook::register('addon_settings', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_addon_settings');
	Hook::register('footer', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_footer');
	Hook::register('dbstructure_definition', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_dbstructure_definition');
	Hook::register('emoji_reaction_form', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_emoji_reaction_form');

	Hook::add('dbstructure_definition', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_dbstructure_definition');
	DBStructure::performUpdate();

	custom_emojis_seed();

	DI::logger()->notice('installed custom_emojis');
}

function custom_emojis_uninstall()
{
	Hook::unregister('smilie', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_smilies');
	Hook::unregister('item_photo_menu', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_item_photo_menu');
	Hook::unregister('item_reaction_button', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_item_reaction_button');
	Hook::unregister('addon_settings', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_addon_settings');
	Hook::unregister('footer', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_footer');
	Hook::unregister('dbstructure_definition', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_dbstructure_definition');
	Hook::unregister('emoji_reaction_form', 'addon/custom_emojis/custom_emojis.php', 'custom_emojis_emoji_reaction_form');

	// Tables and stored photos intentionally stay in place: uninstalling
	// the addon must not silently destroy the emoji registry or break the
	// /photo/ URLs already federated to other servers.
	DI::logger()->notice('uninstalled custom_emojis');
}

function custom_emojis_dbstructure_definition(array &$database)
{
	$database['custom_emojis'] = [
		'comment' => 'Custom emojis registered by the custom_emojis addon',
		'fields'  => [
			'id'         => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1', 'comment' => 'Auto incremented emoji id'],
			'shortcode'  => ['type' => 'varchar(64)', 'not null' => '1', 'comment' => 'Emoji shortcode without colons, alphanumeric only'],
			'photo_rid'  => ['type' => 'varchar(64)', 'not null' => '1', 'default' => '', 'comment' => 'resource-id of the image in the photo table'],
			'category'   => ['type' => 'varchar(191)', 'not null' => '1', 'default' => '', 'comment' => 'Local-only category (not exposed via the Mastodon API)'],
			'license'    => ['type' => 'varchar(191)', 'not null' => '1', 'default' => '', 'comment' => 'Author / license note'],
			'note'       => ['type' => 'varchar(191)', 'not null' => '1', 'default' => '', 'comment' => 'Free-form note'],
			'created_by' => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0', 'comment' => 'uid of the user who registered the emoji'],
			'created'    => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME, 'comment' => 'Creation date'],
			'updated'    => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME, 'comment' => 'Last change date'],
		],
		'indexes' => [
			'PRIMARY'   => ['id'],
			'shortcode' => ['UNIQUE', 'shortcode'],
		],
	];

	$database['custom_emojis_log'] = [
		'comment' => 'Change log of the custom_emojis addon',
		'fields'  => [
			'id'        => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1', 'comment' => 'Auto incremented log id'],
			'uid'       => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0', 'comment' => 'uid of the acting user'],
			'action'    => ['type' => 'varchar(32)', 'not null' => '1', 'comment' => 'create, update, image_replace, delete, seed, managers_update'],
			'shortcode' => ['type' => 'varchar(64)', 'not null' => '1', 'default' => '', 'comment' => 'Affected shortcode (empty for manager list changes)'],
			'detail'    => ['type' => 'mediumtext', 'comment' => 'Human readable detail of the change'],
			'created'   => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME, 'comment' => 'Log entry date'],
		],
		'indexes' => [
			'PRIMARY' => ['id'],
			'created' => ['created'],
		],
	];

	$database['custom_emojis_probe'] = [
		'comment' => 'fediprobe records for emoji reaction form decisions',
		'fields'  => [
			'host'       => ['type' => 'varchar(255)', 'not null' => '1', 'primary' => '1', 'comment' => 'Probed host, lowercased'],
			'record'     => ['type' => 'mediumtext', 'comment' => 'fediprobe Record as JSON'],
			'api'        => ['type' => 'varchar(16)', 'not null' => '1', 'default' => '', 'comment' => 'misskey, mastodon or empty'],
			'checked_at' => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME, 'comment' => 'Last probe date'],
		],
		'indexes' => [
			'PRIMARY' => ['host'],
		],
	];
}

/*
 * Smilie hook (DB-driven, file-based fallback)
 */

function custom_emojis_smilies(array &$b)
{
	$rows = custom_emojis_all();

	if (!empty($rows)) {
		foreach ($rows as $row) {
			$text = ':' . $row['shortcode'] . ':';
			$b['texts'][] = $text;
			$b['icons'][] = '<img class="smiley" width="32" src="' . custom_emojis_photo_url($row['photo_rid']) . '" alt="' . $text . '" title="' . $text . '" />';
		}
		return;
	}

	// Fallback: same behaviour as v0.1.x, bundled icons straight from the
	// addon folder. Used until the seed has run (or if the DB is broken),
	// so existing posts keep rendering their emojis.
	foreach (custom_emojis_bundled() as $shortcode => $meta) {
		$text = ':' . $shortcode . ':';
		$b['texts'][] = $text;
		$b['icons'][] = '<img class="smiley" width="32" src="' . DI::baseUrl() . '/addon/custom_emojis/icons/' . $meta['file'] . '" alt="' . $text . '" title="' . $text . '" />';
	}
}

/**
 * The bundled starter set (shortcode => icon file + seed metadata).
 * Shortcodes are the alphanumeric forms of the みおきー names.
 */
function custom_emojis_bundled(): array
{
	$imported = 'みおきー (mi.okin-jp.net) より輸入。原作者の明記がないため要確認。';

	return [
		'chocomintice'     => ['file' => 'chocomint_ice.png',       'category' => 'てんぷろん', 'license' => '© てんぷろん'],
		'blobcatmeltlove'  => ['file' => 'blobcatmeltlove.png',     'category' => 'blobcat',   'license' => $imported],
		'blobcattea'       => ['file' => 'blobcattea.png',          'category' => 'blobcat',   'license' => $imported],
		'milktea'          => ['file' => 'milktea.png',             'category' => 'ドリンク',   'license' => $imported],
		'blobmail'         => ['file' => 'blobmail.png',            'category' => 'blob',      'license' => $imported],
		'shiropuyodrinktea' => ['file' => 'shiropuyo_drink_tea.png', 'category' => 'しろぷよ',  'license' => $imported],
		'shiropuyopudding' => ['file' => 'shiropuyo_pudding.png',   'category' => 'しろぷよ',   'license' => $imported],
	];
}

/*
 * Data helpers
 */

function custom_emojis_tables_ready(): bool
{
	return DBStructure::existsTable('custom_emojis') && DBStructure::existsTable('custom_emojis_log');
}

/** All registered emojis, ordered by shortcode. Empty when not ready. */
function custom_emojis_all(): array
{
	if (!custom_emojis_tables_ready()) {
		return [];
	}

	return DBA::toArray(DBA::select('custom_emojis', [], [], ['order' => ['shortcode']]));
}

function custom_emojis_by_id(int $id): ?array
{
	if (!custom_emojis_tables_ready()) {
		return null;
	}

	$row = DBA::selectFirst('custom_emojis', [], ['id' => $id]);
	return DBA::isResult($row) ? $row : null;
}

function custom_emojis_log(int $uid, string $action, string $shortcode, string $detail)
{
	if (!DBStructure::existsTable('custom_emojis_log')) {
		return;
	}

	DBA::insert('custom_emojis_log', [
		'uid'       => $uid,
		'action'    => $action,
		'shortcode' => $shortcode,
		'detail'    => $detail,
		'created'   => DateTimeFormat::utcNow(),
	]);
}

/** Public /photo/ URL for a stored emoji image resource-id. */
function custom_emojis_photo_url(string $rid): string
{
	$photo = DBA::selectFirst('photo', ['type'], ['resource-id' => $rid, 'scale' => 0]);
	$ext   = DBA::isResult($photo) ? Images::getExtensionByMimeType($photo['type']) : '';

	return (string) DI::baseUrl() . '/photo/' . $rid . '-0' . $ext;
}

/*
 * Managers / ACL
 */

/** @return int[] uids designated as emoji managers by the site admin */
function custom_emojis_managers(): array
{
	$raw = (string) (DI::config()->get('custom_emojis', 'managers') ?? '');
	if ($raw === '') {
		return [];
	}

	$uids = [];
	foreach (preg_split('/[^0-9]+/', $raw) as $part) {
		if ($part !== '' && (int) $part > 0) {
			$uids[] = (int) $part;
		}
	}

	return array_values(array_unique($uids));
}

function custom_emojis_is_manager(int $uid): bool
{
	if ($uid <= 0) {
		return false;
	}

	if (DI::userSession()->isSiteAdmin()) {
		return true;
	}

	return in_array($uid, custom_emojis_managers(), true);
}

/*
 * Image storage (Photo storage, S3 backend on ien)
 */

/**
 * Stores raw image data as a new public photo and returns its resource-id,
 * or null on failure. $uid is recorded as the photo owner (the acting
 * manager, or 0 for the install-time seed when no admin could be found).
 */
function custom_emojis_store_image(string $data, string $mime, string $filename, int $uid): ?string
{
	$image = new Image($data, $mime, $filename);
	if (!$image->isValid()) {
		return null;
	}

	if (!in_array($image->getType(), ['image/png', 'image/gif', 'image/webp'], true)) {
		return null;
	}

	if ($image->getWidth() > CUSTOM_EMOJIS_MAX_DIMENSION || $image->getHeight() > CUSTOM_EMOJIS_MAX_DIMENSION) {
		$image->scaleDown(CUSTOM_EMOJIS_MAX_DIMENSION);
	}

	$rid = Photo::newResource();
	if (!Photo::store($image, $uid, 0, $rid, $filename, CUSTOM_EMOJIS_ALBUM, 0)) {
		return null;
	}

	return $rid;
}

/** Idempotent seed of the bundled icons into Photo storage + DB. */
function custom_emojis_seed()
{
	if (!custom_emojis_tables_ready()) {
		return;
	}

	// Who "owns" the seeded photos: the acting admin when installing from
	// the web UI, else the site admin found via the configured admin
	// email, else uid 0 (system).
	$uid = (int) (DI::userSession()->getLocalUserId() ?: 0);
	if ($uid <= 0) {
		$admin_email = (string) (DI::config()->get('config', 'admin_email') ?? '');
		if ($admin_email !== '') {
			$admin = User::getByEmail($admin_email, ['uid']);
			if (DBA::isResult($admin)) {
				$uid = (int) $admin['uid'];
			}
		}
	}

	foreach (custom_emojis_bundled() as $shortcode => $meta) {
		if (DBA::exists('custom_emojis', ['shortcode' => $shortcode])) {
			continue;
		}

		$path = __DIR__ . '/icons/' . $meta['file'];
		$data = @file_get_contents($path);
		if ($data === false) {
			DI::logger()->warning('custom_emojis seed: icon missing', ['file' => $meta['file']]);
			continue;
		}

		$rid = custom_emojis_store_image($data, 'image/png', $meta['file'], $uid);
		if ($rid === null) {
			DI::logger()->warning('custom_emojis seed: photo store failed', ['shortcode' => $shortcode]);
			continue;
		}

		$now = DateTimeFormat::utcNow();
		DBA::insert('custom_emojis', [
			'shortcode'  => $shortcode,
			'photo_rid'  => $rid,
			'category'   => $meta['category'],
			'license'    => $meta['license'],
			'note'       => '',
			'created_by' => $uid,
			'created'    => $now,
			'updated'    => $now,
		]);
		custom_emojis_log($uid, 'seed', $shortcode, 'Bundled icon seeded (photo ' . $rid . ')');
	}
}

/*
 * Admin settings (Admin > Addons, site admin only — enforced by core)
 */

/**
 * Parses the managers field of the admin settings. Each comma/space
 * separated token may be a username (nickname, e.g. "tenpuron") or a
 * numeric user id; usernames are resolved to uids for storage, so the
 * config always holds uids while admins can type names.
 *
 * @return array{uids: int[], unresolved: string[]}
 */
function custom_emojis_parse_managers(string $raw): array
{
	$uids       = [];
	$unresolved = [];
	foreach (preg_split('/[\s,]+/', $raw) as $token) {
		$token = trim($token);
		if ($token === '') {
			continue;
		}

		if (ctype_digit($token)) {
			if ((int) $token > 0) {
				$uids[] = (int) $token;
			}
			continue;
		}

		$user = User::getByNickname($token, ['uid']);
		if (DBA::isResult($user)) {
			$uids[] = (int) $user['uid'];
		} else {
			$unresolved[] = $token;
		}
	}

	return ['uids' => array_values(array_unique($uids)), 'unresolved' => $unresolved];
}

/** Display form of the current manager list: "nickname (uid)" entries. */
function custom_emojis_managers_display(): string
{
	$parts = [];
	foreach (custom_emojis_managers() as $uid) {
		$user    = User::getById($uid, ['nickname']);
		$parts[] = DBA::isResult($user) ? $user['nickname'] : (string) $uid;
	}

	return implode(', ', $parts);
}

function custom_emojis_addon_admin(string &$o)
{
	// The emoji CRUD itself lives on the management page (this settings
	// page only designates managers), so link there prominently —
	// otherwise the settings page looks like management is impossible.
	$o = '<p><a class="btn btn-primary" href="' . DI::baseUrl() . '/custom_emojis">' . DI::l10n()->t('Open the emoji management page') . '</a> '
		. DI::l10n()->t('Add, edit and delete emojis there. This settings page only designates who may use it.') . '</p>';

	$t = Renderer::getMarkupTemplate('admin.tpl', 'addon/custom_emojis/');
	$o .= Renderer::replaceMacros($t, [
		'$submit'   => DI::l10n()->t('Save Settings'),
		'$managers' => ['managers', DI::l10n()->t('Emoji managers (usernames)'), custom_emojis_managers_display(), DI::l10n()->t('Comma-separated usernames (e.g. tenpuron) or user ids of the people who may open the emoji management page (/custom_emojis) and use its API. Site admins can always manage.')],
	]);

	// Recent operation log, appended as plain HTML (admin eyes only).
	if (DBStructure::existsTable('custom_emojis_log')) {
		$rows = DBA::toArray(DBA::select('custom_emojis_log', [], [], ['order' => ['id' => true], 'limit' => 50]));
		if (!empty($rows)) {
			$o .= '<h3>' . DI::l10n()->t('Recent emoji changes') . '</h3><table class="table"><thead><tr><th>Date (UTC)</th><th>User</th><th>Action</th><th>Emoji</th><th>Detail</th></tr></thead><tbody>';
			foreach ($rows as $row) {
				$user  = User::getById((int) $row['uid'], ['nickname']);
				$actor = DBA::isResult($user) ? $user['nickname'] . ' (' . (int) $row['uid'] . ')' : (string) (int) $row['uid'];
				$o .= '<tr><td>' . htmlspecialchars($row['created']) . '</td><td>' . htmlspecialchars($actor) . '</td><td>' . htmlspecialchars($row['action']) . '</td><td>:' . htmlspecialchars($row['shortcode']) . ':</td><td>' . htmlspecialchars((string) $row['detail']) . '</td></tr>';
			}
			$o .= '</tbody></table>';
		}
	}
}

function custom_emojis_addon_admin_post()
{
	// Core (Module\Admin\Addons\Details) has already verified the form
	// security token and that the caller is a site admin. The field takes
	// usernames or numeric ids; storage is always the resolved uid list.
	$parsed = custom_emojis_parse_managers((string) ($_POST['managers'] ?? ''));
	$uids   = $parsed['uids'];

	DI::config()->set('custom_emojis', 'managers', implode(',', $uids));

	$detail = 'Managers set to: ' . ($uids ? custom_emojis_managers_display() : '(none)');
	if (!empty($parsed['unresolved'])) {
		$detail .= '; unresolved names ignored: ' . implode(', ', $parsed['unresolved']);
	}
	custom_emojis_log((int) DI::userSession()->getLocalUserId(), 'managers_update', '', $detail);
}

/**
 * User addon settings (/settings/addons): a link to the management
 * page, shown to emoji managers only. Core renders its link
 * template when the hook fills 'href' and renders nothing at all
 * when the hook leaves $data empty, so non-managers never see this
 * addon listed there — the "no link is ever rendered for them"
 * rule the management model above already states.
 */
function custom_emojis_addon_settings(array &$data)
{
	if (!custom_emojis_is_manager((int) DI::userSession()->getLocalUserId())) {
		return;
	}

	$data = [
		'addon' => 'custom_emojis',
		'title' => DI::l10n()->t('Emoji management'),
		'href'  => DI::baseUrl() . '/custom_emojis',
	];
}

/*
 * Web emoji reactions (requires the emoji_reactions core patch for
 * Item::performActivity 'emojireact'/'unemojireact')
 *
 * Every post's menu gains an "Emoji reaction" entry (item_photo_menu
 * hook) that opens a small picker page at /custom_emojis/react/{uri-id}.
 * The picker works for any logged-in user (it is not manager-gated)
 * and toggles reactions through the same core path as the API.
 */

function custom_emojis_item_photo_menu(array &$data)
{
	if (!DI::userSession()->getLocalUserId()) {
		return;
	}

	$item = $data['item'] ?? [];
	if (empty($item['uri-id']) || empty($item['network']) || $item['network'] === 'feed') {
		return;
	}

	$data['menu'][DI::l10n()->t('Emoji reaction')] = 'custom_emojis/react/' . (int) $item['uri-id'];
}

/**
 * Offers the vote-row reaction button (fork core v2.20, event
 * friendica.data.item_reaction_button). When this addon fills
 * the 'button' element, core renders it in place of the dislike
 * button; the footer script binds it to this addon's palette.
 * Same eligibility as the photo-menu entry above.
 */
function custom_emojis_item_reaction_button(array &$data)
{
	if (!DI::userSession()->getLocalUserId()) {
		return;
	}

	$item = $data['item'] ?? [];
	if (empty($item['uri-id']) || empty($item['network']) || $item['network'] === 'feed') {
		return;
	}

	$data['button'] = [
		'label' => DI::l10n()->t('React'),
		'title' => DI::l10n()->t('Emoji reaction'),
	];
}

/**
 * frio never prints the item_photo_menu HTML (its templates dropped
 * it), so reactions would be undiscoverable there. Inject a small
 * script via the footer hook that renders a reactions row under each
 * post's vote buttons, using the data-uri-id frio puts on every post
 * container: emoji+count chips (clicking one toggles the same
 * reaction) plus a single smiley-plus button that opens an in-place
 * palette. Data comes from this addon's reactions API. No-op when no
 * such containers exist.
 *
 * The same script also upgrades the compose experience: frio's emoji
 * button (.emojis in the jot, comment and DM forms) opens a
 * Unicode-only picker, so its clicks are intercepted in the capture
 * phase and answered with this addon's palette instead — the same
 * groups plus the local custom emojis by category, inserting the
 * emoji character or the :shortcode: text at the cursor. And a small
 * stylesheet hides frio's own display-only reaction row (which
 * duplicates the chip row) and un-hides the jot toolbar's formatting
 * buttons on phone-width screens, where frio marks them hidden-xs.
 */
function custom_emojis_footer(string &$html)
{
	if (!DI::userSession()->getLocalUserId()) {
		// Guests get no chip row (the reactions API requires a
		// login), so frio's own display-only reaction row stays
		// visible for them. Give that row the same heart
		// presentation as this addon's own UI: the emoji font stack
		// plus a variation selector after every bare U+2764, which
		// otherwise renders as a black text glyph on many systems.
		// This runs only while the addon is enabled; with the addon
		// disabled, guest pages are exactly the stock core's.
		$html .= <<<'JS'
<script>
(function () {
	var style = document.createElement('style');
	style.textContent = '.wall-item-reactions{font-family:"Apple Color Emoji","Segoe UI Emoji","Noto Color Emoji","Twemoji Mozilla",sans-serif}';
	document.head.appendChild(style);
	function fixHearts(root) {
		var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
		var nodes = [];
		while (walker.nextNode()) { nodes.push(walker.currentNode); }
		nodes.forEach(function (node) {
			if (node.nodeValue.indexOf('\u2764') !== -1) {
				node.nodeValue = node.nodeValue.replace(/\u2764(?!\uFE0F)/g, '\u2764\uFE0F');
			}
		});
	}
	function scan() {
		document.querySelectorAll('.wall-item-reactions').forEach(fixHearts);
	}
	scan();
	new MutationObserver(scan).observe(document.body, {childList: true, subtree: true});
})();
</script>
JS;
		return;
	}

	$base = (string) DI::baseUrl();
	$html .= <<<JS
<script>
(function () {
	var BASE = '{$base}';
	var SVG = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#66727a" stroke-width="1.8" stroke-linecap="round"><circle cx="10.5" cy="10.5" r="7.5"/><path d="M7.2 9.2h.01M13.8 9.2h.01" stroke-width="2.6"/><path d="M7.4 13.2c.8 1.1 1.9 1.7 3.1 1.7s2.3-.6 3.1-1.7"/><path d="M19.5 15.5v6M16.5 18.5h6" stroke-width="2"/></svg>';
	var CHIP = 'display:inline-flex;align-items:center;gap:5px;background:#f2f5f3;border:1px solid #dfe5e1;border-radius:999px;padding:3px 10px 3px 8px;margin:0 4px 4px 0;font-size:15px;line-height:1.3;cursor:pointer;vertical-align:top';
	var POP_LABEL = 'display:block;font-size:11px;color:#8a97a0;margin:7px 0 2px;letter-spacing:.04em';

	// Core Frio renders its own display-only emoji reaction row
	// (.wall-item-reactions) under the action buttons. It duplicates
	// this chip row — Unicode only and not clickable — so hide it and
	// let the chip row be the single reaction display. The media query
	// un-hides the jot toolbar's formatting buttons (marked hidden-xs
	// by the theme) on phone-width screens.
	var coreStyle = document.createElement('style');
	coreStyle.textContent = '.wall-item-reactions{display:none!important}'
		+ '@media (max-width:767px){#profile-jot-submit-wrapper .hidden-xs{display:inline-block!important}}';
	document.head.appendChild(coreStyle);

	// Recently used reactions, kept in this browser (max 10, newest
	// first). Entries: {kind:'unicode', emoji} or
	// {kind:'custom', name, host, url}.
	// Display-only: force emoji presentation for characters whose
	// default presentation is text (U+2764 ❤ renders as a black text
	// glyph on fonts without an emoji mapping for it). The variation
	// selector is appended for rendering only — values sent to the
	// server, inserted into the composer and stored in recents stay
	// the bare codepoint, so stored reactions do not change. Paired
	// with an emoji-first font stack on the same elements.
	function dispEmoji(e) { return e + '\uFE0F'; }
	var EMOJI_FONT = 'font-family:"Apple Color Emoji","Segoe UI Emoji","Noto Color Emoji","Twemoji Mozilla",sans-serif;';

	function recentList() {
		try { return JSON.parse(localStorage.getItem('custom-emoji-recent') || '[]'); } catch (e) { return []; }
	}
	function rememberRecent(entry) {
		var key = entry.kind === 'custom' ? 'c:' + entry.name + '@' + entry.host : 'u:' + entry.emoji;
		var list = recentList().filter(function (e) {
			return (e.kind === 'custom' ? 'c:' + e.name + '@' + e.host : 'u:' + e.emoji) !== key;
		});
		list.unshift(entry);
		try { localStorage.setItem('custom-emoji-recent', JSON.stringify(list.slice(0, 10))); } catch (e) {}
	}
	// Recent entries keep a snapshot image URL. When an emoji image
	// is replaced on the server the old Photo is deleted and the
	// snapshot 404s, so refresh URLs from the palette's current
	// local emojis (matched by name) before rendering recents.
	function refreshRecentUrls(localCustom) {
		var byName = {};
		(localCustom || []).forEach(function (e) { byName[e.name] = e.url; });
		var changed = false;
		var list = recentList().map(function (entry) {
			if (entry.kind === 'custom' && byName[entry.name] && byName[entry.name] !== entry.url) {
				changed = true;
				return {kind: 'custom', name: entry.name, host: entry.host, url: byName[entry.name]};
			}
			return entry;
		});
		if (changed) {
			try { localStorage.setItem('custom-emoji-recent', JSON.stringify(list)); } catch (e) {}
		}
		return list;
	}
	function pruneRecent(entry) {
		var key = 'c:' + entry.name + '@' + entry.host;
		var list = recentList().filter(function (e) {
			return (e.kind === 'custom' ? 'c:' + e.name + '@' + e.host : 'u:' + e.emoji) !== key;
		});
		try { localStorage.setItem('custom-emoji-recent', JSON.stringify(list)); } catch (e) {}
	}
	var CHIP_MINE = 'background:#d8f3e3;border-color:#7bc7a5';

	function api(path, options) {
		return fetch(BASE + path, Object.assign({credentials: 'same-origin'}, options || {})).then(function (r) {
			if (!r.ok) { throw new Error('http ' + r.status); }
			return r.json();
		});
	}

	function react(uriId, payload) {
		return api('/custom_emojis/api/react', {
			method: 'POST',
			headers: {'Content-Type': 'application/json', 'X-Custom-Emojis': '1'},
			body: JSON.stringify(Object.assign({uri_id: Number(uriId)}, payload))
		});
	}

	function chipFor(uriId, entry) {
		var b = document.createElement('button');
		b.type = 'button';
		b.style.cssText = CHIP + (entry.me ? CHIP_MINE : '');
		if (entry.kind === 'custom') {
			var img = document.createElement('img');
			img.src = entry.url;
			img.alt = entry.name;
			img.style.cssText = 'width:23px;height:23px;vertical-align:middle';
			b.appendChild(img);
			b.title = entry.name + '@' + entry.host;
		} else {
			var s = document.createElement('span');
			s.textContent = dispEmoji(entry.emoji);
			s.style.cssText = EMOJI_FONT + 'font-size:18px';
			b.appendChild(s);
			b.title = entry.emoji;
		}
		var c = document.createElement('span');
		c.textContent = entry.count;
		b.appendChild(c);
		b.addEventListener('click', function () {
			var payload = entry.kind === 'custom'
				? {kind: 'custom', name: entry.name, host: entry.host}
				: {kind: 'unicode', emoji: entry.emoji};
			if (entry.kind === 'custom') { rememberRecent({kind: 'custom', name: entry.name, host: entry.host, url: entry.url}); }
			else { rememberRecent({kind: 'unicode', emoji: entry.emoji}); }
			react(uriId, payload).then(function (data) {
				var row = b.closest('.custom-emoji-react-row');
				if (row) { render(row, uriId, data); }
			}).catch(function () {});
		});
		return b;
	}

	function closePops(except) {
		document.querySelectorAll('.custom-emoji-pop').forEach(function (p) {
			if (p !== except) { p.style.display = 'none'; }
		});
	}

	function popLabel(pop, text) {
		var l = document.createElement('span');
		l.style.cssText = POP_LABEL;
		l.textContent = text;
		pop.appendChild(l);
	}

	function unicodeButton(row, uriId, emoji) {
		var b = document.createElement('button');
		b.type = 'button';
		b.textContent = dispEmoji(emoji);
		b.style.cssText = EMOJI_FONT + 'font-size:23px;border:none;background:none;cursor:pointer;padding:2px 3px;line-height:1.2';
		b.addEventListener('click', function () {
			rememberRecent({kind: 'unicode', emoji: emoji});
			react(uriId, {kind: 'unicode', emoji: emoji}).then(function (d) { render(row, uriId, d); }).catch(function () {});
		});
		return b;
	}

	function customButton(row, uriId, entry, size) {
		var b = document.createElement('button');
		b.type = 'button';
		b.title = entry.name + (entry.host ? '@' + entry.host : '');
		b.style.cssText = 'border:none;background:none;cursor:pointer;padding:2px 3px';
		var img = document.createElement('img');
		img.src = entry.url;
		img.alt = entry.name;
		img.style.cssText = 'width:' + size + 'px;height:' + size + 'px;vertical-align:middle';
		img.onerror = function () { pruneRecent(entry); b.style.display = 'none'; };
		b.appendChild(img);
		b.addEventListener('click', function () {
			rememberRecent({kind: 'custom', name: entry.name, host: entry.host, url: entry.url});
			react(uriId, {kind: 'custom', name: entry.name, host: entry.host}).then(function (d) { render(row, uriId, d); }).catch(function () {});
		});
		return b;
	}

	function buildPop(row, uriId, data) {
		var pop = document.createElement('div');
		pop.className = 'custom-emoji-pop';
		pop.style.cssText = 'display:none;position:absolute;left:0;top:100%;z-index:60;background:#fff;border:1px solid #ccd4da;border-radius:10px;box-shadow:0 6px 22px rgba(30,45,60,.16);padding:6px 10px 8px;max-width:360px;max-height:320px;overflow-y:auto';

		var recent = refreshRecentUrls(data.local_custom || []);
		if (recent.length) {
			popLabel(pop, '最近使った');
			recent.forEach(function (entry) {
				if (entry.kind === 'custom') { pop.appendChild(customButton(row, uriId, entry, 26)); }
				else { pop.appendChild(unicodeButton(row, uriId, entry.emoji)); }
			});
		}

		var groups = data.palette_groups || [];
		if (groups.length) {
			groups.forEach(function (group) {
				popLabel(pop, group.label);
				(group.emojis || []).forEach(function (emoji) { pop.appendChild(unicodeButton(row, uriId, emoji)); });
			});
		} else {
			(data.palette_unicode || []).forEach(function (emoji) { pop.appendChild(unicodeButton(row, uriId, emoji)); });
		}

		var customs = data.local_custom || [];
		if (customs.length) {
			var lastCategory = null;
			customs.forEach(function (entry) {
				var category = entry.category || '';
				if (category !== lastCategory) {
					popLabel(pop, category === '' ? 'カスタム絵文字' : category);
					lastCategory = category;
				}
				pop.appendChild(customButton(row, uriId, entry, 26));
			});
		}

		var more = document.createElement('div');
		more.style.cssText = 'margin-top:4px;font-size:12px';
		var a = document.createElement('a');
		a.href = BASE + '/custom_emojis/react/' + uriId;
		a.textContent = '…';
		more.appendChild(a);
		pop.appendChild(more);
		return pop;
	}

	function render(row, uriId, data) {
		row.innerHTML = '';
		// With the core v2.20 reaction button in the vote row, that
		// button is the palette opener and the row keeps only the
		// chips. On a stock core the row makes its own add button,
		// always first so its position never shifts as chips come
		// and go.
		var coreBtn = row._coreBtn || null;
		var add = null;
		if (!coreBtn) {
			add = document.createElement('button');
			add.type = 'button';
			add.title = 'Emoji reaction';
			add.innerHTML = SVG;
			add.style.cssText = 'display:inline-flex;align-items:center;justify-content:center;width:36px;height:30px;border-radius:999px;border:1px solid #d5dce1;background:#fbfcfd;cursor:pointer;vertical-align:top;margin:0 4px 4px 0';
			row.appendChild(add);
		}
		(data.reactions || []).forEach(function (entry) {
			row.appendChild(chipFor(uriId, entry));
		});
		var pop = buildPop(row, uriId, data);
		row.appendChild(pop);
		var toggle = function (ev) {
			ev.stopPropagation();
			var show = pop.style.display === 'none';
			closePops(pop);
			pop.style.display = show ? 'block' : 'none';
		};
		if (coreBtn) {
			if (coreBtn._customPopToggle) {
				coreBtn.removeEventListener('click', coreBtn._customPopToggle);
			}
			coreBtn._customPopToggle = toggle;
			coreBtn.addEventListener('click', toggle);
		} else if (add) {
			add.addEventListener('click', toggle);
		}
	}

	// --- Compose picker ---------------------------------------------
	// Frio's emoji button (.emojis in the jot, comment and DM forms)
	// opens a Unicode-only picker. Intercept its clicks in the
	// capture phase, before the core picker ever sees them, and open
	// this addon's palette instead: recents, the Unicode groups and
	// the local custom emojis by category. Picking inserts the emoji
	// character — or the :shortcode: text for a custom emoji — at the
	// textarea's cursor. If the palette data cannot be loaded, the
	// click is handed back to the core picker once.
	var palettePromise = null;

	function loadPalette() {
		if (!palettePromise) {
			palettePromise = api('/custom_emojis/api/palette').catch(function () { return null; });
		}
		return palettePromise;
	}

	function insertInto(ta, text) {
		if (!ta) { return; }
		ta.focus();
		var start = ta.selectionStart;
		if (typeof start !== 'number') {
			ta.value += text;
			return;
		}
		var end = ta.selectionEnd || start;
		ta.value = ta.value.substring(0, start) + text + ta.value.substring(end);
		ta.setSelectionRange(start + text.length, start + text.length);
		ta.dispatchEvent(new Event('input', {bubbles: true}));
	}

	function composeUnicodeButton(ta, pop, emoji) {
		var b = document.createElement('button');
		b.type = 'button';
		b.textContent = dispEmoji(emoji);
		b.style.cssText = EMOJI_FONT + 'font-size:23px;border:none;background:none;cursor:pointer;padding:2px 3px;line-height:1.2';
		b.addEventListener('click', function () {
			rememberRecent({kind: 'unicode', emoji: emoji});
			insertInto(ta, emoji);
			pop.style.display = 'none';
		});
		return b;
	}

	function composeCustomButton(ta, pop, entry, size) {
		var b = document.createElement('button');
		b.type = 'button';
		b.title = entry.name;
		b.style.cssText = 'border:none;background:none;cursor:pointer;padding:2px 3px';
		var img = document.createElement('img');
		img.src = entry.url;
		img.alt = entry.name;
		img.style.cssText = 'width:' + size + 'px;height:' + size + 'px;vertical-align:middle';
		img.onerror = function () { pruneRecent(entry); b.style.display = 'none'; };
		b.appendChild(img);
		b.addEventListener('click', function () {
			rememberRecent({kind: 'custom', name: entry.name, host: entry.host, url: entry.url});
			insertInto(ta, entry.name);
			pop.style.display = 'none';
		});
		return b;
	}

	function fillComposePop(pop, ta, data) {
		pop.innerHTML = '';
		var recent = refreshRecentUrls(data.local_custom || []);
		if (recent.length) {
			popLabel(pop, '最近使った');
			recent.forEach(function (entry) {
				if (entry.kind === 'custom') { pop.appendChild(composeCustomButton(ta, pop, entry, 26)); }
				else { pop.appendChild(composeUnicodeButton(ta, pop, entry.emoji)); }
			});
		}
		(data.palette_groups || []).forEach(function (group) {
			popLabel(pop, group.label);
			(group.emojis || []).forEach(function (emoji) { pop.appendChild(composeUnicodeButton(ta, pop, emoji)); });
		});
		var lastCategory = null;
		(data.local_custom || []).forEach(function (entry) {
			var category = entry.category || '';
			if (category !== lastCategory) {
				popLabel(pop, category === '' ? 'カスタム絵文字' : category);
				lastCategory = category;
			}
			pop.appendChild(composeCustomButton(ta, pop, entry, 26));
		});
	}

	function openComposePicker(btn) {
		var form = btn.closest('form');
		var ta = form ? form.querySelector('textarea') : null;
		if (!ta) { ta = document.querySelector('#profile-jot-text'); }
		if (!ta) { return; }
		var old = document.querySelector('.custom-emoji-compose-pop');
		if (old) { old.remove(); }
		closePops(null);
		var pop = document.createElement('div');
		pop.className = 'custom-emoji-pop custom-emoji-compose-pop';
		var rect = btn.getBoundingClientRect();
		var left = Math.max(4, Math.min(rect.left, window.innerWidth - 340));
		var place = (rect.bottom + 336 <= window.innerHeight || rect.top < 336)
			? 'top:' + (rect.bottom + 4) + 'px'
			: 'bottom:' + (window.innerHeight - rect.top + 4) + 'px';
		pop.style.cssText = 'position:fixed;left:' + left + 'px;' + place + ';z-index:2000;background:#fff;border:1px solid #ccd4da;border-radius:10px;box-shadow:0 6px 22px rgba(30,45,60,.16);padding:6px 10px 8px;width:330px;max-width:94vw;max-height:320px;overflow-y:auto';
		popLabel(pop, '読み込み中…');
		document.body.appendChild(pop);
		loadPalette().then(function (data) {
			if (!document.body.contains(pop)) { return; }
			if (!data) {
				// Palette unavailable: hand this one click back to the
				// core picker instead of leaving the button dead.
				pop.remove();
				btn.setAttribute('data-custom-fallback', '1');
				btn.click();
				return;
			}
			fillComposePop(pop, ta, data);
		});
	}

	document.addEventListener('click', function (ev) {
		var t = ev.target;
		var btn = t && t.closest ? t.closest('.emojis') : null;
		if (!btn) { return; }
		if (btn.getAttribute('data-custom-fallback')) {
			btn.removeAttribute('data-custom-fallback');
			return;
		}
		ev.preventDefault();
		ev.stopPropagation();
		openComposePicker(btn);
	}, true);
	// Prefetch, so the first click opens instantly.
	loadPalette();

	// --- Display names with custom emoji (v1.7.0) ---
	// Core shows contact names as raw text, so a name like
	// ":icon_short_short_mewlme:" stays a literal string. Where the
	// server resolves a shortcode (local registry or the contact's
	// home instance list), swap that part of the visible name for
	// the icon image. Anything unresolved is left exactly as-is.
	var NAME_SC = /:([^:\s]{1,80}):/;

	function renderNameInto(el, map) {
		var target = el;
		if (el.children.length === 1 && el.children[0].tagName === 'SPAN' && el.children[0].children.length === 0) {
			target = el.children[0];
		}
		if (target.children.length > 0) { return; }
		var text = target.textContent || '';
		if (!NAME_SC.test(text)) { return; }
		var parts = text.split(/:([^:\s]{1,80}):/g);
		var frag = document.createDocumentFragment();
		var changed = false;
		for (var i = 0; i < parts.length; i++) {
			if (i % 2 === 1) {
				var url = map[parts[i]];
				if (url) {
					var img = document.createElement('img');
					img.src = url;
					img.alt = ':' + parts[i] + ':';
					img.title = ':' + parts[i] + ':';
					img.className = 'custom-name-emoji';
					img.style.cssText = 'height:1.25em;width:1.25em;object-fit:contain;vertical-align:-0.25em';
					frag.appendChild(img);
					changed = true;
				} else {
					frag.appendChild(document.createTextNode(':' + parts[i] + ':'));
				}
			} else if (parts[i]) {
				frag.appendChild(document.createTextNode(parts[i]));
			}
		}
		if (changed) {
			target.textContent = '';
			target.appendChild(frag);
		}
	}

	function enhanceNames() {
		var postIds = {}, contactIds = {}, jobs = [];
		function wants(el) {
			return !el.getAttribute('data-custom-name-checked') && NAME_SC.test(el.textContent || '');
		}
		document.querySelectorAll('.wall-item-container[data-uri-id]').forEach(function (box) {
			var uriId = box.getAttribute('data-uri-id');
			box.querySelectorAll('a.wall-item-name-link').forEach(function (a) {
				if (!wants(a)) { return; }
				var owner = !!a.querySelector('span[id^="wall-item-ownername-"]');
				jobs.push({el: a, kind: 'post', id: uriId, role: owner ? 'owner' : 'author'});
				postIds[uriId] = true;
			});
		});
		document.querySelectorAll('a[href*="/contact/"]').forEach(function (a) {
			if (a.classList.contains('wall-item-name-link') || !wants(a)) { return; }
			var m = /\/contact\/(\d+)(?:[/?#]|$)/.exec(a.getAttribute('href') || '');
			if (!m) { return; }
			jobs.push({el: a, kind: 'contact', id: m[1]});
			contactIds[m[1]] = true;
		});
		var cm = /\/contact\/(\d+)(?:[/?#]|$)/.exec(location.pathname);
		if (cm) {
			document.querySelectorAll('h3.fn.p-name, #vcard-short-desc h4.media-heading').forEach(function (h) {
				if (!wants(h)) { return; }
				jobs.push({el: h, kind: 'contact', id: cm[1]});
				contactIds[cm[1]] = true;
			});
		}
		if (!jobs.length) { return; }
		jobs.forEach(function (job) { job.el.setAttribute('data-custom-name-checked', '1'); });
		var qs = [];
		var pids = Object.keys(postIds), cids = Object.keys(contactIds);
		if (pids.length) { qs.push('posts=' + pids.join(',')); }
		if (cids.length) { qs.push('contacts=' + cids.join(',')); }
		api('/custom_emojis/api/name_emojis?' + qs.join('&')).then(function (data) {
			jobs.forEach(function (job) {
				var info = null;
				if (job.kind === 'post') {
					var p = data.posts && data.posts[job.id];
					info = p && p[job.role];
				} else {
					info = data.contacts && data.contacts[job.id];
				}
				if (info && info.emojis) { renderNameInto(job.el, info.emojis); }
			});
		}).catch(function () {});
	}

	function setup() {
		document.querySelectorAll('.wall-item-container[data-uri-id]').forEach(function (el) {
			var uriId = el.getAttribute('data-uri-id');
			if (!uriId || el.querySelector('.custom-emoji-react-row')) {
				return;
			}
			var row = document.createElement('div');
			row.className = 'custom-emoji-react-row';
			row.style.cssText = 'position:relative;margin:2px 0 4px;min-height:30px';
			row._coreBtn = el.querySelector('button.item-reaction-button');
			var like = el.querySelector('button[id^="like-"]');
			if (like && like.closest('div') && like.closest('div').parentNode) {
				var grp = like.closest('div');
				grp.parentNode.insertBefore(row, grp.nextSibling);
			} else {
				el.appendChild(row);
			}
			api('/custom_emojis/api/reactions/' + uriId).then(function (data) {
				render(row, uriId, data);
			}).catch(function () {
				// Fallback: a plain link to the picker page.
				var a = document.createElement('a');
				a.href = BASE + '/custom_emojis/react/' + uriId;
				a.textContent = '😊 Emoji reaction';
				row.appendChild(a);
			});
		});
		enhanceNames();
	}

	document.addEventListener('click', function () { closePops(null); });
	document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { closePops(null); } });
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', setup);
	} else {
		setup();
	}
	var timer = null;
	new MutationObserver(function () {
		clearTimeout(timer);
		timer = setTimeout(setup, 400);
	}).observe(document.body, {childList: true, subtree: true});
})();
</script>
JS;
}

/** Single-codepoint palette for the web picker (explicit codepoints). */
function custom_emojis_reaction_palette(): array
{
	$flat = [];
	foreach (custom_emojis_reaction_palette_groups() as $group) {
		$flat = array_merge($flat, $group['emojis']);
	}
	return $flat;
}

/**
 * Grouped Unicode palette for the pickers. Only single-codepoint
 * emojis can be stored as reactions, so every entry is filtered
 * through the same check the reaction endpoint applies — a listed
 * emoji is always a usable one.
 *
 * @return array[] Entries: {label, emojis[]}
 */
function custom_emojis_reaction_palette_groups(): array
{
	$groups = [
		['label' => 'かお', 'emojis' => [
			"\u{1F60A}", "\u{1F60D}", "\u{1F618}", "\u{1F970}", "\u{1F602}", "\u{1F923}",
			"\u{1F642}", "\u{1F609}", "\u{1F60B}", "\u{1F61C}", "\u{1F913}", "\u{1F914}",
			"\u{1F634}", "\u{1F62E}", "\u{1F622}", "\u{1F62D}", "\u{1F621}", "\u{1F633}",
			"\u{1F92F}", "\u{1F973}", "\u{1F97A}", "\u{1F929}", "\u{1F607}", "\u{1F61E}",
			"\u{1F62A}", "\u{1F635}", "\u{1F920}", "\u{1F974}", "\u{1F976}",
		]],
		['label' => 'こころ・て', 'emojis' => [
			"\u{2764}", "\u{1F9E1}", "\u{1F49B}", "\u{1F49A}", "\u{1F499}", "\u{1F49C}",
			"\u{1F5A4}", "\u{1F90D}", "\u{1F494}", "\u{1F495}", "\u{1F496}", "\u{1F31F}",
			"\u{1F44D}", "\u{1F44E}", "\u{1F44F}", "\u{1F64F}", "\u{1FAF6}", "\u{1F4AA}",
			"\u{1F440}",
		]],
		['label' => 'たべもの', 'emojis' => [
			"\u{1F375}", "\u{2615}", "\u{1F37A}", "\u{1F377}", "\u{1F376}", "\u{1F9CB}",
			"\u{1F370}", "\u{1F36E}", "\u{1F36A}", "\u{1F36B}", "\u{1F36C}", "\u{1F353}",
			"\u{1F351}", "\u{1F347}", "\u{1F34E}", "\u{1F34A}", "\u{1F34B}", "\u{1F349}",
			"\u{1F354}", "\u{1F355}", "\u{1F35C}", "\u{1F363}", "\u{1F359}", "\u{1F35A}",
			"\u{1F366}",
		]],
		['label' => 'どうぶつ・しぜん', 'emojis' => [
			"\u{1F431}", "\u{1F436}", "\u{1F430}", "\u{1F98A}", "\u{1F43B}", "\u{1F43C}",
			"\u{1F428}", "\u{1F42F}", "\u{1F981}", "\u{1F437}", "\u{1F438}", "\u{1F435}",
			"\u{1F425}", "\u{1F994}", "\u{1F41D}", "\u{1F98B}", "\u{1F338}", "\u{1F337}",
			"\u{1F339}", "\u{1F33B}", "\u{1F340}", "\u{1F31E}", "\u{1F319}", "\u{2B50}",
			"\u{1F308}", "\u{2600}", "\u{1F327}", "\u{2744}", "\u{1F525}", "\u{1F4A7}",
			"\u{2728}",
		]],
		['label' => 'もの・イベント', 'emojis' => [
			"\u{1F381}", "\u{1F382}", "\u{1F389}", "\u{1F38A}", "\u{1F384}", "\u{1F383}",
			"\u{1F386}", "\u{1F387}", "\u{2728}", "\u{1F514}", "\u{1F3B5}", "\u{1F3B6}",
			"\u{1F4DA}", "\u{270F}", "\u{1F4DD}", "\u{1F4A1}", "\u{1F511}", "\u{1F3E0}",
			"\u{1F697}", "\u{2708}", "\u{26BD}", "\u{1F3AE}", "\u{1F3A8}", "\u{1F4F7}",
			"\u{23F0}", "\u{1F4AF}",
		]],
	];

	$out = [];
	foreach ($groups as $group) {
		$emojis = [];
		foreach ($group['emojis'] as $emoji) {
			if ((mb_strlen($emoji) === 1) && Smilies::isEmojiPost($emoji) && !in_array($emoji, $emojis, true)) {
				$emojis[] = $emoji;
			}
		}
		if (!empty($emojis)) {
			$out[] = ['label' => $group['label'], 'emojis' => $emojis];
		}
	}
	return $out;
}

/** Emoji the given user has already put on the given post (uri-id). */
function custom_emojis_my_reactions(int $uid, int $uri_id): array
{
	// The emoji must NOT be matched in SQL: this node's columns use
	// utf8mb4_general_ci, under which MySQL considers most astral-plane
	// emoji EQUAL to each other (measured 2026-11-12: a stored 🍵 made
	// Post::exists(body = 🧡) return true). Fetch the bodies and compare
	// byte-exact in PHP instead; stored bodies are exact (hex-verified).
	$rows = DBA::toArray(DBA::select('post-user-view', ['body'], [
		'thr-parent-id' => $uri_id,
		'uid'           => $uid,
		'origin'        => true,
		'gravity'       => Item::GRAVITY_ACTIVITY,
		'vid'           => Verb::getID(Activity::EMOJIREACT),
		'deleted'       => false,
	]));

	$mine = [];
	foreach ($rows as $row) {
		if (!empty($row['body'])) {
			$mine[] = $row['body'];
		}
	}
	return $mine;
}

/**
 * Aggregated reactions on one post, for the chip UI and the API.
 *
 * Unicode reactions are counted here from the stored reaction items
 * as well (not from post-counts), so custom emojis — which post-counts
 * cannot represent — live in the same list. Bodies are grouped
 * byte-exact in PHP for the same collation reason as in
 * custom_emojis_my_reactions().
 *
 * @return array[] Entries: {key, kind ("unicode"|"custom"), emoji,
 *                 name, host, url, count, me}
 */
/**
 * Reaction-body helpers. The fork core keeps this logic in
 * Friendica\Model\Post\EmojiReaction; the ien core it was
 * ported from keeps it in Item. Prefer the fork location and
 * fall back so the addon never calls a method that is not there
 * (v2.2.1: the missing fallback made /custom_emojis/api/react
 * answer 500 after the toggle itself had already succeeded).
 */
function custom_emojis_parse_reaction_body(string $body): ?array
{
	if (class_exists('Friendica\\Model\\Post\\EmojiReaction')) {
		return \Friendica\Model\Post\EmojiReaction::parseBody($body);
	}
	return Item::parseCustomEmojiReactionBody($body);
}

function custom_emojis_reaction_home_host(string $body): string
{
	if (class_exists('Friendica\\Model\\Post\\EmojiReaction')) {
		return \Friendica\Model\Post\EmojiReaction::homeHost($body);
	}
	return Item::customEmojiHomeHost($body);
}

function custom_emojis_reaction_summary(int $uid, int $uri_id): array
{
	// Aggregate from the uid 0 master copies, like the core API
	// reaction lists do. Per-viewer rows cannot be used: an inbound
	// remote reaction only creates rows for the local users it was
	// distributed to (the post's author, the reactor's local
	// followers, ...), so viewers outside that set silently lost
	// other people's reactions from the chips — measured on ien
	// (2026-12-01), where a post with four reactions showed a
	// viewer only her own two. Because the master copies include
	// private posts' reactions, gate on the parent post's own
	// visibility for this viewer first (the audit F-2 rule): the
	// viewer must hold their own copy of the post, or the post
	// must not be private.
	$master = Post::selectFirst(['private'], ['uri-id' => $uri_id, 'uid' => 0]);
	if (!empty($master)) {
		if ((int) $master['private'] === Item::PRIVATE && !Post::exists(['uri-id' => $uri_id, 'uid' => $uid])) {
			return [];
		}
		$source_uid = 0;
	} else {
		// Some posts exist only as per-user copies, with no uid 0
		// master at all (measured in the lab, 2026-12-01, on an
		// API-created followers-only post). The core reaction
		// lists answer 404 for everyone on such posts, but the
		// chip row can do better without giving anything away:
		// fall back to the viewer's own copy, whose rows by
		// definition only contain what was distributed to that
		// viewer. A viewer holding no copy gets nothing.
		if (!Post::exists(['uri-id' => $uri_id, 'uid' => $uid])) {
			return [];
		}
		$source_uid = $uid;
	}

	$rows = DBA::toArray(DBA::select('post-user-view', ['body'], [
		'thr-parent-id' => $uri_id,
		'uid'           => $source_uid,
		'gravity'       => Item::GRAVITY_ACTIVITY,
		'deleted'       => false,
	]));
	$mine = array_flip(custom_emojis_my_reactions($uid, $uri_id));

	$by_body = [];
	foreach ($rows as $row) {
		$body = (string) ($row['body'] ?? '');
		if ($body === '') {
			continue;
		}
		$custom = custom_emojis_parse_reaction_body($body);
		if ($custom !== null) {
			$entry = [
				'key'  => $body,
				'kind' => 'custom',
				'name' => $custom['name'],
				// The emoji's home instance, not the icon's host (the two
				// differ when the instance serves files from a blob host).
				'host' => custom_emojis_reaction_home_host($body) ?: $custom['host'],
				'url'  => $custom['href'],
			];
		} elseif (mb_strlen($body) === 1 && Smilies::isEmojiPost($body)) {
			$entry = [
				'key'   => $body,
				'kind'  => 'unicode',
				'emoji' => $body,
			];
		} else {
			// Verb strings of plain likes/announces and other activities.
			continue;
		}
		if (!isset($by_body[$body])) {
			$entry['count']     = 0;
			$entry['me']        = isset($mine[$body]);
			$by_body[$body]     = $entry;
		}
		$by_body[$body]['count']++;
	}

	$out = array_values($by_body);
	usort($out, fn(array $a, array $b): int => $b['count'] <=> $a['count']);
	return $out;
}

/** This server's custom emojis, in the shape the palette needs. */
function custom_emojis_local_custom(): array
{
	$host = (string) parse_url((string) DI::baseUrl(), PHP_URL_HOST);
	$out  = [];
	foreach (custom_emojis_all() as $row) {
		$out[] = [
			'name'     => ':' . $row['shortcode'] . ':',
			'host'     => $host,
			'url'      => custom_emojis_photo_url($row['photo_rid']),
			'category' => (string) ($row['category'] ?? ''),
		];
	}
	if (empty($out)) {
		foreach (custom_emojis_bundled() as $shortcode => $meta) {
			$out[] = [
				'name'     => ':' . $shortcode . ':',
				'host'     => $host,
				'url'      => (string) DI::baseUrl() . '/addon/custom_emojis/icons/' . $meta['file'],
				'category' => (string) ($meta['category'] ?? ''),
			];
		}
	}
	// Grouped display order: category first (uncategorised last), then name.
	usort($out, function (array $a, array $b): int {
		$ca = $a['category'] === '' ? "\xFF" : $a['category'];
		$cb = $b['category'] === '' ? "\xFF" : $b['category'];
		return [$ca, $a['name']] <=> [$cb, $b['name']];
	});
	return $out;
}

/** Shortcode names (without colons) appearing in a display name. */
function custom_emojis_name_shortcodes(string $name): array
{
	if (!preg_match_all('/:([^:\s]{1,80}):/u', $name, $m)) {
		return [];
	}
	return array_values(array_unique($m[1]));
}

/** A remote icon URL is only ever handed to browsers as an <img src>. */
function custom_emojis_icon_url_ok(string $url): bool
{
	return str_starts_with($url, 'https://') && !preg_match('/[\s"\'<>]/', $url);
}

/**
 * name => icon URL map published by a remote host, cached for an
 * hour: Misskey family (POST /api/emojis, {emojis: [{name, url}]})
 * first, Mastodon family (GET /api/v1/custom_emojis,
 * [{shortcode, url}]) as the fallback. Empty when neither answers.
 */
function custom_emojis_home_emoji_map(string $host): array
{
	if (!preg_match('/^[A-Za-z0-9.-]+$/', $host)) {
		return [];
	}
	$key    = 'custom_emojis:home_emojis:' . $host;
	$cached = DI::cache()->get($key);
	if (is_array($cached)) {
		return $cached;
	}

	$map = [];
	try {
		$response = DI::httpClient()->post('https://' . $host . '/api/emojis', '{}', ['Content-Type' => 'application/json'], 10);
		$data     = json_decode($response->getBodyString(), true);
		if (isset($data['emojis']) && is_array($data['emojis'])) {
			foreach ($data['emojis'] as $entry) {
				if (is_array($entry) && !empty($entry['name']) && !empty($entry['url'])) {
					$map[(string) $entry['name']] = (string) $entry['url'];
				}
			}
		}
	} catch (\Throwable $e) {
		$map = [];
	}

	if (empty($map)) {
		try {
			$response = DI::httpClient()->get('https://' . $host . '/api/v1/custom_emojis', HttpClientAccept::JSON, [HttpClientOptions::TIMEOUT => 10]);
			$data     = json_decode($response->getBodyString(), true);
			if (is_array($data)) {
				foreach ($data as $entry) {
					if (is_array($entry) && !empty($entry['shortcode'])) {
						$url = (string) ($entry['url'] ?? $entry['static_url'] ?? '');
						if ($url !== '') {
							$map[(string) $entry['shortcode']] = $url;
						}
					}
				}
			}
		} catch (\Throwable $e) {
			$map = [];
		}
	}

	foreach ($map as $name => $url) {
		if (!custom_emojis_icon_url_ok($url)) {
			unset($map[$name]);
		}
	}

	DI::cache()->set($key, $map, Duration::HOUR);
	return $map;
}

/**
 * shortcode => icon URL for every shortcode in one contact's display
 * name that can be resolved: this server's registry first (remote
 * names keep their underscores, so the underscore-stripped form is
 * tried too), then the contact's home instance list. Unresolvable
 * shortcodes are simply absent — the caller leaves them as text.
 */
function custom_emojis_name_emoji_map(array $contact): array
{
	$codes = custom_emojis_name_shortcodes((string) ($contact['name'] ?? ''));
	if (empty($codes)) {
		return [];
	}

	$out   = [];
	$local = [];
	foreach (custom_emojis_local_custom() as $entry) {
		$local[trim($entry['name'], ':')] = $entry['url'];
	}
	foreach ($codes as $code) {
		if (isset($local[$code])) {
			$out[$code] = $local[$code];
		} elseif (isset($local[str_replace('_', '', $code)])) {
			$out[$code] = $local[str_replace('_', '', $code)];
		}
	}

	$missing = array_diff($codes, array_keys($out));
	if (!empty($missing)) {
		$host = '';
		if (!empty($contact['addr']) && str_contains((string) $contact['addr'], '@')) {
			$host = (string) substr(strrchr((string) $contact['addr'], '@'), 1);
		}
		$url_host = (string) parse_url((string) ($contact['url'] ?? ''), PHP_URL_HOST);
		if ($url_host !== '') {
			$host = $url_host;
		}
		if ($host !== '') {
			$remote = custom_emojis_home_emoji_map($host);
			foreach ($missing as $code) {
				if (isset($remote[$code])) {
					$out[$code] = $remote[$code];
				}
			}
		}
	}

	return $out;
}

/**
 * GET /custom_emojis/api/name_emojis?contacts=1,2&posts=3,4 (any login)
 *
 * Returns, per requested contact and per requested post (author and
 * owner separately), the stored display name plus the resolvable
 * shortcode => icon URL map for it. Ids are capped at 60 per kind;
 * unknown ids are skipped. Nothing is taken from the client but ids:
 * names and home hosts come from this server's own contact records.
 */
function custom_emojis_api_name_emojis(int $uid)
{
	$parse_ids = function (string $raw): array {
		$ids = [];
		foreach (explode(',', $raw) as $part) {
			$id = (int) trim($part);
			if ($id > 0) {
				$ids[] = $id;
			}
		}
		return array_slice(array_values(array_unique($ids)), 0, 60);
	};
	$shape = function (array $contact): array {
		return [
			'name'   => (string) $contact['name'],
			'emojis' => custom_emojis_name_emoji_map($contact),
		];
	};

	$contacts = [];
	foreach ($parse_ids((string) ($_GET['contacts'] ?? '')) as $cid) {
		$contact = DBA::selectFirst('contact', ['name', 'url', 'addr'], ['id' => $cid]);
		if ($contact) {
			$contacts[$cid] = $shape($contact);
		}
	}

	$posts = [];
	foreach ($parse_ids((string) ($_GET['posts'] ?? '')) as $uri_id) {
		// Public posts fetched for a contact live in the view under
		// uid 0, not under the viewer's uid — accept either copy
		// (the viewer's own row first when both exist).
		$post = DBA::selectFirst('post-user-view', ['author-id', 'owner-id'], ['uri-id' => $uri_id, 'uid' => [0, $uid]], ['order' => ['uid' => true]]);
		if (!$post) {
			continue;
		}
		$entry = [];
		foreach (['author' => 'author-id', 'owner' => 'owner-id'] as $role => $field) {
			$cid = (int) ($post[$field] ?? 0);
			if ($cid <= 0 || isset($entry[$role])) {
				continue;
			}
			$contact = DBA::selectFirst('contact', ['name', 'url', 'addr'], ['id' => $cid]);
			if ($contact) {
				$entry[$role] = $shape($contact);
			}
		}
		if (!empty($entry)) {
			$posts[$uri_id] = $entry;
		}
	}

	custom_emojis_json(200, [
		'contacts' => $contacts ?: new \stdClass(),
		'posts'    => $posts ?: new \stdClass(),
	]);
}

/**
 * Resolves a custom emoji (name ":name:", home host) to the exact body
 * string to store for a reaction on the given post — or null when it
 * cannot be used. Client-supplied URLs are never trusted: the icon URL
 * comes either from a reaction already present on this post
 * (ride-along: reuse its stored body verbatim) or from this server's
 * own emoji registry when the host is this server.
 */
function custom_emojis_resolve_custom_body(int $uri_id, string $name, string $host): ?string
{
	if (!preg_match('/^:[A-Za-z0-9_]+:$/', $name) || $host === '') {
		return null;
	}

	$rows = DBA::toArray(DBA::select('post-view', ['body'], [
		'thr-parent-id' => $uri_id,
		'gravity'       => Item::GRAVITY_ACTIVITY,
		'deleted'       => false,
	]));
	foreach ($rows as $row) {
		$stored = (string) ($row['body'] ?? '');
		$parsed = custom_emojis_parse_reaction_body($stored);
		if ($parsed !== null && $parsed['name'] === $name
			&& (strcasecmp($parsed['host'], $host) === 0 || strcasecmp(custom_emojis_reaction_home_host($stored), $host) === 0)
		) {
			return $stored;
		}
	}

	// Fall back to the local registry by name, whatever host the
	// caller supplied. The picker's "recently used" entries keep the
	// host of wherever the emoji was first picked — for an emoji that
	// arrived from another server that is the foreign home host, even
	// when the same name has since been registered locally (the local
	// copy is that very image). Without this, such an entry can never
	// resolve on a post where the emoji has not arrived yet, and the
	// click fails silently (the JS swallows the 422).
	foreach (custom_emojis_local_custom() as $emoji) {
		if ($emoji['name'] === $name) {
			return '[emoji=' . $emoji['url'] . ']' . $name . '[/emoji]';
		}
	}

	return null;
}

/** Adds the reaction when absent, removes it when present. */
function custom_emojis_toggle_reaction(int $uid, int $uri_id, string $body)
{
	$item = Post::selectOriginalForUser($uid, [], ['uri-id' => $uri_id, 'uid' => [$uid, 0]]);
	if (empty($item)) {
		throw new ForbiddenException();
	}

	$verb = in_array($body, custom_emojis_my_reactions($uid, $uri_id), true) ? 'unemojireact' : 'emojireact';
	Item::performActivity((int) $item['id'], $verb, $uid, null, null, null, null, $body);
}

function custom_emojis_react_content(int $uri_id): string
{
	$uid = (int) (DI::userSession()->getLocalUserId() ?: 0);
	if ($uid <= 0) {
		throw new ForbiddenException();
	}

	$item = Post::selectOriginalForUser($uid, [], ['uri-id' => $uri_id, 'uid' => [$uid, 0]]);
	if (empty($item)) {
		return '<p>' . DI::l10n()->t('Post not found.') . '</p>';
	}

	$summary = custom_emojis_reaction_summary($uid, $uri_id);
	$mine    = custom_emojis_my_reactions($uid, $uri_id);

	$excerpt = trim(strip_tags(\Friendica\Content\Text\BBCode::convert($item['body'] ?? '')));
	if (mb_strlen($excerpt) > 200) {
		$excerpt = mb_substr($excerpt, 0, 200) . '…';
	}

	$o  = '<h2>' . DI::l10n()->t('Emoji reaction') . '</h2>';
	$o .= '<p><strong>' . htmlspecialchars($item['author-name'] ?? '', ENT_QUOTES) . '</strong></p>';
	$o .= '<p>' . nl2br(htmlspecialchars($excerpt, ENT_QUOTES)) . '</p>';
	$o .= '<p><a href="' . htmlspecialchars($item['plink'] ?? '', ENT_QUOTES) . '">' . DI::l10n()->t('Back to the post') . '</a></p>';

	if (!empty($summary)) {
		$o .= '<p>' . DI::l10n()->t('Current reactions:') . ' ';
		foreach ($summary as $entry) {
			if ($entry['kind'] === 'custom') {
				$o .= '<img src="' . htmlspecialchars($entry['url'], ENT_QUOTES) . '" alt="' . htmlspecialchars($entry['name'], ENT_QUOTES) . '" title="' . htmlspecialchars($entry['name'] . '@' . $entry['host'], ENT_QUOTES) . '" style="width:26px;height:26px;vertical-align:middle"> ×' . $entry['count'] . ' &nbsp;';
			} else {
				$o .= '<span style="font-size:1.3em">' . $entry['emoji'] . '</span> ×' . $entry['count'] . ' &nbsp;';
			}
		}
		$o .= '</p>';
	}

	$o .= '<form method="post" action="' . DI::baseUrl() . '/custom_emojis/react/' . $uri_id . '">';
	$o .= '<input type="hidden" name="form_security_token" value="' . BaseModule::getFormSecurityToken() . '">';
	$o .= '<p>' . DI::l10n()->t('Pick an emoji to add your reaction. Picking one you already used removes it.') . '</p>';
	$o .= '<div id="custom-recent"></div>';
	foreach (custom_emojis_reaction_palette_groups() as $group) {
		$o .= '<p style="margin:10px 0 2px;color:#8a97a0;font-size:12px">' . htmlspecialchars($group['label'], ENT_QUOTES) . '</p><p style="margin:0">';
		foreach ($group['emojis'] as $emoji) {
			$is_mine = in_array($emoji, $mine);
			// One single style attribute (a duplicate style attribute is
			// dropped by browsers, which hid the active outline in 1.1.0).
			$style = 'font-size:1.8em;border:none;cursor:pointer;padding:2px 4px;background:' . ($is_mine ? '#d8f3e3;outline:3px solid #7bc7a5;border-radius:8px' : 'none');
			$title = $is_mine ? ' title="' . DI::l10n()->t('Click to remove') . '"' : '';
			$o .= '<button type="submit" name="emoji" value="' . $emoji . '" style="' . $style . '"' . $title . '>' . $emoji . '</button> ';
		}
		$o .= '</p>';
	}

	// Custom emojis: this server's registry (grouped by category) plus
	// the remote ones that already arrived on this post (ride-along).
	// Buttons submit "name@host"; the server resolves the icon URL
	// itself.
	$render_custom = function (array $emoji) use ($uri_id, $mine): string {
		$value    = $emoji['name'] . '@' . $emoji['host'];
		$resolved = custom_emojis_resolve_custom_body($uri_id, $emoji['name'], $emoji['host']);
		$is_mine  = $resolved !== null && in_array($resolved, $mine, true);
		$style    = 'border:none;cursor:pointer;padding:2px 4px;background:' . ($is_mine ? '#d8f3e3;outline:3px solid #7bc7a5;border-radius:8px' : 'none');
		$title    = ' title="' . htmlspecialchars($value, ENT_QUOTES) . ($is_mine ? ' — ' . DI::l10n()->t('Click to remove') : '') . '"';
		return '<button type="submit" name="custom" value="' . htmlspecialchars($value, ENT_QUOTES) . '" style="' . $style . '"' . $title . '><img src="' . htmlspecialchars($emoji['url'], ENT_QUOTES) . '" alt="' . htmlspecialchars($emoji['name'], ENT_QUOTES) . '" style="width:30px;height:30px;vertical-align:middle"></button> ';
	};

	$local_keys = [];
	$last_category = null;
	foreach (custom_emojis_local_custom() as $emoji) {
		$local_keys[$emoji['name'] . '@' . $emoji['host']] = true;
		$category = (string) ($emoji['category'] ?? '');
		if ($category !== $last_category) {
			if ($last_category !== null) {
				$o .= '</p>';
			}
			$o .= '<p style="margin:10px 0 2px;color:#8a97a0;font-size:12px">' . htmlspecialchars($category === '' ? DI::l10n()->t('Custom emojis') : $category, ENT_QUOTES) . '</p><p style="margin:0">';
			$last_category = $category;
		}
		$o .= $render_custom($emoji);
	}
	if ($last_category !== null) {
		$o .= '</p>';
	}

	$remote_buttons = [];
	foreach ($summary as $entry) {
		if ($entry['kind'] === 'custom' && !isset($local_keys[$entry['name'] . '@' . $entry['host']])) {
			$remote_buttons[$entry['name'] . '@' . $entry['host']] = $entry;
		}
	}
	if (!empty($remote_buttons)) {
		$o .= '<p style="margin:10px 0 2px;color:#8a97a0;font-size:12px">' . DI::l10n()->t('From other servers') . '</p><p style="margin:0">';
		foreach ($remote_buttons as $emoji) {
			$o .= $render_custom($emoji);
		}
		$o .= '</p>';
	}
	$o .= '</form>';

	$o .= <<<'HTML'
<script>
(function () {
	try {
		var list = JSON.parse(localStorage.getItem('custom-emoji-recent') || '[]');
		var box = document.getElementById('custom-recent');
		if (box && list.length) {
			var label = document.createElement('p');
			label.style.cssText = 'margin:10px 0 2px;color:#8a97a0;font-size:12px';
			label.textContent = '最近使った';
			box.appendChild(label);
			var p = document.createElement('p');
			p.style.margin = '0';
			list.forEach(function (e) {
				var b = document.createElement('button');
				b.type = 'submit';
				if (e.kind === 'custom') {
					b.name = 'custom';
					b.value = e.name + '@' + e.host;
					b.style.cssText = 'border:none;background:none;cursor:pointer;padding:2px 4px';
					var img = document.createElement('img');
					img.src = e.url;
					img.alt = e.name;
					img.style.cssText = 'width:30px;height:30px;vertical-align:middle';
					img.onerror = function () {
						b.style.display = 'none';
						var kept = list.filter(function (x) { return x !== e; });
						try { localStorage.setItem('custom-emoji-recent', JSON.stringify(kept)); } catch (e2) {}
					};
					b.appendChild(img);
				} else {
					b.name = 'emoji';
					b.value = e.emoji;
					b.textContent = e.emoji;
					b.style.cssText = 'font-size:1.8em;border:none;background:none;cursor:pointer;padding:2px 4px';
				}
				p.appendChild(b);
			});
			box.appendChild(p);
		}
		document.querySelectorAll('button[name="emoji"],button[name="custom"]').forEach(function (b) {
			b.addEventListener('click', function () {
				var entry;
				if (b.name === 'custom') {
					var at = b.value.lastIndexOf('@');
					var img = b.querySelector('img');
					entry = {kind: 'custom', name: b.value.slice(0, at), host: b.value.slice(at + 1), url: img ? img.src : ''};
				} else {
					entry = {kind: 'unicode', emoji: b.value};
				}
				var key = entry.kind === 'custom' ? 'c:' + entry.name + '@' + entry.host : 'u:' + entry.emoji;
				var l = list.filter(function (x) { return (x.kind === 'custom' ? 'c:' + x.name + '@' + x.host : 'u:' + x.emoji) !== key; });
				l.unshift(entry);
				try { localStorage.setItem('custom-emoji-recent', JSON.stringify(l.slice(0, 10))); } catch (e2) {}
			});
		});
	} catch (e) {}
})();
</script>
HTML;
	return $o;
}

function custom_emojis_react_post(int $uri_id)
{
	$uid = (int) (DI::userSession()->getLocalUserId() ?: 0);
	if ($uid <= 0) {
		throw new ForbiddenException();
	}
	if (!BaseModule::checkFormSecurityToken()) {
		throw new ForbiddenException('Invalid form security token');
	}

	$body = null;
	if (!empty($_POST['custom'])) {
		// "name@host" of a custom emoji; the icon URL is resolved
		// server-side, never taken from the request.
		$parts = explode('@', (string) $_POST['custom']);
		if (count($parts) === 2) {
			$body = custom_emojis_resolve_custom_body($uri_id, $parts[0], $parts[1]);
		}
	} else {
		$emoji = (string) ($_POST['emoji'] ?? '');
		if (mb_strlen($emoji) === 1 && Smilies::isEmojiPost($emoji)) {
			$body = $emoji;
		}
	}
	if ($body === null) {
		DI::sysmsg()->addNotice(DI::l10n()->t('That emoji cannot be used as a reaction.'));
		DI::baseUrl()->redirect('custom_emojis/react/' . $uri_id);
	}

	custom_emojis_toggle_reaction($uid, $uri_id, $body);

	DI::baseUrl()->redirect('custom_emojis/react/' . $uri_id);
}

/*
 * Management module (/custom_emojis) + addon API (/custom_emojis/api/...)
 */

function custom_emojis_module()
{
}

function custom_emojis_init()
{
	$argv = DI::args()->getArgv();
	if (count($argv) > 1 && $argv[1] === 'api') {
		custom_emojis_api_dispatch($argv);
		exit;
	}
}

function custom_emojis_post()
{
	$argv = DI::args()->getArgv();
	if (($argv[1] ?? '') === 'react') {
		custom_emojis_react_post((int) ($argv[2] ?? 0));
	}
}


/*
 * Strings used by custom_emojis.js, translated server-side and embedded in
 * the management page as a JSON dictionary (data-i18n attribute).
 * Placeholders (%s/%d) are substituted in JS.
 */
function custom_emojis_i18n_dict(): array
{
	$dict = [];
	foreach ([
		'Icon', 'Edit', 'Replace image', 'Delete', 'Save', 'Import', 'Registered', 'Delete :%s: ? It will no longer be available in new posts.', 'No ride-along reactions yet.', 'Name', 'Home', 'Uses', 'Last used (UTC)', 'Becomes', 'category: %s', 'Added :%s:', 'Deleted :%s:', 'Saved :%s:', 'Image replaced for :%s:', 'Imported :%s:', 'Importing categories from %s …', 'Categories from %s: %d matched, %d updated',
	] as $msgid) {
		$dict[$msgid] = DI::l10n()->t($msgid);
	}
	return $dict;
}

function custom_emojis_content(): string
{
	$argv = DI::args()->getArgv();
	if (($argv[1] ?? '') === 'react') {
		return custom_emojis_react_content((int) ($argv[2] ?? 0));
	}

	$uid = (int) (DI::userSession()->getLocalUserId() ?: 0);
	if (!custom_emojis_is_manager($uid)) {
		// No login form, no hint, no menu entry: a bare 403 for everyone
		// who is not a site admin or a designated emoji manager.
		throw new ForbiddenException();
	}

	$t = Renderer::getMarkupTemplate('manage.tpl', 'addon/custom_emojis/');
	return Renderer::replaceMacros($t, [
		'$title'    => DI::l10n()->t('Custom emoji management'),
		'$baseurl'  => (string) DI::baseUrl(),
		'$api'      => (string) DI::baseUrl() . '/custom_emojis/api',
		'$warning'  => DI::l10n()->t('Shortcodes cannot be renamed (renaming is delete + add). Deleting an emoji removes it for new posts; posts that already exist keep the rendering from when they were posted, because Friendica bakes post HTML at creation time (measured 2026-11-11).'),
		'$t_add_emoji' => DI::l10n()->t('Add emoji'),
		'$t_shortcode_hint' => DI::l10n()->t('Shortcode (alphanumeric only, no underscores)'),
		'$t_category' => DI::l10n()->t('Category'),
		'$t_license_author' => DI::l10n()->t('License / author note'),
		'$t_note' => DI::l10n()->t('Note'),
		'$t_image_hint' => DI::l10n()->t('Image (png/gif/webp, max 1 MB)'),
		'$t_import_categories_title' => DI::l10n()->t('Import categories from a Misskey-family server'),
		'$t_host_hint' => DI::l10n()->t('Host (its /api/emojis categories are adopted for matching shortcodes)'),
		'$t_import_categories' => DI::l10n()->t('Import categories'),
		'$t_import_ainori_title' => DI::l10n()->t('Import from ride-along reactions'),
		'$t_import_ainori_text' => DI::l10n()->t('Custom emojis that users of this server recently reacted with (ride-along). Importing downloads the icon into this server\'s storage and registers it here; underscores are stripped from the name because they break federation naming.'),
		'$t_loading' => DI::l10n()->t('Loading…'),
		'$t_registered_emojis' => DI::l10n()->t('Registered emojis'),
		'$t_icon' => DI::l10n()->t('Icon'),
		'$t_shortcode' => DI::l10n()->t('Shortcode'),
		'$t_license' => DI::l10n()->t('License'),
		'$t_actions' => DI::l10n()->t('Actions'),
		'$t_recent_changes' => DI::l10n()->t('Recent changes'),
		'$t_date_utc' => DI::l10n()->t('Date (UTC)'),
		'$t_user' => DI::l10n()->t('User'),
		'$t_action' => DI::l10n()->t('Action'),
		'$t_emoji' => DI::l10n()->t('Emoji'),
		'$t_detail' => DI::l10n()->t('Detail'),
		'$i18n' => htmlspecialchars(json_encode(custom_emojis_i18n_dict(), JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'),
	]);
}

/*
 * API layer — the single place where the ACL is enforced.
 *
 *   GET    /custom_emojis/api/me               who am I / may I manage
 *   GET    /custom_emojis/api/emojis           list
 *   POST   /custom_emojis/api/emojis           create (multipart: image + fields)
 *   GET    /custom_emojis/api/emojis/{id}      single emoji
 *   PUT    /custom_emojis/api/emojis/{id}      update metadata (JSON or form)
 *   POST   /custom_emojis/api/emojis/{id}/image  replace image (multipart)
 *   DELETE /custom_emojis/api/emojis/{id}      delete
 *   GET    /custom_emojis/api/log              recent operation log
 *   POST   /custom_emojis/api/import_categories  adopt categories from a Misskey-family host's /api/emojis
 *   GET    /custom_emojis/api/ainori           ride-along emojis local users recently reacted with (max 100)
 *   POST   /custom_emojis/api/import_ainori    register one ride-along emoji (JSON: name, host)
 *   GET    /custom_emojis/api/reactions/{id}   reaction summary (any login)
 *   POST   /custom_emojis/api/react            toggle a reaction (any login)
 *   GET    /custom_emojis/api/palette          compose-picker data (any login)
 *   GET    /custom_emojis/api/name_emojis      display-name emoji resolution (any login)
 */

function custom_emojis_api_dispatch(array $argv)
{
	$uid = (int) (DI::userSession()->getLocalUserId() ?: 0);

	$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

	// Lightweight CSRF guard for state-changing calls (see header note).
	if (in_array($method, ['POST', 'PUT', 'DELETE'], true) && empty($_SERVER['HTTP_X_CUSTOM_EMOJIS'])) {
		custom_emojis_json(400, ['error' => 'missing X-Custom-Emojis header']);
	}

	$resource = $argv[2] ?? '';

	// Compose-picker data: every logged-in user, not just managers.
	if ($resource === 'palette' && $method === 'GET') {
		if ($uid <= 0) {
			custom_emojis_json(401, ['error' => 'login required']);
		}
		custom_emojis_json(200, [
			'palette_groups' => custom_emojis_reaction_palette_groups(),
			'local_custom'   => custom_emojis_local_custom(),
		]);
	}

	// Display-name emoji resolution: every logged-in user.
	if ($resource === 'name_emojis' && $method === 'GET') {
		if ($uid <= 0) {
			custom_emojis_json(401, ['error' => 'login required']);
		}
		custom_emojis_api_name_emojis($uid);
	}

	// Reaction endpoints: every logged-in user, not just emoji managers.
	if ($resource === 'reactions' || $resource === 'react') {
		if ($uid <= 0) {
			custom_emojis_json(401, ['error' => 'login required']);
		}
		custom_emojis_api_reactions($uid, $method, $argv);
	}

	if (!custom_emojis_is_manager($uid)) {
		custom_emojis_json($uid <= 0 ? 401 : 403, ['error' => 'not an emoji manager']);
	}
	$id       = isset($argv[3]) ? (int) $argv[3] : 0;
	$sub      = $argv[4] ?? '';

	if ($resource === 'me' && $method === 'GET') {
		custom_emojis_json(200, [
			'uid'        => $uid,
			'is_admin'   => DI::userSession()->isSiteAdmin(),
			'is_manager' => true,
		]);
	}

	if ($resource === 'log' && $method === 'GET') {
		$rows = DBA::toArray(DBA::select('custom_emojis_log', [], [], ['order' => ['id' => true], 'limit' => 100]));
		custom_emojis_json(200, ['log' => $rows]);
	}

	if ($resource === 'import_categories' && $method === 'POST') {
		custom_emojis_api_import_categories($uid);
	}

	if ($resource === 'ainori' && $method === 'GET') {
		custom_emojis_json(200, ['ainori' => custom_emojis_ainori_candidates()]);
	}

	if ($resource === 'import_ainori' && $method === 'POST') {
		custom_emojis_api_import_ainori($uid);
	}

	if ($resource === 'emojis') {
		if ($method === 'GET' && $id <= 0) {
			$out = [];
			foreach (custom_emojis_all() as $row) {
				$out[] = custom_emojis_api_row($row);
			}
			custom_emojis_json(200, ['emojis' => $out]);
		}

		if ($method === 'POST' && $id <= 0) {
			custom_emojis_api_create($uid);
		}

		if ($id > 0) {
			$row = custom_emojis_by_id($id);
			if ($row === null) {
				custom_emojis_json(404, ['error' => 'emoji not found']);
			}

			if ($method === 'GET') {
				custom_emojis_json(200, ['emoji' => custom_emojis_api_row($row)]);
			}

			if ($method === 'PUT') {
				custom_emojis_api_update($uid, $row);
			}

			if ($method === 'POST' && $sub === 'image') {
				custom_emojis_api_replace_image($uid, $row);
			}

			if ($method === 'DELETE') {
				custom_emojis_api_delete($uid, $row);
			}
		}
	}

	custom_emojis_json(404, ['error' => 'no such route']);
}

/**
 * Reaction endpoints (login-only ACL, handled before the manager gate):
 *
 *   GET  /custom_emojis/api/reactions/{uri-id}  summary + palette data
 *   POST /custom_emojis/api/react               toggle one reaction
 *        JSON: {uri_id, kind: "unicode", emoji}
 *              {uri_id, kind: "custom", name: ":name:", host}
 *        Both return the post's fresh summary in the GET shape.
 */
function custom_emojis_api_reactions(int $uid, string $method, array $argv)
{
	if ($method === 'GET' && ($argv[2] ?? '') === 'reactions') {
		$uri_id = (int) ($argv[3] ?? 0);
		if ($uri_id <= 0) {
			custom_emojis_json(400, ['error' => 'missing uri-id']);
		}
		custom_emojis_json(200, [
			'uri_id'          => $uri_id,
			'reactions'       => custom_emojis_reaction_summary($uid, $uri_id),
			'palette_unicode' => custom_emojis_reaction_palette(),
			'palette_groups'  => custom_emojis_reaction_palette_groups(),
			'local_custom'    => custom_emojis_local_custom(),
		]);
	}

	if ($method === 'POST' && ($argv[2] ?? '') === 'react') {
		$input  = custom_emojis_api_input();
		$uri_id = (int) ($input['uri_id'] ?? 0);
		if ($uri_id <= 0) {
			custom_emojis_json(400, ['error' => 'missing uri_id']);
		}

		$body = null;
		if (($input['kind'] ?? '') === 'unicode') {
			$emoji = (string) ($input['emoji'] ?? '');
			if (mb_strlen($emoji) === 1 && Smilies::isEmojiPost($emoji)) {
				$body = $emoji;
			}
		} elseif (($input['kind'] ?? '') === 'custom') {
			$body = custom_emojis_resolve_custom_body($uri_id, (string) ($input['name'] ?? ''), (string) ($input['host'] ?? ''));
		}
		if ($body === null) {
			custom_emojis_json(422, ['error' => 'that emoji cannot be used as a reaction here']);
		}

		try {
			custom_emojis_toggle_reaction($uid, $uri_id, $body);
		} catch (ForbiddenException $e) {
			custom_emojis_json(403, ['error' => 'post not found or not visible']);
		}

		custom_emojis_json(200, [
			'uri_id'          => $uri_id,
			'reactions'       => custom_emojis_reaction_summary($uid, $uri_id),
			'palette_unicode' => custom_emojis_reaction_palette(),
			'palette_groups'  => custom_emojis_reaction_palette_groups(),
			'local_custom'    => custom_emojis_local_custom(),
		]);
	}

	custom_emojis_json(404, ['error' => 'no such route']);
}

/**
 * Imports emoji categories from a Misskey-family server.
 *
 * Categories do not travel in ActivityPub Emoji tags, but Misskey and
 * its forks publish them in the public /api/emojis list. Each registry
 * emoji whose shortcode matches a remote name — exactly, or after
 * removing underscores from the remote name (this server forbids
 * underscores in shortcodes, so imported emojis were renamed) — adopts
 * the remote category when it differs from the stored one.
 */
function custom_emojis_api_import_categories(int $uid)
{
	$input = custom_emojis_api_input();
	$host  = trim((string) ($input['host'] ?? ''));
	if (!preg_match('/^[A-Za-z0-9.-]+$/', $host)) {
		custom_emojis_json(422, ['error' => 'invalid host']);
	}

	try {
		$response = DI::httpClient()->post('https://' . $host . '/api/emojis', '{}', ['Content-Type' => 'application/json'], 15);
		$data     = json_decode($response->getBodyString(), true);
	} catch (\Throwable $e) {
		custom_emojis_json(502, ['error' => 'fetch failed']);
	}

	$remote = $data['emojis'] ?? null;
	if (!is_array($remote)) {
		custom_emojis_json(502, ['error' => 'unexpected response from ' . $host]);
	}

	$by_name = [];
	foreach ($remote as $entry) {
		if (!is_array($entry) || empty($entry['name'])) {
			continue;
		}
		$category = (string) ($entry['category'] ?? '');
		if ($category === '') {
			continue;
		}
		$by_name[(string) $entry['name']]                          = $category;
		$by_name[str_replace('_', '', (string) $entry['name'])] = $category;
	}

	$matched = 0;
	$updated = [];
	foreach (custom_emojis_all() as $row) {
		$category = $by_name[$row['shortcode']] ?? null;
		if ($category === null) {
			continue;
		}
		$matched++;
		// Local settings win: adopt the remote category only when the
		// local one is empty, or when it is the same word in different
		// casing (then normalise to the remote spelling).
		$adopt = ($row['category'] === '')
			|| (mb_strtolower((string) $row['category']) === mb_strtolower($category) && $category !== $row['category']);
		if ($adopt) {
			DBA::update('custom_emojis', ['category' => $category, 'updated' => DateTimeFormat::utcNow()], ['id' => $row['id']]);
			$updated[] = $row['shortcode'];
		}
	}

	if (!empty($updated)) {
		custom_emojis_log($uid, 'category_import', '', 'from ' . $host . ': ' . implode(', ', $updated));
	}

	custom_emojis_json(200, [
		'host'          => $host,
		'remote_emojis' => count($remote),
		'matched'       => $matched,
		'updated'       => $updated,
	]);
}

/**
 * Custom emojis that THIS server's users have used as ride-along
 * (ainori) reactions, most recent first, at most 100 distinct ones.
 *
 * A ride-along reaction body carries the emoji's name and its
 * original icon URL, so everything needed is already stored on this
 * server; nothing here trusts client input. Reactions by remote
 * users are not listed — their emojis are their own servers'
 * business; this list is what local users actually reached for.
 *
 * Entries: {name (with colons), host (home instance), url (icon),
 * uses, last_used, shortcode (registry candidate: non-alphanumerics,
 * including underscores, stripped), registered, error, category
 * (suggested from the closest name family, '' when none applies)}
 */
function custom_emojis_ainori_candidates(): array
{
	$base = (string) DI::baseUrl();
	$rows = DBA::toArray(DBA::p(
		"SELECT `body`, `created` FROM `post-user-view`
		 WHERE `uid` = 0 AND `gravity` = ? AND `deleted` = 0
		   AND `body` LIKE '[emoji=%' AND `author-link` LIKE ?
		 ORDER BY `created` DESC LIMIT 1000",
		Item::GRAVITY_ACTIVITY, $base . '/%'
	));

	$registered = [];
	foreach (custom_emojis_all() as $row) {
		$registered[$row['shortcode']] = true;
	}

	$by_key = [];
	foreach ($rows as $row) {
		$custom = custom_emojis_parse_reaction_body((string) $row['body']);
		if ($custom === null) {
			continue;
		}
		$host = custom_emojis_reaction_home_host((string) $row['body']) ?: $custom['host'];
		$key  = $custom['name'] . '@' . $host;
		if (!isset($by_key[$key])) {
			$shortcode           = (string) preg_replace('/[^A-Za-z0-9]/', '', trim($custom['name'], ':'));
			$entry               = [
				'name'       => $custom['name'],
				'host'       => $host,
				'url'        => $custom['href'],
				'uses'       => 0,
				'last_used'  => (string) $row['created'],
				'shortcode'  => $shortcode,
				'registered' => isset($registered[$shortcode]),
				'error'      => null,
			];
			if (!$entry['registered']) {
				$entry['error']    = $shortcode === '' ? 'no usable shortcode in the name' : custom_emojis_validate_shortcode($shortcode, 0);
				// Defence in depth (audit F-1): the icon URL comes from a
				// remote server's reaction. A URL carrying quotes, spaces
				// or angle brackets is not a usable icon URL — refuse it
				// here so it can neither be rendered nor imported, even
				// if a future display path forgets to escape it.
				if ($entry['error'] === null && preg_match('/[\s"\'<>]/', $entry['url'])) {
					$entry['error'] = 'icon URL contains characters that cannot be used safely';
				}
				$entry['category'] = custom_emojis_suggest_category($shortcode);
			} else {
				$entry['category'] = '';
			}
			$by_key[$key] = $entry;
		}
		$by_key[$key]['uses']++;
	}

	$out = array_values($by_key);
	usort($out, fn(array $a, array $b): int => strcmp($b['last_used'], $a['last_used']));
	return array_slice($out, 0, 100);
}

/**
 * Suggests a category for a new shortcode from the registry's own
 * naming families: the existing categorised emoji with the longest
 * common prefix (at least 4 characters — a family stem like "blob"
 * or "blobcat") lends its category. When the longest prefix is
 * shared by emojis of different categories the suggestion is empty:
 * an ambiguous family is left for the manager to decide. Manual
 * registration is unaffected — this only fills the import default.
 */
function custom_emojis_suggest_category(string $shortcode): string
{
	$best_len = 3; // a match must beat this, i.e. share 4+ characters
	$best     = [];
	foreach (custom_emojis_all() as $row) {
		$category = (string) ($row['category'] ?? '');
		if ($category === '' || $row['shortcode'] === $shortcode) {
			continue;
		}
		$len = 0;
		$max = min(strlen($shortcode), strlen($row['shortcode']));
		while ($len < $max && $shortcode[$len] === $row['shortcode'][$len]) {
			$len++;
		}
		if ($len > $best_len) {
			$best_len = $len;
			$best     = [$category];
		} elseif ($len === $best_len && $len > 3) {
			$best[] = $category;
		}
	}
	$best = array_unique($best);
	return count($best) === 1 ? (string) $best[0] : '';
}

/**
 * Imports one ride-along emoji into the registry. The icon is
 * downloaded from the URL stored in an existing reaction item —
 * never from client input, which only names the emoji and its home
 * host — stored in Photo storage like an uploaded emoji, and
 * registered under the stripped shortcode (underscores break
 * federation naming). Provenance goes into the note field.
 */
function custom_emojis_api_import_ainori(int $uid)
{
	$input = custom_emojis_api_input();
	$name  = (string) ($input['name'] ?? '');
	$host  = (string) ($input['host'] ?? '');

	$found = null;
	foreach (custom_emojis_ainori_candidates() as $candidate) {
		if ($candidate['name'] === $name && $candidate['host'] === $host) {
			$found = $candidate;
			break;
		}
	}
	if ($found === null) {
		custom_emojis_json(404, ['error' => 'no such ride-along emoji in recent reactions']);
	}
	if ($found['registered']) {
		custom_emojis_json(409, ['error' => 'already registered as :' . $found['shortcode'] . ':']);
	}
	if ($found['error'] !== null) {
		custom_emojis_json(422, ['error' => $found['error']]);
	}

	$url = $found['url'];
	if (!str_starts_with($url, 'https://')) {
		custom_emojis_json(422, ['error' => 'icon URL is not https']);
	}
	if (preg_match('/[\s"\'<>]/', $url)) {
		custom_emojis_json(422, ['error' => 'icon URL contains characters that cannot be used safely']);
	}

	try {
		$response = DI::httpClient()->get($url, HttpClientAccept::IMAGE, [HttpClientOptions::TIMEOUT => 15]);
		$data     = $response->getBodyString();
		$headers  = $response->getHeader('Content-Type');
		$mime     = is_array($headers) ? (string) ($headers[0] ?? '') : (string) $headers;
	} catch (\Throwable $e) {
		custom_emojis_json(502, ['error' => 'icon download failed']);
	}

	if (strlen($data) > CUSTOM_EMOJIS_MAX_BYTES) {
		custom_emojis_json(422, ['error' => 'image is too large (max 1 MB)']);
	}

	$filename = basename((string) parse_url($url, PHP_URL_PATH)) ?: 'emoji.png';
	$rid      = custom_emojis_store_image($data, $mime, $filename, $uid);
	if ($rid === null) {
		custom_emojis_json(422, ['error' => 'image could not be stored (png/gif/webp only)']);
	}

	$category = custom_emojis_suggest_category($found['shortcode']);
	$now      = DateTimeFormat::utcNow();
	DBA::insert('custom_emojis', [
		'shortcode'  => $found['shortcode'],
		'photo_rid'  => $rid,
		'category'   => $category,
		'license'    => '',
		'note'       => 'Imported from ' . $host . ' (ride-along reaction)',
		'created_by' => $uid,
		'created'    => $now,
		'updated'    => $now,
	]);
	custom_emojis_log($uid, 'import', $found['shortcode'], 'from ' . $host . ', icon ' . $url . ($category !== '' ? ', category ' . $category . ' (name family)' : ''));

	$row = DBA::selectFirst('custom_emojis', [], ['shortcode' => $found['shortcode']]);
	custom_emojis_json(201, ['emoji' => custom_emojis_api_row($row)]);
}

function custom_emojis_api_row(array $row): array
{
	return [
		'id'         => (int) $row['id'],
		'shortcode'  => $row['shortcode'],
		'url'        => custom_emojis_photo_url($row['photo_rid']),
		'category'   => $row['category'],
		'license'    => $row['license'],
		'note'       => $row['note'],
		'created_by' => (int) $row['created_by'],
		'created'    => $row['created'],
		'updated'    => $row['updated'],
	];
}

function custom_emojis_api_create(int $uid)
{
	$shortcode = trim((string) ($_POST['shortcode'] ?? ''));
	$error     = custom_emojis_validate_shortcode($shortcode, 0);
	if ($error !== null) {
		custom_emojis_json(422, ['error' => $error]);
	}

	if (empty($_FILES['image']) || !is_uploaded_file($_FILES['image']['tmp_name'])) {
		custom_emojis_json(422, ['error' => 'image file is required']);
	}

	if ($_FILES['image']['size'] > CUSTOM_EMOJIS_MAX_BYTES) {
		custom_emojis_json(422, ['error' => 'image is too large (max 1 MB)']);
	}

	$data = @file_get_contents($_FILES['image']['tmp_name']);
	if ($data === false) {
		custom_emojis_json(422, ['error' => 'could not read uploaded file']);
	}

	$rid = custom_emojis_store_image($data, (string) ($_FILES['image']['type'] ?? ''), (string) ($_FILES['image']['name'] ?? 'emoji.png'), $uid);
	if ($rid === null) {
		custom_emojis_json(422, ['error' => 'image could not be stored (png/gif/webp only)']);
	}

	$now = DateTimeFormat::utcNow();
	DBA::insert('custom_emojis', [
		'shortcode'  => $shortcode,
		'photo_rid'  => $rid,
		'category'   => trim((string) ($_POST['category'] ?? '')),
		'license'    => trim((string) ($_POST['license'] ?? '')),
		'note'       => trim((string) ($_POST['note'] ?? '')),
		'created_by' => $uid,
		'created'    => $now,
		'updated'    => $now,
	]);
	custom_emojis_log($uid, 'create', $shortcode, 'Photo ' . $rid);

	$row = DBA::selectFirst('custom_emojis', [], ['shortcode' => $shortcode]);
	custom_emojis_json(201, ['emoji' => custom_emojis_api_row($row)]);
}

function custom_emojis_api_update(int $uid, array $row)
{
	$input = custom_emojis_api_input();

	// The shortcode itself is immutable: a rename is a delete + add, with
	// the new name applying to new posts (existing posts keep the HTML
	// baked at their creation). Refuse it here so it stays a deliberate
	// two-step act.
	if (isset($input['shortcode']) && $input['shortcode'] !== $row['shortcode']) {
		custom_emojis_json(422, ['error' => 'shortcode cannot be changed; delete and re-add instead']);
	}

	$fields = [];
	foreach (['category', 'license', 'note'] as $key) {
		if (isset($input[$key])) {
			$fields[$key] = trim((string) $input[$key]);
		}
	}
	if (empty($fields)) {
		custom_emojis_json(422, ['error' => 'nothing to update']);
	}

	$fields['updated'] = DateTimeFormat::utcNow();
	DBA::update('custom_emojis', $fields, ['id' => $row['id']]);
	custom_emojis_log($uid, 'update', $row['shortcode'], 'Changed: ' . implode(', ', array_keys($fields)));

	custom_emojis_json(200, ['emoji' => custom_emojis_api_row(custom_emojis_by_id((int) $row['id']))]);
}

function custom_emojis_api_replace_image(int $uid, array $row)
{
	if (empty($_FILES['image']) || !is_uploaded_file($_FILES['image']['tmp_name'])) {
		custom_emojis_json(422, ['error' => 'image file is required']);
	}

	if ($_FILES['image']['size'] > CUSTOM_EMOJIS_MAX_BYTES) {
		custom_emojis_json(422, ['error' => 'image is too large (max 1 MB)']);
	}

	$data = @file_get_contents($_FILES['image']['tmp_name']);
	if ($data === false) {
		custom_emojis_json(422, ['error' => 'could not read uploaded file']);
	}

	$rid = custom_emojis_store_image($data, (string) ($_FILES['image']['type'] ?? ''), (string) ($_FILES['image']['name'] ?? 'emoji.png'), $uid);
	if ($rid === null) {
		custom_emojis_json(422, ['error' => 'image could not be stored (png/gif/webp only)']);
	}

	$old_rid = $row['photo_rid'];
	DBA::update('custom_emojis', ['photo_rid' => $rid, 'updated' => DateTimeFormat::utcNow()], ['id' => $row['id']]);
	if ($old_rid !== '' && $old_rid !== $rid) {
		Photo::delete(['resource-id' => $old_rid]);
	}
	custom_emojis_log($uid, 'image_replace', $row['shortcode'], 'Photo ' . $old_rid . ' -> ' . $rid);

	custom_emojis_json(200, ['emoji' => custom_emojis_api_row(custom_emojis_by_id((int) $row['id']))]);
}

function custom_emojis_api_delete(int $uid, array $row)
{
	DBA::delete('custom_emojis', ['id' => $row['id']]);
	if ($row['photo_rid'] !== '') {
		Photo::delete(['resource-id' => $row['photo_rid']]);
	}
	custom_emojis_log($uid, 'delete', $row['shortcode'], 'Photo ' . $row['photo_rid'] . ' removed');

	custom_emojis_json(200, ['deleted' => $row['shortcode']]);
}

/** Request body of a PUT call: JSON when applicable, else form fields. */
function custom_emojis_api_input(): array
{
	$raw = (string) file_get_contents('php://input');
	if ($raw === '') {
		return [];
	}

	$json = json_decode($raw, true);
	if (is_array($json)) {
		return $json;
	}

	parse_str($raw, $fields);
	return is_array($fields) ? $fields : [];
}

/**
 * Validates a new shortcode. Returns an error message or null.
 *
 * Alphanumeric only: any other character (notably "_") survives locally
 * but is mangled by Smilies::extractUsedSmilies() during federation —
 * non-alphanumeric names fall back to "smileyN" and collide with each
 * other in the same post (measured on ien 2026-11-11).
 */
function custom_emojis_validate_shortcode(string $shortcode, int $exclude_id): ?string
{
	if ($shortcode === '' || !preg_match('/^[A-Za-z0-9]+$/', $shortcode)) {
		return 'shortcode must be alphanumeric only (no underscores: they break federation naming)';
	}

	if (strlen($shortcode) > 64) {
		return 'shortcode is too long (max 64)';
	}

	// Collision with core smilies: Smilies::add() would silently overwrite
	// (later registration wins), so refuse core names explicitly. Texts in
	// Smilies::getList() come in several shapes (':coffee', ':-)'), so the
	// comparison is done on the colon-stripped form. Entries contributed by
	// this addon itself (bundled /addon/custom_emojis/ icons and Photo
	// storage URLs) are skipped — those are governed by the registry check
	// below, not by the core-collision rule.
	$list = Smilies::getList();
	foreach ($list['texts'] as $i => $text) {
		$icon = $list['icons'][$i] ?? '';
		if (str_contains($icon, '/addon/custom_emojis/') || str_contains($icon, '/photo/')) {
			continue;
		}
		if (trim($text, ':') === $shortcode) {
			return 'shortcode collides with a built-in Friendica smiley';
		}
	}

	// Collision with our own registry (the DB also has a UNIQUE index).
	$existing = DBA::selectFirst('custom_emojis', ['id'], ['shortcode' => $shortcode]);
	if (DBA::isResult($existing) && (int) $existing['id'] !== $exclude_id) {
		return 'shortcode is already registered';
	}

	return null;
}

/** Emits a JSON response and stops (the API runs inside _init). */
function custom_emojis_json(int $status, array $payload)
{
	http_response_code($status);
	header('Content-Type: application/json; charset=utf-8');
	echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	exit;
}
