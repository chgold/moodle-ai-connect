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
 * Tests for module_registry::call_as() — the acting user is always restored (SEC-20).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect;

use local_aiconnect\module\module_base;
use local_aiconnect\module\module_registry;

defined('MOODLE_INTERNAL') || die();

/**
 * Fixture module: "callas.whoami" reports the acting user, "callas.boom" throws half-way.
 */
final class callas_module_fixture extends module_base {

    /** @var string Module namespace. */
    protected string $module_name = 'callas';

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

/**
 * @covers \local_aiconnect\module\module_registry::call_as
 */
final class call_as_test extends \advanced_testcase {

    /**
     * Register the fixture module for every test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // Signed-in users may use AI Connect on this site (local/aiconnect:use is not granted by default).
        global $CFG;
        assign_capability('local/aiconnect:use', CAP_ALLOW, (int) $CFG->defaultuserroleid,
            \context_system::instance()->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        module_registry::reset_callbacks();
        module_registry::on_init(static function (module_registry $r): void {
            $r->register(new callas_module_fixture());
        });
    }

    /**
     * Reset extension callbacks between tests.
     */
    protected function tearDown(): void {
        module_registry::reset_callbacks();
        parent::tearDown();
    }

    /**
     * CLI: the tool runs as the requested user and the previous user is back afterwards.
     */
    public function test_cli_switch_runs_as_user_and_restores(): void {
        global $USER, $SESSION, $PAGE;
        $caller = $this->getDataGenerator()->create_user();
        $target = $this->getDataGenerator()->create_user();
        $this->setUser($caller);
        $session = $SESSION;
        $page = $PAGE;

        $result = (new module_registry())->call_as((int) $target->id, 'callas.whoami', []);

        $this->assertSame((int) $target->id, $result['userid']);
        $this->assertSame((int) $target->id, $result['contextuserid']);
        $this->assertSame((int) $caller->id, (int) $USER->id);
        $this->assertSame($session, $SESSION);
        $this->assertSame($page, $PAGE);
    }

    /**
     * CLI: a tool that throws half-way still leaves the previous user, session and page in place.
     */
    public function test_exception_mid_call_restores_user(): void {
        global $USER, $SESSION, $PAGE;
        $caller = $this->getDataGenerator()->create_user();
        $target = $this->getDataGenerator()->create_user();
        $this->setUser($caller);
        $session = $SESSION;
        $page = $PAGE;

        $thrown = null;
        try {
            (new module_registry())->call_as((int) $target->id, 'callas.boom', []);
        } catch (\moodle_exception $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'the tool exception must reach the caller');
        $this->assertStringContainsString('boom as ' . $target->id, $thrown->getMessage());
        $this->assertSame((int) $caller->id, (int) $USER->id);
        $this->assertSame($session, $SESSION);
        $this->assertSame($page, $PAGE);
    }

    /**
     * CLI with no signed-in user (id 0, as in a command-test script): restored to id 0 after a throw.
     */
    public function test_exception_mid_call_restores_empty_cli_user(): void {
        global $USER;
        $target = $this->getDataGenerator()->create_user();
        $this->setUser(null);
        $this->assertSame(0, (int) $USER->id);

        try {
            (new module_registry())->call_as((int) $target->id, 'callas.boom', []);
            $this->fail('expected the tool exception');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('boom as ' . $target->id, $e->getMessage());
        }
        $this->assertSame(0, (int) $USER->id);
    }

    /**
     * CLI: a tool error that module_base turns into an error result also leaves the previous user in place.
     */
    public function test_tool_error_result_restores_user(): void {
        global $USER;
        $caller = $this->getDataGenerator()->create_user();
        $target = $this->getDataGenerator()->create_user();
        $this->setUser($caller);

        $result = (new module_registry())->call_as((int) $target->id, 'callas.whoami', ['fail' => 1]);

        $this->assertSame('tool_error', $result['error'] ?? '');
        $this->assertDebuggingCalled();
        $this->assertSame((int) $caller->id, (int) $USER->id);
    }

    /**
     * Same user: no switch at all — the tool runs in the current session.
     */
    public function test_same_user_runs_without_switch(): void {
        global $USER;
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $before = $USER;

        $result = (new module_registry())->call_as((int) $user->id, 'callas.whoami', []);

        $this->assertSame((int) $user->id, $result['userid']);
        $this->assertSame($before, $USER);
    }

    /**
     * An unknown / deleted target user is refused before anything runs.
     */
    public function test_unknown_user_refused(): void {
        $caller = $this->getDataGenerator()->create_user();
        $this->setUser($caller);

        $result = (new module_registry())->call_as(999999, 'callas.whoami', []);

        $this->assertSame('access_denied', $result['error']);
        $this->assertSame(403, $result['statusCode']);
    }
}
