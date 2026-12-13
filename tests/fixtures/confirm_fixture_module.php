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
 * Test fixture for confirmation_test.php.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect;

use local_aiconnect\local\confirmation;
use local_aiconnect\module\module_base;

/**
 * Fixture module: one always-gated tool, one conditional tool, one read tool.
 */
final class confirm_fixture_module extends module_base {
    // phpcs:disable moodle.NamingConventions.ValidVariableName.MemberNameUnderscore -- property name defined by module_base.
    /** @var string Module namespace. */
    protected string $module_name = 'cfix';
    // phpcs:enable

    /** @var int How many times the gated tool really ran. */
    public static int $runs = 0;

    /** @var array Arguments of the last real run. */
    public static array $lastargs = [];

    /**
     * Register tools.
     */
    protected function register_tools(): void {
        $this->register_tool('deleteThing', [
            'description'    => 'Delete a thing',
            'input_schema'   => ['type' => 'object', 'required' => ['thingid', 'confirm'], 'properties' => (object) [
                'thingid' => ['type' => 'integer'],
                'confirm' => ['type' => 'boolean'],
            ]],
            'required_scope' => 'write',
            'confirmation'   => [
                'required' => true,
                'risk'     => 'destructive',
                'summary'  => 'Delete thing #{thingid}',
                'preview'  => 'preview_deletething',
            ],
        ]);
        $this->register_tool('maybeDelete', [
            'description'    => 'Delete only when hard=true',
            'required_scope' => 'write',
            'confirmation'   => [
                'required' => static fn(array $args): bool => !empty($args['hard']),
                'summary'  => 'Hard delete {thingid}',
            ],
        ]);
        $this->register_tool('readThing', [
            'description'    => 'Read',
            'required_scope' => 'read',
            'confirmation'   => 'required',
        ]);
    }

    /**
     * Preview: validates and returns the user's sentence + details.
     *
     * @param array $args Arguments.
     * @param array $context Context.
     * @return array
     */
    public function preview_deletething(array $args, array $context): array {
        $id = $this->clean_required($args, 'thingid', PARAM_INT);
        if ($id === 404) {
            return $this->error('not_found', 'No such thing');
        }
        return ['summary' => 'Permanently delete thing <b>#' . $id . '</b>', 'details' => ['Its 3 files are removed too']];
    }

    /**
     * The destructive tool.
     *
     * @param array $params Arguments.
     * @param array $context Context.
     * @return array
     */
    protected function execute_deletething(array $params, array $context = []): array {
        self::$runs++;
        self::$lastargs = $params;
        return ['deleted' => (int) $params['thingid'], 'newpassword' => 'S3cret!'];
    }

    /**
     * Conditional tool.
     *
     * @param array $params Arguments.
     * @param array $context Context.
     * @return array
     */
    protected function execute_maybedelete(array $params, array $context = []): array {
        self::$runs++;
        return ['ok' => true];
    }

    /**
     * Read tool (never gated).
     *
     * @param array $params Arguments.
     * @param array $context Context.
     * @return array
     */
    protected function execute_readthing(array $params, array $context = []): array {
        return ['read' => true];
    }
}
