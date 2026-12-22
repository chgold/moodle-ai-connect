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
 * Public information page — manifest URL, connection prompt generator, tool list.
 *
 * The page is public on purpose (an AI assistant or a visitor may open it to find the
 * manifest URL); everything that needs an account checks the login and the capability below.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState -- bootstrap.php loads config.php (also when local/aiconnect is a symlink).
require(__DIR__ . '/bootstrap.php');

$context = context_system::instance();
$PAGE->set_context($context);
$PAGE->set_url('/local/aiconnect/info.php');
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('pluginname', 'local_aiconnect'));
$PAGE->set_heading(get_string('pluginname', 'local_aiconnect'));

$isloggedin = isloggedin() && !isguestuser();
$hasuse     = $isloggedin && \local_aiconnect\local\connect_access::can_connect((int) $USER->id);

$manifesturl = new moodle_url('/local/aiconnect/manifest.php');
$tokenaction = new moodle_url('/local/aiconnect/oauth.php', ['action' => 'generate_token']);
$mytokens    = new moodle_url('/local/aiconnect/mytokens.php');
$loginurl    = new moodle_url('/login/index.php', ['wantsurl' => '/local/aiconnect/info.php']);
$docsurl     = 'https://plugins.goldnat.ai/moodle/guide';

$tools = [];
try {
    foreach ((new \local_aiconnect\module\module_registry())->get_all_tools('read write') as $tool) {
        $tools[] = (string) $tool['name'];
    }
} catch (\Throwable $e) {
    debugging('local_aiconnect info: tool list unavailable: ' . $e->getMessage(), DEBUG_DEVELOPER);
}

echo $OUTPUT->header();

echo html_writer::tag('p', get_string('info_subtitle', 'local_aiconnect'), ['class' => 'lead']);

// Manifest URL.
echo $OUTPUT->box_start('generalbox local-aiconnect-section');
if (\local_aiconnect\local\mcp_metadata::enabled()) {
    // 2.4.0: the one address to paste into Claude / ChatGPT / n8n.
    echo $OUTPUT->heading(get_string('info_mcp', 'local_aiconnect'), 3);
    echo html_writer::tag('pre', s(\local_aiconnect\local\mcp_metadata::endpoint_url()), ['class' => 'local-aiconnect-url']);
    echo html_writer::tag('p', get_string('info_mcp_help', 'local_aiconnect'), ['class' => 'text-muted']);
}
echo $OUTPUT->heading(get_string('info_manifest', 'local_aiconnect'), 3);
echo html_writer::tag('pre', s($manifesturl->out(false)), ['class' => 'local-aiconnect-url']);
echo $OUTPUT->box_end();

