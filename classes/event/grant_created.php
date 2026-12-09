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
 * Event: A user let an AI app act without asking (standing grant created).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\event;

/**
 * A user let an AI app act without asking (standing grant created).
 */
class grant_created extends grant_event_base {
    /** @var string CRUD letter. */
    public const CRUD = 'c';
    /** @var string Verb of the description. */
    public const VERB = 'standing AI permission created';

    /**
     * Name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventgrantcreated', 'local_aiconnect');
    }
}
