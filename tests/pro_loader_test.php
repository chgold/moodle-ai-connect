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
 * Tests for pro_loader — only a licence (or the test-server env var) unlocks Pro (2.2.14).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect;

use local_aiconnect\module\module_registry;
use local_aiconnect\module\pro_loader;

/**
 * Unit tests for pro loader.
 *
 * @covers \local_aiconnect\module\pro_loader
 */
final class pro_loader_test extends \advanced_testcase {
    /** @var string|false AICONNECT_EDITION before the test. */
    private $envedition;

    /** @var string|false AICONNECT_TEST_SERVER before the test. */
    private $envtestserver;

    /**
     * Live-site behaviour: the edition setting is ignored, no env override.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        if (!class_exists('\\local_aiconnectteacher\\module\\pro_module')) {
            $this->markTestSkipped('local_aiconnectteacher is not installed.');
        }
        module_registry::reset_callbacks();
        $this->envedition = getenv('AICONNECT_EDITION');
        $this->envtestserver = getenv('AICONNECT_TEST_SERVER');
        putenv('AICONNECT_EDITION');
        putenv('AICONNECT_TEST_SERVER');
        pro_loader::ignore_edition_setting_for_tests(true);
    }

    /**
     * Restore the env var and the PHPUnit edition behaviour.
     */
    protected function tearDown(): void {
        pro_loader::ignore_edition_setting_for_tests(false);
        if ($this->envedition !== false) {
            putenv('AICONNECT_EDITION=' . $this->envedition);
        }
        if ($this->envtestserver !== false) {
            putenv('AICONNECT_TEST_SERVER=' . $this->envtestserver);
        }
        module_registry::reset_callbacks();
        parent::tearDown();
    }

    /**
     * Tool names of a freshly built registry.
     *
     * @return string[]
     */
    private function tool_names(): array {
        return array_column((new module_registry())->get_all_tools('read write'), 'name');
    }

    /**
     * Unlicensed site with edition=pro: falls back to the free tools.
     */
    public function test_edition_setting_without_licence_stays_free(): void {
        set_config('edition', 'pro', 'local_aiconnect');
        set_config('license_key', '', 'local_aiconnectteacher');

        $names = $this->tool_names();

        $this->assertContains('moodle.getCourses', $names);
        $this->assertNotContains('moodle.enrollUser', $names);
        $this->assertNotContains('*', pro_loader::bundles());
        $this->assertFalse(pro_loader::has_bundle('moodle-teacher-ai-connect'));
    }

    /**
     * Licensed site (valid licence for the teacher product): Teacher Pro tools load, with or without the setting.
     */
    public function test_valid_licence_unlocks_its_plugin(): void {
        foreach (['free', 'pro'] as $edition) {
            set_config('edition', $edition, 'local_aiconnect');
            set_config('license_key', 'TEST-KEY', 'local_aiconnectteacher');
            set_config('license_status', json_encode(['status' => 'valid',
                'plugin_slug' => 'moodle-teacher-ai-connect', 'checked_at' => time(),
                'key_hash' => hash('sha256', 'TEST-KEY')]), 'local_aiconnectteacher');

            $names = $this->tool_names();

            $this->assertContains('moodle.enrollUser', $names, "edition={$edition}");
            $this->assertTrue(pro_loader::has_bundle('moodle-teacher-ai-connect'));
        }
    }

    /**
     * A licence for another product does not unlock the teacher tools.
     */
    public function test_licence_for_other_product_does_not_unlock(): void {
        set_config('edition', 'pro', 'local_aiconnect');
        set_config('license_key', 'TEST-KEY', 'local_aiconnectteacher');
        set_config('license_status', json_encode(['status' => 'valid',
            'plugin_slug' => 'moodle-student-ai-connect', 'checked_at' => time(),
            'key_hash' => hash('sha256', 'TEST-KEY')]), 'local_aiconnectteacher');

        $this->assertNotContains('moodle.enrollUser', $this->tool_names());
    }

    /**
     * Test servers: AICONNECT_EDITION=pro together with the AICONNECT_TEST_SERVER=1 marker unlocks every
     * installed Pro module.
     */
    public function test_env_override_unlocks_on_marked_test_server(): void {
        set_config('license_key', '', 'local_aiconnectteacher');
        putenv('AICONNECT_EDITION=pro');
        putenv('AICONNECT_TEST_SERVER=1');
        try {
            $this->assertContains('moodle.enrollUser', $this->tool_names());
            $this->assertSame(['*'], pro_loader::bundles());
        } finally {
            putenv('AICONNECT_EDITION');
            putenv('AICONNECT_TEST_SERVER');
        }
    }

    /**
     * Customer site (2.2.15): AICONNECT_EDITION=pro alone, without the test-server marker, unlocks nothing.
     */
    public function test_env_override_without_test_server_marker_stays_free(): void {
        set_config('license_key', '', 'local_aiconnectteacher');
        foreach (['', '0', 'yes'] as $marker) {
            putenv('AICONNECT_EDITION=pro');
            if ($marker === '') {
                putenv('AICONNECT_TEST_SERVER');
            } else {
                putenv('AICONNECT_TEST_SERVER=' . $marker);
            }
            try {
                $this->assertNotContains('moodle.enrollUser', $this->tool_names(), "marker='{$marker}'");
                $this->assertNotContains('*', pro_loader::bundles(), "marker='{$marker}'");
            } finally {
                putenv('AICONNECT_EDITION');
                putenv('AICONNECT_TEST_SERVER');
            }
        }
    }
}
