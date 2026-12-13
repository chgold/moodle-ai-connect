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
 * 2.2.15 licence hardening: bounded fail-open grace and the test-server marker.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect;

use local_aiconnect\module\license_client;

/**
 * Unit tests for license grace.
 *
 * @covers \local_aiconnect\module\license_client
 */
final class license_grace_test extends \advanced_testcase {
    /** @var string Component used for the checks. */
    private const COMPONENT = 'local_aiconnectteacher';

    /** @var string Paid product slug the component expects. */
    private const SLUG = 'moodle-teacher-ai-connect';

    /** @var array<string,string|false> Env vars saved before each test. */
    private array $savedenv = [];

    /**
     * Point the licence client at a closed local port: every call fails like an outage.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        foreach (['AICONNECT_LICENSE_URL', 'AICONNECT_LICENSE_KEY'] as $name) {
            $this->savedenv[$name] = getenv($name);
        }
        putenv('AICONNECT_LICENSE_KEY');
        putenv('AICONNECT_LICENSE_URL=http://127.0.0.1:9/validate');
    }

    /**
     * Restore the environment.
     */
    protected function tearDown(): void {
        foreach ($this->savedenv as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        parent::tearDown();
    }

    /**
     * Store a key and a cached verdict.
     *
     * @param string $key Licence key entered on the site.
     * @param array|null $cache Cached verdict (null = none).
     */
    private static function seed(string $key, ?array $cache): void {
        set_config('license_key', $key, self::COMPONENT);
        if ($cache === null) {
            unset_config('license_status', self::COMPONENT);
        } else {
            set_config('license_status', json_encode($cache), self::COMPONENT);
        }
    }

    /**
     * Cached "valid" verdict for $key, last checked and last validated $hoursago hours ago.
     *
     * @param string $key Key the verdict was given for.
     * @param float $hoursago Age of the verdict.
     * @param string $slug Slug the server answered with.
     * @return array
     */
    private static function valid_verdict(string $key, float $hoursago, string $slug = self::SLUG): array {
        $at = time() - (int)round($hoursago * 3600);
        return [
            'status' => 'valid', 'plugin_slug' => $slug, 'checked_at' => $at,
            'key_hash' => hash('sha256', $key), 'last_valid_at' => $at, 'last_valid_slug' => $slug,
        ];
    }

    /**
     * Fabricated / unknown key + licence server down + no earlier success: stays locked, also on the next call.
     */
    public function test_fabricated_key_with_server_down_stays_locked(): void {
        self::seed('FAKE-KEY-NEVER-SOLD', null);
        $this->assertFalse(license_client::is_valid_for(self::COMPONENT, self::SLUG), 'first call');
        $this->assertFalse(license_client::is_valid_for(self::COMPONENT, self::SLUG), 'cached outage verdict');
    }

    /**
     * An old 2.2.14 "error_cached" verdict (written for any key during an outage) no longer grants Pro.
     */
    public function test_legacy_error_cached_verdict_is_not_honoured(): void {
        self::seed('FAKE-KEY-NEVER-SOLD', ['valid' => true, 'status' => 'error_cached', 'checked_at' => time()]);
        $this->assertFalse(license_client::is_valid_for(self::COMPONENT, self::SLUG));
    }

    /**
     * Key validated 25 h ago (cache expired), server down now: bounded grace keeps Pro.
     */
    public function test_server_down_with_recent_success_keeps_pro(): void {
        self::seed('REAL-KEY', self::valid_verdict('REAL-KEY', 25));
        $this->assertTrue(license_client::is_valid_for(self::COMPONENT, self::SLUG), 'first outage call');
        $this->assertTrue(license_client::is_valid_for(self::COMPONENT, self::SLUG), 'cached outage verdict');
    }

    /**
     * Key last validated 73 h ago, server down: the grace (max 72 h) is over → locked.
     */
    public function test_server_down_after_grace_window_locks(): void {
        self::seed('REAL-KEY', self::valid_verdict('REAL-KEY', 73));
        $this->assertFalse(license_client::is_valid_for(self::COMPONENT, self::SLUG));
    }

    /**
     * A cached "valid" verdict belongs to the key it was given for: swapping in another key re-checks,
     * and with the server down the new key gets no grace.
     */
    public function test_verdict_is_bound_to_the_key(): void {
        self::seed('FAKE-OTHER-KEY', self::valid_verdict('REAL-KEY', 1));
        $this->assertFalse(license_client::is_valid_for(self::COMPONENT, self::SLUG));
    }

    /**
     * Grace applies only to the product the key was validated for.
     */
    public function test_grace_needs_the_same_product(): void {
        self::seed('REAL-KEY', self::valid_verdict('REAL-KEY', 25, 'moodle-student-ai-connect'));
        $this->assertFalse(license_client::is_valid_for(self::COMPONENT, self::SLUG));
    }

    /**
     * The grace can be lowered by the site setting, never raised above 72 h.
     */
    public function test_grace_setting_lowers_but_never_raises(): void {
        set_config('license_grace_hours', 12, 'local_aiconnect');
        self::seed('REAL-KEY', self::valid_verdict('REAL-KEY', 25));
        $this->assertFalse(license_client::is_valid_for(self::COMPONENT, self::SLUG), '12 h setting');

        set_config('license_grace_hours', 0, 'local_aiconnect');
        self::seed('REAL-KEY', self::valid_verdict('REAL-KEY', 25));
        $this->assertFalse(license_client::is_valid_for(self::COMPONENT, self::SLUG), '0 h setting');

        set_config('license_grace_hours', 1000, 'local_aiconnect');
        self::seed('REAL-KEY', self::valid_verdict('REAL-KEY', 73));
        $this->assertFalse(license_client::is_valid_for(self::COMPONENT, self::SLUG), '1000 h clamps to 72');

        self::seed('REAL-KEY', self::valid_verdict('REAL-KEY', 70));
        $this->assertTrue(license_client::is_valid_for(self::COMPONENT, self::SLUG), '70 h within clamp');
    }

    /**
     * A definitive "expired" answer drops the grace: a later outage does not bring Pro back.
     */
    public function test_definitive_negative_answer_clears_grace(): void {
        $verdict = self::valid_verdict('REAL-KEY', 25);
        $verdict['status'] = 'expired';
        $verdict['last_valid_at'] = null;
        self::seed('REAL-KEY', $verdict);
        $this->assertFalse(license_client::is_valid_for(self::COMPONENT, self::SLUG));
    }
}
