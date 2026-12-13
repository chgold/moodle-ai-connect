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
 * Shared course / activity access checks for the module tools.
 *
 * These mirror what require_login($course, false, $cm) does on a native
 * Moodle page, without the redirects: the course must be accessible to the
 * acting user (active enrolment, course visibility, guest/viewing rules) and
 * the course module must be "uservisible" for that user (hidden activities,
 * stealth activities and availability restrictions are honoured exactly as
 * course_modinfo computes them), plus the module's own :view capability.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\local;

/**
 * Moodle's own access checks for activities, courses and files, shared by the tool modules
 * (the same checks the activity's pages run before showing it).
 */
class activity_access {
    /**
     * Throw unless the acting user may enter the course (require_login equivalent).
     *
     * @param int $courseid Course id.
     * @param int $userid Acting user id.
     * @return \stdClass The course record.
     */
    public static function require_course(int $courseid, int $userid): \stdClass {
        global $DB;
        $course = $DB->get_record('course', ['id' => $courseid], '*', IGNORE_MISSING);
        if (!$course || (int) $course->id === (int) SITEID) {
            throw new \moodle_exception('invalidcourseid', 'error');
        }
        if (!can_access_course($course, $userid, '', true)) {
            throw new \moodle_exception('nopermissions', 'error', '', 'access this course');
        }
        return $course;
    }

    /**
     * Boolean variant of require_course().
     *
     * @param int $courseid Course id.
     * @param int $userid Acting user id.
     * @return bool
     */
    public static function can_enter_course(int $courseid, int $userid): bool {
        try {
            self::require_course($courseid, $userid);
            return true;
        } catch (\moodle_exception $e) {
            return false;
        }
    }

    /**
     * Resolve an activity instance to a cm_info the acting user can see.
     *
     * A hidden / availability-restricted / missing activity all produce the same
     * "not found" error so the tool does not disclose the existence of activities
     * the user could not see natively.
     *
     * @param string $modname Module name (e.g. h5pactivity).
     * @param int $instanceid Activity instance id.
     * @param int $userid Acting user id.
     * @param string $label Human label for the error message.
     * @return \cm_info
     */
    public static function require_instance(string $modname, int $instanceid, int $userid, string $label): \cm_info {
        $cm = get_coursemodule_from_instance($modname, $instanceid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', "{$label} {$instanceid} not found");
        }
        return self::require_cm((int) $cm->course, (int) $cm->id, $modname, $userid, $label, $instanceid);
    }

    /**
     * Resolve a course-module id to a cm_info the acting user can see.
     *
     * @param string $modname Module name.
     * @param int $cmid Course module id.
     * @param int $userid Acting user id.
     * @param string $label Human label for the error message.
     * @return \cm_info
     */
    public static function require_cmid(string $modname, int $cmid, int $userid, string $label): \cm_info {
        $cm = get_coursemodule_from_id($modname, $cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', "{$label} course module {$cmid} not found");
        }
        return self::require_cm((int) $cm->course, (int) $cm->id, $modname, $userid, $label, $cmid);
    }

