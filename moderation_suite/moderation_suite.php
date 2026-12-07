<?php
/**
 * Name: Moderation Suite
 * Description: Generic moderation suite for Friendica: unified work queue, declarative inbound policy rules, graduated sanctions with internal-memo accountability, append-only audit log. Addon-only implementation with documented seams for a future core patch (see DESIGN.md in the project repository).
 * Version: 0.6.0
 * Author: okinjp <okin@ip1.info>
 * License: AGPL-3.0-or-later
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * v0.6.0 (2026-12-07): internationalisation — lang/C and lang/ja
 * tables (152 strings); all UI strings already went through l10n.
 *
 * Design notes (v0.1.0, 2026-11-22):
 * - Enforcement seams: IngestGate = post_remote/post_local hooks,
 *   DisplayGate = prepare_body_content_filter, ReportSource = polling
 *   (queue sync is a later step). Nothing in this addon writes to core
 *   tables except through core models/APIs; all suite state lives in
 *   modsuite_* tables defined below via dbstructure_definition.
 * - Safety defaults: the addon ships with dry_run = true. In dry-run,
 *   rule matches are audit-logged as "would have" and nothing is held
 *   or rejected. The kill switch (config moderation_suite.enabled)
 *   defaults to off until an admin enables the suite.
 * - Accountability: sanctions and rule actions are designed around a
 *   mandatory internal memo for admins/moderators. Notification of the
 *   target user is a per-action choice (full / generic / silent).
 */

use Friendica\Core\Hook;
use Friendica\Core\Renderer;
use Friendica\Database\DBA;
use Friendica\Database\DBStructure;
use Friendica\DI;

const MODSUITE_VERSION = '0.6.0';

function moderation_suite_install()
{
	Hook::register('dbstructure_definition', __FILE__, 'moderation_suite_dbstructure_definition');
	Hook::register('nav_info', __FILE__, 'moderation_suite_nav_info');
	Hook::register('cron', __FILE__, 'moderation_suite_cron');
	Hook::register('post_remote', __FILE__, 'moderation_suite_post_remote');
	Hook::register('post_local', __FILE__, 'moderation_suite_post_local');
	Hook::register('prepare_body_content_filter', __FILE__, 'moderation_suite_prepare_body_content_filter');
	Hook::add('dbstructure_definition', __FILE__, 'moderation_suite_dbstructure_definition');
	DBStructure::performUpdate();
	DI::logger()->notice('installed moderation_suite ' . MODSUITE_VERSION);
}

function moderation_suite_uninstall()
{
	Hook::unregister('dbstructure_definition', __FILE__, 'moderation_suite_dbstructure_definition');
	Hook::unregister('nav_info', __FILE__, 'moderation_suite_nav_info');
	Hook::unregister('cron', __FILE__, 'moderation_suite_cron');
	Hook::unregister('post_remote', __FILE__, 'moderation_suite_post_remote');
	Hook::unregister('post_local', __FILE__, 'moderation_suite_post_local');
	Hook::unregister('prepare_body_content_filter', __FILE__, 'moderation_suite_prepare_body_content_filter');
	DI::logger()->notice('uninstalled moderation_suite');
}

/*
 * Schema. Field layout follows DESIGN.md section 5. Values are plain
 * scalars / JSON text so a future core patch can read the same tables
 * without PHP-specific serialization.
 */
function moderation_suite_dbstructure_definition(array &$database)
{
	$database['modsuite_rules'] = [
		'comment' => 'Moderation Suite: declarative policy rules',
		'fields' => [
			'id'           => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
			'name'         => ['type' => 'varchar(255)', 'not null' => '1', 'default' => ''],
			'enabled'      => ['type' => 'boolean', 'not null' => '1', 'default' => '0'],
			'dry_run'      => ['type' => 'boolean', 'not null' => '1', 'default' => '1'],
			'priority'     => ['type' => 'int', 'not null' => '1', 'default' => '0'],
			'condition_json' => ['type' => 'mediumtext', 'comment' => 'JSON: {type: keyword|regex|domain|link_domain, pattern: string}'],
			'action'       => ['type' => 'varchar(32)', 'not null' => '1', 'default' => 'flag', 'comment' => 'log|flag|sensitive|strip_media|force_media_sensitive|hold|reject'],
			'notify'       => ['type' => 'varchar(16)', 'not null' => '1', 'default' => 'generic', 'comment' => 'full|generic|silent'],
			'created_by'   => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'created_at'   => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME],
			'updated_at'   => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME],
		],
		'indexes' => [
			'PRIMARY' => ['id'],
			'enabled_priority' => ['enabled', 'priority'],
		],
	];

	$database['modsuite_queue'] = [
		'comment' => 'Moderation Suite: unified work queue (core reports + machine flags)',
		'fields' => [
			'id'           => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
			'kind'         => ['type' => 'varchar(16)', 'not null' => '1', 'default' => 'machine', 'comment' => 'report|machine'],
			'report_id'    => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0', 'comment' => 'core report id when kind=report'],
			'uri_id'       => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'target_contact_id' => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'target_uid'   => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0', 'comment' => 'local user uid when kind=follow'],
			'rule_id'      => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'status'       => ['type' => 'varchar(16)', 'not null' => '1', 'default' => 'open', 'comment' => 'open|assigned|resolved|dismissed'],
			'assignee_uid' => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'priority'     => ['type' => 'int', 'not null' => '1', 'default' => '0'],
			'created_at'   => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME],
			'updated_at'   => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME],
		],
		'indexes' => [
			'PRIMARY' => ['id'],
			'report_id' => ['report_id'],
			'status_created' => ['status', 'created_at'],
		],
	];

	$database['modsuite_queue_notes'] = [
		'comment' => 'Moderation Suite: internal notes on queue entries (moderator-only)',
		'fields' => [
			'id'         => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
			'queue_id'   => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'uid'        => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'body'       => ['type' => 'mediumtext'],
			'created_at' => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME],
		],
		'indexes' => [
			'PRIMARY' => ['id'],
			'queue_id' => ['queue_id'],
		],
	];

	$database['modsuite_actions'] = [
		'comment' => 'Moderation Suite: sanctions ladder state',
		'fields' => [
			'id'          => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
			'target_type' => ['type' => 'varchar(16)', 'not null' => '1', 'default' => 'user', 'comment' => 'user|domain|item'],
			'target_id'   => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'target_ref'  => ['type' => 'varchar(255)', 'not null' => '1', 'default' => '', 'comment' => 'domain name or uri for non-numeric targets'],
			'action'      => ['type' => 'varchar(32)', 'not null' => '1', 'default' => 'watch', 'comment' => 'warn|watch|limit|heavy_silent|freeze| suspend'],
			'reason_code' => ['type' => 'varchar(64)', 'not null' => '1', 'default' => '', 'comment' => 'public reason code, safe to show the target'],
			'memo'        => ['type' => 'mediumtext', 'comment' => 'MANDATORY internal memo for admins/moderators'],
			'notify'      => ['type' => 'varchar(16)', 'not null' => '1', 'default' => 'generic', 'comment' => 'full|generic|silent'],
			'state'       => ['type' => 'varchar(16)', 'not null' => '1', 'default' => 'active', 'comment' => 'active|expired|lifted'],
			'expires_at'  => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME],
			'review_at'   => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME],
			'actor_uid'   => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'created_at'  => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME],
		],
		'indexes' => [
			'PRIMARY' => ['id'],
			'target' => ['target_type', 'target_id', 'state'],
		],
	];

	$database['modsuite_audit'] = [
		'comment' => 'Moderation Suite: append-only audit log with hash chain',
		'fields' => [
			'id'         => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
			'actor_uid'  => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'action'     => ['type' => 'varchar(64)', 'not null' => '1', 'default' => ''],
			'target'     => ['type' => 'varchar(255)', 'not null' => '1', 'default' => ''],
			'detail_json' => ['type' => 'mediumtext'],
			'prev_hash'  => ['type' => 'char(64)', 'not null' => '1', 'default' => ''],
			'row_hash'   => ['type' => 'char(64)', 'not null' => '1', 'default' => ''],
			'created_at' => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME],
		],
		'indexes' => [
			'PRIMARY' => ['id'],
			'created_at' => ['created_at'],
		],
	];

	$database['modsuite_holds'] = [
		'comment' => 'Moderation Suite: held inbound items (evidence, TTL-bound)',
		'fields' => [
			'id'         => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
			'uri'        => ['type' => 'varchar(255)', 'not null' => '1', 'default' => '', 'comment' => 'item uri of the held post'],
			'author_id'  => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0', 'comment' => 'author contact id'],
			'item_json'  => ['type' => 'mediumtext', 'comment' => 'held item payload as JSON'],
			'content_hash' => ['type' => 'char(64)', 'not null' => '1', 'default' => '', 'comment' => 'kept after redaction/purge'],
			'rule_id'    => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'quarantine' => ['type' => 'boolean', 'not null' => '1', 'default' => '0', 'comment' => '1 = legal quarantine area, restricted access'],
			'state'      => ['type' => 'varchar(16)', 'not null' => '1', 'default' => 'held', 'comment' => 'held|released|rejected|redacted|purged'],
			'created_at' => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME],
			'purge_at'   => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME],
		],
		'indexes' => [
			'PRIMARY' => ['id'],
			'state_purge' => ['state', 'purge_at'],
		],
	];

	$database['modsuite_appeals'] = [
		'comment' => 'Moderation Suite: user appeals against sanctions',
		'fields' => [
			'id'          => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
			'action_id'   => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'uid'         => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'body'        => ['type' => 'mediumtext'],
			'state'       => ['type' => 'varchar(16)', 'not null' => '1', 'default' => 'pending', 'comment' => 'pending|under_review|approved|rejected'],
			'handler_uid' => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
			'created_at'  => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME],
			'resolved_at' => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME],
		],
		'indexes' => [
			'PRIMARY' => ['id'],
			'action_id' => ['action_id'],
		],
	];
}

/*
 * Audit log: append-only at the application layer (this addon exposes
 * no update/delete path for audit rows) with a SHA-256 hash chain so
 * tampering is detectable.
 */
function moderation_suite_audit(int $actorUid, string $action, string $target, array $detail = []): void
{
	if (!DBStructure::existsTable('modsuite_audit')) {
		return;
	}
	$prev = DBA::selectFirst('modsuite_audit', ['row_hash'], [], ['order' => ['id' => true]]);
	$prevHash = $prev['row_hash'] ?? '';
	$now = date('Y-m-d H:i:s');
	$detailJson = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
	$rowHash = hash('sha256', $prevHash . '|' . $actorUid . '|' . $action . '|' . $target . '|' . $detailJson . '|' . $now);
	DBA::insert('modsuite_audit', [
		'actor_uid' => $actorUid,
		'action' => $action,
		'target' => $target,
		'detail_json' => $detailJson,
		'prev_hash' => $prevHash,
		'row_hash' => $rowHash,
		'created_at' => $now,
	]);
}

function moderation_suite_enabled(): bool
{
	return (bool) DI::config()->get('moderation_suite', 'enabled', false);
}

function moderation_suite_dry_run(): bool
{
	return (bool) DI::config()->get('moderation_suite', 'dry_run', true);
}

/*
 * IngestGate (addon implementation): evaluate one item array against
 * enabled rules. Returns the terminal action or null. Rule matching in
 * v0.1 supports keyword / regex / domain / link_domain conditions.
 * Regexes are validated at save time in the admin UI (later step);
 * here a failing preg_match is treated as "no match" and logged.
 */
function moderation_suite_evaluate_item(array $item): ?array
{
	if (!DBStructure::existsTable('modsuite_rules')) {
		return null;
	}
	$rules = DBA::selectToArray('modsuite_rules', [], ['enabled' => true], ['order' => ['priority' => true]]);
	$body = (string) ($item['body'] ?? '') . ' ' . (string) ($item['title'] ?? '');
	$authorDomain = '';
	if (!empty($item['author-link'])) {
		$authorDomain = (string) parse_url((string) $item['author-link'], PHP_URL_HOST);
	}
	foreach ($rules as $rule) {
		$cond = json_decode((string) ($rule['condition_json'] ?? ''), true);
		if (!is_array($cond) || empty($cond['type']) || !isset($cond['pattern'])) {
			continue;
		}
		$matched = false;
		switch ($cond['type']) {
			case 'keyword':
				$matched = $cond['pattern'] !== '' && mb_stripos($body, (string) $cond['pattern']) !== false;
				break;
			case 'regex':
				$matched = moderation_suite_regex_match((int) $rule['id'], (string) $cond['pattern'], $body);
				break;
			case 'domain':
				$matched = $authorDomain !== '' && fnmatch((string) $cond['pattern'], $authorDomain);
				break;
			case 'link_domain':
				if (preg_match_all('#https?://([a-z0-9.-]+)#i', $body, $m)) {
					foreach ($m[1] as $host) {
						if (fnmatch((string) $cond['pattern'], $host)) {
							$matched = true;
							break;
						}
					}
				}
				break;
		}
		if ($matched) {
			$rule['_matched'] = $cond['type'];
			return $rule;
		}
	}
	return null;
}

