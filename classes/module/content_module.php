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
 * Free-tier (read scope) course content and forum tools.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\module;

use local_aiconnect\local\activity_access;
use local_aiconnect\local\document_text;

/**
 * Course content tools: modules, files, forum discussions and posts.
 *
 * Every tool re-checks course access for the calling user before returning
 * anything, so an agent can never read material from a course its account is
 * not enrolled in.
 */
class content_module extends module_base {
    /** @var string Tool namespace prefix. */
    protected string $module_name = 'moodle'; // phpcs:ignore moodle.NamingConventions.ValidVariableName.MemberNameUnderscore

    /** @var string[] File extensions that may be returned as text. */
    private const TEXT_EXTENSIONS = [
        'txt', 'csv', 'tsv', 'json', 'xml', 'md', 'markdown',
        'log', 'ini', 'yml', 'yaml', 'html', 'htm', 'css', 'sql',
    ];

    /** @var int Default byte cap for downloadCourseFile. */
    private const DEFAULT_MAX_BYTES = 100000;

    /** @var int Hard byte cap for downloadCourseFile. */
    private const MAX_BYTES_LIMIT = 1000000;

    /**
     * Register the seven free read-scope content tools.
     */
    protected function register_tools(): void {
        $this->register_tool('getCourseModules', [
            'description'    => 'List the activities and resources inside a course',
            'input_schema'   => ['type' => 'object', 'required' => ['courseid'],
                'properties' => [
                    'courseid' => ['type' => 'integer', 'description' => 'Course ID'],
                ]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('getModuleContent', [
            'description'    => 'Get the content of a single course module (page, label, resource)',
            'input_schema'   => ['type' => 'object', 'required' => ['cmid'],
                'properties' => [
                    'cmid' => ['type' => 'integer', 'description' => 'Course module ID'],
                ]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('getCourseFiles', [
            'description'    => 'List the files attached to a course, with names, sizes and URLs',
            'input_schema'   => ['type' => 'object', 'required' => ['courseid'],
                'properties' => [
                    'courseid' => ['type' => 'integer', 'description' => 'Course ID'],
                    'limit'    => ['type' => 'integer', 'description' => 'Maximum files (default 50)'],
                ]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('downloadCourseFile', [
            'description'    => 'Read the text content of a course file: text formats (txt, csv, json, xml, md, log) '
                . 'and documents (docx, pptx, odt, odp; pdf when the site can convert it). '
                . 'Images, archives and other binaries are refused — use getCourseFiles for their URLs.',
            'input_schema'   => ['type' => 'object', 'required' => ['fileid'],
                'properties' => [
                    'fileid'    => ['type' => 'integer', 'description' => 'File ID from getCourseFiles'],
                    'max_bytes' => ['type' => 'integer', 'description' => 'Max bytes (default 100000, cap 1000000)'],
                ]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('getForumDiscussions', [
            'description'    => 'List discussion threads in a course forum',
            'input_schema'   => ['type' => 'object', 'required' => ['forumid'],
                'properties' => [
                    'forumid' => ['type' => 'integer', 'description' => 'Forum instance ID'],
                    'limit'   => ['type' => 'integer', 'description' => 'Maximum discussions (default 20)'],
                ]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('getForumPosts', [
            'description'    => 'Get the posts inside a forum discussion',
            'input_schema'   => ['type' => 'object', 'required' => ['discussionid'],
                'properties' => [
                    'discussionid' => ['type' => 'integer', 'description' => 'Discussion ID'],
                    'limit'        => ['type' => 'integer', 'description' => 'Maximum posts (default 50)'],
                ]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('searchForumPosts', [
            'description'    => 'Search forum posts across a course by keyword',
            'input_schema'   => ['type' => 'object', 'required' => ['courseid', 'search'],
                'properties' => [
                    'courseid' => ['type' => 'integer', 'description' => 'Course ID to search within'],
                    'search'   => ['type' => 'string', 'description' => 'Search term'],
                    'limit'    => ['type' => 'integer', 'description' => 'Maximum posts (default 20)'],
                ]],
            'required_scope' => 'read',
        ]);
    }

    /**
     * List the modules of a course.
     *
     * @param array $params Request body.
     * @param array $context Must contain `userid`.
     * @return array Module summaries.
     */
    protected function execute_getcoursemodules(array $params, array $context = []): array {
        $courseid = $this->clean_required($params, 'courseid', PARAM_INT);
        $userid = (int) ($context['userid'] ?? 0);
        $this->require_course_access($courseid, $userid);

        $modinfo = get_fast_modinfo($courseid, $userid);

        $rows = [];
        foreach ($modinfo->get_cms() as $cm) {
            // The uservisible flag honours availability restrictions and group access,
            // so hidden or restricted activities never leak.
            if (!$cm->uservisible) {
                continue;
            }
            $rows[] = [
                'cmid'       => (int) $cm->id,
                'name'       => $cm->name,
                'modname'    => $cm->modname,
                'instance'   => (int) $cm->instance,
                'section'    => (int) $cm->sectionnum,
                'visible'    => (bool) $cm->visible,
                'url'        => $cm->url ? $cm->url->out(false) : null,
            ];
        }

        return $rows;
    }

    /**
     * Get the content of a single module.
     *
     * @param array $params Request body.
     * @param array $context Must contain `userid`.
     * @return array Module content.
     */
    protected function execute_getmodulecontent(array $params, array $context = []): array {
        global $DB;

        $cmid = $this->clean_required($params, 'cmid', PARAM_INT);
        $userid = (int) ($context['userid'] ?? 0);

        $cm = get_coursemodule_from_id('', $cmid, 0, false, MUST_EXIST);
        $this->require_course_access((int) $cm->course, $userid);

        $modinfo = get_fast_modinfo((int) $cm->course, $userid);
        $cminfo = $modinfo->get_cm($cmid);
        // SEC-25: visible + available AND the module's own :view capability
        // (require_login($course, false, $cm) + mod/{modname}:view).
        if (!activity_access::cm_viewable($cminfo, (string) $cm->modname, $userid)) {
            throw new \moodle_exception('nopermissions', 'error', '', 'view this activity');
        }

        // The text of an activity lives in its own module table, and the column
        // differs per module type, so read defensively rather than assuming.
        $record = $DB->get_record($cm->modname, ['id' => $cm->instance]);

        $content = '';
        foreach (['content', 'intro'] as $field) {
            if (!empty($record->{$field})) {
                $content = strip_tags($record->{$field});
                break;
            }
        }

        return [
            'cmid'    => (int) $cm->id,
            'name'    => $cminfo->name,
            'modname' => $cm->modname,
            'course'  => (int) $cm->course,
            'content' => $content,
            'url'     => $cminfo->url ? $cminfo->url->out(false) : null,
        ];
    }

    /**
     * List files attached to a course.
     *
     * @param array $params Request body.
     * @param array $context Must contain `userid`.
     * @return array File summaries.
     */
    protected function execute_getcoursefiles(array $params, array $context = []): array {
        $courseid = $this->clean_required($params, 'courseid', PARAM_INT);
        $limit = (int) $this->clean_optional($params, 'limit', PARAM_INT, 50);
        $userid = (int) ($context['userid'] ?? 0);
        $this->require_course_access($courseid, $userid);

        $modinfo = get_fast_modinfo($courseid, $userid);
        $fs = get_file_storage();

        $rows = [];
        foreach ($modinfo->get_cms() as $cm) {
            if (!activity_access::cm_viewable($cm, (string) $cm->modname, $userid)) {
                continue;
            }

            $component = 'mod_' . $cm->modname;
            $files = $fs->get_area_files($cm->context->id, $component, 'content', false, 'filename', false);
            if (!$files) {
                $files = $fs->get_area_files($cm->context->id, $component, 'intro', false, 'filename', false);
            }

            foreach ($files as $file) {
                if ($file->is_directory()) {
                    continue;
                }
                $rows[] = $this->format_file($file, (int) $cm->id, $cm->name);
                if (count($rows) >= max(1, $limit)) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * Read a text file belonging to a course.
     *
     * @param array $params Request body.
     * @param array $context Must contain `userid`.
     * @return array File content.
     */
    protected function execute_downloadcoursefile(array $params, array $context = []): array {
        $fileid = $this->clean_required($params, 'fileid', PARAM_INT);
        $userid = (int) ($context['userid'] ?? 0);

        $fs = get_file_storage();
        $file = $fs->get_file_by_id($fileid);
        if (!$file || $file->is_directory()) {
            throw new \moodle_exception('filenotfound', 'error');
        }

        // Resolve the course from the file's context and re-check access, so a
        // raw file id cannot be used to read material from another course.
        $filecontext = \context::instance_by_id($file->get_contextid(), IGNORE_MISSING);
        if (!$filecontext) {
            throw new \moodle_exception('filenotfound', 'error');
        }
        // SEC-25: only the files getCourseFiles lists — the content/intro area of
        // an activity the user can see (pluginfile.php rules). A raw file id must
        // not reach another student's submission, a hidden activity or a private
        // area of the same course.
        if (
            !($filecontext instanceof \context_module)
                || !in_array($file->get_filearea(), ['content', 'intro'], true)
        ) {
            throw new \moodle_exception('filenotfound', 'error');
        }
        $cm = get_coursemodule_from_id('', (int) $filecontext->instanceid, 0, false, IGNORE_MISSING);
        if (!$cm || $file->get_component() !== 'mod_' . $cm->modname) {
            throw new \moodle_exception('filenotfound', 'error');
        }
        $this->require_course_access((int) $cm->course, $userid);
        try {
            $cminfo = get_fast_modinfo((int) $cm->course, $userid)->get_cm((int) $cm->id);
        } catch (\moodle_exception $e) {
            throw new \moodle_exception('filenotfound', 'error');
        }
        if (!activity_access::cm_viewable($cminfo, (string) $cm->modname, $userid)) {
            throw new \moodle_exception('filenotfound', 'error');
        }

        $extension = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));
        $istext = in_array($extension, self::TEXT_EXTENSIONS, true);
        if (!$istext && !document_text::can_extract($extension)) {
            throw new \moodle_exception(
                'invalidargument',
                'error',
                '',
                null,
                'This file type (.' . $extension . ') cannot be read as text here. Use getCourseFiles for its URL.'
            );
        }

        $maxbytes = (int) $this->clean_optional($params, 'max_bytes', PARAM_INT, self::DEFAULT_MAX_BYTES);
        $maxbytes = max(1, min($maxbytes, self::MAX_BYTES_LIMIT));

        $content = $istext ? (string) $file->get_content() : document_text::extract($file, $extension, $maxbytes);
        $truncated = strlen($content) > $maxbytes;
        if ($truncated) {
            $content = substr($content, 0, $maxbytes);
        }

        // Guarantee valid UTF-8 so a file in another encoding cannot break the
        // JSON response.
        if (!preg_match('//u', $content)) {
            $content = mb_convert_encoding($content, 'UTF-8', 'UTF-8');
        }

        return [
            'fileid'         => (int) $file->get_id(),
            'filename'       => $file->get_filename(),
            'extension'      => $extension,
            'mimetype'       => $file->get_mimetype(),
            'filesize'       => (int) $file->get_filesize(),
            'returned_bytes' => strlen($content),
            'truncated'      => $truncated,
            'content'        => $content,
        ];
    }

    /**
     * List discussions in a forum.
     *
     * @param array $params Request body.
     * @param array $context Must contain `userid`.
     * @return array Discussion summaries.
     */
    protected function execute_getforumdiscussions(array $params, array $context = []): array {
        global $DB;

        $forumid = (int) $this->clean_required($params, 'forumid', PARAM_INT);
        $limit = (int) $this->clean_optional($params, 'limit', PARAM_INT, 20);
        $userid = (int) ($context['userid'] ?? 0);

        // SEC-25: mod/forum/view.php — the forum activity must be visible and
        // available to the user, with mod/forum:viewdiscussion; each discussion
        // must pass the timed-post and separate-groups rules.
        [$forum, $cm, $ctx] = activity_access::require_forum($forumid, $userid);

        $rows = $DB->get_records(
            'forum_discussions',
            ['forum' => $forumid],
            'timemodified DESC',
            '*'
        );

        $out = [];
        foreach ($rows as $d) {
            if (!activity_access::forum_discussion_visible($forum, $d, $ctx, $userid)) {
                continue;
            }
            $out[] = [
                'id'           => (int) $d->id,
                'name'         => $d->name,
                'userid'       => (int) $d->userid,
                'author'       => $this->author_name((int) $d->userid, $ctx, $userid),
                'timemodified' => (int) $d->timemodified,
                'pinned'       => (bool) $d->pinned,
            ];
            if (count($out) >= max(1, $limit)) {
                break;
            }
        }
        return $out;
    }

    /**
     * List posts inside a discussion.
     *
     * @param array $params Request body.
     * @param array $context Must contain `userid`.
     * @return array Post summaries.
     */
    protected function execute_getforumposts(array $params, array $context = []): array {
        global $DB;

        $discussionid = (int) $this->clean_required($params, 'discussionid', PARAM_INT);
        $limit = (int) $this->clean_optional($params, 'limit', PARAM_INT, 50);
        $userid = (int) ($context['userid'] ?? 0);

        // SEC-25: mod/forum/discuss.php — parent forum visible + the discussion
        // visible to the user, then forum_user_can_see_post() per post (private
        // replies, Q&A "post first", deleted posts).
        $discussion = $DB->get_record('forum_discussions', ['id' => $discussionid], '*', IGNORE_MISSING);
        if (!$discussion) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', "Discussion {$discussionid} not found");
        }
        try {
            [$forum, $cm, $ctx] = activity_access::require_forum((int) $discussion->forum, $userid);
        } catch (\moodle_exception $e) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', "Discussion {$discussionid} not found");
        }
        if (!activity_access::forum_discussion_visible($forum, $discussion, $ctx, $userid)) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', "Discussion {$discussionid} not found");
        }

        $posts = $DB->get_records('forum_posts', ['discussion' => $discussionid], 'created ASC');

        $out = [];
        foreach ($posts as $p) {
            if (!activity_access::forum_post_visible($forum, $discussion, $p, $cm, $userid)) {
                continue;
            }
            $out[] = [
                'id'       => (int) $p->id,
                'parent'   => (int) $p->parent,
                'userid'   => (int) $p->userid,
                'author'   => $this->author_name((int) $p->userid, $ctx, $userid),
                'subject'  => $p->subject,
                'message'  => strip_tags($p->message),
                'created'  => (int) $p->created,
                'modified' => (int) $p->modified,
            ];
            if (count($out) >= max(1, $limit)) {
                break;
            }
        }
        return $out;
    }

    /**
     * Search forum posts within a course.
     *
     * @param array $params Request body.
     * @param array $context Must contain `userid`.
     * @return array Matching posts.
     */
    protected function execute_searchforumposts(array $params, array $context = []): array {
        global $DB;

        $courseid = (int) $this->clean_required($params, 'courseid', PARAM_INT);
        $search = $this->clean_required($params, 'search', PARAM_TEXT);
        $limit = (int) $this->clean_optional($params, 'limit', PARAM_INT, 20);
        $userid = (int) ($context['userid'] ?? 0);
        $this->require_course_access($courseid, $userid);

        // SEC-25: only forums the user can see (visible, available,
        // mod/forum:viewdiscussion), and each hit passes the same post rules as
        // the forum's own search (private replies, groups, Q&A, timed posts).
        $forums = [];
        foreach (activity_access::visible_instances('forum', $courseid, $userid) as $forumid => $cm) {
            if (has_capability('mod/forum:viewdiscussion', \context_module::instance($cm->id), $userid)) {
                $forums[(int) $forumid] = $cm;
            }
        }
        if (!$forums) {
            return [];
        }
        [$insql, $inparams] = $DB->get_in_or_equal(array_keys($forums), SQL_PARAMS_NAMED);
        $like = $DB->sql_like('p.message', ':search', false);
        $sql = "SELECT p.*
                  FROM {forum_posts} p
                  JOIN {forum_discussions} d ON d.id = p.discussion
                 WHERE d.course = :courseid AND d.forum {$insql} AND {$like}
              ORDER BY p.created DESC";

        $rs = $DB->get_recordset_sql($sql, [
            'courseid' => $courseid,
            'search'   => '%' . $DB->sql_like_escape($search) . '%',
        ] + $inparams);

        $out = [];
        $forumrecs = [];
        $discussions = [];
        foreach ($rs as $p) {
            if (!isset($discussions[$p->discussion])) {
                $discussions[$p->discussion] = $DB->get_record('forum_discussions', ['id' => $p->discussion]);
            }
            $d = $discussions[$p->discussion];
            if (!isset($forumrecs[$d->forum])) {
                $forumrecs[$d->forum] = $DB->get_record('forum', ['id' => $d->forum]);
            }
            if (!activity_access::forum_post_visible($forumrecs[$d->forum], $d, $p, $forums[(int) $d->forum], $userid)) {
                continue;
            }
            $out[] = [
                'id'           => (int) $p->id,
                'discussionid' => (int) $p->discussion,
                'userid'       => (int) $p->userid,
                'author'       => $this->author_name(
                    (int) $p->userid,
                    \context_module::instance($forums[(int) $d->forum]->id),
                    $userid
                ),
                'subject'      => $p->subject,
                'message'      => strip_tags($p->message),
                'created'      => (int) $p->created,
            ];
            if (count($out) >= max(1, $limit)) {
                break;
            }
        }
        $rs->close();
        return $out;
    }

    /** @var array<string, string> Per-request cache of author display names. */
    private array $authornames = [];

    /**
     * Display name of a post author, as the forum page shows it to the viewer.
     *
     * fullname() with the viewer's moodle/site:viewfullnames in the forum
     * context (the forum's own rule); never e-mail or other profile fields.
     *
     * @param int       $authorid Author user id.
     * @param \context  $ctx Forum module context.
     * @param int       $viewerid Calling user.
     * @return string Display name ('' when the user record is gone).
     */
    private function author_name(int $authorid, \context $ctx, int $viewerid): string {
        $full = has_capability('moodle/site:viewfullnames', $ctx, $viewerid);
        $key = $authorid . ':' . ($full ? 1 : 0);
        if (!isset($this->authornames[$key])) {
            $user = $authorid > 0 ? \core_user::get_user($authorid) : false;
            $this->authornames[$key] = $user ? fullname($user, $full) : '';
        }
        return $this->authornames[$key];
    }

    /**
     * Throw unless the user may access the course.
     *
     * @param int $courseid Course ID.
     * @param int $userid   Acting user ID.
     */
    private function require_course_access(int $courseid, int $userid): void {
        // SEC-25: the require_login($course) rule (active enrolment, course
        // visibility, guest access) instead of a bare is_enrolled() check, which
        // also accepted suspended enrolments and hidden courses.
        activity_access::require_course($courseid, $userid);
    }

    /**
     * Shape a stored file for output.
     *
     * @param \stored_file $file The file.
     * @param int          $cmid Owning course module ID.
     * @param string       $cmname Owning course module name.
     * @return array File summary.
     */
    private function format_file(\stored_file $file, int $cmid, string $cmname): array {
        $extension = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));

        $url = \moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            $file->get_component(),
            $file->get_filearea(),
            $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename()
        );

        return [
            'fileid'            => (int) $file->get_id(),
            'filename'          => $file->get_filename(),
            'extension'         => $extension,
            'mimetype'          => $file->get_mimetype(),
            'filesize'          => (int) $file->get_filesize(),
            'readable_as_text'  => in_array($extension, self::TEXT_EXTENSIONS, true)
                || document_text::can_extract($extension),
            'cmid'              => $cmid,
            'activity'          => $cmname,
            'url'               => $url->out(false),
        ];
    }
}
