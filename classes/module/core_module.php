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
 * Free-tier (read scope) Moodle tools.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\module;

use local_aiconnect\local\activity_access;

/**
 * Free Moodle tools: list courses, view assignments, grades, profile.
 */
class core_module extends module_base {
    /** @var string Tool namespace prefix. */
    protected string $module_name = 'moodle'; // phpcs:ignore moodle.NamingConventions.ValidVariableName.MemberNameUnderscore

    /**
     * Register the six free read-scope tools.
     */
    protected function register_tools(): void {
        $this->register_tool('getCourses', [
            'description'    => 'List available courses',
            'input_schema'   => ['type' => 'object',
                'properties' => ['limit' => ['type' => 'integer']]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('getCourse', [
            'description'    => 'Get details of a specific course',
            'input_schema'   => ['type' => 'object', 'required' => ['courseid'],
                'properties' => ['courseid' => ['type' => 'integer']]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('getEnrollments', [
            'description'    => 'Get courses the current user is enrolled in',
            'input_schema'   => ['type' => 'object', 'properties' => new \stdClass()],
            'required_scope' => 'read',
        ]);

        $this->register_tool('getAssignments', [
            'description'    => 'List assignments in a course with their due dates (user overrides applied) and '
                . 'the calling user\'s own submission status. Dated assignments first, soonest due first.',
            'input_schema'   => ['type' => 'object', 'required' => ['courseid'],
                'properties' => [
                    'courseid'  => ['type' => 'integer'],
                    'due_after' => ['type' => 'integer',
                        'description' => 'Only assignments due at or after this Unix time (undated ones are left out)'],
                    'limit'     => ['type' => 'integer', 'description' => 'Maximum assignments (default 20, max 100)'],
                    'offset'    => ['type' => 'integer', 'description' => 'Skip this many (paging, default 0)'],
                ]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('getGrades', [
            'description'    => 'Get grades for the current user in a course',
            'input_schema'   => ['type' => 'object', 'required' => ['courseid'],
                'properties' => ['courseid' => ['type' => 'integer']]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('getUserProfile', [
            'description'    => 'Get profile of the current user',
            'input_schema'   => ['type' => 'object', 'properties' => new \stdClass()],
            'required_scope' => 'read',
        ]);
    }

    /**
     * List courses visible to the caller.
     *
     * @param array $params  Request body.
     * @param array $context Must contain `userid`.
     * @return array Course summaries.
     */
    protected function execute_getcourses(array $params, array $context = []): array {
        $userid = (int) ($context['userid'] ?? 0);
        $limit = $this->clean_optional($params, 'limit', PARAM_INT, 20);
        // SEC-25: enrol_get_users_courses() (not the _all_ variant) drops hidden
        // courses the user may not see, exactly like the "My courses" page.
        $courses = enrol_get_users_courses(
            $userid,
            true,
            ['id', 'fullname', 'shortname', 'summary', 'startdate', 'enddate']
        );
        return array_values(array_map(static fn($c) => [
            'id'        => (int) $c->id,
            'fullname'  => $c->fullname,
            'shortname' => $c->shortname,
            'summary'   => strip_tags($c->summary ?? ''),
            'startdate' => (int) $c->startdate,
        ], array_slice($courses, 0, max(1, (int) $limit))));
    }

    /**
     * Single course details.
     *
     * @param array $params Request body.
     * @param array $context Request context.
     * @return array Course details.
     */
    protected function execute_getcourse(array $params, array $context = []): array {
        $userid = (int) ($context['userid'] ?? 0);
        $courseid = $this->clean_required($params, 'courseid', PARAM_INT);
        // SEC-25: same rule as course/info.php — a hidden course (or one in a
        // hidden category) answers "not found" unless the user may view it.
        $course = activity_access::course_info_viewable((int) $courseid, $userid);
        return [
            'id'        => (int) $course->id,
            'fullname'  => $course->fullname,
            'shortname' => $course->shortname,
            'summary'   => strip_tags($course->summary ?? ''),
            'startdate' => (int) $course->startdate,
        ];
    }

    /**
     * List of the caller's enrolled courses.
     *
     * @param array $params Request body (unused).
     * @param array $context Must contain `userid`.
     * @return array Course summaries.
     */
    protected function execute_getenrollments(array $params, array $context = []): array {
        $userid = (int) ($context['userid'] ?? 0);
        $courses = enrol_get_users_courses(
            $userid,
            true,
            ['id', 'fullname', 'shortname']
        );
        return array_values(array_map(static fn($c) => [
            'id'        => (int) $c->id,
            'fullname'  => $c->fullname,
            'shortname' => $c->shortname,
        ], $courses));
    }

    /**
     * Assignments inside a course.
     *
     * @param array $params Request body.
     * @param array $context Request context.
     * @return array Assignment summaries.
     */
    protected function execute_getassignments(array $params, array $context = []): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        $userid = (int) ($context['userid'] ?? 0);
        $courseid = (int) $this->clean_required($params, 'courseid', PARAM_INT);
        $dueafter = $this->clean_optional($params, 'due_after', PARAM_INT, null);
        $limit = max(1, min(100, (int) $this->clean_optional($params, 'limit', PARAM_INT, 20)));
        $offset = max(0, (int) $this->clean_optional($params, 'offset', PARAM_INT, 0));
        // SEC-25: the course must be enterable and only assignments the user can
        // see (visible, available, mod/assign:view) are listed — mod/assign/index.php.
        $course = activity_access::require_course($courseid, $userid);
        $visible = activity_access::visible_instances('assign', $courseid, $userid);
        if (!$visible) {
            return [];
        }
        $rows = [];
        foreach ($visible as $cm) {
            $assign = new \assign(\context_module::instance($cm->id), $cm, $course);
            // The instance as this user sees it: user / group overrides of the
            // dates applied (mod/assign/view.php shows the same dates).
            $inst = $assign->get_instance($userid);
            $duedate = (int) $inst->duedate;
            if ($dueafter !== null && ($duedate === 0 || $duedate < (int) $dueafter)) {
                continue;
            }
            $rows[] = [
                'id'                       => (int) $inst->id,
                'cmid'                     => (int) $cm->id,
                'name'                     => $inst->name,
                'intro'                    => strip_tags((string) $inst->intro),
                'duedate'                  => $duedate,
                'cutoffdate'               => (int) $inst->cutoffdate,
                'allowsubmissionsfromdate' => (int) $inst->allowsubmissionsfromdate,
            ] + $this->own_submission($assign, $inst, $userid, $duedate);
        }
        usort($rows, static function (array $a, array $b): int {
            $ad = $a['duedate'] ?: PHP_INT_MAX;
            $bd = $b['duedate'] ?: PHP_INT_MAX;
            return [$ad, $a['id']] <=> [$bd, $b['id']];
        });
        return array_slice($rows, $offset, $limit);
    }

    /**
     * The caller's own submission state for one assignment (never another user's).
     *
     * @param \assign    $assign Assignment.
     * @param \stdClass  $inst Instance with the user's overrides.
     * @param int        $userid Caller.
     * @param int        $duedate Effective due date.
     * @return array submission_status (none|new|draft|submitted|reopened), submitted_at, overdue.
     */
    private function own_submission(\assign $assign, \stdClass $inst, int $userid, int $duedate): array {
        $submission = null;
        try {
            if (!empty($inst->teamsubmission)) {
                $submission = $assign->get_group_submission($userid, 0, false);
            } else {
                $submission = $assign->get_user_submission($userid, false);
            }
        } catch (\Throwable $e) {
            $submission = null;
        }
        $status = $submission ? (string) $submission->status : 'none';
        $submitted = $status === ASSIGN_SUBMISSION_STATUS_SUBMITTED;
        return [
            'submission_status' => $status,
            'submitted_at'      => $submitted ? (int) $submission->timemodified : null,
            'overdue'           => !$submitted && $duedate > 0 && $duedate < time(),
        ];
    }

    /**
     * Grades for the caller in a course.
     *
     * @param array $params Request body.
     * @param array $context Must contain `userid`.
     * @return array Grade items.
     */
    protected function execute_getgrades(array $params, array $context = []): array {
        $userid   = (int) ($context['userid'] ?? 0);
        $courseid = (int) $this->clean_required($params, 'courseid', PARAM_INT);

        // SEC-25: grade/report/user rules — course access + moodle/grade:view,
        // hidden items/grades and items of activities the user cannot see are
        // left out unless the user holds moodle/grade:viewhidden.
        activity_access::require_course($courseid, $userid);
        $rows = [];
        foreach (activity_access::visible_user_grades($courseid, $userid, $userid, ['itemtype' => 'mod']) as [$item, $grade]) {
            $rows[] = [
                'itemname'   => $item->get_name(),
                'itemtype'   => $item->itemtype,
                'itemmodule' => $item->itemmodule ?? '',
                'grademax'   => (float) $item->grademax,
                'grademin'   => (float) $item->grademin,
                'grade'      => $grade ? (float) $grade->finalgrade : null,
                'str_grade'  => $grade ? $grade->str_long_grade ?? '' : '',
            ];
        }
        return $rows;
    }

    /**
     * Public profile of the caller.
     *
     * @param array $params Request body (unused).
     * @param array $context Must contain `userid`.
     * @return array Profile summary.
     */
    protected function execute_getuserprofile(array $params, array $context = []): array {
        $userid = (int) ($context['userid'] ?? 0);
        $u = \core_user::get_user($userid, '*', MUST_EXIST);
        return [
            'id'        => (int) $u->id,
            'username'  => $u->username,
            'fullname'  => fullname($u),
            'email'     => $u->email,
            'lastlogin' => (int) $u->lastlogin,
        ];
    }
}
