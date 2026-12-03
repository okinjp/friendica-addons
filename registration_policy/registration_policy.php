<?php
/**
 * Name: Registration Policy
 * Description: Per-domain policy decisions for Friendica registration (OPEN/APPROVE/REJECT)
 * Version: 1.9.0
 * Author: registration_policy contributors
 *
 * Directory layout follows friendica-addons conventions:
 *   registration_policy.php        - this file (entry point)
 *   composer.json                  - PSR-4 autoload
 *   src/                           - classes (PSR-4: RegistrationPolicy\)
 *   templates/                     - Smarty templates (admin_*.tpl, notice_reject.tpl)
 *   lang/{C,de,ja}/strings.php     - language files (C = English fallback)
 *   bin/                           - CLI tools
 *   doc/en/                        - documentation
 */

use Friendica\Core\Hook;
use Friendica\Core\Renderer;
use Friendica\Core\Worker;
use Friendica\Database\DBA;
use Friendica\Database\DBStructure;
use Friendica\DI;

/**
 * Hook and database bootstrap.
 *
 * Registers:
 *   - dbstructure_definition:    7 tables declared
 *   - register_post (legacy):    REJECT injection (clears the real email fields)
 *   - register_account (legacy): audit logging
 *   - addon_settings / _post:    settings page under /admin/addons
 *   - cron:                      periodic external-source sync
 *   - <addon>_module / _content: /registration_policy/<section>
 */
function registration_policy_install(): void
{
    Hook::register('dbstructure_definition', __FILE__, 'registration_policy_dbstructure_definition');
    Hook::register('register_post',    __FILE__, 'registration_policy_register_post');
    Hook::register('register_account', __FILE__, 'registration_policy_register_account');
    Hook::register('addon_settings',                        __FILE__, 'registration_policy_addon_settings');
    Hook::register('addon_settings_post',                   __FILE__, 'registration_policy_addon_settings_post');
    Hook::register('cron',                                  __FILE__, 'registration_policy_cron');

    DBStructure::performUpdate();
    registration_policy_create_tables();

    // Generate the per-install audit salt on first install (B917).
    try {
        \RegistrationPolicy\Repository\AuditRepository::ensureSalt();
    } catch (\Throwable $e) {
        // best effort; ensureSalt() also runs lazily on first audit write
    }
}

/**
 * Schema state and explicit initialization (B910-2, redesigned v1.8.0).
 *
 * DBStructure::performUpdate() inside install() cannot see tables a
 * newer addon version adds: while the addon is being enabled, its own
 * dbstructure_definition is not yet part of the definition the update
 * diffs against in that process, and `bin/console dbstructure update`
 * is gated by the core build number, so a table added by an addon
 * upgrade may never be created (observed in the lab with
 * registration_policy_mx_rules, v1.4.0).
 *
 * Up to v1.7.3 the missing tables were recreated silently from the
 * hook entry points. Since v1.8.0 there is no automatic repair on
 * request paths (decision by the instance admin, 2026-12-03): tables
 * are created at install() time, and afterwards a broken database
 * state is surfaced as a warning in the admin UI with an explicit
 * "Initialize database" button. Registration fails open while the
 * database is incomplete, as designed.
 */

/** @return string[] Names of this addon's tables that do not exist. */
function registration_policy_missing_tables(): array
{
    try {
        $database = [];
        registration_policy_dbstructure_definition($database);
        $present = DBA::toArray(DBA::select('INFORMATION_SCHEMA.TABLES', ['TABLE_NAME'], [
            'TABLE_SCHEMA' => DBA::databaseName(),
            'TABLE_NAME'   => array_keys($database),
        ]));
        $found = array_map(static fn(array $row): string => (string)$row['TABLE_NAME'], $present);
        return array_values(array_diff(array_keys($database), $found));
    } catch (\Throwable $e) {
        // The check is advisory; a failed check must not raise a
        // false alarm on every admin page.
        return [];
    }
}

/**
 * Creates any missing tables with the core's own SQL writer.
 *
 * @return string[] Names of the tables that were created.
 */
