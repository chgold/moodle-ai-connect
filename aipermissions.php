<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * "My AI permissions" — standing grants of the signed-in user (user confirmation v2).
 *
 * The user sees every app that may act without asking (what, until when, last use),
 * removes a permission, or adds a rule ("let {app} run {tool} without asking me for
 * 1 hour / today / until I remove it"). Every change is POST + sesskey (SEC-23) from the
 * user's own browser session; a request with an Authorization header (an agent's token)
 * is refused. Who may add rules: local/aiconnect:standinggrant (managers by default).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState -- bootstrap.php loads config.php (also when local/aiconnect is a symlink).
require(__DIR__ . '/bootstrap.php');

use local_aiconnect\local\confirmation;
use local_aiconnect\local\grant_manager;
use local_aiconnect\local\grant_policy;

// An agent holding a token must never manage its own permissions.
$authheader = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if ($authheader === '' && function_exists('getallheaders')) {
    $hdrs = array_change_key_case((array) getallheaders(), CASE_LOWER);
    $authheader = (string) ($hdrs['authorization'] ?? '');
}
if ($authheader !== '') {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'session_required',
        'message' => 'AI permissions can only be managed by the signed-in user in a browser, not with a token.']);
    exit;
}

require_login(null, false);
if (isguestuser()) {
    throw new require_login_exception('Guests cannot manage AI permissions');
}

global $USER, $PAGE, $OUTPUT, $DB;

$userid = (int) $USER->id;
$do = optional_param('do', '', PARAM_ALPHA);
$pageurl = new moodle_url('/local/aiconnect/aipermissions.php');
$PAGE->set_url($pageurl);
$PAGE->set_context(context_user::instance($userid));
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('perm_heading', 'local_aiconnect'));
$PAGE->set_heading(get_string('perm_heading', 'local_aiconnect'));

/**
 * Clients this user is connected to (a live access token).
 *
 * @param int $userid User.
 * @return array<string,string> client_id => label
 */
function local_aiconnect_perm_clients(int $userid): array {
    global $DB;
    $rows = $DB->get_records_sql(
        "SELECT DISTINCT client_id FROM {local_aiconnect_tokens}
          WHERE userid = ? AND tokentype = 'access' AND revoked = 0 AND expiry > ?",
        [$userid, time()]
    );
    $out = [];
    foreach ($rows as $r) {
        $cid = (string) $r->client_id;
        if ($cid !== '') {
            $out[$cid] = grant_manager::client_label('', 'rest:' . $cid);
        }
    }
    return $out;
}

/**
 * Tools that need the user's confirmation and may be granted: full name => [label, risk].
 *
 * @return array<string,array>
 */
function local_aiconnect_perm_tools(): array {
    $out = [];
    foreach ((new \local_aiconnect\module\module_registry())->get_all_tools('read write') as $t) {
        if (!empty($t['confirmation']) && !grant_policy::never_grantable((string) $t['name'])) {
            $out[(string) $t['name']] = (string) ($t['risk'] ?? 'destructive');
        }
    }
    ksort($out);
    return $out;
}

