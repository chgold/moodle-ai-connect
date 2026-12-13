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
 * Grant request (settings toggle of a signed runtime, user confirmation v2 §14.3 / §18).
 *
 * GET …/grantrequest.php?servio=1&client_id&scope=tool|category&tool&duration&redirect_uri
 *     &state&code_challenge&code_challenge_method=S256
 * shows what the app asks; the signed-in user clicks Allow / Don't allow (POST + sesskey,
 * SEC-23). The one-time code (sgc_…, 5 minutes, PKCE S256) only travels to a redirect URI
 * registered for the runtime's OWN OAuth client (exact match, SEC-22; the copy-the-code
 * address only when the request's client IS that client). An invalid request shows an error
 * page and never redirects. Only a call the runtime SIGNS can exchange the code
 * (grants.php).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState -- bootstrap.php loads config.php (also when local/aiconnect is a symlink).
require(__DIR__ . '/bootstrap.php');

use local_aiconnect\lib\redirect_uri;
use local_aiconnect\local\grant_manager;
use local_aiconnect\local\grant_policy;
use local_aiconnect\local\runtime_signature;

$authheader = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if ($authheader === '' && function_exists('getallheaders')) {
    $hdrs = array_change_key_case((array) getallheaders(), CASE_LOWER);
    $authheader = (string) ($hdrs['authorization'] ?? '');
}
if ($authheader !== '') {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'error' => 'session_required',
        'message' => 'A grant request is decided by the signed-in user in a browser.',
    ]);
    exit;
}

$params = [
    'servio'                => 1,
    'client_id'             => optional_param('client_id', '', PARAM_RAW_TRIMMED),
    'scope'                 => optional_param('scope', 'tool', PARAM_ALPHANUMEXT),
    'tool'                  => optional_param('tool', '', PARAM_RAW_TRIMMED),
    'duration'              => optional_param('duration', '1h', PARAM_ALPHANUMEXT),
    'redirect_uri'          => optional_param('redirect_uri', '', PARAM_RAW_TRIMMED),
    'state'                 => optional_param('state', '', PARAM_RAW_TRIMMED),
    'code_challenge'        => optional_param('code_challenge', '', PARAM_RAW_TRIMMED),
    'code_challenge_method' => optional_param('code_challenge_method', '', PARAM_ALPHANUM),
];
$pageurl = new moodle_url('/local/aiconnect/grantrequest.php', $params);
require_login(null, false);
if (isguestuser()) {
    throw new require_login_exception('Guests cannot give AI permissions');
}
global $USER, $PAGE, $OUTPUT, $DB;
$userid = (int) $USER->id;
$PAGE->set_url($pageurl);
$PAGE->set_context(context_user::instance($userid));
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('grantreq_heading', 'local_aiconnect'));
$PAGE->set_heading(get_string('grantreq_heading', 'local_aiconnect'));

$scope = $params['scope'] === grant_policy::CATEGORY_DESTRUCTIVE || $params['scope'] === 'category' ? 'category' : $params['scope'];
$tool = $scope === 'category' ? '' : (string) $params['tool'];
$risk = 'destructive';

// Validation: an invalid request is an error page — never a redirect.
$error = null;
$runtime = '';
if ($params['client_id'] === '' || !$DB->record_exists('local_aiconnect_clients', ['client_id' => $params['client_id']])) {
    $error = 'unknown_client';
} else if (
    $params['redirect_uri'] === ''
    || ($runtime = grant_manager::grant_request_runtime($params['client_id'], $params['redirect_uri'])) === ''
) {
    $error = 'redirect_uri';
} else if ($params['code_challenge_method'] !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43}$/', $params['code_challenge'])) {
    $error = 'pkce';
} else if (
    !in_array($scope, grant_policy::SCOPES, true)
    || !in_array($params['duration'], ['1h', 'today', 'conversation', 'permanent'], true)
) {
    $error = 'bad_request';
} else if ($scope === 'tool') {
    $found = null;
    foreach ((new \local_aiconnect\module\module_registry())->get_all_tools('read write') as $t) {
        if ((string) $t['name'] === $tool && !empty($t['confirmation'])) {
            $found = $t;
        }
    }
    if ($found === null) {
        $error = 'bad_tool';
    } else {
        $risk = (string) ($found['risk'] ?? 'destructive');
    }
}
if ($error === null && !grant_policy::user_may_grant($userid)) {
    $error = 'no_permission';
}
if ($error === null && ($why = grant_policy::refusal($tool, $risk, $scope, $params['duration'])) !== null) {
    $error = $why;
}
if ($error !== null) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('grantreq_invalid', 'local_aiconnect', s($error)), 'error');
    echo $OUTPUT->footer();
    exit;
}