function registration_policy_create_tables(): array
{
    $created = [];
    try {
        $database = [];
        registration_policy_dbstructure_definition($database);
        foreach (registration_policy_missing_tables() as $name) {
            DBA::e(\Friendica\Util\Writer\DbaDefinitionSqlWriter::createTable($name, $database[$name]));
            $exists = DBA::selectFirst('INFORMATION_SCHEMA.TABLES', ['TABLE_NAME'], [
                'TABLE_SCHEMA' => DBA::databaseName(),
                'TABLE_NAME'   => $name,
            ]);
            if (DBA::isResult($exists)) {
                $created[] = $name;
            }
        }
        if (registration_policy_missing_tables() === []) {
            DI::keyValue()->set('registration_policy.schema_rev', '3');
        }
    } catch (\Throwable $e) {
        DI::logger()->warning('[registration_policy] table creation failed: ' . $e->getMessage());
    }
    return $created;
}

/**
 * Plain-function wrapper for the register_post hook (B96-1).
 *
 * @param array<string,mixed> $data Hook payload (by ref).
 */
function registration_policy_register_post(array &$data): void
{
    // No schema work on request paths since v1.8.0: a broken database
    // state is reported in the admin UI instead of repaired silently.
    \RegistrationPolicy\Hook\RegisterPostHook::handle($data);
}

/**
 * Plain-function wrapper for the register_account hook (B96-1).
 *
 * @param mixed $data New user's uid (int) from the bridge.
 */
function registration_policy_register_account($data): void
{
    \RegistrationPolicy\Hook\AccountRegisterHook::handle($data);
}

function registration_policy_uninstall(): void
{
    Hook::unregister('dbstructure_definition', __FILE__, 'registration_policy_dbstructure_definition');
    Hook::unregister('register_post',          __FILE__, 'registration_policy_register_post');
    Hook::unregister('register_account',       __FILE__, 'registration_policy_register_account');
    Hook::unregister('addon_settings',         __FILE__, 'registration_policy_addon_settings');
    Hook::unregister('addon_settings_post',    __FILE__, 'registration_policy_addon_settings_post');
    Hook::unregister('cron',                   __FILE__, 'registration_policy_cron');

    // Config and keyValue state intentionally stay in place, like the
    // tables and audit data: disabling the addon is a routine admin
    // action, and deleting audit_salt here would silently reset the
    // audit hash salt (and drop the admin's policy settings) on the
    // next enable. Observed on production 2026-12-02 (B916), where a
    // disable/enable cycle wiped the whole config category; the code
    // now only unregisters hooks, matching the "disable leaves no
    // trace in hook" contract without destroying state.
}

/**
 * Module marker. Enables /registration_policy URL routing via the module pattern.
 */
function registration_policy_module(): void
{
}

/**
 * Adds 7 tables to the dbstructure via the standard filter hook.
 *
 * Schema is defined per friendica-develop conventions:
 *   https://github.com/friendica/friendica/blob/develop/static/dbstructure.config.php
 *
 * @param array $database Reference to the DBStructure definition array.
 */
