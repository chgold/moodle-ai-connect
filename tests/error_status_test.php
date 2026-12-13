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
 * 2.3.1: a refused tool answers like the site — 403 forbidden / 404 not_found / 401 unauthorized — not 400 tool_error.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect;

use local_aiconnect\module\module_base;
use local_aiconnect\module\module_registry;

/**
 * Unit tests for error status.
 *
 * @covers \local_aiconnect\module\module_base
 * @covers \local_aiconnect\module\module_registry
 */
final class error_status_test extends \advanced_testcase {
    public function test_status_for_error_codes(): void {
        foreach (
            ['forbidden', 'no_permission', 'nopermission', 'permission_denied', 'access_denied', 'group_denied',
                'unenrol_not_allowed', 'tool_not_allowed'] as $code
        ) {
            $this->assertSame(403, module_base::status_for_error($code), $code);
        }
        foreach (['not_found', 'assign_not_found', 'context_not_found', 'user_not_found', 'category_not_found'] as $code) {
            $this->assertSame(404, module_base::status_for_error($code), $code);
        }
        $this->assertSame(401, module_base::status_for_error('unauthorized'));
        $codes = ['tool_error', 'invalid_parameter', 'no_fields', 'update_failed', 'file_too_large', 'feedback_disabled'];
        foreach ($codes as $code) {
            $this->assertNull(module_base::status_for_error($code), $code);
        }
        // An explicit status is never overwritten; other answers are unchanged.
        $this->assertSame(409, module_base::with_status(['error' => 'not_found', 'statusCode' => 409])['statusCode']);
        $this->assertSame(['ok' => 1], module_base::with_status(['ok' => 1]));
    }

    public function test_exception_refusals(): void {
        $this->resetAfterTest();
        $ctx = \context_system::instance();
        $r = module_base::exception_refusal(new \required_capability_exception($ctx, 'moodle/site:config', 'nopermissions', ''));
        $this->assertSame(['forbidden', 403, 'nopermissions'], [$r['error'], $r['statusCode'], $r['reason']]);
        $r = module_base::exception_refusal(new \require_login_exception('Course is hidden'));
        $this->assertSame(['forbidden', 403], [$r['error'], $r['statusCode']]);
        $r = module_base::exception_refusal(new \dml_missing_record_exception('course'));
        $this->assertSame(['not_found', 404], [$r['error'], $r['statusCode']]);
        $r = module_base::exception_refusal(new \moodle_exception('invalidcourseid'));
        $this->assertSame(['not_found', 404, 'invalidcourseid'], [$r['error'], $r['statusCode'], $r['reason']]);
        $r = module_base::exception_refusal(
            new \moodle_exception('generalexceptionmessage', 'error', '', 'Discussion 7 not found')
        );
        $this->assertSame(404, $r['statusCode']);
        $this->assertNull(module_base::exception_refusal(
            new \moodle_exception('generalexceptionmessage', 'error', '', 'Disk full')
        ));
        $this->assertNull(module_base::exception_refusal(new \coding_exception('bug')));
    }

    public function test_core_tools_answer_like_the_site(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $mine = $gen->create_course();
        $other = $gen->create_course();
        $hidden = $gen->create_course(['visible' => 0]);
        $student = $gen->create_and_enrol($mine, 'student');
        $gen->enrol_user($student->id, $hidden->id, 'student');
        $page = $gen->create_module('page', ['course' => $other->id]);
        $this->setUser($student);
        $registry = new module_registry();
        $call = fn(string $tool, array $args) => $registry->execute(
            $tool,
            $args,
            ['userid' => (int) $student->id, 'scope' => 'read', 'clientid' => 'claude-ai']
        );

        // Own course: allowed.
        $r = $call('moodle.getCourse', ['courseid' => $mine->id]);
        $this->assertArrayNotHasKey('error', $r, json_encode($r));
        // A course he is not enrolled in: no permission (403).
        $r = $call('moodle.getCourseModules', ['courseid' => $other->id]);
        $this->assertSame([403, 'forbidden'], [$r['statusCode'] ?? null, $r['error'] ?? null], json_encode($r));
        $r = $call('moodle.getModuleContent', ['cmid' => $page->cmid]);
        $this->assertSame(403, $r['statusCode'] ?? null, json_encode($r));
        // A hidden course and a missing one: not found (404), the same answer.
        $r = $call('moodle.getCourse', ['courseid' => $hidden->id]);
        $this->assertSame([404, 'not_found'], [$r['statusCode'] ?? null, $r['error'] ?? null], json_encode($r));
        $r = $call('moodle.getCourse', ['courseid' => 987654]);
        $this->assertSame([404, 'not_found'], [$r['statusCode'] ?? null, $r['error'] ?? null], json_encode($r));
        $r = $call('moodle.getModuleContent', ['cmid' => 987654]);
        $this->assertSame(404, $r['statusCode'] ?? null, json_encode($r));
        // Unknown tool keeps its own code.
        $r = $call('moodle.noSuchTool', []);
        $this->assertSame('tool_not_found', $r['error']);
    }
}