/*
 * Apply a matched rule to an item being inserted. In dry-run (global
 * or per-rule) the match is only audit-logged. hold/reject cancel the
 * insertion via $item['cancel']; hold also stores the payload in
 * modsuite_holds with a purge deadline (default 14 days).
 */
function moderation_suite_apply_rule(array &$item, array $rule, string $origin): void
{
	$dryRun = moderation_suite_dry_run() || !empty($rule['dry_run']);
	$target = (string) ($item['uri'] ?? $item['guid'] ?? '');
	// One item can pass the gate twice (local + distribution insert);
	// do not double-log the same rule match within two minutes.
	if ($target !== '' && DBStructure::existsTable('modsuite_audit')) {
		$recent = DBA::selectFirst('modsuite_audit', ['id'], [
			'target' => $target,
			'action' => $dryRun ? 'rule_match_dry_run' : 'rule_match',
		], ['order' => ['id' => true]]);
		if (!empty($recent)) {
			$detail = DBA::selectFirst('modsuite_audit', ['detail_json', 'created_at'], ['id' => (int) $recent['id']]);
			$d = json_decode((string) ($detail['detail_json'] ?? ''), true);
			if (($d['rule_id'] ?? 0) === (int) $rule['id'] && strtotime((string) $detail['created_at']) >= time() - 120) {
				if (!$dryRun && $rule['action'] === 'hold') {
					moderation_suite_hold_item($item, (int) $rule['id'], 0);
				} elseif (!$dryRun && $rule['action'] === 'reject') {
					$item['cancel'] = true;
				}
				return;
			}
		}
	}
	moderation_suite_audit(0, $dryRun ? 'rule_match_dry_run' : 'rule_match', $target, [
		'rule_id' => (int) $rule['id'],
		'action' => $rule['action'],
		'origin' => $origin,
		'matched' => $rule['_matched'] ?? '',
	]);
	if ($dryRun) {
		return;
	}
	switch ($rule['action']) {
		case 'sensitive':
		case 'force_media_sensitive':
			$item['sensitive'] = 1;
			break;
		case 'hold':
			moderation_suite_hold_item($item, (int) $rule['id'], 0);
			break;
		case 'reject':
			$item['cancel'] = true;
			break;
		case 'flag':
			moderation_suite_queue_add('machine', 0, (int) ($item['uri-id'] ?? 0), (int) ($item['author-id'] ?? 0), (int) $rule['id']);
			break;
		case 'log':
		default:
			break;
	}
}

function moderation_suite_post_remote(array &$item)
{
	if (!moderation_suite_enabled()) {
		return;
	}
	moderation_suite_gate_item($item, 'remote');
}

function moderation_suite_post_local(array &$data)
{
	if (!moderation_suite_enabled() || empty($data['item']) || !is_array($data['item'])) {
		return;
	}
	moderation_suite_gate_item($data['item'], 'local');
}

/*
 * IngestGate order: active limit/heavy_silent sanction on the author
 * first (their new posts are held), then policy rules.
 */
function moderation_suite_gate_item(array &$item, string $origin): void
{
	$authorId = (int) ($item['author-id'] ?? 0);
	if ($authorId > 0 && !moderation_suite_dry_run()) {
		$sanction = moderation_suite_active_sanction($authorId, ['limit', 'heavy_silent']);
		if ($sanction !== null) {
			moderation_suite_audit(0, 'sanction_hold', (string) ($item['uri'] ?? ''), [
				'action_id' => (int) $sanction['id'],
				'action' => $sanction['action'],
				'origin' => $origin,
			]);
			moderation_suite_hold_item($item, 0, (int) $sanction['id']);
			return;
		}
	}
	$rule = moderation_suite_evaluate_item($item);
	if ($rule !== null) {
		moderation_suite_apply_rule($item, $rule, $origin);
	}
}

/*
 * DisplayGate (addon implementation): v0.1 is a pass-through. The
 * display-time collapse for held/heavy-silent authors arrives with
 * the sanctions step; the hook is registered now so the seam exists.
 */
function moderation_suite_prepare_body_content_filter(array &$data)
{
	if (!moderation_suite_enabled() || moderation_suite_dry_run()) {
		return;
	}
	$authorId = (int) ($data['item']['author-id'] ?? 0);
	if ($authorId <= 0) {
		return;
	}
	// The author themself and suite managers always see the content.
	$viewerUid = (int) ($data['uid'] ?? DI::userSession()->getLocalUserId());
	if ($viewerUid > 0) {
		$self = DBA::selectFirst('contact', ['id'], ['uid' => $viewerUid, 'self' => true]);
		if (!empty($self) && (int) $self['id'] === $authorId) {
			return;
		}
	}
	if (moderation_suite_can_manage()) {
		return;
	}
	if (moderation_suite_active_sanction($authorId, ['heavy_silent']) !== null) {
		$data['filter_reasons'][] = DI::l10n()->t('Withheld by moderation (heavy silent)');
	}
}

/*
 * Admin settings (Admin > Addons > Moderation Suite).
 */
/*
 * User-menu entry (nav_info hook). Shown only to users who can manage
 * the suite. The label deliberately says "(addon)" so it is never
 * confused with the built-in Moderation page (/moderation).
 */
function moderation_suite_nav_info(array &$nav)
{
	if (!moderation_suite_can_manage()) {
		return;
	}
	if (!isset($nav['nav']['usermenu']) || !is_array($nav['nav']['usermenu'])) {
		return;
	}
	$nav['nav']['usermenu'][] = [
		'moderation_suite',
		DI::l10n()->t('Moderation Suite (addon)'),
		'',
		DI::l10n()->t('Extended moderation by the Moderation Suite addon: queue, sanctions and audit log. This is NOT the built-in Moderation page.'),
		'ri-shield-line',
	];
}

function moderation_suite_addon_admin(string &$o)
{
	$t = Renderer::getMarkupTemplate('admin.tpl', 'addon/moderation_suite/');
	$o = '<p><a class="btn btn-default" href="moderation_suite">' . DI::l10n()->t('Open the Moderation Suite dashboard') . '</a></p>'
		. '<p>' . DI::l10n()->t('The dashboard is part of this addon. It is separate from the built-in Moderation page.') . '</p>'
		. Renderer::replaceMacros($t, [
		'$submit' => DI::l10n()->t('Save Settings'),
		'$enabled' => ['enabled', DI::l10n()->t('Enable Moderation Suite (kill switch)'), DI::config()->get('moderation_suite', 'enabled', false), DI::l10n()->t('Master switch. When off, no rule is evaluated and no action is taken.')],
		'$dry_run' => ['dry_run', DI::l10n()->t('Dry-run mode'), DI::config()->get('moderation_suite', 'dry_run', true), DI::l10n()->t('Matches are audit-logged only; nothing is held, rejected or changed. Recommended while tuning rules.')],
	]);
}

function moderation_suite_addon_admin_post()
{
	DI::config()->set('moderation_suite', 'enabled', !empty($_POST['enabled']));
	DI::config()->set('moderation_suite', 'dry_run', !empty($_POST['dry_run']));
	moderation_suite_audit(DI::userSession()->getLocalUserId(), 'settings_saved', 'moderation_suite', [
		'enabled' => !empty($_POST['enabled']),
		'dry_run' => !empty($_POST['dry_run']),
	]);
}

/*
 * Module page: /moderation_suite
 * Dashboard skeleton: shows the current enforcement level per feature
 * honestly (addon-only build), plus queue/audit counts. Access is
 * limited to site admins in v0.1; the moderator role split arrives
 * with the queue step.
 */
function moderation_suite_module()
{
	return '';
}

/*
 * Access control for suite surfaces: site admins and core moderators
 * (UserSession::isModerator, the same check core's /moderation uses),
 * plus uids a site admin lists in config moderation_suite.managers.
 * The finer role split (view/queue/sanction/rule-edit) refines this
 * in a later step.
 */
function moderation_suite_can_manage(): bool
{
	$session = DI::userSession();
	if (!$session->getLocalUserId()) {
		return false;
	}
	if ($session->isSiteAdmin() || $session->isModerator()) {
		return true;
	}
	$managers = (string) DI::config()->get('moderation_suite', 'managers', '');
	if ($managers === '') {
		return false;
	}
	$uids = array_map('intval', array_filter(array_map('trim', explode(',', $managers))));
	return in_array($session->getLocalUserId(), $uids, true);
}

function moderation_suite_content()
{
	$view = (string) ($_GET['view'] ?? '');
	if ($view === 'appeal') {
		return moderation_suite_view_appeal_self();
	}
	if (!moderation_suite_can_manage()) {
		throw new \Friendica\Network\HTTPException\ForbiddenException();
	}
	switch ($view) {
		case 'queue':
			return moderation_suite_page_wrap(moderation_suite_view_queue());
		case 'entry':
			return moderation_suite_page_wrap(moderation_suite_view_entry((int) ($_GET['id'] ?? 0)));
		case 'users':
			return moderation_suite_page_wrap(moderation_suite_view_users());
		case 'sanction':
			return moderation_suite_page_wrap(moderation_suite_view_sanction((int) ($_GET['id'] ?? 0)));
		case 'sanctions':
			return moderation_suite_page_wrap(moderation_suite_view_sanctions());
		case 'rules':
			return moderation_suite_page_wrap(moderation_suite_view_rules());
		case 'rule':
			return moderation_suite_page_wrap(moderation_suite_view_rule((int) ($_GET['id'] ?? 0)));
		case 'holds':
			return moderation_suite_page_wrap(moderation_suite_view_holds());
		case 'appeals':
			return moderation_suite_page_wrap(moderation_suite_view_appeals_manager());
	}
	$o = '<h1>' . DI::l10n()->t('Moderation Suite') . ' <small>' . DI::l10n()->t('(addon)') . '</small></h1>';
	$o .= '<p>' . DI::l10n()->t('This dashboard belongs to the Moderation Suite addon. The built-in moderation page is separate:') . ' <a href="moderation">' . DI::l10n()->t('built-in Moderation') . '</a></p>';
	$o .= '<p>' . DI::l10n()->t('Version') . ' ' . MODSUITE_VERSION . ' — '
		. (moderation_suite_enabled() ? DI::l10n()->t('enabled') : DI::l10n()->t('disabled (kill switch)'))
		. (moderation_suite_dry_run() ? ' / ' . DI::l10n()->t('dry-run') : '') . '</p>';
	$o .= moderation_suite_nav_links();
	$o .= '<h2>' . DI::l10n()->t('Enforcement level (addon-only build)') . '</h2><ul>'
		. '<li>' . DI::l10n()->t('Inbound policy rules: active at the insert gate (post_remote / post_local).') . '</li>'
		. '<li>' . DI::l10n()->t('Heavy silent: provisional only — new posts can be held and web display filtered; API/search are NOT covered without the future core patch.') . '</li>'
		. '<li>' . DI::l10n()->t('Report notifications: polling-based (no core report-created hook yet).') . '</li>'
		. '</ul>';
	if (DBStructure::existsTable('modsuite_queue')) {
		$open = DBA::count('modsuite_queue', ['status' => 'open']);
		$o .= '<p>' . DI::l10n()->t('Open queue entries:') . ' ' . (int) $open . '</p>';
	}
	if (DBStructure::existsTable('modsuite_audit')) {
		$total = DBA::count('modsuite_audit');
		$o .= '<p>' . DI::l10n()->t('Audit entries:') . ' ' . (int) $total . '</p>';
	}
	return $o;
}

/* ================= v0.2: queue, sanctions, holds, appeals ================= */

function moderation_suite_queue_add(string $kind, int $reportId, int $uriId, int $contactId, int $ruleId): int
{
	if (!DBStructure::existsTable('modsuite_queue')) {
		return 0;
	}
	if ($kind === 'report' && $reportId > 0) {
		$existing = DBA::selectFirst('modsuite_queue', ['id'], ['kind' => 'report', 'report_id' => $reportId]);
		if (!empty($existing)) {
			return (int) $existing['id'];
		}
	}
	$now = date('Y-m-d H:i:s');
	DBA::insert('modsuite_queue', [
		'kind' => $kind,
		'report_id' => $reportId,
		'uri_id' => $uriId,
		'target_contact_id' => $contactId,
		'rule_id' => $ruleId,
		'status' => 'open',
		'created_at' => $now,
		'updated_at' => $now,
	]);
	return (int) DBA::lastInsertId();
}

