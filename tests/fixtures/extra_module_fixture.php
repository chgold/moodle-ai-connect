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
 * Test fixture for module_registry_test.php.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect;

use local_aiconnect\module\module_base;

/**
 * Third-party extension fixture — provides an "extra.echo" tool.
 */
final class extra_module_fixture extends module_base {
    // phpcs:disable moodle.NamingConventions.ValidVariableName.MemberNameUnderscore -- property name defined by module_base.
    /** @var string Different namespace to prove side-by-side modules work. */
    protected string $module_name = 'extra';
    // phpcs:enable

    /**
     * Register a single read tool.
     */
    protected function register_tools(): void {
        $this->register_tool('echo', [
            'description'    => 'Echoes input',
            'input_schema'   => ['type' => 'object', 'properties' => ['msg' => ['type' => 'string']]],
            'required_scope' => 'read',
        ]);
    }

    /**
     * Echo tool.
     *
     * @param array $params  Request body.
     * @param array $context Request context.
     * @return array Echoed message.
     */
    protected function execute_echo(array $params, array $context = []): array {
        return ['msg' => $params['msg'] ?? ''];
    }
}
