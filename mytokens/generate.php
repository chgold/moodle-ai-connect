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
 * Generate a new AI Connect access token + AI agent prompt for the current user.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState -- bootstrap.php loads config.php (also when local/aiconnect is a symlink).
require(__DIR__ . '/../bootstrap.php');

use local_aiconnect\service\token_registry;

require_login();
require_sesskey();

global $USER, $PAGE, $OUTPUT, $CFG, $SITE;

$userid = optional_param('userid', (int) $USER->id, PARAM_INT);

if ((int) $userid !== (int) $USER->id) {
    require_capability('moodle/site:config', context_system::instance());
}

$PAGE->set_url('/local/aiconnect/mytokens/generate.php', ['userid' => $userid]);
$PAGE->set_context(context_user::instance($userid));
$PAGE->set_title(get_string('mytokens_generate_title', 'local_aiconnect'));
$PAGE->set_heading(get_string('mytokens_generate_title', 'local_aiconnect'));

$accesstoken  = bin2hex(random_bytes(32));
$refreshtoken = bin2hex(random_bytes(32));
$now          = time();
$expiresat    = $now + 3600;
$refreshexp   = $now + (30 * 86400);

token_registry::register(
    $accesstoken,
    $userid,
    'moodle-user-ui',
    'read write',
    $expiresat,
    'user-ui',
    $refreshexp
);

global $DB;
$DB->insert_record('local_aiconnect_tokens', (object) [
    'token'        => $accesstoken,
    'tokentype'    => 'access',
    'client_id'    => 'moodle-user-ui',
    'userid'       => $userid,
    'scope'        => 'read write',
    'parenttoken'  => null,
    'expiry'       => $expiresat,
    'revoked'      => 0,
    'timecreated'  => $now,
]);
$DB->insert_record('local_aiconnect_tokens', (object) [
    'token'        => $refreshtoken,
    'tokentype'    => 'refresh',
    'client_id'    => 'moodle-user-ui',
    'userid'       => $userid,
    'scope'        => 'read write',
    'parenttoken'  => $accesstoken,
    'expiry'       => $refreshexp,
    'revoked'      => 0,
    'timecreated'  => $now,
]);

$baseurl     = rtrim($CFG->wwwroot, '/') . '/local/aiconnect';
$manifesturl = rtrim($CFG->wwwroot, '/') . '/api/aiconnect-manifest';
$toolroot    = $baseurl . '/tools.php';
$tokenurl    = $baseurl . '/oauth.php?action=token';
$hostname    = parse_url($CFG->wwwroot, PHP_URL_HOST);
$pathpart    = rtrim(parse_url($CFG->wwwroot, PHP_URL_PATH) ?? '', '/');
$sitenamemcp = $pathpart !== '' ? $hostname . $pathpart : $hostname;
$sitekey     = preg_replace('/[^a-zA-Z0-9_-]/', '_', $sitenamemcp);
$sitename    = format_string($SITE->fullname) ?: 'Moodle Site';

/**
 * Summarise a tool's parameters from its input schema, for the agent prompt.
 *
 * @param array $tool        Tool definition carrying an input_schema.
 * @param int   $maxoptional Cap on optional params before summarising the rest.
 * @return string
 */
function local_aiconnect_build_schema_hint(array $tool, int $maxoptional = 3): string {
    $schema = $tool['input_schema'] ?? [];
    $properties = $schema['properties'] ?? [];
    if (is_object($properties)) {
        $properties = (array) $properties;
    }
    if (!is_array($properties) || empty($properties)) {
        return 'no arguments';
    }

    $required = array_flip((array) ($schema['required'] ?? []));
    $req = [];
    $opt = [];

    foreach ($properties as $name => $spec) {
        $type = is_array($spec) ? ($spec['type'] ?? 'string') : 'string';
        $part = $name . '=' . $type;

        if (isset($required[$name])) {
            $req[] = $part;
            continue;
        }
        if (is_array($spec) && isset($spec['default'])) {
            $default = $spec['default'];
            $part .= ' (default ' . (is_bool($default) ? ($default ? 'true' : 'false') : (string) $default) . ')';
        }
        $opt[] = $part;
    }

    $parts = $req;
    if (!empty($req)) {
        $parts[count($parts) - 1] .= ' [required]';
    }

    $shown = array_slice($opt, 0, $maxoptional);
    $parts = array_merge($parts, $shown);

    $hint = implode(', ', $parts);
    if (count($opt) > count($shown)) {
        $hint .= ', +' . (count($opt) - count($shown)) . ' more';
    }

    return $hint;
}

$readtools = [
    ['name' => 'moodle.getCourses', 'params' => 'limit=10', 'hint' => 'List courses the user is enrolled in'],
    ['name' => 'moodle.getCourse', 'params' => 'course_id=COURSE_ID', 'hint' => 'Get course details'],
    ['name' => 'moodle.getAssignments', 'params' => 'course_id=COURSE_ID', 'hint' => 'List assignments in a course'],
    ['name' => 'moodle.getGrades', 'params' => 'course_id=COURSE_ID', 'hint' => 'Get grades for current user'],
    ['name' => 'moodle.getUserProfile', 'params' => '', 'hint' => 'Get current user profile'],
];
$writetools = [
    ['name' => 'moodle.enrollUser', 'body' => '{"course_id":CID,"user_id":UID}', 'hint' => 'Enroll user (Pro)'],
    ['name' => 'moodle.submitAssignment', 'body' => '{"assignment_id":AID,"text":"BODY"}', 'hint' => 'Submit assignment (Pro)'],
    ['name' => 'moodle.gradeAssignment', 'body' => '{"submission_id":SID,"grade":85}', 'hint' => 'Grade submission (Pro)'],
];