// Connection prompt.
echo $OUTPUT->box_start('generalbox local-aiconnect-section');
echo $OUTPUT->heading(get_string('info_prompt_heading', 'local_aiconnect'), 3);
if (!$isloggedin) {
    echo html_writer::tag('p', get_string('info_login_desc', 'local_aiconnect'));
    echo html_writer::link($loginurl, get_string('login'), ['class' => 'btn btn-primary']);
} else if (!$hasuse) {
    echo $OUTPUT->notification(get_string('info_nocap', 'local_aiconnect', s(fullname($USER))), 'info', false);
} else {
    echo html_writer::tag('p', get_string('info_generate_desc', 'local_aiconnect'));
    echo html_writer::start_tag('form', ['id' => 'local-aiconnect-generate', 'method' => 'post',
        'action' => $tokenaction->out(false)]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::tag(
        'button',
        get_string('info_generate_btn', 'local_aiconnect'),
        ['type' => 'submit', 'class' => 'btn btn-primary', 'id' => 'local-aiconnect-submit']
    );
    echo html_writer::div('', 'text-danger mt-2', ['id' => 'local-aiconnect-error', 'role' => 'alert']);
    echo html_writer::end_tag('form');

    echo html_writer::start_div('local-aiconnect-result', ['id' => 'local-aiconnect-result', 'hidden' => 'hidden']);
    echo $OUTPUT->notification(get_string('info_save_warning', 'local_aiconnect'), 'warning', false);
    echo html_writer::tag(
        'button',
        get_string('info_copy_btn', 'local_aiconnect'),
        ['type' => 'button', 'class' => 'btn btn-secondary', 'id' => 'local-aiconnect-copy']
    );
    echo html_writer::tag('pre', '', ['class' => 'local-aiconnect-prompt mt-3', 'id' => 'local-aiconnect-prompt']);
    echo html_writer::end_div();
}
echo $OUTPUT->box_end();

// My tokens.
if ($isloggedin) {
    echo $OUTPUT->box_start('generalbox local-aiconnect-section');
    echo $OUTPUT->heading(get_string('mytokens_heading', 'local_aiconnect'), 3);
    echo html_writer::tag('p', get_string('info_mytokens_desc', 'local_aiconnect'));
    echo html_writer::link(
        $mytokens,
        get_string('info_mytokens_btn', 'local_aiconnect'),
        ['class' => 'btn btn-outline-secondary']
    );
    echo $OUTPUT->box_end();
}

// Tools offered by this site (the same list as the public manifest).
echo $OUTPUT->box_start('generalbox local-aiconnect-section');
echo $OUTPUT->heading(get_string('info_tools_heading', 'local_aiconnect'), 3);
echo html_writer::tag('p', get_string('info_tools_desc', 'local_aiconnect', count($tools)));
if ($tools) {
    $items = array_map(static fn(string $name): string => html_writer::tag('code', s($name)), $tools);
    echo html_writer::tag('details', html_writer::tag('summary', get_string('info_tools_show', 'local_aiconnect'))
        . html_writer::alist($items, ['class' => 'local-aiconnect-tools']));
}
echo $OUTPUT->box_end();

echo html_writer::div(
    html_writer::link($docsurl, get_string('info_docs', 'local_aiconnect'), ['target' => '_blank', 'rel' => 'noopener']),
    'local-aiconnect-docs'
);

if ($hasuse) {
    $jsstrings = json_encode([
        'generating' => get_string('info_generating', 'local_aiconnect'),
        'generate'   => get_string('info_generate_btn', 'local_aiconnect'),
        'failed'     => get_string('info_generate_failed', 'local_aiconnect'),
        'network'    => get_string('info_network_error', 'local_aiconnect'),
        'copied'     => get_string('info_copied', 'local_aiconnect'),
        'manifest'   => $manifesturl->out(false),
    ]);
    $PAGE->requires->js_amd_inline(<<<JS
(function(str) {
    var form = document.getElementById('local-aiconnect-generate');
    var box = document.getElementById('local-aiconnect-result');
    var txt = document.getElementById('local-aiconnect-prompt');
    var copy = document.getElementById('local-aiconnect-copy');
    var btn = document.getElementById('local-aiconnect-submit');
    var err = document.getElementById('local-aiconnect-error');
    if (!form) {
        return;
    }
    var reset = function(message) {
        err.textContent = message;
        btn.disabled = false;
        btn.textContent = str.generate;
    };
    form.addEventListener('submit', function(e) {
        e.preventDefault();
        err.textContent = '';
        btn.disabled = true;
        btn.textContent = str.generating;
        fetch(form.action, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
            body: new FormData(form)
        }).then(function(r) {
            return r.json().then(function(d) {
                return {ok: r.ok, data: d};
            });
        }).then(function(res) {
            if (res.ok && (res.data.prompt || res.data.access_token)) {
                var content = res.data.prompt;
                if (!content) {
                    var lines = ['You have access to this Moodle site via AI Connect for Moodle.', '',
                        'Manifest URL: ' + str.manifest, 'Access Token: ' + res.data.access_token];
                    if (res.data.refresh_token) {
                        lines.push('Refresh Token: ' + res.data.refresh_token);
                    }
                    if (res.data.expires_in) {
                        lines.push('Expires in: ' + res.data.expires_in + ' seconds');
                    }
                    content = lines.join('\\n');
                }
                txt.textContent = content;
                box.hidden = false;
                form.hidden = true;
                box.scrollIntoView({behavior: 'smooth', block: 'nearest'});
            } else {
                reset((res.data && (res.data.message || res.data.error)) || str.failed);
            }
        }).catch(function(e) {
            reset(str.network + ' ' + e.message);
        });
    });
    if (copy) {
        copy.addEventListener('click', function() {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(txt.textContent).then(function() {
                    var orig = copy.textContent;
                    copy.textContent = str.copied;
                    setTimeout(function() {
                        copy.textContent = orig;
                    }, 1500);
                });
            }
        });
    }
})($jsstrings);
JS
    );
}

echo $OUTPUT->footer();
