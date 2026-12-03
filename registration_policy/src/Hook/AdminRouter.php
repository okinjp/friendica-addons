<?php
declare(strict_types=1);

namespace RegistrationPolicy\Hook;

use Friendica\BaseModule;
use Friendica\Core\Renderer;
use Friendica\DI;
use Friendica\Network\HTTPException\BadRequestException;
use RegistrationPolicy\Policy\Action;
use RegistrationPolicy\Repository\AuditRepository;
use RegistrationPolicy\Repository\CompiledCacheRepository;
use RegistrationPolicy\Repository\ExternalSourceRepository;
use RegistrationPolicy\Repository\AdminLogRepository;
use RegistrationPolicy\Repository\LocalRuleRepository;
use RegistrationPolicy\Repository\MxRuleRepository;
use RegistrationPolicy\Service\Compiler;
use RegistrationPolicy\Service\DomainTester;
use RegistrationPolicy\Service\ImpactAnalyzer;
use RegistrationPolicy\Service\RegressionRunner;
use RegistrationPolicy\Service\Synchronizer;

/**
 * Renders /registration_policy/<section>.
 *
 * Sections are dispatched via simple string matching; each section template
 * pulls its data from this class's static helpers so the templates stay
 * declarative.
 */
final class AdminRouter
{
    public const SECTIONS = [
        'overview'    => 'admin_overview.tpl',
        'local'       => 'admin_local.tpl',
        'external'    => 'admin_external.tpl',
        'mx'          => 'admin_mx.tpl',
        'compiled'    => 'admin_compiled.tpl',
        'tester'      => 'admin_tester.tpl',
        'regression'  => 'admin_regression.tpl',
        'impact'      => 'admin_impact.tpl',
        'audit'       => 'admin_audit.tpl',
        'adminlog'    => 'admin_adminlog.tpl',
        'users'       => 'admin_users.tpl',
        'settings'    => 'admin_settings_full.tpl',
    ];

    public static function render(string $section): string
    {
        // Broken database state (v1.8.0): no silent repair. Every
        // section is replaced by a warning with an explicit
        // initialization action until an admin restores the tables.
        $missing = registration_policy_missing_tables();
        if ($missing !== []) {
            $title = DI::l10n()->t('Registration Policy') . ' – ' . ucfirst($section);
            DI::page()['title'] = $title;
            $navTpl = Renderer::getMarkupTemplate('admin_nav.tpl', 'addon/registration_policy/');
            $navHtml = Renderer::replaceMacros($navTpl, [
                '$nav_groups' => self::navMacros($section),
            ]);
            return '<div class="generic-page-wrapper"><h2>' . $title . '</h2>'
                . $navHtml
                . self::dbPanelHtml($missing, $section)
                . '</div>';
        }

        $tplFile = self::SECTIONS[$section] ?? self::SECTIONS['overview'];
        $tpl     = Renderer::getMarkupTemplate($tplFile, 'addon/registration_policy/');

        $macros = match ($section) {
            'overview'    => self::overviewMacros(),
            'local'       => self::localMacros(),
            'external'    => self::externalMacros(),
            'mx'          => self::mxMacros(),
            'compiled'    => self::compiledMacros(),
            'tester'      => self::testerMacros(),
            'regression'  => self::regressionMacros(),
            'impact'      => self::impactMacros(),
            'audit'       => self::auditMacros(),
            'adminlog'    => self::adminLogMacros(),
            'users'       => self::usersMacros(),
            'settings'    => self::settingsMacros(),
            default       => self::overviewMacros(),
        };

        // Friendica's Smarty template dirs only cover the core view/ tree,
        // so an addon cannot {{include}} its own templates by bare name
        // (that was the 2026-11-30 production failure). Render the nav
        // separately and hand it to the section template as a string.
        $navTpl = Renderer::getMarkupTemplate('admin_nav.tpl', 'addon/registration_policy/');
        $macros['$nav_html'] = Renderer::replaceMacros($navTpl, [
            '$nav_groups' => self::navMacros($section),
        ]);
        // Per-section page title (v1.7.0): the browser tab and the page
        // heading both say which section is open.
        $title = DI::l10n()->t('Registration Policy') . ' – ' . ucfirst($section);
        DI::page()['title'] = $title;
        $macros['$title'] = $title;
        $macros['$form_security_token'] = BaseModule::getFormSecurityToken('regpol');

        return Renderer::replaceMacros($tpl, $macros);
    }