/*
 * ReportSource (addon implementation): core has no report-created
 * hook, so a throttled cron sync mirrors new core reports into the
 * queue. Report text and reporter identity stay in core's tables and
 * are never copied into anything shown to a sanction target.
 */
function moderation_suite_cron()
{
	if (!moderation_suite_enabled()) {
		return;
	}
	$last = (int) DI::config()->get('moderation_suite', 'last_report_sync', 0);
	if (time() - $last < 120) {
		return;
	}
	DI::config()->set('moderation_suite', 'last_report_sync', time());
	if (!DBStructure::existsTable('report') || !DBStructure::existsTable('modsuite_queue')) {
		return;
	}
	$reports = DBA::selectToArray('report', ['id', 'cid', 'created'], [], ['order' => ['id' => false], 'limit' => 200]);
	foreach ($reports as $report) {
		moderation_suite_queue_add('report', (int) $report['id'], 0, (int) $report['cid'], 0);
	}
	moderation_suite_sync_follows();
}

/*
 * A person has two contact rows in Friendica: the uid=0 public
 * contact (the id posts actually carry as author-id) and the owner's
 * uid>0 self copy. Sanctions must match both, so resolve the twin
 * set by contact URL.
 */
function moderation_suite_twin_ids(int $contactId): array
{
	$contact = DBA::selectFirst('contact', ['url'], ['id' => $contactId]);
	if (empty($contact) || empty($contact['url'])) {
		return [$contactId];
	}
	$ids = DBA::selectToArray('contact', ['id'], ['url' => $contact['url']]);
	$out = array_map(fn ($r) => (int) $r['id'], $ids ?: []);
	return $out ?: [$contactId];
}

/*
 * Active sanction lookup for one author contact. Expiry is honoured
 * lazily: an expired-but-active row is flipped to state=expired here.
 */
function moderation_suite_active_sanction(int $contactId, array $kinds): ?array
{
	if (!DBStructure::existsTable('modsuite_actions')) {
		return null;
	}
	$rows = DBA::selectToArray('modsuite_actions', [], [
		'target_type' => 'user',
		'target_id' => moderation_suite_twin_ids($contactId),
		'state' => 'active',
	], ['order' => ['id' => false]]);
	foreach ($rows as $row) {
		if (!in_array($row['action'], $kinds, true)) {
			continue;
		}
		if (!empty($row['expires_at']) && $row['expires_at'] !== DBA::NULL_DATETIME && strtotime((string) $row['expires_at']) < time()) {
			DBA::update('modsuite_actions', ['state' => 'expired'], ['id' => $row['id']]);
			moderation_suite_audit(0, 'sanction_expired', 'contact:' . $contactId, ['action_id' => (int) $row['id'], 'action' => $row['action']]);
			continue;
		}
		return $row;
	}
	return null;
}

/*
 * Provisional hold (addon form): the post is inserted with self-only
 * permissions (author contact only), so the author still sees it and
 * nobody else does. The original visibility is stored in
 * modsuite_holds and restored on release. Honest limit: delivery and
 * API edge cases are not fully covered without the future core patch.
 */