function registration_policy_dbstructure_definition(array &$database): void
{
    $database['registration_policy_admin_log'] = [
        'comment' => 'registration_policy: administrative change log (manual vs sync origin)',
        'fields'  => [
            'id'         => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
            'origin'     => ['type' => 'varchar(16)',  'not null' => '1', 'default' => ''],
            'actor'      => ['type' => 'varchar(190)', 'not null' => '1', 'default' => ''],
            'event'      => ['type' => 'varchar(64)',  'not null' => '1', 'default' => ''],
            'detail'     => ['type' => 'varchar(512)', 'not null' => '1', 'default' => ''],
            'created_at' => ['type' => 'datetime',     'not null' => '1', 'default' => '0000-00-00 00:00:00'],
        ],
        'indexes' => [
            'PRIMARY'    => ['id'],
            'created_at' => ['created_at'],
            'origin'     => ['origin'],
        ],
    ];

    $database['registration_policy_mx_rules'] = [
        'comment' => 'registration_policy: blocked MX host patterns (Mastodon-style MX blocks)',
        'fields'  => [
            'id'          => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
            'host'        => ['type' => 'varchar(255)', 'not null' => '1', 'default' => ''],
            'description' => ['type' => 'text'],
            'enabled'     => ['type' => 'boolean',      'not null' => '1', 'default' => '1'],
            'created_at'  => ['type' => 'datetime',     'not null' => '1', 'default' => '0000-00-00 00:00:00'],
            'updated_at'  => ['type' => 'datetime',     'not null' => '1', 'default' => '0000-00-00 00:00:00'],
        ],
        'indexes' => [
            'PRIMARY' => ['id'],
            'host'    => ['host'],
        ],
    ];

    $database['registration_policy_local_rules'] = [
        'comment' => 'registration_policy: per-domain local rules',
        'fields'  => [
            'id'          => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
            'domain'      => ['type' => 'varchar(255)', 'not null' => '1', 'default' => ''],
            'action'      => ['type' => 'varchar(16)',  'not null' => '1', 'default' => ''],
            'description' => ['type' => 'text'],
            'enabled'     => ['type' => 'boolean',      'not null' => '1', 'default' => '1'],
            'priority'    => ['type' => 'int unsigned', 'not null' => '1', 'default' => '100'],
            'created_at'  => ['type' => 'datetime',     'not null' => '1', 'default' => '0000-00-00 00:00:00'],
            'updated_at'  => ['type' => 'datetime',     'not null' => '1', 'default' => '0000-00-00 00:00:00'],
        ],
        'indexes' => [
            'PRIMARY'         => ['id'],
            'domain'          => ['domain'],
            'enabled_priority'=> ['enabled', 'priority'],
        ],
    ];

    $database['registration_policy_external_sources'] = [
        'comment' => 'registration_policy: external domain list sources',
        'fields'  => [
            'id'              => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
            'name'            => ['type' => 'varchar(255)', 'not null' => '1', 'default' => ''],
            'url'             => ['type' => 'varchar(512)', 'not null' => '1', 'default' => ''],
            'action'          => ['type' => 'varchar(16)',  'not null' => '1', 'default' => 'REJECT'],
            'etag'            => ['type' => 'varchar(255)'],
            'last_modified'   => ['type' => 'varchar(255)'],
            'last_fetched_at' => ['type' => 'datetime',     'not null' => '1', 'default' => '0000-00-00 00:00:00'],
            'last_status'     => ['type' => 'smallint unsigned'],
            'last_error'      => ['type' => 'text'],
            'enabled'         => ['type' => 'boolean',      'not null' => '1', 'default' => '1'],
            'fetch_interval'  => ['type' => 'int unsigned', 'not null' => '1', 'default' => '3600'],
            'created_at'      => ['type' => 'datetime',     'not null' => '1', 'default' => '0000-00-00 00:00:00'],
            'updated_at'      => ['type' => 'datetime',     'not null' => '1', 'default' => '0000-00-00 00:00:00'],
        ],
        'indexes' => [
            'PRIMARY'    => ['id'],
            'enabled'    => ['enabled'],
        ],
    ];

    $database['registration_policy_external_entries'] = [
        'comment' => 'registration_policy: entries parsed from external sources',
        'fields'  => [
            'id'              => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
            'source_id'       => ['type' => 'int unsigned', 'not null' => '1', 'default' => '0'],
            'domain'          => ['type' => 'varchar(255)', 'not null' => '1', 'default' => ''],
            'action_override' => ['type' => 'varchar(16)'],
            'raw_line'        => ['type' => 'text'],
            'created_at'      => ['type' => 'datetime',     'not null' => '1', 'default' => '0000-00-00 00:00:00'],
        ],
        'indexes' => [
            'PRIMARY'     => ['id'],
            'source_id'   => ['source_id'],
            'domain'      => ['domain'],
        ],
    ];

    $database['registration_policy_audit'] = [
        'comment' => 'registration_policy: evaluation audit log',
        'fields'  => [
            'id'            => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
            'email_hash'    => ['type' => 'varbinary(32)'],
            'domain'        => ['type' => 'varchar(255)', 'not null' => '1', 'default' => ''],
            'action'        => ['type' => 'varchar(16)',  'not null' => '1', 'default' => ''],
            'matched_rule'  => ['type' => 'varchar(255)'],
            'source'        => ['type' => 'varchar(32)',  'not null' => '1', 'default' => 'default'],
            'evaluated_at'  => ['type' => 'datetime',     'not null' => '1', 'default' => '0000-00-00 00:00:00'],
        ],
        'indexes' => [
            'PRIMARY'        => ['id'],
            'domain'         => ['domain'],
            'evaluated_at'   => ['evaluated_at'],
        ],
    ];

    $database['registration_policy_compiled_cache'] = [
        'comment' => 'registration_policy: compiled ruleset cache',
        'fields'  => [
            'id'                   => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1'],
            'hash'                 => ['type' => 'varchar(64)',  'not null' => '1', 'default' => ''],
            'ruleset_json'         => ['type' => 'longtext'],
            'source_versions_json' => ['type' => 'text'],
            'compiled_at'          => ['type' => 'datetime',     'not null' => '1', 'default' => '0000-00-00 00:00:00'],
            'ttl_until'            => ['type' => 'datetime',     'not null' => '1', 'default' => '0000-00-00 00:00:00'],
        ],
        'indexes' => [
            'PRIMARY' => ['id'],
            'hash'    => ['hash'],
        ],
    ];

}