$oob = $params['redirect_uri'] === redirect_uri::OOB;
$back = static function (array $query) use ($params): moodle_url {
    $u = new moodle_url($params['redirect_uri']);
    foreach ($query as $k => $v) {
        $u->param($k, $v);
    }
    return $u;
};

$do = optional_param('do', '', PARAM_ALPHA);
if ($do !== '') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        throw new moodle_exception('aiactions_post_only', 'local_aiconnect');
    }
    require_sesskey();
    if ($do === 'allow') {
        $made = grant_manager::create_grant_request(
            $userid,
            $params['client_id'],
            $tool,
            $risk,
            $scope,
            $params['duration'],
            $params['code_challenge'],
            $runtime
        );
        if (empty($made['code'])) {
            echo $OUTPUT->header();
            echo $OUTPUT->notification(get_string('grantreq_invalid', 'local_aiconnect', s((string) $made['error'])), 'error');
            echo $OUTPUT->footer();
            exit;
        }
        if ($oob) {
            echo $OUTPUT->header();
            echo $OUTPUT->notification(get_string('grantreq_code', 'local_aiconnect'), 'success');
            echo html_writer::tag('pre', s($made['code']), ['class' => 'p-2 bg-light']);
            echo $OUTPUT->footer();
            exit;
        }
        redirect($back(['grant_code' => $made['code'], 'state' => $params['state']]));
    }
    \local_aiconnect\local\confirmation::log(
        'grant_refused',
        '',
        $userid,
        $tool,
        $params['client_id'],
        ['reason' => 'user_denied']
    );
    if ($oob) {
        redirect(new moodle_url('/local/aiconnect/aipermissions.php'), get_string('grantreq_denied', 'local_aiconnect'));
    }
    redirect($back(['error' => 'access_denied', 'state' => $params['state']]));
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('grantreq_heading', 'local_aiconnect'));
$label = runtime_signature::label($runtime);
$sentence = $scope === 'category'
    ? get_string('grant_sentence_category', 'local_aiconnect', $label)
    : get_string('grant_sentence_tool', 'local_aiconnect', (object) ['client' => $label, 'tool' => $tool]);
$until = ['1h' => 'aiactions_remember_1h', 'today' => 'aiactions_remember_today', 'conversation' => 'grantreq_conversation',
    'permanent' => 'aiactions_remember_permanent'][$params['duration']];
echo html_writer::tag('p', get_string('grantreq_intro', 'local_aiconnect', s($label)));
echo html_writer::tag('h3', s($sentence), ['class' => 'h5']);
echo html_writer::tag('p', get_string('perm_until', 'local_aiconnect') . ': ' . get_string($until, 'local_aiconnect'));
echo html_writer::tag('p', get_string('grantreq_note', 'local_aiconnect'), ['class' => 'text-muted small']);
$form = static function (string $do, string $label, string $class) use ($pageurl): string {
    $html = html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'do', 'value' => $do])
        . html_writer::tag('button', s($label), ['type' => 'submit', 'class' => 'btn ' . $class, 'name' => 'grant_' . $do]);
    return html_writer::tag('form', $html, ['method' => 'post', 'action' => $pageurl->out(false),
        'class' => 'd-inline-block mr-2 me-2']);
};
echo $form('allow', get_string('grantreq_allow', 'local_aiconnect'), 'btn-primary');
echo $form('deny', get_string('grantreq_deny', 'local_aiconnect'), 'btn-secondary');
echo $OUTPUT->footer();
