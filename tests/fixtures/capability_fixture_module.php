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
 * Test fixture for capability_license_test.php.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect;

use local_aiconnect\module\module_base;

/**
 * Fixture module: one tool that needs a Moodle plugin that does not exist, one core tool.
 */
final class capability_fixture_module extends module_base {
    // phpcs:disable moodle.NamingConventions.ValidVariableName.MemberNameUnderscore -- property name defined by module_base.
    /** @var string Module namespace. */
    protected string $module_name = 'capfixture';
    // phpcs:enable

    /**
     * Register the two tools.
     */
    protected function register_tools(): void {
        $this->register_tool('needsMissingPlugin', [
            'description'         => 'Needs mod_doesnotexist',
            'required_scope'      => 'read',
            'requires_capability' => 'mod_doesnotexist',
        ]);
        $this->register_tool('core', [
            'description'    => 'No dependency',
            'required_scope' => 'read',
        ]);
    }

    /**
     * Must never run: the capability is missing.
     *
     * @param array $params Tool arguments.
     * @param array $context Call context.
     * @return array
     */
    protected function execute_needsmissingplugin(array $params, array $context = []): array {
        return ['ran' => true];
    }

    /**
     * Core tool.
     *
     * @param array $params Tool arguments.
     * @param array $context Call context.
     * @return array
     */
    protected function execute_core(array $params, array $context = []): array {
        return ['ran' => true];
    }
}