/**
 * Cron entrypoint: refresh external sources whose fetch_interval has elapsed.
 *
 * Dispatched by Hook::fork from Friendica\\Worker\\Cron (PRIORITY_MEDIUM).
 *
 * The cron hook payload can be null depending on the dispatch path,
 * so this takes no required parameter (B97-2).
 */
function registration_policy_cron(): void
{
    if (!DI::config()->get('registration_policy', 'enable_cron', true)) {
        return;
    }

    \RegistrationPolicy\Service\Retention::maybePrune();

    Worker::add(Worker::PRIORITY_LOW, 'addon/registration_policy/registration_policy_sync.php');
}

/**
 * /admin/addons page: render per-addon settings form.
 *
 * Friendica merges $b['addon'] values with $b['html'] into the addons admin page.
 *
 * @param array $b Hook payload (by reference).
 */
function registration_policy_addon_settings(array &$b): void
{
    // Link style only (tenpu, 2026-11-30): the addon's real settings live
    // on its own /registration_policy/settings page. Rendering a form
    // here previously crashed /settings/addons for every admin, because
    // the embedded template tried to {{include}} an addon-private
    // subtemplate that Friendica's Smarty dirs cannot resolve.
    // Non-admins get nothing, so the addon does not appear on their page.
    if (!DI::userSession()->isSiteAdmin()) {
        return;
    }

    $b['addon'] = 'registration_policy';
    $b['title'] = DI::l10n()->t('Registration Policy');
    // Land on the Overview, not the Settings form: the addon settings
    // page is the signpost into the whole admin UI (admin request,
    // 2026-12-03).
    $b['href']  = '/registration_policy';
}

/**
 * Persist settings posted from the /admin/addons page.
 *
 * @param array $b Hook payload (by reference).
 */
function registration_policy_addon_settings_post(array &$b): void
{
    if (empty($_POST['regpol-submit'])) {
        return;
    }

    DI::config()->set('registration_policy', 'default_action', trim($_POST['regpol_default'] ?? 'APPROVE'));
    DI::config()->set('registration_policy', 'enable_cron',    !empty($_POST['regpol_cron']));
    DI::config()->set('registration_policy', 'mx_enabled',     !empty($_POST['regpol_mx']));
}

/**
 * Admin addon details page (/admin/addons/registration_policy).
 *
 * Core calls this when the addon defines it (the 'admin' flag in the
 * addons config is set from function_exists() at install time) and
 * renders the returned HTML in the page's Settings area. The real
 * management UI lives at /registration_policy, so — like tenpu_emojis
 * — this is a prominent signpost to the Overview (admin request,
 * 2026-12-03: the user settings page link alone was not discoverable
 * from the admin pages).
 */
function registration_policy_addon_admin(string &$o): void
{
    $o = '<p><a class="btn btn-primary" href="' . DI::baseUrl() . '/registration_policy">'
        . DI::l10n()->t('Open the Registration Policy admin page') . '</a> '
        . DI::l10n()->t('Manage rules, external sources, MX rules and audit logs there.') . '</p>';
}

/**
 * Module dispatcher: render /registration_policy/<section> pages.
 *
 * URL contract:
 *   /registration_policy            -> overview
 *   /registration_policy/local
 *   /registration_policy/external
 *   /registration_policy/mx
 *   /registration_policy/compiled
 *   /registration_policy/tester
 *   /registration_policy/impact
 *   /registration_policy/audit
 *   /registration_policy/settings
 */
function registration_policy_content(): string
{
    if (!DI::userSession()->isSiteAdmin()) {
        throw new \Friendica\Network\HTTPException\ForbiddenException(DI::l10n()->t('Permission denied.'));
    }

    $section = DI::args()->get(1) ?? 'overview';

    if (!empty($_POST['regpol-submit'])) {
        $msg = RegistrationPolicy\Hook\AdminRouter::handlePost($section);
        if ($msg !== null) {
            DI::sysmsg()->addNotice($msg);
        }
    }

    return RegistrationPolicy\Hook\AdminRouter::render($section);
}