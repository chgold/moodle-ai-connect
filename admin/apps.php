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
 * Admin page — Approved apps (2.4.0): OAuth apps such as n8n that may connect to the MCP endpoint.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState -- bootstrap.php loads config.php (also when local/aiconnect is a symlink).
require(__DIR__ . '/../bootstrap.php');
require_once($CFG->libdir . '/adminlib.php');

use local_aiconnect\local\approved_apps;
use local_aiconnect\local\mcp_metadata;

admin_externalpage_setup('local_aiconnect_apps');
$context = context_system::instance();
require_capability('moodle/site:config', $context);

$pageurl = new moodle_url('/local/aiconnect/admin/apps.php');
$action = optional_param('action', '', PARAM_ALPHA);
$created = null;
$error = '';

if ($action === 'create') {
    require_sesskey();
    $parsed = approved_apps::parse_uris(optional_param('redirect_uris', '', PARAM_RAW));
    $scopes = optional_param_array('scopes', [], PARAM_ALPHANUMEXT);
    if ($parsed['invalid']) {
        $error = get_string('apps_error_invalid_uris', 'local_aiconnect', s(implode(', ', $parsed['invalid'])));
    } else {
        $result = approved_apps::create(
            optional_param('name', '', PARAM_TEXT),
            $parsed['uris'],
            array_values($scopes),
            (bool) optional_param('confidential', 0, PARAM_BOOL),
            (int) $USER->id
        );
        if (isset($result['error'])) {
            $error = $result['error'];
        } else {
            $created = $result;
        }
    }
}

if ($action === 'delete') {
    require_sesskey();
    $clientid = required_param('client_id', PARAM_ALPHANUMEXT);
    $count = approved_apps::delete($clientid);
    redirect(
        $pageurl,
        get_string('apps_deleted', 'local_aiconnect', max(0, $count)),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->set_url($pageurl);
$PAGE->set_title(get_string('apps_heading', 'local_aiconnect'));
$PAGE->set_heading(get_string('apps_heading', 'local_aiconnect'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('apps_heading', 'local_aiconnect'));

if ($created !== null) {
    // Shown on this page only, once (only a hash of the secret is stored).
    $html = html_writer::tag('p', get_string('apps_created', 'local_aiconnect'));
    $html .= html_writer::tag('p', get_string('apps_client_id', 'local_aiconnect') . ' '
        . html_writer::tag('code', s($created['client_id'])));
    if ($created['client_secret'] !== '') {
        $html .= html_writer::tag('p', get_string('apps_client_secret', 'local_aiconnect') . ' '
            . html_writer::tag('code', s($created['client_secret'])));
        $html .= html_writer::tag('p', html_writer::tag('strong', get_string('apps_secret_once', 'local_aiconnect')));
    }
    echo $OUTPUT->notification($html, \core\output\notification::NOTIFY_SUCCESS, false);
}
if ($error !== '') {
    echo $OUTPUT->notification($error, \core\output\notification::NOTIFY_ERROR);
}

echo html_writer::tag('p', get_string('apps_intro', 'local_aiconnect'));
$facts = [
    get_string('apps_fact_mcp', 'local_aiconnect') . ' ' . html_writer::tag('code', s(mcp_metadata::endpoint_url())),
    get_string('apps_fact_authorize', 'local_aiconnect') . ' '
        . html_writer::tag('code', s(mcp_metadata::issuer() . '/authorize')),
    get_string('apps_fact_token', 'local_aiconnect') . ' ' . html_writer::tag('code', s(mcp_metadata::issuer())),
    get_string('apps_fact_pkce', 'local_aiconnect'),
];
echo html_writer::alist($facts);

$table = new html_table();
$table->head = [
    get_string('apps_col_name', 'local_aiconnect'),
    get_string('apps_client_id', 'local_aiconnect'),
    get_string('apps_col_type', 'local_aiconnect'),
    get_string('apps_col_uris', 'local_aiconnect'),
    get_string('apps_col_scopes', 'local_aiconnect'),
    get_string('apps_col_live', 'local_aiconnect'),
    '',
];
foreach (approved_apps::all() as $app) {
    $delete = html_writer::start_tag('form', ['method' => 'post', 'action' => $pageurl->out(false)])
        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'delete'])
        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'client_id', 'value' => $app->client_id])
        . html_writer::tag('button', get_string('delete'), ['type' => 'submit', 'class' => 'btn btn-danger btn-sm',
            'onclick' => 'return confirm(' . json_encode(get_string('apps_delete_confirm', 'local_aiconnect')) . ');'])
        . html_writer::end_tag('form');
    $table->data[] = [
        s($app->client_name),
        html_writer::tag('code', s($app->client_id)),
        get_string($app->client_type === 'confidential' ? 'apps_type_secret' : 'apps_type_public', 'local_aiconnect'),
        implode('<br>', array_map('s', $app->redirect_uris)),
        s($app->scopes),
        (int) $app->live,
        $delete,
    ];
}
if (empty($table->data)) {
    echo html_writer::tag('p', get_string('apps_none', 'local_aiconnect'), ['class' => 'text-muted']);
} else {
    echo html_writer::table($table);
}

echo $OUTPUT->heading(get_string('apps_add', 'local_aiconnect'), 3);
$form = html_writer::start_tag('form', ['method' => 'post', 'action' => $pageurl->out(false)]);
$form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
$form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'create']);
$form .= html_writer::div(html_writer::label(get_string('apps_col_name', 'local_aiconnect'), 'apps-name')
    . html_writer::empty_tag('input', ['type' => 'text', 'name' => 'name', 'id' => 'apps-name', 'maxlength' => 100,
        'class' => 'form-control', 'required' => 'required']), 'mb-3');
$form .= html_writer::div(html_writer::label(get_string('apps_col_uris', 'local_aiconnect'), 'apps-uris')
    . html_writer::tag('textarea', '', ['name' => 'redirect_uris', 'id' => 'apps-uris', 'rows' => 3, 'class' => 'form-control'])
    . html_writer::tag('small', get_string('apps_uris_help', 'local_aiconnect'), ['class' => 'form-text text-muted']), 'mb-3');
$checks = '';
foreach (mcp_metadata::SCOPES as $scope) {
    $checks .= html_writer::div(html_writer::checkbox(
        'scopes[]',
        $scope,
        $scope !== 'delete',
        get_string('apps_scope_' . $scope, 'local_aiconnect')
    ), 'form-check');
}
$form .= html_writer::div(html_writer::tag('p', get_string('apps_col_scopes', 'local_aiconnect')) . $checks, 'mb-3');
$form .= html_writer::div(
    html_writer::checkbox('confidential', 1, true, get_string('apps_confidential', 'local_aiconnect')),
    'form-check mb-3'
);
$form .= html_writer::tag('button', get_string('apps_approve', 'local_aiconnect'), ['type' => 'submit',
    'class' => 'btn btn-primary']);
$form .= html_writer::end_tag('form');
echo $form;

echo $OUTPUT->footer();
