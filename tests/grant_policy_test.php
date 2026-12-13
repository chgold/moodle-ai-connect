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
 * Unit tests of the confirmation v2 rules (grant_policy) and the signed-runtime verifier.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect;

use local_aiconnect\local\grant_policy;
use local_aiconnect\local\runtime_signature;

/**
 * Rules + signature.
 *
 * @covers \local_aiconnect\local\grant_policy
 * @covers \local_aiconnect\local\runtime_signature
 */
final class grant_policy_test extends \advanced_testcase {
    /** @var string Secret key of the test runtime. */
    private string $sk = '';
    /** @var string Key id. */
    private string $kid = '';

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $pair = sodium_crypto_sign_keypair();
        $this->sk = sodium_crypto_sign_secretkey($pair);
        $x = rtrim(strtr(base64_encode(sodium_crypto_sign_publickey($pair)), '+/', '-_'), '=');
        $this->kid = 'test-' . substr(hash('sha256', $x), 0, 16);
        runtime_signature::write_test_keys('goldnat', [$this->kid => $x], 600);
    }

    protected function tearDown(): void {
        runtime_signature::write_test_keys('goldnat', []);
        runtime_signature::reset();
        parent::tearDown();
    }

    /**
     * A signed request (parts as the site sees them).
     *
     * @param array $o Overrides: body, sign_body, ts, nonce, uri, sign_uri, host.
     * @return array
     */
    private function signed(array $o = []): array {
        $b64 = static fn(string $r): string => rtrim(strtr(base64_encode($r), '+/', '-_'), '=');
        $ts = (string) ($o['ts'] ?? time());
        $nonce = $o['nonce'] ?? $b64(random_bytes(16));
        $body = $o['body'] ?? '{"a":1}';
        $auth = 'Bearer t0ken';
        $uri = $o['uri'] ?? '/local/aiconnect/v1/tools/x.y';
        $host = parse_url((new \moodle_url('/'))->out(false), PHP_URL_HOST);
        $msg = "servio-runtime-v1\nPOST\n" . ($o['sign_host'] ?? $host) . "\n" . ($o['sign_uri'] ?? $uri)
            . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $o['sign_body'] ?? $body) . "\n" . hash('sha256', $auth);
        return ['headers' => ['runtime' => 'goldnat', 'kid' => $this->kid, 'ts' => $ts, 'nonce' => $nonce,
            'sig' => $b64(sodium_crypto_sign_detached($msg, $this->sk))], 'method' => 'POST', 'uri' => $uri, 'body' => $body,
            'host' => $o['host'] ?? $host, 'authorization' => $auth];
    }

    public function test_refusal_matrix(): void {
        $this->assertNull(grant_policy::refusal('a.b', 'destructive', 'tool', '1h'));
        $this->assertNull(grant_policy::refusal('a.b', 'financial', 'tool', 'permanent'));
        $this->assertSame('financial_per_tool_only', grant_policy::refusal('a.b', 'financial', 'category', '1h'));
        $this->assertSame('bad_duration', grant_policy::refusal('a.b', 'destructive', 'tool', 'once'));
        $this->assertSame('bad_scope', grant_policy::refusal('a.b', 'destructive', 'module', '1h'));
        set_config('grants_permanent', 0, 'local_aiconnect');
        $this->assertSame('permanent_off', grant_policy::refusal('a.b', 'destructive', 'tool', 'permanent'));
        set_config('grants_category', 0, 'local_aiconnect');
        $this->assertSame('category_off', grant_policy::refusal('', 'destructive', 'category', '1h'));
        set_config('grants_never', "x.*\na.b", 'local_aiconnect');
        $this->assertSame('never_grantable', grant_policy::refusal('a.b', 'destructive', 'tool', '1h'));
        $this->assertTrue(grant_policy::never_grantable('x.anything'));
        set_config('grants_kill_switch', 1, 'local_aiconnect');
        $this->assertSame('grants_off', grant_policy::refusal('c.d', 'destructive', 'tool', '1h'));
    }

    public function test_covers_and_durations(): void {
        $cat = ['tool' => grant_policy::CATEGORY_DESTRUCTIVE];
        $this->assertTrue(grant_policy::covers($cat, 'a.b', 'destructive'));
        $this->assertFalse(grant_policy::covers($cat, 'a.b', 'financial'));
        $this->assertTrue(grant_policy::covers(['tool' => 'a.b'], 'a.b', 'financial'));
        $now = 1796774400; // 2026-12-09 00:00:00 UTC.
        $this->assertSame($now + 3600, grant_policy::expires_for('1h', $now));
        $this->assertSame($now + 86400, grant_policy::expires_for('conversation', $now));
        $this->assertSame(0, grant_policy::expires_for('permanent', $now));
        $end = new \DateTime('@' . $now);
        $end->setTimezone(new \DateTimeZone('Asia/Jerusalem'));
        $end->setTime(23, 59, 59);
        $this->assertSame($end->getTimestamp(), grant_policy::expires_for('today', $now, 'Asia/Jerusalem'));
        $this->assertSame(
            ['scope' => 'category', 'duration' => '1h'],
            grant_policy::parse_remember('scope=category:destructive; duration=1h')
        );
        $this->assertNull(grant_policy::parse_remember('scope=tool; duration=once'));
        $this->assertTrue(grant_policy::looks_like(grant_policy::new_secret('sgr_'), 'sgr_'));
        $this->assertNotSame(grant_policy::hash_secret('a'), grant_policy::hash_secret('b'));
    }

    public function test_signature(): void {
        runtime_signature::reset($this->signed());
        $this->assertSame('goldnat', runtime_signature::verify()['runtime']);
        $replay = $this->signed(['nonce' => 'nonce-nonce-nonce-1']);
        runtime_signature::reset($replay);
        $this->assertSame('goldnat', runtime_signature::verify()['runtime']);
        runtime_signature::reset($replay);
        $this->assertSame('replay', runtime_signature::verify()['reason']);
        runtime_signature::reset($this->signed(['sign_body' => '{"a":2}']));
        $this->assertSame('bad_signature', runtime_signature::verify()['reason']);
        runtime_signature::reset($this->signed(['ts' => time() - 301]));
        $this->assertSame('stale', runtime_signature::verify()['reason']);
        $r = $this->signed();
        $r['headers']['kid'] = 'test-0123456789abcdef';
        runtime_signature::reset($r);
        $this->assertSame('unknown_kid', runtime_signature::verify()['reason']);
        runtime_signature::reset(['headers' => []]);
        $this->assertSame('unsigned', runtime_signature::verify()['reason']);
        // A reverse proxy that changed Host: the public host still verifies.
        runtime_signature::reset($this->signed(['host' => 'internal:8080']));
        $this->assertSame('goldnat', runtime_signature::verify()['runtime']);
        // A proxy that stripped the site's folder.
        set_config('public_base_url', 'https://example.org/moodle', 'local_aiconnect');
        runtime_signature::reset($this->signed([
            'sign_uri' => '/moodle/local/aiconnect/v1/tools/x.y',
            'sign_host' => 'example.org',
        ]));
        $this->assertSame('goldnat', runtime_signature::verify()['runtime']);
        set_config('trusted_runtimes', '', 'local_aiconnect');
        runtime_signature::reset($this->signed());
        $this->assertSame('unknown_runtime', runtime_signature::verify()['reason']);
    }
}
