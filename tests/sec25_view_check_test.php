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
 * SEC-25 regression tests: tools enforce the same view checks as Moodle's own pages.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect;

use local_aiconnect\controller\tools_controller;

/**
 * Unit tests for sec25 view check.
 *
 * @covers \local_aiconnect\module\core_module
 * @covers \local_aiconnect\module\content_module
 * @covers \local_aiconnect\local\activity_access
 */
final class sec25_view_check_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;
    /** @var \stdClass */
    private $student;
    /** @var \stdClass */
    private $other;

    /**
     * Course with one student, one other student and a teacher.
     */
    private function setup_course(): void {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course();
        $this->student = $gen->create_user();
        $this->other = $gen->create_user();
        $gen->enrol_user($this->student->id, $this->course->id, 'student');
        $gen->enrol_user($this->other->id, $this->course->id, 'student');
    }

    /**
     * Run a tool as the student (tools.php sets $USER the same way).
     *
     * @param string $tool Tool name.
     * @param array $params Arguments.
     * @param \stdClass|null $user Acting user (default: the student).
     * @return array
     */
    private function run_tool(string $tool, array $params, ?\stdClass $user = null): array {
        $user = $user ?? $this->student;
        $this->setUser($user);
        $result = (new tools_controller())->execute($tool, $params, (int) $user->id, 'read');
        // A refused call is logged with debugging() by module_base; that is expected here.
        $this->resetDebugging();
        return $result;
    }

    public function test_get_course_hidden_course_not_found(): void {
        $this->setup_course();
        $hidden = $this->getDataGenerator()->create_course(['visible' => 0, 'fullname' => 'SECRETCOURSE']);
        $result = $this->run_tool('moodle.getCourse', ['courseid' => (int) $hidden->id]);
        $this->assertArrayHasKey('error', $result);
        $this->assertStringNotContainsString('SECRETCOURSE', json_encode($result));
        // A visible course still answers.
        $ok = $this->run_tool('moodle.getCourse', ['courseid' => (int) $this->course->id]);
        $this->assertSame((int) $this->course->id, $ok['id']);
    }

    public function test_get_courses_and_enrollments_skip_hidden_enrolled_course(): void {
        $this->setup_course();
        $hidden = $this->getDataGenerator()->create_course(['visible' => 0, 'fullname' => 'SECRETCOURSE']);
        $this->getDataGenerator()->enrol_user($this->student->id, $hidden->id, 'student');
        foreach (['moodle.getCourses', 'moodle.getEnrollments'] as $tool) {
            $result = $this->run_tool($tool, []);
            $this->assertStringNotContainsString('SECRETCOURSE', json_encode($result), $tool);
            $this->assertContains((int) $this->course->id, array_column($result, 'id'), $tool);
        }
    }

    public function test_get_assignments_skips_hidden_and_needs_course_access(): void {
        $this->setup_course();
        $gen = $this->getDataGenerator();
        $gen->create_module('assign', ['course' => $this->course->id, 'name' => 'VISIBLEASSIGN']);
        $gen->create_module('assign', ['course' => $this->course->id, 'name' => 'HIDDENASSIGN', 'visible' => 0]);
        $json = json_encode($this->run_tool('moodle.getAssignments', ['courseid' => (int) $this->course->id]));
        $this->assertStringContainsString('VISIBLEASSIGN', $json);
        $this->assertStringNotContainsString('HIDDENASSIGN', $json);

        $foreign = $gen->create_course();
        $gen->create_module('assign', ['course' => $foreign->id, 'name' => 'FOREIGNASSIGN']);
        $result = $this->run_tool('moodle.getAssignments', ['courseid' => (int) $foreign->id]);
        $this->assertArrayHasKey('error', $result);
    }

    public function test_get_grades_hides_hidden_items_and_hidden_activities(): void {
        $this->setup_course();
        $gen = $this->getDataGenerator();
        $visible = $gen->create_module('assign', ['course' => $this->course->id, 'name' => 'VISIBLEGRADED']);
        $hidden = $gen->create_module('assign', ['course' => $this->course->id, 'name' => 'HIDDENGRADED', 'visible' => 0]);
        $item = \grade_item::fetch(['courseid' => $this->course->id, 'itemmodule' => 'assign', 'iteminstance' => $visible->id]);
        $item->set_hidden(1);
        $item = \grade_item::fetch(['courseid' => $this->course->id, 'itemmodule' => 'assign', 'iteminstance' => $hidden->id]);
        $this->assertNotEmpty($item);
        $json = json_encode($this->run_tool('moodle.getGrades', ['courseid' => (int) $this->course->id]));
        $this->assertStringNotContainsString('VISIBLEGRADED', $json, 'hidden grade item');
        $this->assertStringNotContainsString('HIDDENGRADED', $json, 'hidden activity');
    }

    public function test_hidden_forum_tools_answer_not_found(): void {
        $this->setup_course();
        $gen = $this->getDataGenerator();
        $teacher = $gen->create_user();
        $gen->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $forum = $gen->create_module('forum', ['course' => $this->course->id, 'visible' => 0]);
        $disc = $gen->get_plugin_generator('mod_forum')->create_discussion([
            'course' => $this->course->id, 'forum' => $forum->id, 'userid' => $teacher->id,
            'name' => 'HIDDENDISC', 'message' => 'HIDDENWORD',
        ]);
        $r = $this->run_tool('moodle.getForumDiscussions', ['forumid' => (int) $forum->id]);
        $this->assertArrayHasKey('error', $r);
        $r = $this->run_tool('moodle.getForumPosts', ['discussionid' => (int) $disc->id]);
        $this->assertArrayHasKey('error', $r);
        $r = $this->run_tool('moodle.searchForumPosts', ['courseid' => (int) $this->course->id, 'search' => 'HIDDENWORD']);
        $this->assertStringNotContainsString('HIDDENWORD', json_encode($r));
        // The teacher still sees it.
        $r = $this->run_tool('moodle.getForumPosts', ['discussionid' => (int) $disc->id], $teacher);
        $this->assertStringContainsString('HIDDENWORD', json_encode($r));
    }

    public function test_private_reply_visible_only_to_its_recipient(): void {
        $this->setup_course();
        $gen = $this->getDataGenerator();
        $teacher = $gen->create_user();
        $gen->enrol_user($teacher->id, $this->course->id, 'editingteacher');
        $forum = $gen->create_module('forum', ['course' => $this->course->id]);
        $fg = $gen->get_plugin_generator('mod_forum');
        $disc = $fg->create_discussion([
            'course' => $this->course->id, 'forum' => $forum->id, 'userid' => $teacher->id, 'message' => 'OPENPOST',
        ]);
        $fg->create_post([
            'discussion' => $disc->id, 'parent' => $disc->firstpost, 'userid' => $teacher->id,
            'privatereplyto' => $this->other->id, 'message' => 'PRIVATEWORD',
        ]);
        $json = json_encode($this->run_tool('moodle.getForumPosts', ['discussionid' => (int) $disc->id]));
        $this->assertStringContainsString('OPENPOST', $json);
        $this->assertStringNotContainsString('PRIVATEWORD', $json);
        $json = json_encode($this->run_tool(
            'moodle.searchForumPosts',
            ['courseid' => (int) $this->course->id, 'search' => 'PRIVATEWORD']
        ));
        $this->assertStringNotContainsString('PRIVATEWORD', $json);
        $json = json_encode($this->run_tool('moodle.getForumPosts', ['discussionid' => (int) $disc->id], $this->other));
        $this->assertStringContainsString('PRIVATEWORD', $json);
    }

    public function test_download_course_file_refuses_other_students_submission(): void {
        $this->setup_course();
        $gen = $this->getDataGenerator();
        $assign = $gen->create_module('assign', ['course' => $this->course->id]);
        $ctx = \context_module::instance($assign->cmid);
        $file = get_file_storage()->create_file_from_string([
            'contextid' => $ctx->id, 'component' => 'assignsubmission_file', 'filearea' => 'submission_files',
            'itemid' => 1, 'filepath' => '/', 'filename' => 'essay.txt', 'userid' => $this->other->id,
        ], 'OTHERSTUDENTESSAY');
        $r = $this->run_tool('moodle.downloadCourseFile', ['fileid' => (int) $file->get_id()]);
        $this->assertArrayHasKey('error', $r);
        $this->assertStringNotContainsString('OTHERSTUDENTESSAY', json_encode($r));

        // A file of a visible page's content area is still readable.
        $page = $gen->create_module('page', ['course' => $this->course->id]);
        $pctx = \context_module::instance($page->cmid);
        $pfile = get_file_storage()->create_file_from_string([
            'contextid' => $pctx->id, 'component' => 'mod_page', 'filearea' => 'content',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'notes.txt',
        ], 'PAGENOTES');
        $r = $this->run_tool('moodle.downloadCourseFile', ['fileid' => (int) $pfile->get_id()]);
        $this->assertSame('PAGENOTES', $r['content'] ?? null);
    }

    public function test_suspended_enrolment_cannot_read_course_modules(): void {
        $this->setup_course();
        $gen = $this->getDataGenerator();
        $c2 = $gen->create_course();
        $gen->enrol_user($this->student->id, $c2->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $r = $this->run_tool('moodle.getCourseModules', ['courseid' => (int) $c2->id]);
        $this->assertArrayHasKey('error', $r);
    }
}