$lines = [];
$lines[] = "You have access to {$sitename} via AI Connect.";
$lines[] = "";
$lines[] = "## Add site (goldnat.ai recommended)";
$lines[] = "Call servio_addSite (or webmcp_addSite for backward compat) with these parameters:";
$lines[] = "  name:          \"{$sitenamemcp}\"";
$lines[] = "  manifest_url:  \"{$manifesturl}\"";
$lines[] = "  token_url:     \"{$tokenurl}\"";
$lines[] = "  token:         \"Bearer {$accesstoken}\"";
$lines[] = "  refresh_token: \"{$refreshtoken}\"";
$lines[] = "";
$lines[] = "IMPORTANT: Paste BOTH token and refresh_token — otherwise the connection will stop working after 1 hour.";
$lines[] = "";
$lines[] = "After adding the site, call these tools by EXACT name (do not search — use directly):";

// The tables above are hand-maintained and cover only a fraction of the
// registered tools, so the rest printed as bare names. Derive from the registry.
$curatedhints = [];
foreach (array_merge($readtools, $writetools) as $t) {
    $curatedhints[$t['name']] = $t['hint'];
}

$listedtools = [];
try {
    $registry = new \local_aiconnect\module\module_registry();
    foreach ($registry->get_all_tools('read write delete admin') as $tool) {
        $listedtools[] = [
            'name' => $tool['name'],
            'hint' => $curatedhints[$tool['name']] ?? local_aiconnect_build_schema_hint($tool),
        ];
    }
} catch (\Throwable $e) {
    foreach (array_merge($readtools, $writetools) as $t) {
        $listedtools[] = ['name' => $t['name'], 'hint' => $t['hint']];
    }
}

foreach ($listedtools as $t) {
    $mcpname = $sitekey . '_' . str_replace('.', '_', $t['name']);
    $lines[] = '  ' . str_pad($mcpname, 50) . '<- ' . $t['hint'];
}
$lines[] = "";
$lines[] = "## Direct URL Access (Fallback — read-only tools)";
$lines[] = "If MCP is not available, read-only tools can be called via GET:";
$lines[] = "";
foreach ($readtools as $t) {
    $url = $toolroot . '?tool=' . $t['name'] . '&token=' . $accesstoken;
    if (!empty($t['params'])) {
        $url .= '&' . $t['params'];
    }
    $lines[] = '  ' . $url;
}
$lines[] = "";
$lines[] = "Replace placeholders: COURSE_ID/CID/AID/SID/UID=numbers";
$lines[] = "";
$lines[] = "## Write Tools (POST only — use MCP when possible)";
$lines[] = "  POST {$toolroot}";
$lines[] = "  Authorization: Bearer {$accesstoken}";
$lines[] = "  Content-Type: application/json";
$lines[] = "";
foreach ($writetools as $t) {
    $lines[] = '  // ' . $t['name'] . ' — ' . $t['hint'];
    $lines[] = '  POST ' . $toolroot . '  body: {"name":"' . $t['name'] . '","arguments":' . $t['body'] . '}';
    $lines[] = '';
}
$lines[] = "## Token Refresh (valid 30 days)";
$lines[] = "When access_token expires (after 1 hour), refresh it:";
$lines[] = "  POST {$tokenurl}";
$lines[] = "  Content-Type: application/json";
$lines[] = '  {"grant_type":"refresh_token","refresh_token":"' . $refreshtoken . '","client_id":"claude-ai"}';
$lines[] = "Response contains a new access_token + new refresh_token (old pair is revoked).";
$lines[] = "";
$lines[] = "IMPORTANT: Do NOT use webmcp tool search — it may return tools from other sites.";
$lines[] = "Call the tools listed above by their EXACT full name.";
$lines[] = "Security note: This token acts on behalf of the user who generated it. Handle it with care.";
$lines[] = "Documentation: https://plugins.goldnat.ai/moodle/guide";

$prompt = implode("\n", $lines);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('mytokens_generate_title', 'local_aiconnect'));

echo $OUTPUT->notification(get_string('generate_created', 'local_aiconnect'), 'success', false);
echo $OUTPUT->notification(get_string('generate_save_warning', 'local_aiconnect'), 'warning', false);

echo html_writer::tag(
    'button',
    get_string('info_copy_btn', 'local_aiconnect'),
    ['type' => 'button', 'class' => 'btn btn-primary mb-3', 'id' => 'local-aiconnect-copy']
);
echo html_writer::tag('pre', s($prompt), ['class' => 'local-aiconnect-prompt', 'id' => 'local-aiconnect-prompt']);

$back = new moodle_url('/local/aiconnect/mytokens.php', ['userid' => $userid]);
echo html_writer::link($back, get_string('generate_back', 'local_aiconnect'), ['class' => 'btn btn-secondary mt-3']);

$copied = json_encode(get_string('info_copied', 'local_aiconnect'));
$PAGE->requires->js_amd_inline(<<<JS
(function(copied) {
    var btn = document.getElementById('local-aiconnect-copy');
    var txt = document.getElementById('local-aiconnect-prompt');
    if (!btn || !txt) {
        return;
    }
    btn.addEventListener('click', function() {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(txt.textContent).then(function() {
                var orig = btn.textContent;
                btn.textContent = copied;
                setTimeout(function() {
                    btn.textContent = orig;
                }, 1500);
            });
        }
    });
})($copied);
JS
);

echo $OUTPUT->footer();
