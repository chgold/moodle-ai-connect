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
 * Event: A standing AI permission was refused (setting, capability or rule).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\event;

/**
 * A standing AI permission was refused (setting, capability or rule).
 */
class grant_refused extends grant_event_base {
    /** @var string CRUD letter. */
    public const CRUD = 'r';
    /** @var string Verb of the description. */
    public const VERB = 'standing AI permission refused';
    /** @var bool A refused grant has no stored row. */
    public const HASOBJECT = false;

    /**
     * Name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventgrantrefused', 'local_aiconnect');
    }
}