// Decisions: POST + sesskey only.
if ($do !== '') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        throw new moodle_exception('aiactions_post_only', 'local_aiconnect');
    }
    require_sesskey();
    if ($do === 'revoke') {
        $ok = grant_manager::revoke_grant(required_param('grantid', PARAM_INT), $userid);
        redirect(
            $pageurl,
            get_string($ok ? 'aiactions_grant_removed' : 'aiactions_cannot', 'local_aiconnect'),
            null,
            $ok ? \core\output\notification::NOTIFY_INFO : \core\output\notification::NOTIFY_ERROR
        );
    }
    if ($do === 'newrule') {
        $clientid = required_param('clientid', PARAM_RAW_TRIMMED);
        $target = required_param('target', PARAM_RAW_TRIMMED);
        $duration = required_param('duration', PARAM_ALPHANUMEXT);
        $clients = local_aiconnect_perm_clients($userid);
        $tools = local_aiconnect_perm_tools();
        $scope = $target === grant_policy::CATEGORY_DESTRUCTIVE ? 'category' : 'tool';
        $error = null;
        if (!isset($clients[$clientid])) {
            $error = 'no_client';
        } else if ($scope === 'tool' && !isset($tools[$target])) {
            $error = 'not_grantable';
        } else if (!in_array($duration, ['1h', 'today', 'permanent'], true)) {
            $error = 'bad_duration';
        }
        $made = $error === null ? grant_manager::create_grant($userid, [
            'tool' => $scope === 'tool' ? $target : '', 'risk' => $scope === 'tool' ? $tools[$target] : 'destructive',
            'clientkey' => confirmation::client_key($clientid), 'clientid' => $clientid,
        ], $scope, $duration, 'permissions_page', false) : ['error' => $error];
        if (!empty($made['grant_id'])) {
            redirect($pageurl, get_string('perm_rule_added', 'local_aiconnect'), null, \core\output\notification::NOTIFY_SUCCESS);
        }
        redirect(
            $pageurl,
            get_string('aiactions_not_remembered', 'local_aiconnect', s((string) ($made['error'] ?? ''))),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    redirect($pageurl);
}

/**
 * A small POST form with sesskey.
 *
 * @param array  $fields Hidden fields.
 * @param string $inner  Extra HTML.
 * @param string $label  Button label.
 * @param string $class  Button class.
 * @return string
 */
function local_aiconnect_perm_form(array $fields, string $inner, string $label, string $class): string {
    $html = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    foreach ($fields as $k => $v) {
        $html .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $k, 'value' => $v]);
    }
    $html .= $inner . html_writer::tag('button', s($label), ['type' => 'submit', 'class' => 'btn ' . $class]);
    return html_writer::tag('form', $html, ['method' => 'post',
        'action' => (new moodle_url('/local/aiconnect/aipermissions.php'))->out(false),
        'class' => 'd-inline-block mr-2 me-2 mb-2']);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('perm_heading', 'local_aiconnect'));
echo html_writer::tag('p', get_string('perm_intro', 'local_aiconnect'));

$maygrant = grant_policy::user_may_grant($userid);
if (grant_policy::killed()) {
    echo $OUTPUT->notification(get_string('perm_killed', 'local_aiconnect'), 'warning');
} else if (!$maygrant) {
    echo $OUTPUT->notification(get_string('perm_no_capability', 'local_aiconnect'), 'info');
}

$what = static function (\stdClass $g): string {
    return (string) $g->tool === grant_policy::CATEGORY_DESTRUCTIVE
        ? get_string('aiactions_scope_category', 'local_aiconnect')
        : html_writer::tag('code', s($g->tool));
};
$grants = grant_manager::list_grants($userid);
echo $OUTPUT->heading(get_string('perm_current', 'local_aiconnect'), 3);
if (!$grants) {
    echo html_writer::tag('p', get_string('perm_none', 'local_aiconnect'), ['class' => 'text-muted']);
} else {
    $t = new html_table();
    $t->attributes['class'] = 'generaltable';
    $t->head = [get_string('aiactions_client', 'local_aiconnect'), get_string('perm_what', 'local_aiconnect'),
        get_string('perm_given', 'local_aiconnect'), get_string('perm_until', 'local_aiconnect'),
        get_string('perm_lastused', 'local_aiconnect'), ''];
    foreach ($grants as $g) {
        $label = s(grant_manager::client_label((string) $g->runtime, (string) $g->clientkey));
        if ((string) $g->tokenprefix !== '') {
            $label .= html_writer::tag('div', get_string('perm_token_bound', 'local_aiconnect'), ['class' => 'small text-muted']);
        }
        $t->data[] = [
            $label,
            $what($g),
            userdate((int) $g->timegranted),
            (int) $g->expires > 0 ? userdate((int) $g->expires) : get_string('perm_until_revoked', 'local_aiconnect'),
            (int) $g->lastused > 0 ? userdate((int) $g->lastused) . ' (' . (int) $g->usecount . ')' : '-',
            local_aiconnect_perm_form(
                ['do' => 'revoke', 'grantid' => (int) $g->id],
                '',
                get_string('aiactions_grant_remove', 'local_aiconnect'),
                'btn-outline-secondary btn-sm'
            ),
        ];
    }
    echo html_writer::table($t);
}

