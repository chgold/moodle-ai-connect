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
 * Admin page — refused app signatures (servio-runtime-v1).
 *
 * One row per refused signature: reason and the canonical parts THIS site used (method,
 * hosts, paths, body length / hash prefix, kind of Authorization header). Never a token,
 * secret, signature or nonce. Use it when an app that signs its requests (goldnat) reports
 * that its approval card did not appear.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState -- bootstrap.php loads config.php (also when local/aiconnect is a symlink).
require(__DIR__ . '/../bootstrap.php');

use local_aiconnect\local\grant_policy;
use local_aiconnect\local\runtime_signature;

admin_externalpage_setup('local_aiconnect_signatures');
require_capability('moodle/site:config', context_system::instance());

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('admin_signatures_heading', 'local_aiconnect'));
echo html_writer::tag('p', get_string('admin_signatures_intro', 'local_aiconnect'));

$verifiable = grant_policy::verifiable_runtimes();
echo html_writer::tag('p', html_writer::tag('strong', get_string('trusted_runtimes', 'local_aiconnect') . ': ')
    . s($verifiable ? implode(', ', array_map([runtime_signature::class, 'label'], $verifiable)) : '-'));

$rows = runtime_signature::recent_refusals(50);
if (!$rows) {
    echo html_writer::tag('p', get_string('admin_signatures_none', 'local_aiconnect'), ['class' => 'text-muted']);
} else {
    $t = new html_table();
    $t->attributes['class'] = 'generaltable small';
    $t->head = [get_string('aiactions_created', 'local_aiconnect'), get_string('admin_signatures_reason', 'local_aiconnect'),
        get_string('admin_signatures_parts', 'local_aiconnect')];
    foreach ($rows as $r) {
        $d = json_decode((string) $r->detail, true);
        $d = is_array($d) ? $d : [];
        $reason = (string) ($d['reason'] ?? '');
        unset($d['reason']);
        $t->data[] = [userdate((int) $r->timecreated), s($reason),
            html_writer::tag('code', s(json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))];
    }
    echo html_writer::table($t);
}
echo $OUTPUT->footer();