    /**
     * Shared tail of require_instance()/require_cmid().
     *
     * @param int $courseid Course id.
     * @param int $cmid Course module id.
     * @param string $modname Module name.
     * @param int $userid Acting user id.
     * @param string $label Human label.
     * @param int $shownid Id echoed in the error message.
     * @return \cm_info
     */
    private static function require_cm(
        int $courseid,
        int $cmid,
        string $modname,
        int $userid,
        string $label,
        int $shownid
    ): \cm_info {
        self::require_course($courseid, $userid);
        $notfound = "{$label} {$shownid} not found";
        try {
            $cminfo = get_fast_modinfo($courseid, $userid)->get_cm($cmid);
        } catch (\moodle_exception $e) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', $notfound);
        }
        if (!self::cm_viewable($cminfo, $modname, $userid)) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', $notfound);
        }
        return $cminfo;
    }

    /**
     * Whether a cm_info is visible to the user and they hold mod/{modname}:view.
     *
     * @param \cm_info $cm Course module (modinfo built for $userid).
     * @param string $modname Module name.
     * @param int $userid Acting user id.
     * @return bool
     */
    public static function cm_viewable(\cm_info $cm, string $modname, int $userid): bool {
        if ($cm->modname !== $modname || !$cm->uservisible) {
            return false;
        }
        // Not every module defines a :view capability (forum, label, ...): then
        // uservisible is the native rule (require_login($course, false, $cm)).
        $cap = "mod/{$modname}:view";
        if (!get_capability_info($cap)) {
            return true;
        }
        return has_capability($cap, \context_module::instance($cm->id), $userid);
    }

    /**
     * Activities of a module in one course that the user can see, keyed by instance id.
     *
     * @param string $modname Module name.
     * @param int $courseid Course id (access already verified by the caller or not).
     * @param int $userid Acting user id.
     * @return \cm_info[] instanceid => cm_info
     */
    public static function visible_instances(string $modname, int $courseid, int $userid): array {
        if (!self::can_enter_course($courseid, $userid)) {
            return [];
        }
        $out = [];
        foreach (get_fast_modinfo($courseid, $userid)->get_instances_of($modname) as $instanceid => $cm) {
            if (self::cm_viewable($cm, $modname, $userid)) {
                $out[(int) $instanceid] = $cm;
            }
        }
        return $out;
    }

    /**
     * User ids whose data the viewer may see under the activity's group mode.
     *
     * Returns null when no group restriction applies (no groups, visible groups,
     * or the viewer has moodle/site:accessallgroups) and otherwise the members of
     * the viewer's allowed groups — the same rule groups_user_groups_visible()
     * applies on native reports.
     *
     * @param \cm_info $cm Course module.
     * @param int $userid Viewer id.
     * @return int[]|null
     */
    public static function group_visible_userids(\cm_info $cm, int $userid): ?array {
        $context = \context_module::instance($cm->id);
        if (
            groups_get_activity_groupmode($cm) != SEPARATEGROUPS
            || has_capability('moodle/site:accessallgroups', $context, $userid)
        ) {
            return null;
        }
        $ids = [$userid => $userid];
        foreach (groups_get_activity_allowed_groups($cm, $userid) as $group) {
            foreach (groups_get_members($group->id, 'u.id') as $member) {
                $ids[(int) $member->id] = (int) $member->id;
            }
        }
        return array_values($ids);
    }

    /**
     * Whether the viewer may see data of $targetid under the activity's group mode.
     *
     * @param \cm_info $cm Course module.
     * @param int $viewerid Viewer id.
     * @param int $targetid Target user id.
     * @return bool
     */
    public static function user_in_visible_groups(\cm_info $cm, int $viewerid, int $targetid): bool {
        if ($viewerid === $targetid) {
            return true;
        }
        $ids = self::group_visible_userids($cm, $viewerid);
        return $ids === null || in_array($targetid, $ids, true);
    }

    /**
     * The course record when the user may see its information page (course/info.php).
     *
     * A hidden course, or one in a category the user cannot see, answers the
     * same "not found" as a missing id (SEC-25), so the tool does not reveal it.
     *
     * @param int $courseid Course id.
     * @param int $userid Acting user id.
     * @return \stdClass
     */
    public static function course_info_viewable(int $courseid, int $userid): \stdClass {
        global $DB;
        $course = $DB->get_record('course', ['id' => $courseid], '*', IGNORE_MISSING);
        if (!$course || (int) $course->id === (int) SITEID) {
            throw new \moodle_exception('invalidcourseid', 'error');
        }
        $user = \core_user::get_user($userid, '*', IGNORE_MISSING);
        if (!$user || !\core_course_category::can_view_course_info($course, $user)) {
            throw new \moodle_exception('invalidcourseid', 'error');
        }
        return $course;
    }

    /**
     * Grade items of a course with the target user's grade, filtered the way the
     * native user grade report filters them for the viewer (SEC-25).
     *
     * The viewer needs moodle/grade:view (own grades) or moodle/grade:viewall
     * (other users). Without moodle/grade:viewhidden, hidden items, hidden
     * grades and items of activities the viewer cannot see are left out.
     *
     * @param int $courseid Course id (course access must be checked by the caller).
     * @param int $viewerid Viewer id.
     * @param int $targetid User whose grades are read.
     * @param array $filter Extra grade_item::fetch_all() conditions.
     * @return array<int, array{0: \grade_item, 1: \grade_grade|null}>
     */
    public static function visible_user_grades(int $courseid, int $viewerid, int $targetid, array $filter = []): array {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $ctx = \context_course::instance($courseid);
        $cap = $viewerid === $targetid ? 'moodle/grade:view' : 'moodle/grade:viewall';
        if (!has_capability($cap, $ctx, $viewerid) && !has_capability('moodle/grade:viewall', $ctx, $viewerid)) {
            throw new \moodle_exception('nopermissions', 'error', '', 'view grades');
        }
        $viewhidden = has_capability('moodle/grade:viewhidden', $ctx, $viewerid);
        $items = \grade_item::fetch_all(['courseid' => $courseid] + $filter) ?: [];
        uasort($items, static fn($a, $b) => ($a->sortorder ?? 0) <=> ($b->sortorder ?? 0));
        $modinfo = $viewhidden ? null : get_fast_modinfo($courseid, $viewerid);
        $out = [];
        foreach ($items as $item) {
            if (!$viewhidden) {
                if ($item->is_hidden()) {
                    continue;
                }
                if ($item->itemtype === 'mod') {
                    $instances = $modinfo->get_instances_of((string) $item->itemmodule);
                    $cm = $instances[(int) $item->iteminstance] ?? null;
                    if (!$cm || !$cm->uservisible) {
                        continue;
                    }
                }
            }
            $grade = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $targetid]) ?: null;
            if ($grade && !$viewhidden) {
                $grade->grade_item = $item;
                if ($grade->is_hidden()) {
                    $grade = null;
                }
            }
            $out[] = [$item, $grade];
        }
        return $out;
    }

    /**
     * Resolve a forum the user can see (visible, available, mod/forum:viewdiscussion).
     *
     * @param int $forumid Forum instance id.
     * @param int $userid Acting user id.
     * @return array{0: \stdClass, 1: \cm_info, 2: \context_module}
     */
    public static function require_forum(int $forumid, int $userid): array {
        global $DB;
        $cm = self::require_instance('forum', $forumid, $userid, 'Forum');
        $ctx = \context_module::instance($cm->id);
        if (!has_capability('mod/forum:viewdiscussion', $ctx, $userid)) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', "Forum {$forumid} not found");
        }
        $forum = $DB->get_record('forum', ['id' => $forumid], '*', MUST_EXIST);
        return [$forum, $cm, $ctx];
    }

    /**
     * Whether the user may see a forum post (private replies, Q&A, groups, timed posts).
     *
     * Wraps mod_forum's own forum_user_can_see_post() — the check discuss.php uses.
     *
     * @param \stdClass $forum Forum record.
     * @param \stdClass $discussion Discussion record.
     * @param \stdClass $post Post record.
     * @param \cm_info $cm Course module.
     * @param int $userid Acting user id.
     * @return bool
     */
    public static function forum_post_visible(
        \stdClass $forum,
        \stdClass $discussion,
        \stdClass $post,
        \cm_info $cm,
        int $userid
    ): bool {
        global $CFG;
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        $user = \core_user::get_user($userid, '*', MUST_EXIST);
        return forum_user_can_see_post($forum, $discussion, $post, $user, $cm);
    }

    /**
     * Whether the user may see a discussion (viewdiscussion, timed, groups).
     *
     * @param \stdClass $forum Forum record.
     * @param \stdClass $discussion Discussion record.
     * @param \context_module $ctx Forum context.
     * @param int $userid Acting user id.
     * @return bool
     */
    public static function forum_discussion_visible(
        \stdClass $forum,
        \stdClass $discussion,
        \context_module $ctx,
        int $userid
    ): bool {
        global $CFG;
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        $user = \core_user::get_user($userid, '*', MUST_EXIST);
        return forum_user_can_see_discussion($forum, $discussion, $ctx, $user);
    }
}