// New rule.
if ($maygrant && grant_policy::grants_enabled() && !grant_policy::killed()) {
    $clients = local_aiconnect_perm_clients($userid);
    $tools = local_aiconnect_perm_tools();
    echo $OUTPUT->heading(get_string('perm_new', 'local_aiconnect'), 3);
    if (!$clients || !$tools) {
        echo html_writer::tag('p', get_string('perm_new_none', 'local_aiconnect'), ['class' => 'text-muted']);
    } else {
        $targets = [];
        if (grant_policy::category_allowed()) {
            $targets[grant_policy::CATEGORY_DESTRUCTIVE] = get_string('aiactions_scope_category', 'local_aiconnect');
        }
        foreach ($tools as $name => $risk) {
            $targets[$name] = $name . ($risk === 'financial'
                ? ' (' . get_string('aiactions_risk_financial', 'local_aiconnect') . ')' : '');
        }
        $durations = ['1h' => get_string('aiactions_remember_1h', 'local_aiconnect'),
            'today' => get_string('aiactions_remember_today', 'local_aiconnect')];
        if (grant_policy::permanent_allowed()) {
            $durations['permanent'] = get_string('aiactions_remember_permanent', 'local_aiconnect');
        }
        $inner = html_writer::div(html_writer::label(get_string('aiactions_client', 'local_aiconnect'), 'perm-client') . ' '
            . html_writer::select(
                $clients,
                'clientid',
                '',
                false,
                ['id' => 'perm-client', 'class' => 'custom-select form-select']
            ), 'mb-2')
            . html_writer::div(html_writer::label(get_string('perm_what', 'local_aiconnect'), 'perm-target') . ' '
            . html_writer::select(
                $targets,
                'target',
                '',
                false,
                ['id' => 'perm-target', 'class' => 'custom-select form-select']
            ), 'mb-2')
            . html_writer::div(
                html_writer::label(get_string('perm_until', 'local_aiconnect'), 'perm-duration') . ' '
                . html_writer::select(
                    $durations,
                    'duration',
                    '1h',
                    false,
                    ['id' => 'perm-duration', 'class' => 'custom-select form-select']
                ),
                'mb-2'
            );
        echo local_aiconnect_perm_form(['do' => 'newrule'], $inner, get_string('perm_add', 'local_aiconnect'), 'btn-primary');
    }
}

// Recent history.
$history = grant_manager::history($userid, 20);
if ($history) {
    echo $OUTPUT->heading(get_string('perm_history', 'local_aiconnect'), 3);
    $t = new html_table();
    $t->attributes['class'] = 'generaltable small';
    $t->head = [get_string('aiactions_created', 'local_aiconnect'), get_string('aiactions_event', 'local_aiconnect'),
        get_string('perm_what', 'local_aiconnect'), get_string('aiactions_client', 'local_aiconnect')];
    foreach ($history as $h) {
        $key = 'perm_event_' . $h->event;
        $ev = get_string_manager()->string_exists($key, 'local_aiconnect') ? get_string($key, 'local_aiconnect') : s($h->event);
        $t->data[] = [userdate((int) $h->timecreated), $ev, s($h->tool), s($h->clientid)];
    }
    echo html_writer::table($t);
}

echo html_writer::tag('p', html_writer::link(
    new moodle_url('/local/aiconnect/aiactions.php'),
    get_string('aiactions_heading', 'local_aiconnect')
), ['class' => 'mt-3']);
echo $OUTPUT->footer();