    /**
     * Handles POST submissions to /registration_policy. Caller is expected to
     * have performed checkFormSecurityToken().
     *
     * @return string|null  Optional flash message.
     */
    public static function handlePost(string $section): ?string
    {
        // Fixed (tenpu, 2026-11-30): the original call passed the args
        // command as the token type and 'regpol' as the form field name,
        // so no real form could ever pass. Forms now carry a standard
        // form_security_token generated with type 'regpol'.
        BaseModule::checkFormSecurityTokenRedirectOnError('registration_policy/' . $section, 'regpol');
        $msg = null;

        // Explicit database initialization (v1.8.0), available from
        // the broken-state warning and from the Settings panel.
        if (($_POST['regpol_action'] ?? '') === 'initialize_db') {
            $created = registration_policy_create_tables();
            try {
                AuditRepository::ensureSalt();
            } catch (\Throwable $e) {
                // best effort
            }
            if ($created !== []) {
                AdminLogRepository::recordManual('db.initialize', 'created: ' . implode(', ', $created));
                return DI::l10n()->t('Database initialized. Created tables: %s', implode(', ', $created));
            }
            AdminLogRepository::recordManual('db.initialize', 'already complete');
            return DI::l10n()->t('Database was already complete.');
        }

        switch ($section) {
            case 'local':
                $msg = self::postLocal();
                break;
            case 'external':
                $msg = self::postExternal();
                break;
            case 'mx':
                $msg = self::postMx();
                break;
            case 'compiled':
                $msg = self::postCompiled();
                break;
            case 'tester':
                $msg = self::postTester();
                break;
            case 'regression':
                $msg = self::postRegression();
                break;
            case 'settings':
                $msg = self::postSettings();
                break;
            default:
                throw new BadRequestException('Unknown section');
        }
        Compiler::enqueueAsync();
        return $msg;
    }

    /* ------------------------------------------------------------------
     * Sections
     * ------------------------------------------------------------------ */

