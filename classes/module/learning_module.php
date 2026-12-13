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
 * Free study tools: course content search and readers for books, lessons, wikis and glossaries.
 *
 * Every tool re-checks, as the calling user, what the activity's own page
 * checks (require_login on the course + the activity, mod/{name}:view, hidden
 * book chapters, lesson password / dependency / dates, wiki group and
 * individual-wiki rules, unapproved glossary entries).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\module;

use local_aiconnect\local\activity_access;

/**
 * Study tools (local_aiconnect 2.2.13).
 */
class learning_module extends module_base {
    /** @var string Tool namespace prefix. */
    protected string $module_name = 'moodle'; // phpcs:ignore moodle.NamingConventions.ValidVariableName.MemberNameUnderscore

    /** @var int Characters returned per chapter / page / entry when listing. */
    private const LIST_CHARS = 1500;

    /** @var int Characters returned for one requested chapter / page. */
    private const ONE_CHARS = 30000;

    /** @var int Total characters a listing tool returns. */
    private const TOTAL_CHARS = 60000;

    /** @var int Courses searched when no courseid is given. */
    private const SEARCH_MAX_COURSES = 30;

    /**
     * Register the five study tools.
     */
    protected function register_tools(): void {
        $this->register_tool('searchCourseContent', [
            'description'    => 'Search the text of course material the user can see: activity names and descriptions, '
                . 'pages, book chapters and glossary entries. Searches one course, or all of the user\'s courses. '
                . 'Returns cmid + a short snippet per hit; read the full text with getModuleContent / getBook / getGlossary.',
            'input_schema'   => ['type' => 'object', 'required' => ['query'],
                'properties' => [
                    'query'    => ['type' => 'string', 'description' => 'Words to find (at least 2 characters)'],
                    'courseid' => ['type' => 'integer', 'description' => 'Limit to one course (optional)'],
                    'limit'    => ['type' => 'integer', 'description' => 'Maximum hits (default 20, max 50)'],
                ]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('getBook', [
            'description'    => 'Read a book activity: table of contents and chapter text. Pass chapterid for one full chapter.',
            'input_schema'   => ['type' => 'object',
                'properties' => [
                    'cmid'      => ['type' => 'integer', 'description' => 'Course module id (from getCourseModules)'],
                    'bookid'    => ['type' => 'integer', 'description' => 'Book instance id (alternative to cmid)'],
                    'chapterid' => ['type' => 'integer', 'description' => 'One chapter in full (optional)'],
                ]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('getLesson', [
            'description'    => 'Read the content pages of a lesson activity (question pages and answers are not returned). '
                . 'Pass pageid for one full page.',
            'input_schema'   => ['type' => 'object',
                'properties' => [
                    'cmid'     => ['type' => 'integer', 'description' => 'Course module id (from getCourseModules)'],
                    'lessonid' => ['type' => 'integer', 'description' => 'Lesson instance id (alternative to cmid)'],
                    'pageid'   => ['type' => 'integer', 'description' => 'One content page in full (optional)'],
                ]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('getWiki', [
            'description'    => 'Read a wiki activity: the pages of the wikis the user may see (own group / own individual wiki). '
                . 'Pass pageid for one full page.',
            'input_schema'   => ['type' => 'object',
                'properties' => [
                    'cmid'   => ['type' => 'integer', 'description' => 'Course module id (from getCourseModules)'],
                    'wikiid' => ['type' => 'integer', 'description' => 'Wiki instance id (alternative to cmid)'],
                    'pageid' => ['type' => 'integer', 'description' => 'One page in full (optional)'],
                ]],
            'required_scope' => 'read',
        ]);

        $this->register_tool('getGlossary', [
            'description'    => 'Read the entries (term + definition) of a glossary activity, optionally filtered by a word.',
            'input_schema'   => ['type' => 'object',
                'properties' => [
                    'cmid'       => ['type' => 'integer', 'description' => 'Course module id (from getCourseModules)'],
                    'glossaryid' => ['type' => 'integer', 'description' => 'Glossary instance id (alternative to cmid)'],
                    'search'     => ['type' => 'string', 'description' => 'Only entries whose term or definition contains this'],
                    'limit'      => ['type' => 'integer', 'description' => 'Maximum entries (default 50, max 200)'],
                ]],
            'required_scope' => 'read',
        ]);
    }

    /**
     * Search course material.
     *
     * @param array $params Request body.
     * @param array $context Must contain `userid`.
     * @return array Hits.
     */
    protected function execute_searchcoursecontent(array $params, array $context = []): array {
        $userid = (int) ($context['userid'] ?? 0);
        $query = trim((string) $this->clean_required($params, 'query', PARAM_TEXT));
        if (\core_text::strlen($query) < 2) {
            return $this->error('invalid_query', 'The query must have at least 2 characters.');
        }
        $limit = max(1, min(50, (int) $this->clean_optional($params, 'limit', PARAM_INT, 20)));
        $courseid = (int) $this->clean_optional($params, 'courseid', PARAM_INT, 0);

        if ($courseid > 0) {
            $courses = [activity_access::require_course($courseid, $userid)];
        } else {
            // The user's own courses — the same list as "My courses".
            $courses = array_slice(
                array_values(enrol_get_users_courses($userid, true, 'id, fullname')),
                0,
                self::SEARCH_MAX_COURSES
            );
        }

        $hits = [];
        foreach ($courses as $course) {
            if (!activity_access::can_enter_course((int) $course->id, $userid)) {
                continue;
            }
            $this->search_course((int) $course->id, (string) $course->fullname, $query, $userid, $limit, $hits);
            if (count($hits) >= $limit) {
                break;
            }
        }
        return array_slice($hits, 0, $limit);
    }

    /**
     * Search one course the user may enter.
     *
     * @param int    $courseid Course id.
     * @param string $coursename Course name.
     * @param string $query Query.
     * @param int    $userid Caller.
     * @param int    $limit Max hits.
     * @param array  $hits Collected hits (by reference).
     */
    private function search_course(int $courseid, string $coursename, string $query, int $userid, int $limit, array &$hits): void {
        global $DB;
        $modinfo = get_fast_modinfo($courseid, $userid);
        $bymod = [];
        foreach ($modinfo->get_cms() as $cm) {
            if (!activity_access::cm_viewable($cm, (string) $cm->modname, $userid)) {
                continue;
            }
            $bymod[$cm->modname][(int) $cm->instance] = $cm;
            // Activity name.
            if (\core_text::strpos(\core_text::strtolower($cm->name), \core_text::strtolower($query)) !== false) {
                $hits[] = $this->hit($courseid, $coursename, $cm, 'name', $cm->name, $cm->name, $query);
            }
            if (count($hits) >= $limit) {
                return;
            }
        }
        $like = '%' . $DB->sql_like_escape($query) . '%';
        foreach ($bymod as $modname => $cms) {
            $columns = ['intro'];
            if ($modname === 'page') {
                $columns[] = 'content';
            }
            [$insql, $inparams] = $DB->get_in_or_equal(array_keys($cms), SQL_PARAMS_NAMED);
            $dbman = $DB->get_manager();
            foreach ($columns as $column) {
                // Third-party activities may lack an intro column.
                if (!$dbman->field_exists($modname, $column)) {
                    continue;
                }
                $where = "id {$insql} AND " . $DB->sql_like($column, ':q', false);
                $recs = $DB->get_records_select($modname, $where, $inparams + ['q' => $like], 'id', "id, {$column}", 0, $limit);
                foreach ($recs as $rec) {
                    $cm = $cms[(int) $rec->id];
                    $hits[] = $this->hit($courseid, $coursename, $cm, $column, $cm->name, (string) $rec->{$column}, $query);
                    if (count($hits) >= $limit) {
                        return;
                    }
                }
            }
        }
        // Book chapters (hidden chapters only with mod/book:viewhiddenchapters).
        foreach ($bymod['book'] ?? [] as $bookid => $cm) {
            $hidden = has_capability('mod/book:viewhiddenchapters', \context_module::instance($cm->id), $userid);
            $where = 'bookid = :b AND (' . $DB->sql_like('title', ':q1', false)
                . ' OR ' . $DB->sql_like('content', ':q2', false) . ')'
                . ($hidden ? '' : ' AND hidden = 0');
            $recs = $DB->get_records_select(
                'book_chapters',
                $where,
                ['b' => $bookid, 'q1' => $like, 'q2' => $like],
                'pagenum',
                'id, title, content',
                0,
                $limit
            );
            foreach ($recs as $ch) {
                $hit = $this->hit(
                    $courseid,
                    $coursename,
                    $cm,
                    'chapter',
                    (string) $ch->title,
                    $ch->title . "\n" . $ch->content,
                    $query
                );
                $hits[] = $hit + ['chapterid' => (int) $ch->id];
                if (count($hits) >= $limit) {
                    return;
                }
            }
        }
        // Glossary entries (approved, own, or with mod/glossary:approve).
        foreach ($bymod['glossary'] ?? [] as $glossaryid => $cm) {
            $approve = has_capability('mod/glossary:approve', \context_module::instance($cm->id), $userid);
            $where = 'glossaryid = :g AND (' . $DB->sql_like('concept', ':q1', false) . ' OR '
                . $DB->sql_like('definition', ':q2', false) . ')' . ($approve ? '' : ' AND (approved = 1 OR userid = :u)');
            $recs = $DB->get_records_select(
                'glossary_entries',
                $where,
                ['g' => $glossaryid, 'q1' => $like, 'q2' => $like, 'u' => $userid],
                'concept',
                'id, concept, definition',
                0,
                $limit
            );
            foreach ($recs as $e) {
                $hit = $this->hit(
                    $courseid,
                    $coursename,
                    $cm,
                    'entry',
                    (string) $e->concept,
                    $e->concept . ': ' . $e->definition,
                    $query
                );
                $hits[] = $hit + ['entryid' => (int) $e->id];
                if (count($hits) >= $limit) {
                    return;
                }
            }
        }
    }

    /**
     * One search hit.
     *
     * @param int      $courseid Course.
     * @param string   $coursename Course name.
     * @param \cm_info $cm Activity.
     * @param string   $where name|intro|content|chapter|entry.
     * @param string   $title Hit title.
     * @param string   $text Matched text (HTML allowed).
     * @param string   $query Query.
     * @return array
     */
    private function hit(
        int $courseid,
        string $coursename,
        \cm_info $cm,
        string $where,
        string $title,
        string $text,
        string $query
    ): array {
        return [
            'courseid' => $courseid,
            'course'   => $coursename,
            'cmid'     => (int) $cm->id,
            'modname'  => $cm->modname,
            'activity' => $cm->name,
            'where'    => $where,
            'title'    => $title,
            'snippet'  => self::snippet($text, $query),
            'url'      => $cm->url ? $cm->url->out(false) : null,
        ];
    }

    /**
     * Plain text around the first match.
     *
     * @param string $html Text.
     * @param string $query Query.
     * @return string
     */
    private static function snippet(string $html, string $query): string {
        $text = self::plain($html);
        $pos = \core_text::strpos(\core_text::strtolower($text), \core_text::strtolower($query));
        $start = $pos === false ? 0 : max(0, $pos - 120);
        $piece = \core_text::substr($text, $start, 300);
        return ($start > 0 ? '…' : '') . $piece . (\core_text::strlen($text) > $start + 300 ? '…' : '');
    }

    /**
     * HTML to plain text (no filters run, no images).
     *
     * @param string $html HTML.
     * @return string
     */
    private static function plain(string $html): string {
        $html = preg_replace('~<(br|/p|/div|/li|/h[1-6]|/tr)\b[^>]*>~i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/u", ' ', $text) ?? $text;
        return trim(preg_replace("/\n\s*\n+/u", "\n", $text) ?? $text);
    }

    /**
     * Cut text to a length.
     *
     * @param string $text Text.
     * @param int    $chars Max characters.
     * @return array [text, truncated]
     */
    private static function cut(string $text, int $chars): array {
        if (\core_text::strlen($text) <= $chars) {
            return [$text, false];
        }
        return [\core_text::substr($text, 0, $chars), true];
    }

    /**
     * Resolve the activity, answering a structured error instead of an exception.
     *
     * A wrong id, another activity type or a hidden activity answer not_found (404); a course
     * the user may not enter answers forbidden (403) — the same messages as the site.
     *
     * @param array  $params Request.
     * @param string $modname Module.
     * @param string $idkey Instance id key.
     * @param int    $userid Caller.
     * @param string $label Label.
     * @return \cm_info|array cm, or an error array.
     */
    private function resolve_cm(array $params, string $modname, string $idkey, int $userid, string $label) {
        try {
            return $this->resolve_cm_raw($params, $modname, $idkey, $userid, $label);
        } catch (\invalid_parameter_exception $e) {
            throw $e;
        } catch (\moodle_exception $e) {
            if ($e->errorcode === 'nopermissions' || $e->errorcode === 'requireloginerror') {
                return $this->error('forbidden', 'You do not have access to this course.') + ['statusCode' => 403];
            }
            return $this->error('not_found', "{$label} not found (pass the cmid of a {$modname} activity from getCourseModules)")
                + ['statusCode' => 404];
        }
    }

    /**
     * Resolve cmid / instance id to a cm the user can see.
     *
     * @param array  $params Request.
     * @param string $modname Module.
     * @param string $idkey Instance id key.
     * @param int    $userid Caller.
     * @param string $label Label.
     * @return \cm_info
     */
    private function resolve_cm_raw(array $params, string $modname, string $idkey, int $userid, string $label): \cm_info {
        $cmid = (int) $this->clean_optional($params, 'cmid', PARAM_INT, 0);
        if ($cmid > 0) {
            return activity_access::require_cmid($modname, $cmid, $userid, $label);
        }
        $instanceid = (int) $this->clean_optional($params, $idkey, PARAM_INT, 0);
        if ($instanceid > 0) {
            return activity_access::require_instance($modname, $instanceid, $userid, $label);
        }
        throw new \invalid_parameter_exception("Missing parameter: cmid or {$idkey}");
    }

    /**
     * Read a book.
     *
     * @param array $params Request body.
     * @param array $context Must contain `userid`.
     * @return array Book.
     */
    protected function execute_getbook(array $params, array $context = []): array {
        global $DB;
        $userid = (int) ($context['userid'] ?? 0);
        $cm = $this->resolve_cm($params, 'book', 'bookid', $userid, 'Book');
        if (is_array($cm)) {
            return $cm;
        }
        $book = $DB->get_record('book', ['id' => $cm->instance], 'id, name, intro', MUST_EXIST);
        // Same as mod/book/view.php: hidden chapters only for mod/book:viewhiddenchapters.
        $hidden = has_capability('mod/book:viewhiddenchapters', \context_module::instance($cm->id), $userid);
        $chapters = $DB->get_records(
            'book_chapters',
            ['bookid' => $book->id],
            'pagenum',
            'id, pagenum, subchapter, title, content, hidden'
        );
        $chapterid = (int) $this->clean_optional($params, 'chapterid', PARAM_INT, 0);
        $out = ['cmid' => (int) $cm->id, 'bookid' => (int) $book->id, 'name' => $book->name,
            'intro' => self::plain((string) $book->intro), 'chapters' => []];
        $total = 0;
        foreach ($chapters as $ch) {
            if (!empty($ch->hidden) && !$hidden) {
                continue;
            }
            if ($chapterid > 0 && (int) $ch->id !== $chapterid) {
                continue;
            }
            [$text, $cut] = self::cut(self::plain((string) $ch->content), $chapterid > 0 ? self::ONE_CHARS : self::LIST_CHARS);
            if ($chapterid === 0 && $total + \core_text::strlen($text) > self::TOTAL_CHARS) {
                $text = '';
                $cut = true;
            }
            $total += \core_text::strlen($text);
            $out['chapters'][] = ['chapterid' => (int) $ch->id, 'pagenum' => (int) $ch->pagenum,
                'subchapter' => (bool) $ch->subchapter, 'title' => $ch->title, 'text' => $text, 'truncated' => $cut];
        }
        if ($chapterid > 0 && !$out['chapters']) {
            return $this->error('not_found', "Chapter {$chapterid} not found") + ['statusCode' => 404];
        }
        return $out;
    }

    /**
     * Read the content pages of a lesson.
     *
     * @param array $params Request body.
     * @param array $context Must contain `userid`.
     * @return array Lesson.
     */
    protected function execute_getlesson(array $params, array $context = []): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/lesson/locallib.php');
        $userid = (int) ($context['userid'] ?? 0);
        $cm = $this->resolve_cm($params, 'lesson', 'lessonid', $userid, 'Lesson');
        if (is_array($cm)) {
            return $cm;
        }
        $record = $DB->get_record('lesson', ['id' => $cm->instance], '*', MUST_EXIST);
        $manage = has_capability('mod/lesson:manage', \context_module::instance($cm->id), $userid);
        if (!$manage) {
            // Same as mod/lesson/view.php: open / close dates (with the user's overrides),
            // a password, or a dependency on another lesson stop a student first.
            $lesson = new \lesson($record, $cm, $cm->get_course());
            $lesson->update_effective_access($userid);
            $eff = $lesson->properties();
            $now = time();
            if ((!empty($eff->available) && $eff->available > $now) || (!empty($eff->deadline) && $eff->deadline < $now)) {
                return $this->error('not_available', 'This lesson is not open now.') + ['statusCode' => 403];
            }
            if (!empty($eff->usepassword) || !empty($eff->dependency)) {
                return $this->error('not_available', 'This lesson must be opened on the site (password or prerequisite).')
                    + ['statusCode' => 403];
            }
        }
        $pageid = (int) $this->clean_optional($params, 'pageid', PARAM_INT, 0);
        // Content pages only (LESSON_PAGE_BRANCHTABLE = 20); question pages and
        // answers would give the answers away.
        $pages = $DB->get_records('lesson_pages', ['lessonid' => $record->id, 'qtype' => 20], 'id', 'id, title, contents');
        $out = ['cmid' => (int) $cm->id, 'lessonid' => (int) $record->id, 'name' => $record->name,
            'intro' => self::plain((string) $record->intro), 'pages' => []];
        $total = 0;
        foreach ($pages as $p) {
            if ($pageid > 0 && (int) $p->id !== $pageid) {
                continue;
            }
            [$text, $cut] = self::cut(self::plain((string) $p->contents), $pageid > 0 ? self::ONE_CHARS : self::LIST_CHARS);
            if ($pageid === 0 && $total + \core_text::strlen($text) > self::TOTAL_CHARS) {
                $text = '';
                $cut = true;
            }
            $total += \core_text::strlen($text);
            $out['pages'][] = ['pageid' => (int) $p->id, 'title' => $p->title, 'text' => $text, 'truncated' => $cut];
        }
        if ($pageid > 0 && !$out['pages']) {
            return $this->error('not_found', "Page {$pageid} not found") + ['statusCode' => 404];
        }
        return $out;
    }

    /**
     * Read the wiki pages the user may see.
     *
     * @param array $params Request body.
     * @param array $context Must contain `userid`.
     * @return array Wiki.
     */
    protected function execute_getwiki(array $params, array $context = []): array {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/mod/wiki/locallib.php');
        $userid = (int) ($context['userid'] ?? 0);
        $cm = $this->resolve_cm($params, 'wiki', 'wikiid', $userid, 'Wiki');
        if (is_array($cm)) {
            return $cm;
        }
        // The function wiki_user_can_view() is the wiki's own rule (group mode, individual
        // wikis, mod/wiki:viewpage / managewiki) and reads the session user.
        if ((int) $USER->id !== $userid) {
            return $this->error('not_found', 'Wiki not found') + ['statusCode' => 404];
        }
        $wiki = $DB->get_record('wiki', ['id' => $cm->instance], '*', MUST_EXIST);
        $pageid = (int) $this->clean_optional($params, 'pageid', PARAM_INT, 0);
        $out = ['cmid' => (int) $cm->id, 'wikiid' => (int) $wiki->id, 'name' => $wiki->name,
            'mode' => $wiki->wikimode, 'intro' => self::plain((string) $wiki->intro), 'pages' => []];
        $total = 0;
        foreach ($DB->get_records('wiki_subwikis', ['wikiid' => $wiki->id], 'id') as $sub) {
            if (!wiki_user_can_view($sub, $wiki)) {
                continue;
            }
            $pages = $DB->get_records('wiki_pages', ['subwikiid' => $sub->id], 'title', 'id, title, cachedcontent, timemodified');
            foreach ($pages as $p) {
                if ($pageid > 0 && (int) $p->id !== $pageid) {
                    continue;
                }
                [$text, $cut] = self::cut(
                    self::plain((string) $p->cachedcontent),
                    $pageid > 0 ? self::ONE_CHARS : self::LIST_CHARS
                );
                if ($pageid === 0 && $total + \core_text::strlen($text) > self::TOTAL_CHARS) {
                    $text = '';
                    $cut = true;
                }
                $total += \core_text::strlen($text);
                $out['pages'][] = ['pageid' => (int) $p->id, 'title' => $p->title, 'groupid' => (int) $sub->groupid,
                    'own' => (int) $sub->userid === $userid, 'timemodified' => (int) $p->timemodified,
                    'text' => $text, 'truncated' => $cut];
            }
        }
        if ($pageid > 0 && !$out['pages']) {
            return $this->error('not_found', "Page {$pageid} not found") + ['statusCode' => 404];
        }
        return $out;
    }

    /**
     * Read glossary entries.
     *
     * @param array $params Request body.
     * @param array $context Must contain `userid`.
     * @return array Glossary.
     */
    protected function execute_getglossary(array $params, array $context = []): array {
        global $DB;
        $userid = (int) ($context['userid'] ?? 0);
        $cm = $this->resolve_cm($params, 'glossary', 'glossaryid', $userid, 'Glossary');
        if (is_array($cm)) {
            return $cm;
        }
        $glossary = $DB->get_record('glossary', ['id' => $cm->instance], 'id, name, intro', MUST_EXIST);
        $limit = max(1, min(200, (int) $this->clean_optional($params, 'limit', PARAM_INT, 50)));
        $search = trim((string) $this->clean_optional($params, 'search', PARAM_TEXT, ''));
        // Same as glossary_can_view_entry(): unapproved entries only for their author or
        // mod/glossary:approve.
        $approve = has_capability('mod/glossary:approve', \context_module::instance($cm->id), $userid);
        $where = 'glossaryid = :g' . ($approve ? '' : ' AND (approved = 1 OR userid = :u)');
        $sqlparams = ['g' => $glossary->id, 'u' => $userid];
        if ($search !== '') {
            $where .= ' AND (' . $DB->sql_like('concept', ':q1', false) . ' OR ' . $DB->sql_like('definition', ':q2', false) . ')';
            $sqlparams['q1'] = $sqlparams['q2'] = '%' . $DB->sql_like_escape($search) . '%';
        }
        $entries = $DB->get_records_select(
            'glossary_entries',
            $where,
            $sqlparams,
            'concept',
            'id, concept, definition, approved',
            0,
            $limit
        );
        $out = ['cmid' => (int) $cm->id, 'glossaryid' => (int) $glossary->id, 'name' => $glossary->name, 'entries' => []];
        foreach ($entries as $e) {
            [$text, $cut] = self::cut(self::plain((string) $e->definition), self::LIST_CHARS);
            $out['entries'][] = ['entryid' => (int) $e->id, 'concept' => $e->concept, 'definition' => $text,
                'truncated' => $cut, 'approved' => (bool) $e->approved];
        }
        return $out;
    }
}
