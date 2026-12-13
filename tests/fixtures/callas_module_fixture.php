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
 * Test fixture for call_as_test.php.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect;

use local_aiconnect\module\module_base;

/**
 * Fixture module: "callas.whoami" reports the acting user, "callas.boom" throws half-way.
 */
final class callas_module_fixture extends module_base {
    // phpcs:disable moodle.NamingConventions.ValidVariableName.MemberNameUnderscore -- property name defined by module_base.
    /** @var string Module namespace. */
    protected string $module_name = 'callas';
    // phpcs:enable

    /**
     * Register the two read tools.
     */
    protected function register_tools(): void {
        $schema = ['type' => 'object', 'properties' => []];
        $this->register_tool('whoami', ['description' => 'Acting user', 'input_schema' => $schema,
            'required_scope' => 'read']);
        $this->register_tool('boom', ['description' => 'Throws', 'input_schema' => $schema,
            'required_scope' => 'read']);
    }

    /**
     * "boom" throws past module_base's own error handling (as a fatal Error / a bug in the
     * dispatcher would), so the exception really leaves call_as() half-way.
     *
     * @param string $toolname Short tool name.
     * @param array  $params   Request body.
     * @param array  $context  Request context.
     * @return array Tool result.
     */
    public function execute_tool(string $toolname, array $params, array $context = []): array {
        if ($toolname === 'boom') {
            return $this->execute_boom($params, $context);
        }
        return parent::execute_tool($toolname, $params, $context);
    }

    /**
     * Report the acting user.
     *
     * @param array $params  Request body.
     * @param array $context Request context.
     * @return array The global $USER id and the context user id.
     */
    protected function execute_whoami(array $params, array $context = []): array {
        global $USER;
        if (!empty($params['fail'])) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', 'caught by module_base');
        }
        return ['userid' => (int) $USER->id, 'contextuserid' => (int) ($context['userid'] ?? 0)];
    }

    /**
     * Throw while running as the other user.
     *
     * @param array $params  Request body.
     * @param array $context Request context.
     * @return array Never returns.
     */
    protected function execute_boom(array $params, array $context = []): array {
        global $USER;
        throw new \moodle_exception('generalexceptionmessage', 'error', '', 'boom as ' . (int) $USER->id);
    }
}