    /**
     * @return array<string,mixed>
     */
    private static function overviewMacros(): array
    {
        $default = (string)DI::config()->get('registration_policy', 'default_action', Action::APPROVE);
        $cron    = (bool)DI::config()->get('registration_policy', 'enable_cron', true);
        $mx      = (bool)DI::config()->get('registration_policy', 'mx_enabled', true);
        $local   = count(LocalRuleRepository::all());
        $sources = count(ExternalSourceRepository::allSources());
        $lastCompile = (int)DI::keyValue()->get('registration_policy.last_compile');

        $recent = array_map(static function (array $r): array {
            return [
                'domain'       => (string)$r['domain'],
                'action'       => (string)$r['action'],
                'action_class' => Action::labelClass((string)$r['action']),
                'source'       => (string)$r['source'],
                'evaluated_at' => (string)$r['evaluated_at'],
            ];
        }, AuditRepository::recent(5));

        return [
            '$default'             => $default,
            '$default_class'       => Action::labelClass($default),
            '$recent_rows'         => $recent,
            '$recent_label'        => DI::l10n()->t('Recent decisions'),
            '$recent_empty'        => DI::l10n()->t('No registrations have been evaluated yet.'),
            '$domain_label'        => DI::l10n()->t('Domain'),
            '$action_label'        => DI::l10n()->t('Action'),
            '$source_label'        => DI::l10n()->t('Source'),
            '$evaluated_label'     => DI::l10n()->t('Evaluated at'),
            '$cron'                => $cron,
            '$mx_enabled'          => $mx,
            '$local_count'         => $local,
            '$source_count'        => $sources,
            '$last_compile'        => $lastCompile ? date('Y-m-d H:i:s', $lastCompile) : '-',
            '$default_label'       => DI::l10n()->t('Default policy'),
            '$cron_label'          => DI::l10n()->t('Cron sync'),
            '$mx_label'            => DI::l10n()->t('MX evaluation'),
            '$local_count_label'   => DI::l10n()->t('Local rules'),
            '$source_count_label'  => DI::l10n()->t('External sources'),
            '$last_compile_label'  => DI::l10n()->t('Last compile'),
            '$compile_now_label'   => DI::l10n()->t('Compile now'),
            '$yes'                 => DI::l10n()->t('Yes'),
            '$no'                  => DI::l10n()->t('No'),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function localMacros(): array
    {
        $rules = LocalRuleRepository::all();
        return [
            '$rules' => array_map(static function (array $r): array {
                return [
                    'id'          => (int)$r['id'],
                    'domain'      => (string)$r['domain'],
                    'action'      => (string)$r['action'],
                    'action_class' => Action::labelClass((string)$r['action']),
                    'description' => (string)($r['description'] ?? ''),
                    'enabled'     => !empty($r['enabled']),
                    'priority'    => (int)($r['priority'] ?? 100),
                ];
            }, $rules),
            '$actions'         => Action::options(),
            '$create_label'    => DI::l10n()->t('Create new rule'),
            '$existing_label'  => DI::l10n()->t('Existing rules'),
            '$domain_label'    => DI::l10n()->t('Domain'),
            '$action_label'    => DI::l10n()->t('Action'),
            '$enabled_label'   => DI::l10n()->t('Enabled'),
            '$priority_label'  => DI::l10n()->t('Priority'),
            '$description_label' => DI::l10n()->t('Description'),
            '$save_label'      => DI::l10n()->t('Save'),
            '$delete_label'    => DI::l10n()->t('Delete'),
            '$yes'             => DI::l10n()->t('Yes'),
            '$no'              => DI::l10n()->t('No'),
            '$domain_field'    => ['regpol_domain', DI::l10n()->t('Domain (e.g. example.org or *.example.com)'), '', DI::l10n()->t('Use "*." for wildcard match.'), 'text'],
            '$action_field'    => ['regpol_action', DI::l10n()->t('Action'), Action::APPROVE, '', Action::options()],
            '$description_field' => ['regpol_description', DI::l10n()->t('Description (optional)'), '', '', 'text'],
            '$priority_field'  => ['regpol_priority', DI::l10n()->t('Priority (lower wins)'), 100, '', 'number'],
            '$enabled_field'   => ['regpol_enabled', DI::l10n()->t('Enabled'), true, '', ''],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function externalMacros(): array
    {
        $sources = ExternalSourceRepository::allSources();
        return [
            '$sources' => array_map(static function (array $s): array {
                return [
                    'id'              => (int)$s['id'],
                    'name'            => (string)$s['name'],
                    'url'             => (string)$s['url'],
                    'action'          => (string)$s['action'],
                    'action_class'    => Action::labelClass((string)$s['action']),
                    'enabled'         => !empty($s['enabled']),
                    'last_fetched_at' => (string)($s['last_fetched_at'] ?? ''),
                    'last_status'     => (int)($s['last_status'] ?? 0),
                    'last_error'      => (string)($s['last_error'] ?? ''),
                    'fetch_interval'  => (int)($s['fetch_interval'] ?? 3600),
                    'entry_count'     => count(ExternalSourceRepository::entriesForSource((int)$s['id'])),
                ];
            }, $sources),
            '$actions'         => Action::options(),
            '$create_label'    => DI::l10n()->t('Add external source'),
            '$existing_label'  => DI::l10n()->t('Existing sources'),
            '$name_label'      => DI::l10n()->t('Name'),
            '$url_label'       => DI::l10n()->t('URL'),
            '$action_label'    => DI::l10n()->t('Default action'),
            '$last_label'      => DI::l10n()->t('Last sync'),
            '$count_label'     => DI::l10n()->t('Entries'),
            '$sync_label'      => DI::l10n()->t('Update now'),
            '$delete_label'    => DI::l10n()->t('Delete'),
            '$save_label'      => DI::l10n()->t('Save'),
            '$name_field'      => ['regpol_name', DI::l10n()->t('Source name'), '', '', 'text'],
            '$url_field'       => ['regpol_url', DI::l10n()->t('List URL'), '', '', 'url'],
            '$action_field'    => ['regpol_action', DI::l10n()->t('Default action'), Action::REJECT, '', Action::options()],
            '$interval_field'  => ['regpol_interval', DI::l10n()->t('Fetch interval (seconds)'), 3600, '', 'number'],
            '$enabled_field'   => ['regpol_enabled', DI::l10n()->t('Enabled'), true, '', ''],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function mxMacros(): array
    {
        $rules = MxRuleRepository::all();
        return [
            '$enabled'          => DI::config()->get('registration_policy', 'mx_enabled', true),
            '$rules'            => array_map(static function (array $r): array {
                return [
                    'id'          => (int)$r['id'],
                    'host'        => (string)$r['host'],
                    'description' => (string)($r['description'] ?? ''),
                    'enabled'     => !empty($r['enabled']),
                ];
            }, $rules),
            '$help_text'        => DI::l10n()->t('Blocked MX hosts: at registration time the MX hosts of the applicant\'s email domain are resolved and matched against this list (exact or "*.suffix"). A match rejects the registration, so a spam operation that rotates domains but keeps one mail provider is stopped as a whole.'),
            '$enabled_label'    => DI::l10n()->t('MX evaluation enabled'),
            '$create_label'     => DI::l10n()->t('Add blocked MX host'),
            '$existing_label'   => DI::l10n()->t('Blocked MX hosts'),
            '$host_label'       => DI::l10n()->t('MX host'),
            '$enabled_col_label' => DI::l10n()->t('Enabled'),
            '$description_label'=> DI::l10n()->t('Description'),
            '$save_label'       => DI::l10n()->t('Save'),
            '$delete_label'     => DI::l10n()->t('Delete'),
            '$yes'              => DI::l10n()->t('Yes'),
            '$no'               => DI::l10n()->t('No'),
            '$host_field'       => ['regpol_mx_host', DI::l10n()->t('MX host (e.g. mail.spam-provider.example or *.spam-provider.example)'), '', '', 'text'],
            '$description_field' => ['regpol_description', DI::l10n()->t('Description (optional)'), '', '', 'text'],
            '$enabled_field'    => ['regpol_enabled', DI::l10n()->t('Enabled'), true, '', ''],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function compiledMacros(): array
    {
        $active = CompiledCacheRepository::loadActive();
        return [
            '$active_hash'        => $active ? $active->hash() : '-',
            '$local_count'        => $active ? count($active->local()) : 0,
            '$external_count'     => $active ? count($active->external()) : 0,
            '$mx_count'           => $active ? count($active->mx()) : 0,
            '$compiled_at'        => date('Y-m-d H:i:s'),
            '$hash_label'         => DI::l10n()->t('Active hash'),
            '$local_label'        => DI::l10n()->t('Local rules'),
            '$external_label'     => DI::l10n()->t('External rules'),
            '$mx_label'           => DI::l10n()->t('MX rules'),
            '$compiled_at_label'  => DI::l10n()->t('Compiled at'),
            '$compile_label'      => DI::l10n()->t('Compile now'),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function testerMacros(): array
    {
        $email = trim((string)($_REQUEST['regpol_email'] ?? ''));
        $decision = null;
        $mx       = [];
        if ($email !== '') {
            $ruleset = CompiledCacheRepository::loadActive();
            if ($ruleset !== null) {
                try {
                    $decision = DomainTester::single($ruleset, $email);
                    $mx       = DomainTester::mxOnly(\RegistrationPolicy\Util\DomainExtractor::fromEmail($email), $ruleset->mxEnabled())['mx'];
                } catch (\Throwable $e) {
                    // ignore; render error macro
                }
            }
        }
        return [
            '$email'           => $email,
            // The template reads $decision as an array; passing the
            // Decision object itself fataled the tester page (B95-5).
            '$decision'        => $decision?->toArray(),
            '$mx'              => $mx,
            '$email_field'     => ['regpol_email', DI::l10n()->t('Email to test'), $email, '', 'email'],
            '$evaluate_label'  => DI::l10n()->t('Evaluate'),
            '$result_label'    => DI::l10n()->t('Result'),
            '$email_label'     => DI::l10n()->t('Email'),
            '$action_label'    => DI::l10n()->t('Action'),
            '$source_label'    => DI::l10n()->t('Source'),
            '$rule_label'      => DI::l10n()->t('Matched rule'),
            '$description_label'=> DI::l10n()->t('Description'),
            '$mx_label'        => DI::l10n()->t('MX records'),
            '$trace_label'     => DI::l10n()->t('Evaluation trace'),
            '$no'              => DI::l10n()->t('(none)'),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function regressionMacros(): array
    {
        $fixtures = RegressionRunner::fixtures();
        return [
            '$fixtures'             => array_map(static function (array $r): array {
                return [
                    'id'                => (int)$r['id'],
                    'domain'            => (string)$r['domain'],
                    'last_decision'     => (string)($r['last_decision'] ?? ''),
                    'last_matched_rule' => (string)($r['last_matched_rule'] ?? ''),
                ];
            }, $fixtures),
            '$domain_field'         => ['regpol_regression_domain', DI::l10n()->t('Domain to track'), '', '', 'text'],
            '$add_label'            => DI::l10n()->t('Add fixture'),
            '$run_label'            => DI::l10n()->t('Run regression'),
            '$remove_label'         => DI::l10n()->t('Remove'),
            '$domain_label'         => DI::l10n()->t('Domain'),
            '$last_decision_label'  => DI::l10n()->t('Last decision'),
            '$last_rule_label'      => DI::l10n()->t('Matched rule'),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function impactMacros(): array
    {
        $current  = CompiledCacheRepository::loadActive() ?? Compiler::compile(Action::APPROVE, false);
        $proposed = Compiler::compile(
            (string)DI::config()->get('registration_policy', 'default_action', Action::APPROVE),
            (bool)DI::config()->get('registration_policy', 'mx_enabled', true)
        );
        // B914-1: rows carry Decision objects; the template reads
        // arrays, so convert here (same fix as the tester in B95-5).
        $impact   = array_map(static function (array $row): array {
            $row['old'] = $row['old']->toArray();
            $row['new'] = $row['new']->toArray();
            return $row;
        }, ImpactAnalyzer::run($current, $proposed));
        return [
            '$rows'                 => $impact,
            '$domain_count'         => count($impact),
            '$domain_count_label'   => DI::l10n()->t('Domains analysed'),
            '$domain_label'         => DI::l10n()->t('Domain'),
            '$transition_label'     => DI::l10n()->t('Transition'),
            '$old_label'            => DI::l10n()->t('Current'),
            '$new_label'            => DI::l10n()->t('Proposed'),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function auditMacros(): array
    {
        // Server-side paging + filtering (v1.6.0): the SQL does the
        // work, the page only ever renders one page of rows.
        $filters = [
            'q'      => trim((string)($_GET['q'] ?? '')),
            'action' => (string)($_GET['action'] ?? ''),
            'source' => (string)($_GET['source'] ?? ''),
        ];
        $sort = (string)($_GET['sort'] ?? 'evaluated_at');
        $dir  = strtolower((string)($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $page = max(1, (int)($_GET['page'] ?? 1));
        $result = AuditRepository::page($filters, $sort, $dir, $page, 50);
        $pages  = max(1, (int)ceil($result['total'] / 50));
        if ($page > $pages) {
            $page   = $pages;
            $result = AuditRepository::page($filters, $sort, $dir, $page, 50);
        }
        $base = array_filter(['q' => $filters['q'], 'action' => $filters['action'], 'source' => $filters['source']]);
        $sortUrl = static function (string $col) use ($base, $sort, $dir): string {
            $d = ($sort === $col && $dir === 'desc') ? 'asc' : 'desc';
            return '/registration_policy/audit?' . http_build_query($base + ['sort' => $col, 'dir' => $d]);
        };
        $mark = static function (string $col) use ($sort, $dir): string {
            return $sort === $col ? ($dir === 'asc' ? ' ▲' : ' ▼') : '';
        };
        $pageUrl = static function (int $p) use ($base, $sort, $dir): string {
            return '/registration_policy/audit?' . http_build_query($base + ['sort' => $sort, 'dir' => $dir, 'page' => $p]);
        };
        return [
            '$rows' => array_map(static function (array $r): array {
                return [
                    'id'           => (int)$r['id'],
                    'email_hash'   => substr(bin2hex((string)$r['email_hash']), 0, 16) . '…',
                    'domain'       => (string)$r['domain'],
                    'action'       => (string)$r['action'],
                    'action_class' => Action::labelClass((string)$r['action']),
                    'matched_rule' => (string)($r['matched_rule'] ?? ''),
                    'source'       => (string)$r['source'],
                    'evaluated_at' => (string)$r['evaluated_at'],
                ];
            }, $result['rows']),
            '$aggregate_csv_b64' => base64_encode(self::auditAggregateCsv()),
            '$download_label' => DI::l10n()->t('Download aggregate CSV (day / domain / action / source / count)'),
            '$hash_label'     => DI::l10n()->t('Email hash'),
            '$domain_label'   => DI::l10n()->t('Domain'),
            '$action_label'   => DI::l10n()->t('Action'),
            '$rule_label'     => DI::l10n()->t('Rule'),
            '$source_label'   => DI::l10n()->t('Source'),
            '$evaluated_label'=> DI::l10n()->t('Evaluated at'),
            '$f_q'            => $filters['q'],
            '$f_action'       => $filters['action'],
            '$f_source'       => $filters['source'],
            '$search_label'   => DI::l10n()->t('Domain contains'),
            '$filter_label'   => DI::l10n()->t('Filter'),
            '$all_label'      => DI::l10n()->t('All'),
            '$sort_domain_url' => $sortUrl('domain'), '$sort_domain_mark' => $mark('domain'),
            '$sort_action_url' => $sortUrl('action'), '$sort_action_mark' => $mark('action'),
            '$sort_source_url' => $sortUrl('source'), '$sort_source_mark' => $mark('source'),
            '$sort_evaluated_url' => $sortUrl('evaluated_at'), '$sort_evaluated_mark' => $mark('evaluated_at'),
            '$pager_text'     => DI::l10n()->t('Page %d of %d - %d entries', $page, $pages, $result['total']),
            '$prev_url'       => $page > 1 ? $pageUrl($page - 1) : '',
            '$next_url'       => $page < $pages ? $pageUrl($page + 1) : '',
            '$prev_label'     => DI::l10n()->t('Previous'),
            '$next_label'     => DI::l10n()->t('Next'),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    /**
     * Database state panel (v1.8.0). With missing tables it is the
     * broken-state warning; on the Settings page it also shows in the
     * healthy state so the initialization action stays discoverable.
     *
     * @param string[] $missing
     */
    private static function dbPanelHtml(array $missing, string $section): string
    {
        $token = BaseModule::getFormSecurityToken('regpol');
        $form  = '<form method="post" action="/registration_policy/' . $section . '">'
            . '<input type="hidden" name="form_security_token" value="' . $token . '">'
            . '<input type="hidden" name="regpol_action" value="initialize_db">'
            . '<button type="submit" name="regpol-submit" value="1" class="btn btn-primary">' . DI::l10n()->t('Initialize database') . '</button>'
            . '</form>';
        if ($missing !== []) {
            $names = implode(', ', array_map(static fn(string $n): string => '<code>' . htmlspecialchars($n) . '</code>', $missing));
            return '<div class="panel panel-danger">'
                . '<div class="panel-heading"><h3 class="panel-title">' . DI::l10n()->t('Database incomplete') . '</h3></div>'
                . '<div class="panel-body">'
                . '<p>' . DI::l10n()->t('The following tables are missing: %s', $names) . '</p>'
                . '<p>' . DI::l10n()->t('While the database is incomplete, registration decisions are not enforced and no audit is written. Existing rules and settings are kept; initialization only creates the missing tables.') . '</p>'
                . $form
                . '</div></div>';
        }
        return '<div class="panel panel-default">'
            . '<div class="panel-heading"><h3 class="panel-title">' . DI::l10n()->t('Database') . '</h3></div>'
            . '<div class="panel-body">'
            . '<p>' . DI::l10n()->t('All tables are present. Initialization only creates tables that are missing; existing rules and settings are kept.') . '</p>'
            . $form
            . '</div></div>';
    }

    private static function settingsMacros(): array
    {
        $default = (string)DI::config()->get('registration_policy', 'default_action', Action::APPROVE);
        $cron    = (bool)DI::config()->get('registration_policy', 'enable_cron', true);
        $mx      = (bool)DI::config()->get('registration_policy', 'mx_enabled', true);
        return [
            '$default'        => $default,
            '$cron'           => $cron,
            '$mx'             => $mx,
            '$actions'        => Action::options(),
            '$default_field'  => ['regpol_default', DI::l10n()->t('Default policy'), $default, '', Action::options()],
            '$cron_field'     => ['regpol_cron', DI::l10n()->t('Cron sync'), (int)$cron, '', [1 => DI::l10n()->t('Enabled'), 0 => DI::l10n()->t('Disabled')]],
            '$mx_field'       => ['regpol_mx', DI::l10n()->t('MX evaluation'), (int)$mx, '', [1 => DI::l10n()->t('Enabled'), 0 => DI::l10n()->t('Disabled')]],
            '$audit_days_field'    => ['regpol_audit_days', DI::l10n()->t('Audit detail retention (days)'), \RegistrationPolicy\Service\Retention::auditDays(), '', 'number'],
            '$adminlog_days_field' => ['regpol_adminlog_days', DI::l10n()->t('Admin log retention (days)'), \RegistrationPolicy\Service\Retention::adminLogDays(), '', 'number'],
            '$compiled_keep_field' => ['regpol_compiled_keep', DI::l10n()->t('Compiled rulesets to keep'), \RegistrationPolicy\Service\Retention::compiledKeep(), '', 'number'],
            '$save_label'     => DI::l10n()->t('Save'),
            '$db_panel'       => self::dbPanelHtml(registration_policy_missing_tables(), 'settings'),
        ];
    }

    /* ------------------------------------------------------------------
     * POST handlers
     * ------------------------------------------------------------------ */

    private static function postMx(): ?string
    {
        $msg = null;
        if (!empty($_POST['regpol_mx_create'])) {
            try {
                MxRuleRepository::create([
                    'host'        => (string)$_POST['regpol_mx_host'],
                    'description' => (string)($_POST['regpol_description'] ?? ''),
                    'enabled'     => !empty($_POST['regpol_enabled']),
                ]);
                AdminLogRepository::recordManual('mx.create', (string)$_POST['regpol_mx_host']);
                $msg = DI::l10n()->t('Blocked MX host added.');
            } catch (\InvalidArgumentException $e) {
                $msg = DI::l10n()->t('Invalid MX host pattern.');
            }
        }
        if (!empty($_POST['regpol_mx_delete'])) {
            MxRuleRepository::delete((int)$_POST['regpol_mx_id']);
            AdminLogRepository::recordManual('mx.delete', 'id ' . (int)$_POST['regpol_mx_id']);
            $msg = DI::l10n()->t('Blocked MX host deleted.');
        }
        if (!empty($_POST['regpol_mx_toggle'])) {
            MxRuleRepository::toggle((int)$_POST['regpol_mx_id']);
        }
        return $msg;
    }

    private static function postLocal(): ?string
    {
        $msg = null;
        if (!empty($_POST['regpol_local_create'])) {
            $created = LocalRuleRepository::create([
                'domain'   => (string)$_POST['regpol_domain'],
                'action'   => (string)($_POST['regpol_action'] ?? Action::APPROVE),
                'description' => (string)($_POST['regpol_description'] ?? ''),
                'enabled'  => !empty($_POST['regpol_enabled']),
                'priority' => (int)($_POST['regpol_priority'] ?? 100),
            ]);
            AdminLogRepository::recordManual('local.create', (string)$_POST['regpol_domain'] . ' ' . (string)($_POST['regpol_action'] ?? ''));
            $msg = DI::l10n()->t('Local rule created.');
        }
        if (!empty($_POST['regpol_local_update'])) {
            LocalRuleRepository::update((int)$_POST['regpol_local_id'], [
                'domain'   => (string)$_POST['regpol_domain'],
                'action'   => (string)$_POST['regpol_action'],
                'description' => (string)$_POST['regpol_description'],
                'enabled'  => !empty($_POST['regpol_enabled']),
                'priority' => (int)$_POST['regpol_priority'],
            ]);
            $msg = DI::l10n()->t('Local rule updated.');
        }
        if (!empty($_POST['regpol_local_delete'])) {
            LocalRuleRepository::delete((int)$_POST['regpol_local_id']);
            AdminLogRepository::recordManual('local.delete', 'id ' . (int)$_POST['regpol_local_id']);
            $msg = DI::l10n()->t('Local rule deleted.');
        }
        if (!empty($_POST['regpol_local_toggle'])) {
            LocalRuleRepository::toggle((int)$_POST['regpol_local_id']);
        }
        return $msg;
    }

    private static function postExternal(): ?string
    {
        $msg = null;
        if (!empty($_POST['regpol_source_create'])) {
            ExternalSourceRepository::createSource([
                'name'           => (string)$_POST['regpol_name'],
                'url'            => (string)$_POST['regpol_url'],
                'action'         => (string)($_POST['regpol_action'] ?? Action::REJECT),
                'enabled'        => !empty($_POST['regpol_enabled']),
                'fetch_interval' => (int)($_POST['regpol_interval'] ?? 3600),
            ]);
            AdminLogRepository::recordManual('external.create', (string)$_POST['regpol_name']);
            $msg = DI::l10n()->t('Source created.');
        }
        if (!empty($_POST['regpol_source_sync'])) {
            $result = Synchronizer::syncSource((int)$_POST['regpol_source_id']);
            AdminLogRepository::recordManual('external.sync', 'source ' . (int)$_POST['regpol_source_id'] . ': ' . (string)($result['status'] ?? '') . ' (' . (int)($result['count'] ?? 0) . ' entries)');
            $msg = DI::l10n()->t('Sync finished: %s (%d entries)', $result['message'], $result['count']);
        }
        if (!empty($_POST['regpol_source_delete'])) {
            ExternalSourceRepository::deleteSource((int)$_POST['regpol_source_id']);
            AdminLogRepository::recordManual('external.delete', 'id ' . (int)$_POST['regpol_source_id']);
            $msg = DI::l10n()->t('Source deleted.');
        }
        return $msg;
    }

    private static function postCompiled(): ?string
    {
        if (!empty($_POST['regpol_compile_now'])) {
            Compiler::compileAndStore();
            return DI::l10n()->t('Compiled ruleset updated.');
        }
        return null;
    }

    private static function postTester(): ?string
    {
        // Tester is read-only; no writes.
        return null;
    }

    private static function postRegression(): ?string
    {
        $msg = null;
        if (!empty($_POST['regpol_regression_add'])) {
            RegressionRunner::addFixture((string)$_POST['regpol_regression_domain']);
            $msg = DI::l10n()->t('Regression fixture added.');
        }
        if (!empty($_POST['regpol_regression_remove'])) {
            RegressionRunner::removeFixture((int)$_POST['regpol_regression_id']);
        }
        if (!empty($_POST['regpol_regression_run'])) {
            $current  = CompiledCacheRepository::loadActive() ?? Compiler::compile(Action::APPROVE, false);
            $proposed = Compiler::compile(
                (string)DI::config()->get('registration_policy', 'default_action', Action::APPROVE),
                (bool)DI::config()->get('registration_policy', 'mx_enabled', true)
            );
            $rows = RegressionRunner::run($current, $proposed);
            $changed = array_filter($rows, static fn($r) => $r['changed']);
            $msg = DI::l10n()->t('Regression finished: %d change(s) detected.', count($changed));
        }
        return $msg;
    }

    private static function postSettings(): ?string
    {
        $changed = [];
        $set = static function (string $key, $new) use (&$changed): void {
            $old = DI::config()->get('registration_policy', $key);
            if ((string)$old !== (string)$new) {
                $changed[] = $key;
            }
            DI::config()->set('registration_policy', $key, $new);
        };
        $set('default_action', Action::normalize((string)($_POST['regpol_default'] ?? Action::APPROVE)));
        $set('enable_cron',    !empty($_POST['regpol_cron']));
        $set('mx_enabled',     !empty($_POST['regpol_mx']));
        if (isset($_POST['regpol_audit_days'])) {
            $set('audit_retention_days', \RegistrationPolicy\Service\Retention::clampDays((int)$_POST['regpol_audit_days']));
        }
        if (isset($_POST['regpol_adminlog_days'])) {
            $set('admin_log_retention_days', \RegistrationPolicy\Service\Retention::clampDays((int)$_POST['regpol_adminlog_days']));
        }
        if (isset($_POST['regpol_compiled_keep'])) {
            $set('compiled_keep', max(1, min(1000, (int)$_POST['regpol_compiled_keep'])));
        }
        if ($changed !== []) {
            AdminLogRepository::recordManual('settings.update', implode(', ', $changed));
        }
        return DI::l10n()->t('Settings saved.');
    }

    /**
     * @return array<string,mixed>
     */
    private static function adminLogMacros(): array
    {
        $filters = [
            'q'      => trim((string)($_GET['q'] ?? '')),
            'origin' => (string)($_GET['origin'] ?? ''),
        ];
        $sort = (string)($_GET['sort'] ?? 'created_at');
        $dir  = strtolower((string)($_GET['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $page = max(1, (int)($_GET['page'] ?? 1));
        $result = AdminLogRepository::page($filters, $sort, $dir, $page, 50);
        $pages  = max(1, (int)ceil($result['total'] / 50));
        if ($page > $pages) {
            $page   = $pages;
            $result = AdminLogRepository::page($filters, $sort, $dir, $page, 50);
        }
        $base = array_filter(['q' => $filters['q'], 'origin' => $filters['origin']]);
        $sortUrl = static function (string $col) use ($base, $sort, $dir): string {
            $d = ($sort === $col && $dir === 'desc') ? 'asc' : 'desc';
            return '/registration_policy/adminlog?' . http_build_query($base + ['sort' => $col, 'dir' => $d]);
        };
        $mark = static function (string $col) use ($sort, $dir): string {
            return $sort === $col ? ($dir === 'asc' ? ' ▲' : ' ▼') : '';
        };
        $pageUrl = static function (int $p) use ($base, $sort, $dir): string {
            return '/registration_policy/adminlog?' . http_build_query($base + ['sort' => $sort, 'dir' => $dir, 'page' => $p]);
        };
        return [
            '$rows' => array_map(static function (array $r): array {
                return [
                    'origin'     => (string)$r['origin'],
                    'actor'      => (string)$r['actor'],
                    'event'      => (string)$r['event'],
                    'detail'     => (string)$r['detail'],
                    'created_at' => (string)$r['created_at'],
                ];
            }, $result['rows']),
            '$help_text'     => DI::l10n()->t('Configuration changes: "manual" rows are changes an admin made here; "sync" rows arrived through external-list synchronisation.'),
            '$origin_label'  => DI::l10n()->t('Origin'),
            '$actor_label'   => DI::l10n()->t('Actor'),
            '$event_label'   => DI::l10n()->t('Event'),
            '$detail_label'  => DI::l10n()->t('Detail'),
            '$when_label'    => DI::l10n()->t('When'),
            '$f_q'           => $filters['q'],
            '$f_origin'      => $filters['origin'],
            '$search_label'  => DI::l10n()->t('Event or detail contains'),
            '$filter_label'  => DI::l10n()->t('Filter'),
            '$all_label'     => DI::l10n()->t('All'),
            '$sort_origin_url' => $sortUrl('origin'), '$sort_origin_mark' => $mark('origin'),
            '$sort_event_url'  => $sortUrl('event'), '$sort_event_mark' => $mark('event'),
            '$sort_when_url'   => $sortUrl('created_at'), '$sort_when_mark' => $mark('created_at'),
            '$pager_text'    => DI::l10n()->t('Page %d of %d - %d entries', $page, $pages, $result['total']),
            '$prev_url'      => $page > 1 ? $pageUrl($page - 1) : '',
            '$next_url'      => $page < $pages ? $pageUrl($page + 1) : '',
            '$prev_label'    => DI::l10n()->t('Previous'),
            '$next_label'    => DI::l10n()->t('Next'),
        ];
    }

    /**
     * Existing-users report (v1.6.0): judge only, never act.
     *
     * @return array<string,mixed>
     */
    private static function usersMacros(): array
    {
        $ruleset = CompiledCacheRepository::loadActive()
            ?? Compiler::compile(
                (string)DI::config()->get('registration_policy', 'default_action', Action::APPROVE),
                (bool)DI::config()->get('registration_policy', 'mx_enabled', true)
            );
        $scope  = (($_GET['scope'] ?? 'matched') === 'all') ? 'all' : 'matched';
        $removed = (($_GET['removed'] ?? 'exclude') === 'include') ? 'include' : 'exclude';
        $report = \RegistrationPolicy\Service\UserReport::run($ruleset, $scope === 'matched', $removed === 'include');
        AdminLogRepository::recordManual('users.report', 'viewed (' . $scope . ', removed ' . $removed . '): ' . $report['total'] . ' users, ' . $report['reject'] . ' REJECT matches');
        return [
            '$rows'          => $report['rows'],
            '$help_text'     => DI::l10n()->t('Existing accounts judged against the active ruleset. This report never changes any account: no blocking, no flagging, nothing is written back.'),
            '$summary_text'  => DI::l10n()->t('%d accounts: %d would match REJECT, %d match some rule.', $report['total'], $report['reject'], $report['ruled']),
            '$nickname_label' => DI::l10n()->t('Nickname'),
            '$uid_label'      => DI::l10n()->t('UID'),
            '$domain_label'   => DI::l10n()->t('Email domain'),
            '$action_label'   => DI::l10n()->t('Action'),
            '$source_label'   => DI::l10n()->t('Source'),
            '$rule_label'     => DI::l10n()->t('Matched rule'),
            '$search_label'   => DI::l10n()->t('Search nickname or domain'),
            '$all_actions_label' => DI::l10n()->t('All actions'),
            '$all_sources_label' => DI::l10n()->t('All sources'),
            '$scope'          => $scope,
            '$matched_label'  => DI::l10n()->t('Rule matches only'),
            '$all_users_label' => DI::l10n()->t('All accounts'),
            '$removed'        => $removed,
            '$removed_exclude_label' => DI::l10n()->t('Removed accounts: excluded'),
            '$removed_include_label' => DI::l10n()->t('Removed accounts: included'),
        ];
    }

    private static function auditAggregateCsv(): string
    {
        $lines = ['day,domain,action,source,count'];
        foreach (AuditRepository::aggregate() as $r) {
            $lines[] = implode(',', [
                (string)$r['day'],
                (string)$r['domain'],
                (string)$r['action'],
                (string)$r['source'],
                (int)$r['count'],
            ]);
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * @return array<string,mixed>
     */
    private static function navMacros(string $active): array
    {
        // Grouped tab bar (UI refresh, v1.7.0). Group labels are passed
        // through l10n like every other UI string.
        $groups = [
            ['',            ['overview']],
            ['Rules',       ['local', 'external', 'mx', 'compiled']],
            ['Check',       ['tester', 'impact', 'users']],
            ['Records',     ['audit', 'adminlog', 'regression']],
            ['Config',      ['settings']],
        ];
        $out = [];
        foreach ($groups as [$label, $keys]) {
            $items = [];
            foreach ($keys as $key) {
                $items[] = [
                    'key'    => $key,
                    'label'  => ucfirst($key),
                    'active' => $key === $active,
                ];
            }
            $out[] = [
                'label' => $label === '' ? '' : DI::l10n()->t($label),
                'items' => $items,
            ];
        }
        return $out;
    }
}