function moderation_suite_hold_item(array &$item, int $ruleId, int $actionId): void
{
	$authorId = (int) ($item['author-id'] ?? 0);
	// The same item can pass the gate twice (local insert + remote
	// distribution copy). A second hold must NOT overwrite the stored
	// original visibility with the already-held self-only values.
	$uri = (string) ($item['uri'] ?? '');
	if ($uri !== '' && DBStructure::existsTable('modsuite_holds')) {
		$existing = DBA::selectFirst('modsuite_holds', ['id'], ['uri' => $uri, 'state' => 'held']);
		if (!empty($existing)) {
			$item['private'] = 1;
			$item['allow_cid'] = $authorId > 0 ? '<' . $authorId . '>' : '';
			$item['allow_gid'] = '';
			$item['deny_cid'] = '';
			$item['deny_gid'] = '';
			return;
		}
	}
	$original = [
		'private' => $item['private'] ?? 0,
		'allow_cid' => $item['allow_cid'] ?? '',
		'allow_gid' => $item['allow_gid'] ?? '',
		'deny_cid' => $item['deny_cid'] ?? '',
		'deny_gid' => $item['deny_gid'] ?? '',
		'uri' => (string) ($item['uri'] ?? ''),
		'body' => mb_substr((string) ($item['body'] ?? ''), 0, 500),
		'action_id' => $actionId,
	];
	if (DBStructure::existsTable('modsuite_holds')) {
		$json = json_encode($original, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
		DBA::insert('modsuite_holds', [
			'uri' => $original['uri'],
			'author_id' => $authorId,
			'item_json' => $json,
			'content_hash' => hash('sha256', $json),
			'rule_id' => $ruleId,
			'state' => 'held',
			'created_at' => date('Y-m-d H:i:s'),
			'purge_at' => date('Y-m-d H:i:s', time() + 14 * 86400),
		]);
	}
	$item['private'] = 1;
	$item['allow_cid'] = $authorId > 0 ? '<' . $authorId . '>' : '';
	$item['allow_gid'] = '';
	$item['deny_cid'] = '';
	$item['deny_gid'] = '';
}

function moderation_suite_hold_release(array $hold, int $actorUid, string $memo): bool
{
	$data = json_decode((string) ($hold['item_json'] ?? ''), true);
	$uri = (string) ($hold['uri'] ?? ($data['uri'] ?? ''));
	if ($uri === '') {
		return false;
	}
	$uriRow = DBA::selectFirst('item-uri', ['id'], ['uri' => $uri]);
	if (empty($uriRow)) {
		return false;
	}
	$uriId = (int) $uriRow['id'];
	// Visibility ACLs live in the permissionset table (post-user.psid),
	// not on post-user itself: resolve or create the set matching the
	// original ACL for the author's owner uid, then repoint the rows.
	$ownerUid = 0;
	foreach (moderation_suite_twin_ids((int) ($hold['author_id'] ?? 0)) as $tid) {
		$c = DBA::selectFirst('contact', ['uid'], ['id' => $tid]);
		if (!empty($c) && (int) $c['uid'] > 0) {
			$ownerUid = (int) $c['uid'];
			break;
		}
	}
	$allowCid = (string) ($data['allow_cid'] ?? '');
	$allowGid = (string) ($data['allow_gid'] ?? '');
	$denyCid = (string) ($data['deny_cid'] ?? '');
	$denyGid = (string) ($data['deny_gid'] ?? '');
	$repo = DI::permissionSet();
	if ($allowCid === '' && $allowGid === '' && $denyCid === '' && $denyGid === '') {
		$psid = (int) $repo->selectPublicForUser($ownerUid)->id;
	} else {
		$entity = DI::permissionSetFactory()->createFromString($ownerUid, $allowCid, $allowGid, $denyCid, $denyGid);
		$psid = (int) $repo->selectOrCreate($entity)->id;
	}
	$restore = ['private' => (int) ($data['private'] ?? 0), 'psid' => $psid];
	DBA::update('post-user', $restore, ['uri-id' => $uriId]);
	if (DBStructure::existsTable('post-thread-user')) {
		DBA::update('post-thread-user', $restore, ['uri-id' => $uriId]);
	}
	DBA::update('modsuite_holds', ['state' => 'released'], ['id' => $hold['id']]);
	moderation_suite_audit($actorUid, 'hold_released', $uri, ['hold_id' => (int) $hold['id'], 'memo' => $memo]);
	return true;
}

function moderation_suite_hold_reject(array $hold, int $actorUid, string $memo): bool
{
	$uri = (string) ($hold['uri'] ?? '');
	$uriRow = $uri !== '' ? DBA::selectFirst('item-uri', ['id'], ['uri' => $uri]) : null;
	if (!empty($uriRow)) {
		$post = DBA::selectFirst('post-user', ['id'], ['uri-id' => (int) $uriRow['id']], ['order' => ['id' => false]]);
		if (!empty($post) && method_exists(\Friendica\Model\Item::class, 'markForDeletionById')) {
			\Friendica\Model\Item::markForDeletionById((int) $post['id']);
		}
	}
	DBA::update('modsuite_holds', ['state' => 'rejected'], ['id' => $hold['id']]);
	moderation_suite_audit($actorUid, 'hold_rejected', $uri, ['hold_id' => (int) $hold['id'], 'memo' => $memo]);
	return true;
}

/*
 * Sanction enforcement that maps onto core primitives. freeze blocks
 * login/posting for local users (User::block) and blocks the contact;
 * suspend does both regardless of local/remote. limit/heavy_silent
 * are enforced by the gate/display seams and need no core flags.
 */
function moderation_suite_sanction_enforce(array $action, bool $on): void
{
	if (!in_array($action['action'], ['freeze', 'suspend'], true)) {
		return;
	}
	$contactId = (int) $action['target_id'];
	$twins = moderation_suite_twin_ids($contactId);
	$localUid = 0;
	foreach ($twins as $tid) {
		$c = DBA::selectFirst('contact', ['uid'], ['id' => $tid]);
		if (!empty($c) && (int) $c['uid'] > 0) {
			$localUid = (int) $c['uid'];
			break;
		}
	}
	if ($on) {
		if ($localUid > 0) {
			\Friendica\Model\User::block($localUid, true);
		}
		foreach ($twins as $tid) {
			\Friendica\Model\Contact::block($tid, 'Moderation Suite: ' . $action['action']);
		}
	} else {
		if ($localUid > 0) {
			\Friendica\Model\User::block($localUid, false);
		}
		foreach ($twins as $tid) {
			\Friendica\Model\Contact::unblock($tid);
		}
	}
}

function moderation_suite_contact_label(int $contactId): string
{
	if ($contactId <= 0) {
		return '-';
	}
	$contact = DBA::selectFirst('contact', ['name', 'addr', 'url'], ['id' => $contactId]);
	if (empty($contact)) {
		return '#' . $contactId;
	}
	$label = trim((string) ($contact['name'] ?? '')) ?: (string) ($contact['addr'] ?? $contact['url'] ?? ('#' . $contactId));
	return $label . ' (#' . $contactId . ')';
}

function moderation_suite_h(string $s): string
{
	return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/* ================= v0.2: web UI (queue / sanctions / holds / appeals) ================= */

function moderation_suite_token_field(): string
{
	return '<input type="hidden" name="form_security_token" value="' . \Friendica\BaseModule::getFormSecurityToken() . '">';
}

function moderation_suite_post()
{
	if (empty($_POST['ms_action'])) {
		return;
	}
	if (!\Friendica\BaseModule::checkFormSecurityToken()) {
		DI::sysmsg()->addNotice(DI::l10n()->t('Invalid form token.'));
		return;
	}
	$me = DI::userSession()->getLocalUserId();
	$act = (string) $_POST['ms_action'];

	// Appeals can be filed by the sanctioned user themself.
	if ($act === 'appeal_submit') {
		$actionId = (int) ($_POST['action_id'] ?? 0);
		$body = trim((string) ($_POST['body'] ?? ''));
		$action = DBA::selectFirst('modsuite_actions', [], ['id' => $actionId]);
		$owns = false;
		if ($action) {
			foreach (moderation_suite_twin_ids((int) $action['target_id']) as $tid) {
				$c = DBA::selectFirst('contact', ['uid'], ['id' => $tid]);
				if ((int) ($c['uid'] ?? 0) === $me) {
					$owns = true;
					break;
				}
			}
		}
		if ($action && $body !== '' && $owns && $action['state'] === 'active') {
			DBA::insert('modsuite_appeals', [
				'action_id' => $actionId,
				'uid' => $me,
				'body' => $body,
				'state' => 'pending',
				'created_at' => date('Y-m-d H:i:s'),
			]);
			moderation_suite_audit($me, 'appeal_submitted', 'action:' . $actionId, []);
			DI::sysmsg()->addInfo(DI::l10n()->t('Appeal submitted.'));
		}
		return;
	}

	if (!moderation_suite_can_manage()) {
		throw new \Friendica\Network\HTTPException\ForbiddenException();
	}
	$memo = trim((string) ($_POST['memo'] ?? ''));

	switch ($act) {
		case 'note_add':
			$queueId = (int) ($_POST['queue_id'] ?? 0);
			$body = trim((string) ($_POST['body'] ?? ''));
			if ($queueId > 0 && $body !== '') {
				DBA::insert('modsuite_queue_notes', ['queue_id' => $queueId, 'uid' => $me, 'body' => $body, 'created_at' => date('Y-m-d H:i:s')]);
				moderation_suite_audit($me, 'queue_note_added', 'queue:' . $queueId, []);
			}
			break;

		case 'queue_assign':
			$queueId = (int) ($_POST['queue_id'] ?? 0);
			if ($queueId > 0) {
				DBA::update('modsuite_queue', ['assignee_uid' => $me, 'status' => 'assigned', 'updated_at' => date('Y-m-d H:i:s')], ['id' => $queueId]);
				moderation_suite_audit($me, 'queue_assigned', 'queue:' . $queueId, ['assignee_uid' => $me]);
			}
			break;

		case 'queue_status':
			$queueId = (int) ($_POST['queue_id'] ?? 0);
			$status = (string) ($_POST['status'] ?? '');
			if ($queueId > 0 && in_array($status, ['open', 'assigned', 'resolved', 'dismissed'], true)) {
				if (in_array($status, ['resolved', 'dismissed'], true) && $memo === '') {
					DI::sysmsg()->addNotice(DI::l10n()->t('An internal memo is required to resolve or dismiss a queue entry.'));
					break;
				}
				DBA::update('modsuite_queue', ['status' => $status, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $queueId]);
				if ($memo !== '') {
					DBA::insert('modsuite_queue_notes', ['queue_id' => $queueId, 'uid' => $me, 'body' => $memo, 'created_at' => date('Y-m-d H:i:s')]);
				}
				moderation_suite_audit($me, 'queue_status_' . $status, 'queue:' . $queueId, ['memo' => $memo]);
			}
			break;

		case 'sanction_create':
			$contactId = (int) ($_POST['target_contact_id'] ?? 0);
			$kind = (string) ($_POST['action_kind'] ?? '');
			$notify = (string) ($_POST['notify'] ?? 'generic');
			if ($contactId <= 0 || !in_array($kind, ['warn', 'watch', 'limit', 'heavy_silent', 'freeze', 'suspend'], true)) {
				DI::sysmsg()->addNotice(DI::l10n()->t('Invalid sanction target or kind.'));
				break;
			}
			if ($memo === '') {
				DI::sysmsg()->addNotice(DI::l10n()->t('An internal memo is required for every sanction. Nothing was applied.'));
				break;
			}
			if (!in_array($notify, ['full', 'generic', 'silent'], true)) {
				$notify = 'generic';
			}
			$expiresDays = (int) ($_POST['expires_days'] ?? 0);
			$reviewDays = (int) ($_POST['review_days'] ?? 7);
			$now = time();
			DBA::insert('modsuite_actions', [
				'target_type' => 'user',
				'target_id' => $contactId,
				'target_ref' => '',
				'action' => $kind,
				'reason_code' => trim((string) ($_POST['reason_code'] ?? '')),
				'memo' => $memo,
				'notify' => $notify,
				'state' => 'active',
				'expires_at' => $expiresDays > 0 ? date('Y-m-d H:i:s', $now + $expiresDays * 86400) : DBA::NULL_DATETIME,
				'review_at' => $notify === 'silent' ? date('Y-m-d H:i:s', $now + max(1, $reviewDays) * 86400) : DBA::NULL_DATETIME,
				'actor_uid' => $me,
				'created_at' => date('Y-m-d H:i:s', $now),
			]);
			$actionId = (int) DBA::lastInsertId();
			$action = DBA::selectFirst('modsuite_actions', [], ['id' => $actionId]);
			if ($action) {
				moderation_suite_sanction_enforce($action, true);
			}
			moderation_suite_audit($me, 'sanction_created', 'contact:' . $contactId, [
				'action_id' => $actionId, 'action' => $kind, 'notify' => $notify, 'memo' => $memo,
			]);
			DI::sysmsg()->addInfo(DI::l10n()->t('Sanction applied.'));
			break;

		case 'sanction_edit':
			$actionId = (int) ($_POST['action_id'] ?? 0);
			$note = trim((string) ($_POST['note'] ?? ''));
			$row = $actionId > 0 ? DBA::selectFirst('modsuite_actions', [], ['id' => $actionId]) : null;
			if (!$row || ($row['state'] ?? '') !== 'active') {
				DI::sysmsg()->addNotice(DI::l10n()->t('Sanction not found or no longer active.'));
				break;
			}
			if ($note === '') {
				DI::sysmsg()->addNotice(DI::l10n()->t('A note explaining the edit is required (it is appended to the internal memo and audit-logged).'));
				break;
			}
			$fields = [];
			$changed = [];
			$newNotify = (string) ($_POST['notify'] ?? '');
			if (in_array($newNotify, ['full', 'generic', 'silent'], true) && $newNotify !== (string) $row['notify']) {
				$fields['notify'] = $newNotify;
				$changed[] = 'notify:' . $row['notify'] . '->' . $newNotify;
				if ($newNotify === 'silent'
					&& (empty($row['review_at']) || $row['review_at'] === DBA::NULL_DATETIME)) {
					$fields['review_at'] = date('Y-m-d H:i:s', time() + 7 * 86400);
					$changed[] = 'review_at:+7d';
				}
				if ($newNotify !== 'silent'
					&& !empty($row['review_at']) && $row['review_at'] !== DBA::NULL_DATETIME) {
					$fields['review_at'] = DBA::NULL_DATETIME;
					$changed[] = 'review_at:cleared';
				}
			}
			$newReason = trim((string) ($_POST['reason_code'] ?? ''));
			if ($newReason !== (string) ($row['reason_code'] ?? '')) {
				$fields['reason_code'] = $newReason;
				$changed[] = 'reason_code';
			}
			$expiresDays = (int) ($_POST['expires_days'] ?? 0);
			if ($expiresDays === -1) {
				$fields['expires_at'] = DBA::NULL_DATETIME;
				$changed[] = 'expires:cleared';
			} elseif ($expiresDays > 0) {
				$fields['expires_at'] = date('Y-m-d H:i:s', time() + $expiresDays * 86400);
				$changed[] = 'expires:+' . $expiresDays . 'd';
			}
			$stamp = date('Y-m-d H:i:s');
			$fields['memo'] = trim((string) ($row['memo'] ?? ''))
				. "\n--- edit " . $stamp . " (uid " . $me . ") ---\n" . $note;
			$changed[] = 'memo:appended';
			DBA::update('modsuite_actions', $fields, ['id' => $actionId]);
			moderation_suite_audit($me, 'sanction_edited', 'contact:' . (int) $row['target_id'], [
				'action_id' => $actionId, 'changed' => $changed, 'note' => $note,
			]);
			DI::sysmsg()->addInfo(DI::l10n()->t('Sanction updated.'));
			break;

		case 'sanction_lift':
			$actionId = (int) ($_POST['action_id'] ?? 0);
			if ($memo === '') {
				DI::sysmsg()->addNotice(DI::l10n()->t('An internal memo is required to lift a sanction.'));
				break;
			}
			$action = DBA::selectFirst('modsuite_actions', [], ['id' => $actionId, 'state' => 'active']);
			if ($action) {
				DBA::update('modsuite_actions', ['state' => 'lifted'], ['id' => $actionId]);
				moderation_suite_sanction_enforce($action, false);
				moderation_suite_audit($me, 'sanction_lifted', 'contact:' . (int) $action['target_id'], ['action_id' => $actionId, 'memo' => $memo]);
			}
			break;

		case 'hold_release':
		case 'hold_reject':
			$holdId = (int) ($_POST['hold_id'] ?? 0);
			if ($memo === '') {
				DI::sysmsg()->addNotice(DI::l10n()->t('An internal memo is required to release or reject a held post.'));
				break;
			}
			$hold = DBA::selectFirst('modsuite_holds', [], ['id' => $holdId, 'state' => 'held']);
			if ($hold) {
				if ($act === 'hold_release') {
					moderation_suite_hold_release($hold, $me, $memo);
				} else {
					moderation_suite_hold_reject($hold, $me, $memo);
				}
			}
			break;

		case 'follow_decide':
			$entry = DBA::selectFirst('modsuite_queue', [], ['id' => (int) ($_POST['queue_id'] ?? 0), 'kind' => 'follow']);
			$memo = trim((string) ($_POST['memo'] ?? ''));
			$decision = (string) ($_POST['decision'] ?? '');
			if (!$entry || $memo === '' || !in_array($decision, ['approve', 'reject'], true)) {
				DI::sysmsg()->addNotice(DI::l10n()->t('An internal memo is required for a follow decision.'));
				break;
			}
			$targetUid = (int) ($entry['target_uid'] ?? 0);
			$cid = (int) $entry['target_contact_id'];
			$introId = (int) $entry['report_id'];
			$done = false;
			if ($introId > 0) {
				try {
					$intro = DI::intro()->selectOneById($introId, $targetUid);
					if ($decision === 'approve') {
						\Friendica\Model\Contact\Introduction::confirm($intro);
					} else {
						\Friendica\Model\Contact\Introduction::discard($intro);
						// Core's discard leaves the per-user contact in
						// pending=1 with no intro, which silently swallows
						// any future follow from the same account
						// (addRelationship early-returns on pending).
						// A moderation reject removes it, so a later
						// follow starts as a fresh request.
						$stale = DBA::selectFirst('contact', ['pending'], ['id' => $cid]);
						if ($stale && !empty($stale['pending'])) {
							\Friendica\Model\Contact::remove($cid);
						}
					}
					DI::intro()->delete($intro);
					$done = true;
				} catch (\Throwable $ex) {
					DI::logger()->notice('moderation_suite: follow intro already decided', ['intro' => $introId]);
				}
			} elseif ($decision === 'approve') {
				$done = true; // auto-approved earlier; approval = acknowledgement
			} else {
				$contact = DBA::selectFirst('contact', ['url', 'hub-verify'], ['id' => $cid]);
				$owner = \Friendica\Model\User::getOwnerDataById($targetUid);
				if ($contact && $owner) {
					\Friendica\Protocol\ActivityPub\Transmitter::sendContactReject((string) $contact['url'], (string) ($contact['hub-verify'] ?? ''), $owner);
				}
				\Friendica\Model\Contact::remove($cid);
				$done = true;
			}
			DBA::insert('modsuite_queue_notes', ['queue_id' => (int) $entry['id'], 'uid' => $me, 'body' => $memo, 'created_at' => date('Y-m-d H:i:s')]);
			DBA::update('modsuite_queue', ['status' => 'resolved', 'updated_at' => date('Y-m-d H:i:s')], ['id' => (int) $entry['id']]);
			moderation_suite_audit($me, $decision === 'approve' ? 'follow_approved' : 'follow_rejected', 'contact:' . $cid, ['memo' => $memo, 'target_uid' => $targetUid, 'intro' => $introId, 'executed' => $done]);
			DI::sysmsg()->addInfo($done ? DI::l10n()->t('Follow decision applied.') : DI::l10n()->t('The introduction was already decided elsewhere; entry closed.'));
			break;

		case 'rule_save':
			$ruleId = (int) ($_POST['rule_id'] ?? 0);
			$type = (string) ($_POST['cond_type'] ?? '');
			$pattern = trim((string) ($_POST['pattern'] ?? ''));
			$actionKind = (string) ($_POST['action'] ?? '');
			if (!in_array($type, ['keyword', 'regex', 'domain', 'link_domain', 'follow_domain', 'follow_keyword', 'follow_regex'], true) || !in_array($actionKind, ['flag', 'log', 'sensitive', 'hold', 'reject'], true)) {
				DI::sysmsg()->addNotice(DI::l10n()->t('Invalid rule type or action.'));
				break;
			}
			$error = moderation_suite_validate_rule($type, $pattern);
			if ($error !== null) {
				DI::sysmsg()->addNotice($error);
				break;
			}
			$fields = [
				'name' => trim((string) ($_POST['name'] ?? '')) ?: 'rule',
				'enabled' => !empty($_POST['enabled']),
				'dry_run' => !empty($_POST['dry_run']),
				'priority' => (int) ($_POST['priority'] ?? 100),
				'condition_json' => json_encode(['type' => $type, 'pattern' => $pattern], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
				'action' => $actionKind,
				'notify' => in_array(($_POST['notify'] ?? ''), ['full', 'generic', 'silent'], true) ? (string) $_POST['notify'] : 'generic',
				'updated_at' => date('Y-m-d H:i:s'),
			];
			if ($ruleId > 0) {
				DBA::update('modsuite_rules', $fields, ['id' => $ruleId]);
				moderation_suite_audit($me, 'rule_updated', 'rule:' . $ruleId, ['name' => $fields['name'], 'action' => $actionKind]);
			} else {
				$fields['created_by'] = $me;
				$fields['created_at'] = date('Y-m-d H:i:s');
				DBA::insert('modsuite_rules', $fields);
				$ruleId = (int) DBA::lastInsertId();
				moderation_suite_audit($me, 'rule_created', 'rule:' . $ruleId, ['name' => $fields['name'], 'action' => $actionKind]);
			}
			moderation_suite_rules_bump();
			DI::sysmsg()->addInfo(DI::l10n()->t('Rule saved.'));
			break;

		case 'rule_toggle':
			$ruleId = (int) ($_POST['rule_id'] ?? 0);
			$rule = DBA::selectFirst('modsuite_rules', ['enabled'], ['id' => $ruleId]);
			if ($rule) {
				DBA::update('modsuite_rules', ['enabled' => empty($rule['enabled']), 'updated_at' => date('Y-m-d H:i:s')], ['id' => $ruleId]);
				moderation_suite_audit($me, empty($rule['enabled']) ? 'rule_enabled' : 'rule_disabled', 'rule:' . $ruleId, []);
				moderation_suite_rules_bump();
			}
			break;

		case 'rule_delete':
			$ruleId = (int) ($_POST['rule_id'] ?? 0);
			if ($ruleId > 0) {
				DBA::delete('modsuite_rules', ['id' => $ruleId]);
				moderation_suite_audit($me, 'rule_deleted', 'rule:' . $ruleId, []);
				moderation_suite_rules_bump();
			}
			break;

		case 'appeal_decide':
			$appealId = (int) ($_POST['appeal_id'] ?? 0);
			$decision = (string) ($_POST['decision'] ?? '');
			if ($memo === '') {
				DI::sysmsg()->addNotice(DI::l10n()->t('An internal memo is required to decide an appeal.'));
				break;
			}
			$appeal = DBA::selectFirst('modsuite_appeals', [], ['id' => $appealId, 'state' => 'pending']);
			if ($appeal && in_array($decision, ['approve', 'reject'], true)) {
				DBA::update('modsuite_appeals', [
					'state' => $decision === 'approve' ? 'approved' : 'rejected',
					'handler_uid' => $me,
					'resolved_at' => date('Y-m-d H:i:s'),
				], ['id' => $appealId]);
				moderation_suite_audit($me, 'appeal_' . $decision . 'd', 'appeal:' . $appealId, ['memo' => $memo]);
				if ($decision === 'approve') {
					$action = DBA::selectFirst('modsuite_actions', [], ['id' => (int) $appeal['action_id'], 'state' => 'active']);
					if ($action) {
						DBA::update('modsuite_actions', ['state' => 'lifted'], ['id' => $action['id']]);
						moderation_suite_sanction_enforce($action, false);
						moderation_suite_audit($me, 'sanction_lifted', 'contact:' . (int) $action['target_id'], ['action_id' => (int) $action['id'], 'memo' => 'appeal approved: ' . $memo]);
					}
				}
			}
			break;
	}
}

function moderation_suite_page_wrap(string $body): string
{
	return '<h1>' . DI::l10n()->t('Moderation Suite') . ' <small>' . DI::l10n()->t('(addon)') . '</small></h1>'
		. moderation_suite_nav_links()
		. $body;
}

function moderation_suite_nav_links(): string
{
	return '<p><a href="moderation_suite">' . DI::l10n()->t('Dashboard') . '</a> | '
		. '<a href="moderation_suite?view=queue">' . DI::l10n()->t('Work queue') . '</a> | '
		. '<a href="moderation_suite?view=users">' . DI::l10n()->t('Users') . '</a> | '
		. '<a href="moderation_suite?view=sanctions">' . DI::l10n()->t('Sanctions') . '</a> | '
		. '<a href="moderation_suite?view=holds">' . DI::l10n()->t('Held posts') . '</a> | '
		. '<a href="moderation_suite?view=rules">' . DI::l10n()->t('Rules') . '</a> | '
		. '<a href="moderation_suite?view=appeals">' . DI::l10n()->t('Appeals') . '</a></p>';
}

function moderation_suite_view_queue(): string
{
	$o = '<h2>' . DI::l10n()->t('Work queue') . '</h2>';
	$entries = DBA::selectToArray('modsuite_queue', [], ['status' => ['open', 'assigned']], ['order' => ['id' => false], 'limit' => 100]);
	if (!$entries) {
		return $o . '<p>' . DI::l10n()->t('No open entries.') . '</p>';
	}
	$o .= '<table class="table"><tr><th>#</th><th>' . DI::l10n()->t('Kind') . '</th><th>' . DI::l10n()->t('Target') . '</th><th>' . DI::l10n()->t('Status') . '</th><th>' . DI::l10n()->t('Assignee') . '</th><th>' . DI::l10n()->t('Created') . '</th></tr>';
	foreach ($entries as $e) {
		$o .= '<tr><td><a href="moderation_suite?view=entry&amp;id=' . (int) $e['id'] . '">' . (int) $e['id'] . '</a></td>'
			. '<td>' . moderation_suite_h((string) $e['kind']) . ($e['report_id'] ? ' (report #' . (int) $e['report_id'] . ')' : '') . '</td>'
			. '<td>' . moderation_suite_h(moderation_suite_contact_label((int) $e['target_contact_id'])) . '</td>'
			. '<td>' . moderation_suite_h((string) $e['status']) . '</td>'
			. '<td>' . ($e['assignee_uid'] ? (int) $e['assignee_uid'] : '-') . '</td>'
			. '<td>' . moderation_suite_h((string) $e['created_at']) . '</td></tr>';
	}
	return $o . '</table>';
}

function moderation_suite_view_entry(int $id): string
{
	$e = DBA::selectFirst('modsuite_queue', [], ['id' => $id]);
	if (!$e) {
		return '<p>' . DI::l10n()->t('Entry not found.') . '</p>';
	}
	$o = '<h2>' . DI::l10n()->t('Queue entry') . ' #' . $id . '</h2>';
	$o .= '<p>' . DI::l10n()->t('Kind') . ': ' . moderation_suite_h((string) $e['kind'])
		. ' / ' . DI::l10n()->t('Status') . ': ' . moderation_suite_h((string) $e['status'])
		. ' / ' . DI::l10n()->t('Target') . ': ' . moderation_suite_h(moderation_suite_contact_label((int) $e['target_contact_id'])) . '</p>';
	if ($e['kind'] === 'follow') {
		$follower = DBA::selectFirst('contact', ['name', 'url', 'nick', 'pending'], ['id' => (int) $e['target_contact_id']]);
		$targetUser = DBA::selectFirst('user', ['username'], ['uid' => (int) ($e['target_uid'] ?? 0)]);
		$o .= '<p>' . DI::l10n()->t('Follow request') . ': <strong>' . moderation_suite_h((string) ($follower['name'] ?? '')) . '</strong> '
			. moderation_suite_h((string) ($follower['url'] ?? '')) . ' → ' . moderation_suite_h((string) ($targetUser['username'] ?? '')) . '<br>'
			. ($e['report_id'] ? DI::l10n()->t('Status: held as a pending introduction (no Accept sent yet).') : DI::l10n()->t('Status: AUTO-APPROVED by core (post-hoc review) — the follower was already accepted; rejecting severs the relationship.'))
			. '</p>';
		if ((string) $e['status'] === 'open' || (string) $e['status'] === 'assigned') {
			$o .= '<form method="post" action="moderation_suite?view=entry&amp;id=' . $id . '">' . moderation_suite_token_field()
				. '<input type="hidden" name="ms_action" value="follow_decide"><input type="hidden" name="queue_id" value="' . $id . '">'
				. '<input type="text" name="memo" size="50" required placeholder="' . DI::l10n()->t('Internal memo (required)') . '"> '
				. '<button type="submit" name="decision" value="approve" class="btn btn-primary">' . DI::l10n()->t('Approve follow') . '</button> '
				. '<button type="submit" name="decision" value="reject" class="btn btn-default">' . DI::l10n()->t('Reject follow') . '</button></form>';
		}
	}
	if ($e['kind'] === 'report' && $e['report_id']) {
		$report = DBA::selectFirst('report', ['comment', 'status', 'created'], ['id' => (int) $e['report_id']]);
		if ($report) {
			$o .= '<p>' . DI::l10n()->t('Report text (moderators only, never shown to the target)') . ':<br><em>' . nl2br(moderation_suite_h((string) ($report['comment'] ?? ''))) . '</em></p>';
		}
		$o .= '<p><a href="moderation/reports">' . DI::l10n()->t('Open in the built-in moderation reports') . '</a></p>';
	}
	$tok = moderation_suite_token_field();
	$o .= '<form method="post" action="moderation_suite?view=entry&amp;id=' . $id . '">' . $tok
		. '<input type="hidden" name="ms_action" value="queue_assign"><input type="hidden" name="queue_id" value="' . $id . '">'
		. '<button type="submit" class="btn btn-default">' . DI::l10n()->t('Assign to me') . '</button></form>';

	$o .= '<h3>' . DI::l10n()->t('Internal notes') . '</h3>';
	$notes = DBA::selectToArray('modsuite_queue_notes', [], ['queue_id' => $id], ['order' => ['id' => false]]);
	foreach ($notes as $n) {
		$o .= '<p><small>' . moderation_suite_h((string) $n['created_at']) . ' / uid ' . (int) $n['uid'] . '</small><br>' . nl2br(moderation_suite_h((string) $n['body'])) . '</p>';
	}
	$o .= '<form method="post" action="moderation_suite?view=entry&amp;id=' . $id . '">' . $tok
		. '<input type="hidden" name="ms_action" value="note_add"><input type="hidden" name="queue_id" value="' . $id . '">'
		. '<textarea name="body" rows="3" cols="60" required></textarea><br>'
		. '<button type="submit" class="btn btn-default">' . DI::l10n()->t('Add note') . '</button></form>';

	$o .= '<h3>' . DI::l10n()->t('Close this entry') . '</h3>'
		. '<form method="post" action="moderation_suite?view=entry&amp;id=' . $id . '">' . $tok
		. '<input type="hidden" name="ms_action" value="queue_status"><input type="hidden" name="queue_id" value="' . $id . '">'
		. '<select name="status"><option value="resolved">resolved</option><option value="dismissed">dismissed</option><option value="open">open</option></select> '
		. '<input type="text" name="memo" size="50" placeholder="' . DI::l10n()->t('Internal memo (required to resolve/dismiss)') . '"> '
		. '<button type="submit" class="btn btn-default">' . DI::l10n()->t('Save status') . '</button></form>';

	$o .= '<h3>' . DI::l10n()->t('Sanction this entry\'s target') . '</h3>'
		. '<p>' . DI::l10n()->t('Use the form below to sanction the target of this entry (silence, freeze, …). To sanction someone else, find them in the')
		. ' <a href="moderation_suite?view=users">' . DI::l10n()->t('Users list') . '</a>.</p>';
	$o .= moderation_suite_sanction_form((int) $e['target_contact_id']);
	return $o;
}

/**
 * The public (uid=0) contact id for a local user, falling back to the
 * self contact. Sanctions resolve contact twins by URL either way;
 * the public copy is the id posts and queue entries carry.
 */
function moderation_suite_public_contact_id(int $uid): int
{
	$self = DBA::selectFirst('contact', ['id', 'url'], ['uid' => $uid, 'self' => true]);
	if (empty($self)) {
		return 0;
	}
	if (!empty($self['url'])) {
		$pub = DBA::selectFirst('contact', ['id'], ['uid' => 0, 'url' => (string) $self['url']]);
		if (!empty($pub['id'])) {
			return (int) $pub['id'];
		}
	}
	return (int) $self['id'];
}

/** All currently active sanction rows recorded against a contact (twins included). */
function moderation_suite_active_actions(int $contactId): array
{
	if (!DBStructure::existsTable('modsuite_actions')) {
		return [];
	}
	return DBA::selectToArray('modsuite_actions', ['id', 'action'], [
		'target_type' => 'user',
		'target_id' => moderation_suite_twin_ids($contactId),
		'state' => 'active',
	], ['order' => ['id' => true]]);
}

/** Active sanctions as links into the sanction detail/edit view. */
function moderation_suite_active_links(int $contactId): string
{
	$links = [];
	foreach (moderation_suite_active_actions($contactId) as $a) {
		$links[] = '<a href="moderation_suite?view=sanction&amp;id=' . (int) $a['id'] . '"><strong>'
			. moderation_suite_h((string) $a['action']) . '</strong></a>';
	}
	return $links ? implode(', ', $links) : '<small>' . DI::l10n()->t('none') . '</small>';
}

function moderation_suite_user_row(array $contact, bool $isLocal, string $profileUrl): string
{
	$contactId = (int) $contact['id'];
	$name = trim((string) ($contact['name'] ?? '')) ?: (string) ($contact['addr'] ?? ('#' . $contactId));
	$nameHtml = $profileUrl !== ''
		? '<a href="' . moderation_suite_h($profileUrl) . '">' . moderation_suite_h($name) . '</a>'
		: moderation_suite_h($name);
	return '<tr><td>' . $nameHtml . ' <small>(#' . $contactId . ')</small></td>'
		. '<td>' . moderation_suite_h((string) ($contact['addr'] ?? '')) . '</td>'
		. '<td>' . ($isLocal ? DI::l10n()->t('local') : DI::l10n()->t('remote')) . '</td>'
		. '<td>' . moderation_suite_active_links($contactId) . '</td>'
		. '<td><a href="moderation_suite?view=sanctions&amp;target=' . $contactId . '">'
		. DI::l10n()->t('Apply sanction (silence, freeze, …)') . '</a></td></tr>';
}

function moderation_suite_pager(array $params, string $pageKey, int $page, int $total, int $perPage): string
{
	$pages = max(1, (int) ceil($total / $perPage));
	if ($pages <= 1) {
		return '';
	}
	$mk = function (int $p) use ($params, $pageKey): string {
		$params[$pageKey] = $p;
		$qs = [];
		foreach ($params as $k => $v) {
			if ($v !== '' && $v !== null) {
				$qs[] = urlencode((string) $k) . '=' . urlencode((string) $v);
			}
		}
		return 'moderation_suite?' . implode('&amp;', $qs);
	};
	$o = '<p>';
	if ($page > 1) {
		$o .= '<a href="' . $mk($page - 1) . '">' . DI::l10n()->t('← Prev') . '</a> ';
	}
	$o .= DI::l10n()->t('Page') . ' ' . $page . ' / ' . $pages;
	if ($page < $pages) {
		$o .= ' <a href="' . $mk($page + 1) . '">' . DI::l10n()->t('Next →') . '</a>';
	}
	return $o . '</p>';
}

/**
 * User directory: local users are listed outright; remote contacts
 * are found by searching name / nick / address / URL. Every row
 * shows the active sanctions and links into the sanction form with
 * the target prefilled, so a moderator never has to know or type a
 * numeric contact id.
 */
function moderation_suite_view_users(): string
{
	$q = trim((string) ($_GET['q'] ?? ''));
	$perPage = 25;
	$lp = max(1, (int) ($_GET['lp'] ?? 1));
	$rp = max(1, (int) ($_GET['rp'] ?? 1));
	$o = '<h2>' . DI::l10n()->t('Users') . '</h2>';
	$o .= '<form method="get" action="moderation_suite">'
		. '<input type="hidden" name="view" value="users">'
		. '<input type="text" name="q" size="40" value="' . moderation_suite_h($q) . '" placeholder="'
		. DI::l10n()->t('Filter by name, @address or profile URL') . '"> '
		. '<button type="submit" class="btn btn-default">' . DI::l10n()->t('Filter') . '</button></form>';
	$head = '<table class="table"><tr><th>' . DI::l10n()->t('User') . '</th><th>' . DI::l10n()->t('Address')
		. '</th><th>' . DI::l10n()->t('Type') . '</th><th>' . DI::l10n()->t('Active sanctions') . '</th><th></th></tr>';

	// Local users (the filter applies to them too).
	$o .= '<h3>' . DI::l10n()->t('Local users') . '</h3>';
	$locals = [];
	$users = DBA::selectToArray('user', ['uid', 'username', 'nickname'], [], ['order' => ['uid' => true], 'limit' => 500]);
	foreach ($users as $u) {
		$cid = moderation_suite_public_contact_id((int) $u['uid']);
		if ($cid <= 0) {
			continue;
		}
		$contact = DBA::selectFirst('contact', ['id', 'name', 'addr', 'url'], ['id' => $cid]);
		if (!$contact) {
			continue;
		}
		if ($q !== '' && stripos((string) $contact['name'], $q) === false
			&& stripos((string) $contact['addr'], $q) === false
			&& stripos((string) $contact['url'], $q) === false
			&& stripos((string) $u['nickname'], $q) === false) {
			continue;
		}
		$contact['_profile'] = 'profile/' . (string) $u['nickname'];
		$locals[] = $contact;
	}
	if (!$locals) {
		$o .= '<p>' . DI::l10n()->t('No local users found.') . '</p>';
	} else {
		$o .= $head;
		foreach (array_slice($locals, ($lp - 1) * $perPage, $perPage) as $contact) {
			$o .= moderation_suite_user_row($contact, true, (string) $contact['_profile']);
		}
		$o .= '</table>';
		$o .= moderation_suite_pager(['view' => 'users', 'q' => $q, 'rp' => $rp], 'lp', $lp, count($locals), $perPage);
	}

	// Remote contacts: only via the filter (the table is far too big to list).
	if ($q !== '') {
		$o .= '<h3>' . DI::l10n()->t('Remote contacts matching') . ' "' . moderation_suite_h($q) . '"</h3>';
		if (mb_strlen($q) < 2) {
			$o .= '<p>' . DI::l10n()->t('Please search with at least 2 characters.') . '</p>';
		} else {
			$like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
			$where = "FROM `contact` WHERE `uid` = 0 AND (`name` LIKE ? OR `nick` LIKE ? OR `addr` LIKE ? OR `url` LIKE ?)";
			$countStmt = DBA::p("SELECT COUNT(*) AS c " . $where, $like, $like, $like, $like);
			$countRow = DBA::toArray($countStmt);
			$total = (int) ($countRow[0]['c'] ?? 0);
			$offset = ($rp - 1) * $perPage;
			$stmt = DBA::p(
				"SELECT `id`, `name`, `addr`, `url` " . $where . " ORDER BY `id` DESC LIMIT " . $perPage . " OFFSET " . $offset,
				$like,
				$like,
				$like,
				$like
			);
			$rows = DBA::toArray($stmt);
			if (!$rows) {
				$o .= '<p>' . DI::l10n()->t('No matching contacts.') . '</p>';
			} else {
				$o .= $head;
				foreach ($rows as $r) {
					$o .= moderation_suite_user_row($r, false, (string) ($r['url'] ?? ''));
				}
				$o .= '</table>';
				$o .= moderation_suite_pager(['view' => 'users', 'q' => $q, 'lp' => $lp], 'rp', $rp, $total, $perPage);
			}
		}
	}
	return $o;
}

function moderation_suite_sanction_form(int $contactId): string
{
	$tok = moderation_suite_token_field();
	$o = '<h3>' . DI::l10n()->t('Apply a sanction') . '</h3>'
		. '<form method="post" action="moderation_suite">' . $tok
		. '<input type="hidden" name="ms_action" value="sanction_create">'
		. ($contactId > 0
			? '<p>' . DI::l10n()->t('Target') . ': <strong>' . moderation_suite_h(moderation_suite_contact_label($contactId)) . '</strong>'
				. '<input type="hidden" name="target_contact_id" value="' . $contactId . '"> '
				. '<small>(' . DI::l10n()->t('to sanction someone else, find them in the') . ' <a href="moderation_suite?view=users">' . DI::l10n()->t('Users list') . '</a>)</small></p>'
			: '<p>' . DI::l10n()->t('Target contact id') . ': <input type="number" name="target_contact_id" value="" required> '
				. '<small>(' . DI::l10n()->t('or pick the target from the') . ' <a href="moderation_suite?view=users">' . DI::l10n()->t('Users list') . '</a>)</small></p>')
		. '<p>' . DI::l10n()->t('Sanction') . ': <select name="action_kind">'
		. '<option value="warn">warn</option><option value="watch">watch</option><option value="limit">limit</option>'
		. '<option value="heavy_silent">heavy_silent</option><option value="freeze">freeze</option><option value="suspend">suspend</option></select> '
		. DI::l10n()->t('Notify') . ': <select name="notify"><option value="generic">generic</option><option value="full">full</option><option value="silent">silent</option></select></p>'
		. '<p>' . DI::l10n()->t('Public reason code') . ': <input type="text" name="reason_code" size="30"> '
		. DI::l10n()->t('Expires in (days, 0 = none)') . ': <input type="number" name="expires_days" value="0" min="0" size="4"> '
		. DI::l10n()->t('Silent review in (days)') . ': <input type="number" name="review_days" value="7" min="1" size="4"></p>'
		. '<p>' . DI::l10n()->t('Internal memo (required)') . ':<br><textarea name="memo" rows="3" cols="60" required></textarea></p>'
		. '<button type="submit" class="btn btn-primary">' . DI::l10n()->t('Apply sanction') . '</button></form>'
		. '<p><small>' . DI::l10n()->t('limit/heavy_silent hold new posts provisionally (author-only visibility). freeze/suspend use core user/contact blocking. The memo is stored for admins/moderators only and is never shown to the target.') . '</small></p>';
	return $o;
}

/**
 * Sanction detail: full record (including the internal memo) plus an
 * edit form. Edits never rewrite history — a note explaining the
 * edit is required, appended to the memo, and the change is
 * audit-logged. Changing the sanction KIND is deliberately not
 * offered: lift this sanction and apply a new one instead, so the
 * enforcement ladder stays explicit.
 */
function moderation_suite_view_sanction(int $id): string
{
	$row = $id > 0 ? DBA::selectFirst('modsuite_actions', [], ['id' => $id]) : null;
	if (!$row) {
		return '<h2>' . DI::l10n()->t('Sanction') . '</h2><p>' . DI::l10n()->t('Sanction not found.') . '</p>';
	}
	$targetId = (int) $row['target_id'];
	$contact = DBA::selectFirst('contact', ['url'], ['id' => $targetId]);
	$profileUrl = (string) ($contact['url'] ?? '');
	$fmt = function ($v): string {
		return (empty($v) || $v === DBA::NULL_DATETIME) ? '-' : moderation_suite_h((string) $v);
	};
	$o = '<h2>' . DI::l10n()->t('Sanction') . ' #' . (int) $row['id'] . ' — ' . moderation_suite_h((string) $row['action']) . '</h2>';
	$o .= '<table class="table">'
		. '<tr><th>' . DI::l10n()->t('Target') . '</th><td>'
		. ($profileUrl !== '' ? '<a href="' . moderation_suite_h($profileUrl) . '">' : '')
		. moderation_suite_h(moderation_suite_contact_label($targetId))
		. ($profileUrl !== '' ? '</a>' : '') . '</td></tr>'
		. '<tr><th>' . DI::l10n()->t('State') . '</th><td>' . moderation_suite_h((string) $row['state']) . '</td></tr>'
		. '<tr><th>' . DI::l10n()->t('Notify') . '</th><td>' . moderation_suite_h((string) $row['notify']) . '</td></tr>'
		. '<tr><th>' . DI::l10n()->t('Public reason code') . '</th><td>' . moderation_suite_h((string) ($row['reason_code'] ?? '')) . '</td></tr>'
		. '<tr><th>' . DI::l10n()->t('Expires') . '</th><td>' . $fmt($row['expires_at']) . '</td></tr>'
		. '<tr><th>' . DI::l10n()->t('Silent review due') . '</th><td>' . $fmt($row['review_at']) . '</td></tr>'
		. '<tr><th>' . DI::l10n()->t('Applied by / at') . '</th><td>uid ' . (int) $row['actor_uid'] . ' / ' . $fmt($row['created_at']) . '</td></tr>'
		. '</table>';
	$o .= '<h3>' . DI::l10n()->t('Internal memo') . '</h3><pre style="white-space:pre-wrap">'
		. moderation_suite_h((string) ($row['memo'] ?? '')) . '</pre>';

	if (($row['state'] ?? '') === 'active') {
		$tok = moderation_suite_token_field();
		$sel = function (string $cur, string $v): string {
			return $cur === $v ? ' selected' : '';
		};
		$o .= '<h3>' . DI::l10n()->t('Edit this sanction') . '</h3>'
			. '<form method="post" action="moderation_suite?view=sanction&amp;id=' . (int) $row['id'] . '">' . $tok
			. '<input type="hidden" name="ms_action" value="sanction_edit">'
			. '<input type="hidden" name="action_id" value="' . (int) $row['id'] . '">'
			. '<p>' . DI::l10n()->t('Notify') . ': <select name="notify">'
			. '<option value="full"' . $sel((string) $row['notify'], 'full') . '>full</option>'
			. '<option value="generic"' . $sel((string) $row['notify'], 'generic') . '>generic</option>'
			. '<option value="silent"' . $sel((string) $row['notify'], 'silent') . '>silent</option></select> '
			. DI::l10n()->t('Public reason code') . ': <input type="text" name="reason_code" size="30" value="'
			. moderation_suite_h((string) ($row['reason_code'] ?? '')) . '"></p>'
			. '<p>' . DI::l10n()->t('Expires in (days)') . ': <input type="number" name="expires_days" value="0" size="4"> '
			. '<small>' . DI::l10n()->t('0 = keep current expiry, -1 = clear (no expiry), N = N days from now') . '</small></p>'
			. '<p>' . DI::l10n()->t('Edit note (required, appended to the memo)') . ':<br>'
			. '<textarea name="note" rows="3" cols="60" required></textarea></p>'
			. '<button type="submit" class="btn btn-primary">' . DI::l10n()->t('Save changes') . '</button></form>'
			. '<p><small>' . DI::l10n()->t('Changing the sanction kind is not possible here — lift this sanction and apply a new one, so each step of the ladder stays on record. A notification already sent at creation cannot be unsent; changing "notify" updates the record (and the silent-review deadline).') . '</small></p>';

		$o .= '<h3>' . DI::l10n()->t('Lift this sanction') . '</h3>'
			. '<form method="post" action="moderation_suite?view=sanction&amp;id=' . (int) $row['id'] . '">' . $tok
			. '<input type="hidden" name="ms_action" value="sanction_lift">'
			. '<input type="hidden" name="action_id" value="' . (int) $row['id'] . '">'
			. '<input type="text" name="memo" size="50" required placeholder="' . DI::l10n()->t('Internal memo (required)') . '"> '
			. '<button type="submit" class="btn btn-default">' . DI::l10n()->t('Lift sanction') . '</button></form>';
	}
	return $o;
}

function moderation_suite_view_sanctions(): string
{
	$o = '<h2>' . DI::l10n()->t('Active sanctions') . '</h2>';
	$rows = DBA::selectToArray('modsuite_actions', [], ['state' => 'active'], ['order' => ['id' => false], 'limit' => 100]);
	if (!$rows) {
		$o .= '<p>' . DI::l10n()->t('No active sanctions.') . '</p>';
	}
	$tok = moderation_suite_token_field();
	foreach ($rows as $r) {
		// Surface due silent reviews.
		$due = ($r['notify'] === 'silent' && !empty($r['review_at']) && $r['review_at'] !== DBA::NULL_DATETIME && strtotime((string) $r['review_at']) <= time())
			? ' <strong>' . DI::l10n()->t('REVIEW DUE') . '</strong>' : '';
		$o .= '<p>#' . (int) $r['id'] . ' <a href="moderation_suite?view=sanction&amp;id=' . (int) $r['id'] . '"><strong>' . moderation_suite_h((string) $r['action']) . '</strong></a> — '
			. moderation_suite_h(moderation_suite_contact_label((int) $r['target_id']))
			. ' / notify: ' . moderation_suite_h((string) $r['notify']) . $due . '<br>'
			. '<small>' . DI::l10n()->t('Memo') . ': ' . moderation_suite_h((string) ($r['memo'] ?? '')) . '</small></p>'
			. '<form method="post" action="moderation_suite?view=sanctions">' . $tok
			. '<input type="hidden" name="ms_action" value="sanction_lift"><input type="hidden" name="action_id" value="' . (int) $r['id'] . '">'
			. '<input type="text" name="memo" size="50" required placeholder="' . DI::l10n()->t('Internal memo (required)') . '"> '
			. '<button type="submit" class="btn btn-default">' . DI::l10n()->t('Lift sanction') . '</button></form>';
	}
	$target = (int) ($_GET['target'] ?? 0);
	if ($target > 0) {
		$o .= '<p><strong>' . DI::l10n()->t('Sanctioning') . ': '
			. moderation_suite_h(moderation_suite_contact_label($target)) . '</strong></p>';
	}
	$o .= moderation_suite_sanction_form($target);
	return $o;
}

function moderation_suite_view_holds(): string
{
	$o = '<h2>' . DI::l10n()->t('Held posts') . '</h2>';
	$rows = DBA::selectToArray('modsuite_holds', [], ['state' => 'held'], ['order' => ['id' => false], 'limit' => 100]);
	if (!$rows) {
		return $o . '<p>' . DI::l10n()->t('No held posts.') . '</p>';
	}
	$tok = moderation_suite_token_field();
	foreach ($rows as $r) {
		$data = json_decode((string) ($r['item_json'] ?? ''), true);
		$o .= '<p>#' . (int) $r['id'] . ' — ' . moderation_suite_h(moderation_suite_contact_label((int) $r['author_id']))
			. ' / ' . moderation_suite_h((string) $r['created_at']) . '<br><em>'
			. moderation_suite_h(mb_substr((string) ($data['body'] ?? ''), 0, 200)) . '</em></p>'
			. '<form method="post" action="moderation_suite?view=holds">' . $tok
			. '<input type="hidden" name="hold_id" value="' . (int) $r['id'] . '">'
			. '<input type="text" name="memo" size="50" required placeholder="' . DI::l10n()->t('Internal memo (required)') . '"> '
			. '<button type="submit" name="ms_action" value="hold_release" class="btn btn-default">' . DI::l10n()->t('Release (restore visibility)') . '</button> '
			. '<button type="submit" name="ms_action" value="hold_reject" class="btn btn-default">' . DI::l10n()->t('Reject (delete post)') . '</button></form>';
	}
	return $o;
}

function moderation_suite_view_appeals_manager(): string
{
	$o = '<h2>' . DI::l10n()->t('Appeals') . '</h2>';
	$rows = DBA::selectToArray('modsuite_appeals', [], ['state' => 'pending'], ['order' => ['id' => false], 'limit' => 100]);
	if (!$rows) {
		return $o . '<p>' . DI::l10n()->t('No pending appeals.') . '</p>';
	}
	$tok = moderation_suite_token_field();
	foreach ($rows as $r) {
		$o .= '<p>#' . (int) $r['id'] . ' / action #' . (int) $r['action_id'] . ' / uid ' . (int) $r['uid'] . '<br><em>'
			. nl2br(moderation_suite_h((string) $r['body'])) . '</em></p>'
			. '<form method="post" action="moderation_suite?view=appeals">' . $tok
			. '<input type="hidden" name="ms_action" value="appeal_decide"><input type="hidden" name="appeal_id" value="' . (int) $r['id'] . '">'
			. '<input type="text" name="memo" size="50" required placeholder="' . DI::l10n()->t('Internal memo (required)') . '"> '
			. '<button type="submit" name="decision" value="approve" class="btn btn-default">' . DI::l10n()->t('Approve (lift sanction)') . '</button> '
			. '<button type="submit" name="decision" value="reject" class="btn btn-default">' . DI::l10n()->t('Reject appeal') . '</button></form>';
	}
	return $o;
}

function moderation_suite_view_appeal_self(): string
{
	$me = DI::userSession()->getLocalUserId();
	if (!$me) {
		throw new \Friendica\Network\HTTPException\ForbiddenException();
	}
	$o = '<h2>' . DI::l10n()->t('Your sanctions and appeals') . '</h2>';
	$self = DBA::selectFirst('contact', ['id'], ['uid' => $me, 'self' => true]);
	$rows = $self ? DBA::selectToArray('modsuite_actions', [], ['target_type' => 'user', 'target_id' => moderation_suite_twin_ids((int) $self['id']), 'state' => 'active'], ['order' => ['id' => false]]) : [];
	if (!$rows) {
		return $o . '<p>' . DI::l10n()->t('You have no active sanctions.') . '</p>';
	}
	$tok = moderation_suite_token_field();
	foreach ($rows as $r) {
		// The target only ever sees the public reason code, never the memo.
		$o .= '<p><strong>' . moderation_suite_h((string) $r['action']) . '</strong>'
			. ($r['reason_code'] ? ' — ' . moderation_suite_h((string) $r['reason_code']) : '')
			. ' / ' . moderation_suite_h((string) $r['created_at']) . '</p>'
			. '<form method="post" action="moderation_suite?view=appeal">' . $tok
			. '<input type="hidden" name="ms_action" value="appeal_submit"><input type="hidden" name="action_id" value="' . (int) $r['id'] . '">'
			. '<textarea name="body" rows="3" cols="60" required></textarea><br>'
			. '<button type="submit" class="btn btn-default">' . DI::l10n()->t('Submit appeal') . '</button></form>';
	}
	$o .= '<p><small>' . DI::l10n()->t('Note: accounts under freeze/suspend cannot sign in; in that case appeals arrive by email with a token (planned).') . '</small></p>';
	return $o;
}

/* ================= v0.3: rule management + engine hardening ================= */

/*
 * Regex evaluation guard: run with a lowered PCRE backtrack limit.
 * A backtrack-limit blowout (or compile error) counts as a failure
 * for the rule; 3 consecutive failures auto-disable the rule and
 * leave an audit entry plus a queue entry for the managers
 * (circuit breaker), so one bad pattern cannot stall every insert.
 */
/*
 * Rule regexes are stored WITHOUT delimiters (like other Friendica
 * addons); wrap them here. A pattern that itself starts and ends
 * with the same classic delimiter is used as-is.
 */
function moderation_suite_regex_wrap(string $pattern): string
{
	if (strlen($pattern) >= 2) {
		$first = $pattern[0];
		if (in_array($first, ['/', '#', '~', '%', '!'], true)) {
			$end = strrpos($pattern, $first);
			if ($end > 0 && preg_match('/^[a-zA-Z]*$/', substr($pattern, $end + 1))) {
				return $pattern;
			}
		}
	}
	return '~' . str_replace('~', '\\~', $pattern) . '~';
}

function moderation_suite_regex_match(int $ruleId, string $pattern, string $subject): bool
{
	$pattern = moderation_suite_regex_wrap($pattern);
	$old = ini_get('pcre.backtrack_limit');
	ini_set('pcre.backtrack_limit', '100000');
	$result = @preg_match($pattern, $subject);
	$error = preg_last_error();
	if ($old !== false) {
		ini_set('pcre.backtrack_limit', (string) $old);
	}
	if ($result === false || $error !== PREG_NO_ERROR) {
		$fails = (int) DI::config()->get('moderation_suite', 'regex_fail_' . $ruleId, 0) + 1;
		DI::config()->set('moderation_suite', 'regex_fail_' . $ruleId, $fails);
		DI::logger()->warning('moderation_suite: regex failure', ['rule_id' => $ruleId, 'fails' => $fails, 'pcre_error' => $error]);
		if ($fails >= 3) {
			DBA::update('modsuite_rules', ['enabled' => false, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $ruleId]);
			DI::config()->set('moderation_suite', 'regex_fail_' . $ruleId, 0);
			moderation_suite_audit(0, 'rule_auto_disabled', 'rule:' . $ruleId, ['reason' => 'regex failures (circuit breaker)']);
			moderation_suite_queue_add('machine', 0, 0, 0, $ruleId);
			moderation_suite_rules_bump();
		}
		return false;
	}
	if ((int) DI::config()->get('moderation_suite', 'regex_fail_' . $ruleId, 0) > 0) {
		DI::config()->set('moderation_suite', 'regex_fail_' . $ruleId, 0);
	}
	return $result === 1;
}

/*
 * Save-time rule validation. Regexes must compile, stay within a
 * length cap, and pass a nested-quantifier heuristic plus a timed
 * trial against sample strings (ReDoS screening). This is a screen,
 * not a proof; the runtime circuit breaker above is the backstop.
 */
function moderation_suite_validate_rule(string $type, string $pattern): ?string
{
	if ($pattern === '' || mb_strlen($pattern) > 512) {
		return DI::l10n()->t('Pattern must be 1-512 characters.');
	}
	if ($type === 'regex' || $type === 'follow_regex') {
		$wrapped = moderation_suite_regex_wrap($pattern);
		if (@preg_match($wrapped, '') === false) {
			return DI::l10n()->t('The regex does not compile.');
		}
		// Nested quantifiers like (a+)+ are the classic ReDoS shape.
		if (preg_match('/\([^()]*[+*][^()]*\)\s*[+*{]/', $pattern) || preg_match('/\([^()]*\|[^()]*\)\s*[+*{]/', $pattern)) {
			return DI::l10n()->t('The regex contains a nested quantifier or quantified alternation group (ReDoS risk) and was rejected.');
		}
		$samples = [str_repeat('a', 5000), str_repeat('ab ', 2000), str_repeat('https://example.invalid/x ', 500)];
		foreach ($samples as $sample) {
			$start = microtime(true);
			ini_set('pcre.backtrack_limit', '100000');
			@preg_match($wrapped, $sample);
			$error = preg_last_error();
			$elapsed = microtime(true) - $start;
			if ($error !== PREG_NO_ERROR || $elapsed > 0.25) {
				return DI::l10n()->t('The regex failed the ReDoS trial run against sample text and was rejected.');
			}
		}
	}
	if (($type === 'domain' || $type === 'link_domain' || $type === 'follow_domain') && !preg_match('/^[a-z0-9.*?-]+$/i', $pattern)) {
		return DI::l10n()->t('Domain patterns may only contain letters, digits, dots, hyphens and wildcards.');
	}
	return null;
}

function moderation_suite_rules_bump(): void
{
	$v = (int) DI::config()->get('moderation_suite', 'rules_version', 0) + 1;
	DI::config()->set('moderation_suite', 'rules_version', $v);
}

function moderation_suite_view_rules(): string
{
	$o = '<h2>' . DI::l10n()->t('Policy rules') . '</h2>';
	$rows = DBA::selectToArray('modsuite_rules', [], [], ['order' => ['priority' => false, 'id' => false]]);
	$tok = moderation_suite_token_field();
	if ($rows) {
		$o .= '<table class="table"><tr><th>#</th><th>' . DI::l10n()->t('Name') . '</th><th>' . DI::l10n()->t('Condition') . '</th><th>' . DI::l10n()->t('Action') . '</th><th>prio</th><th>dry</th><th>on</th><th></th></tr>';
		foreach ($rows as $r) {
			$cond = json_decode((string) $r['condition_json'], true);
			$o .= '<tr><td>' . (int) $r['id'] . '</td><td>' . moderation_suite_h((string) $r['name']) . '</td>'
				. '<td>' . moderation_suite_h((string) ($cond['type'] ?? '')) . ': ' . moderation_suite_h(mb_substr((string) ($cond['pattern'] ?? ''), 0, 60)) . '</td>'
				. '<td>' . moderation_suite_h((string) $r['action']) . '</td><td>' . (int) $r['priority'] . '</td>'
				. '<td>' . (!empty($r['dry_run']) ? '✓' : '') . '</td><td>' . (!empty($r['enabled']) ? '✓' : '') . '</td>'
				. '<td><a href="moderation_suite?view=rule&amp;id=' . (int) $r['id'] . '">' . DI::l10n()->t('Edit') . '</a> '
				. '<form method="post" action="moderation_suite?view=rules" style="display:inline">' . $tok
				. '<input type="hidden" name="ms_action" value="rule_toggle"><input type="hidden" name="rule_id" value="' . (int) $r['id'] . '">'
				. '<button type="submit" class="btn btn-default btn-xs">' . (!empty($r['enabled']) ? DI::l10n()->t('Disable') : DI::l10n()->t('Enable')) . '</button></form> '
				. '<form method="post" action="moderation_suite?view=rules" style="display:inline">' . $tok
				. '<input type="hidden" name="ms_action" value="rule_delete"><input type="hidden" name="rule_id" value="' . (int) $r['id'] . '">'
				. '<button type="submit" class="btn btn-default btn-xs">' . DI::l10n()->t('Delete') . '</button></form></td></tr>';
		}
		$o .= '</table>';
	} else {
		$o .= '<p>' . DI::l10n()->t('No rules yet.') . '</p>';
	}
	$o .= moderation_suite_rule_form(null);
	return $o;
}

function moderation_suite_rule_form(?array $rule): string
{
	$tok = moderation_suite_token_field();
	$cond = $rule ? (json_decode((string) $rule['condition_json'], true) ?: []) : [];
	$id = $rule ? (int) $rule['id'] : 0;
	$o = '<h3>' . ($rule ? DI::l10n()->t('Edit rule') . ' #' . $id : DI::l10n()->t('New rule')) . '</h3>'
		. '<form method="post" action="moderation_suite?view=rules">' . $tok
		. '<input type="hidden" name="ms_action" value="rule_save"><input type="hidden" name="rule_id" value="' . $id . '">'
		. '<p>' . DI::l10n()->t('Name') . ': <input type="text" name="name" size="40" required value="' . moderation_suite_h((string) ($rule['name'] ?? '')) . '"> '
		. DI::l10n()->t('Priority') . ': <input type="number" name="priority" value="' . (int) ($rule['priority'] ?? 100) . '" size="5"></p>'
		. '<p>' . DI::l10n()->t('Condition') . ': <select name="cond_type">'
		. '<option value="keyword"' . (($cond['type'] ?? '') === 'keyword' ? ' selected' : '') . '>keyword</option>'
		. '<option value="regex"' . (($cond['type'] ?? '') === 'regex' ? ' selected' : '') . '>regex</option>'
		. '<option value="domain"' . (($cond['type'] ?? '') === 'domain' ? ' selected' : '') . '>domain (author)</option>'
		. '<option value="link_domain"' . (($cond['type'] ?? '') === 'link_domain' ? ' selected' : '') . '>link_domain</option>'
		. '<option value="follow_domain"' . (($cond['type'] ?? '') === 'follow_domain' ? ' selected' : '') . '>follow_domain (follower server)</option>'
		. '<option value="follow_keyword"' . (($cond['type'] ?? '') === 'follow_keyword' ? ' selected' : '') . '>follow_keyword (follower name/url)</option>'
		. '<option value="follow_regex"' . (($cond['type'] ?? '') === 'follow_regex' ? ' selected' : '') . '>follow_regex (follower name/url)</option></select> '
		. '<input type="text" name="pattern" size="50" required value="' . moderation_suite_h((string) ($cond['pattern'] ?? '')) . '"></p>'
		. '<p>' . DI::l10n()->t('Action') . ': <select name="action">'
		. '<option value="flag"' . (($rule['action'] ?? '') === 'flag' ? ' selected' : '') . '>flag (queue)</option>'
		. '<option value="log"' . (($rule['action'] ?? '') === 'log' ? ' selected' : '') . '>log</option>'
		. '<option value="sensitive"' . (($rule['action'] ?? '') === 'sensitive' ? ' selected' : '') . '>sensitive</option>'
		. '<option value="hold"' . (($rule['action'] ?? '') === 'hold' ? ' selected' : '') . '>hold</option>'
		. '<option value="reject"' . (($rule['action'] ?? '') === 'reject' ? ' selected' : '') . '>reject</option></select> '
		. DI::l10n()->t('Notify') . ': <select name="notify"><option value="generic">generic</option><option value="full">full</option><option value="silent">silent</option></select></p>'
		. '<p><label><input type="checkbox" name="enabled" value="1"' . (!empty($rule['enabled']) || !$rule ? ' checked' : '') . '> ' . DI::l10n()->t('Enabled') . '</label> '
		. '<label><input type="checkbox" name="dry_run" value="1"' . (!empty($rule['dry_run']) || !$rule ? ' checked' : '') . '> ' . DI::l10n()->t('Dry-run (log only)') . '</label></p>'
		. '<button type="submit" class="btn btn-primary">' . DI::l10n()->t('Save rule') . '</button></form>'
		. '<p><small>' . DI::l10n()->t('Regexes are written WITHOUT delimiters (e.g. spam|scam[0-9]+). They are screened at save time (compile, nested-quantifier heuristic, timed trial) and guarded at runtime by a backtrack limit with an auto-disable circuit breaker after 3 consecutive failures.') . '</small></p>';
	return $o;
}

function moderation_suite_view_rule(int $id): string
{
	$rule = DBA::selectFirst('modsuite_rules', [], ['id' => $id]);
	if (!$rule) {
		return '<p>' . DI::l10n()->t('Rule not found.') . '</p>';
	}
	return '<h2>' . DI::l10n()->t('Policy rules') . '</h2>' . moderation_suite_rule_form($rule);
}

/* ================= v0.4: inbound follow screening ================= */

/*
 * FollowGate (addon implementation): core holds follows to normal
 * accounts as pending introductions (no Accept is sent until the
 * user approves), so a throttled cron mirrors condition-matching
 * intros into the queue for moderator review. Accounts whose
 * page-flags make core auto-approve cannot be pre-held by an addon;
 * their new followers are flagged for post-hoc review instead
 * (rejecting severs the relationship). A pre-acceptance gate for
 * those accounts is the FollowGate core-patch seam.
 */
function moderation_suite_match_follow_rule(array $contact): ?array
{
	if (!DBStructure::existsTable('modsuite_rules')) {
		return null;
	}
	$rules = DBA::selectToArray('modsuite_rules', [], ['enabled' => true], ['order' => ['priority' => false, 'id' => false]]);
	$subject = (string) ($contact['name'] ?? '') . ' ' . (string) ($contact['nick'] ?? '') . ' ' . (string) ($contact['url'] ?? '');
	$host = (string) (parse_url((string) ($contact['url'] ?? ''), PHP_URL_HOST) ?? '');
	foreach ($rules as $rule) {
		$cond = json_decode((string) $rule['condition_json'], true);
		$type = (string) ($cond['type'] ?? '');
		$pattern = (string) ($cond['pattern'] ?? '');
		if ($pattern === '') {
			continue;
		}
		$matched = false;
		switch ($type) {
			case 'follow_domain':
				$matched = fnmatch(mb_strtolower($pattern), mb_strtolower($host));
				break;
			case 'follow_keyword':
				$matched = mb_stripos($subject, $pattern) !== false;
				break;
			case 'follow_regex':
				$matched = moderation_suite_regex_match((int) $rule['id'], $pattern, $subject);
				break;
		}
		if ($matched) {
			return $rule;
		}
	}
	return null;
}

function moderation_suite_queue_add_follow(int $introId, int $contactId, int $targetUid, int $ruleId): int
{
	$now = date('Y-m-d H:i:s');
	DBA::insert('modsuite_queue', [
		'kind' => 'follow',
		'report_id' => $introId,
		'uri_id' => 0,
		'target_contact_id' => $contactId,
		'target_uid' => $targetUid,
		'rule_id' => $ruleId,
		'status' => 'open',
		'created_at' => $now,
		'updated_at' => $now,
	]);
	return (int) DBA::lastInsertId();
}

function moderation_suite_sync_follows(): void
{
	if (!DBStructure::existsTable('modsuite_queue') || !DBStructure::existsTable('intro')) {
		return;
	}
	// 1) Pending introductions (core is holding these; no Accept sent).
	$intros = DBA::selectToArray('intro', ['id', 'uid', 'contact-id'], [], ['order' => ['id' => true], 'limit' => 200]);
	foreach ($intros as $intro) {
		$introId = (int) $intro['id'];
		if (DBA::exists('modsuite_queue', ['kind' => 'follow', 'report_id' => $introId])) {
			continue;
		}
		$contact = DBA::selectFirst('contact', ['id', 'name', 'nick', 'url', 'pending'], ['id' => (int) $intro['contact-id']]);
		if (!$contact || empty($contact['pending'])) {
			continue;
		}
		$rule = moderation_suite_match_follow_rule($contact);
		if (!$rule) {
			continue;
		}
		if (!empty($rule['dry_run']) || moderation_suite_dry_run()) {
			if (!DBA::exists('modsuite_audit', ['action' => 'follow_match_dry_run', 'target' => 'intro:' . $introId])) {
				moderation_suite_audit(0, 'follow_match_dry_run', 'intro:' . $introId, ['rule_id' => (int) $rule['id'], 'follower' => (string) $contact['url']]);
			}
			continue;
		}
		moderation_suite_queue_add_follow($introId, (int) $contact['id'], (int) $intro['uid'], (int) $rule['id']);
		moderation_suite_audit(0, 'follow_held', 'intro:' . $introId, ['rule_id' => (int) $rule['id'], 'follower' => (string) $contact['url'], 'target_uid' => (int) $intro['uid']]);
	}
	// 2) Auto-approved followers (post-hoc review): recent, accepted,
	//    ActivityPub followers without an introduction.
	if (!DBStructure::existsTable('contact')) {
		return;
	}
	$since = date('Y-m-d H:i:s', time() - 48 * 3600);
	$contacts = DBA::p(
		"SELECT `id`, `name`, `nick`, `url`, `uid` FROM `contact` WHERE `uid` > 0 AND `pending` = 0 AND `rel` IN (1, 3) AND `network` = 'apub' AND `created` > ? ORDER BY `id` DESC LIMIT 200",
		$since
	);
	if ($contacts) {
		foreach (DBA::toArray($contacts) as $contact) {
			$cid = (int) $contact['id'];
			if (DBA::exists('modsuite_queue', ['kind' => 'follow', 'target_contact_id' => $cid])) {
				continue;
			}
			if (DBA::exists('intro', ['contact-id' => $cid])) {
				continue;
			}
			$rule = moderation_suite_match_follow_rule($contact);
			if (!$rule) {
				continue;
			}
			if (!empty($rule['dry_run']) || moderation_suite_dry_run()) {
				if (!DBA::exists('modsuite_audit', ['action' => 'follow_match_dry_run', 'target' => 'contact:' . $cid])) {
					moderation_suite_audit(0, 'follow_match_dry_run', 'contact:' . $cid, ['rule_id' => (int) $rule['id'], 'follower' => (string) $contact['url'], 'auto_approved' => true]);
				}
				continue;
			}
			moderation_suite_queue_add_follow(0, $cid, (int) $contact['uid'], (int) $rule['id']);
			moderation_suite_audit(0, 'follow_auto_flagged', 'contact:' . $cid, ['rule_id' => (int) $rule['id'], 'follower' => (string) $contact['url'], 'target_uid' => (int) $contact['uid']]);
		}
	}
}
