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
 * Base of the standing-grant events (user confirmation v2).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\event;

/**
 * A step of a standing grant. other: tool, clientid (+ reason / via / duration / runtime). Never a secret.
 */
abstract class grant_event_base extends \core\event\base {
    /** @var bool The event is about a stored grant row (objectid set). */
    public const HASOBJECT = true;

    /**
     * Init.
     */
    protected function init() {
        $this->data['crud'] = static::CRUD;
        $this->data['edulevel'] = self::LEVEL_OTHER;
        if (static::HASOBJECT) {
            $this->data['objecttable'] = 'local_aiconnect_grant';
        }
    }

    /**
     * Description.
     *
     * @return string
     */
    public function get_description() {
        $extra = [];
        foreach (['via', 'duration', 'runtime', 'reason'] as $k) {
            if (!empty($this->other[$k])) {
                $extra[] = $k . ' ' . s((string) $this->other[$k]);
            }
        }
        return "User {$this->relateduserid}: " . static::VERB . " for '" . s($this->other['tool'] ?? '') . "', client '"
            . s($this->other['clientid'] ?? '') . "'" . ($this->objectid ? " (grant {$this->objectid})" : '')
            . ($extra ? ' — ' . implode(', ', $extra) : '') . '.';
    }

    /**
     * Link to the user's AI permissions page.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/local/aiconnect/aipermissions.php');
    }

    /**
     * Validate.
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['tool'])) {
            throw new \coding_exception('tool is required in other');
        }
    }

    /**
     * Object id mapping (backup/restore: not restored).
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'local_aiconnect_grant', 'restore' => \core\event\base::NOT_MAPPED];
    }

    /**
     * Other mapping.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
