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
 * Tests for the native MCP endpoint, CIMD and Approved apps (2.4.0).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect;

use local_aiconnect\local\approved_apps;
use local_aiconnect\local\cimd;
use local_aiconnect\local\mcp_metadata;
use local_aiconnect\local\mcp_server;
use local_aiconnect\local\tool_gateway;

/**
 * Unit tests for the MCP endpoint.
 *
 * @covers \local_aiconnect\local\mcp_server
 * @covers \local_aiconnect\local\mcp_metadata
 * @covers \local_aiconnect\local\cimd
 * @covers \local_aiconnect\local\approved_apps
 * @covers \local_aiconnect\local\tool_gateway
 */
final class mcp_test extends \advanced_testcase {
    /**
     * A token of a fresh user.
     *
     * @param string $scope Scopes.
     * @return array [token, userid]
     */
    private function token(string $scope): array {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $t = 'mcpu_' . bin2hex(random_bytes(16));
        $DB->insert_record('local_aiconnect_tokens', (object) ['token' => $t, 'tokentype' => 'access', 'client_id' => 'claude',
            'userid' => $user->id, 'scope' => $scope, 'expiry' => time() + 600, 'revoked' => 0, 'timecreated' => time()]);
        return [$t, (int) $user->id];
    }

    /**
     * One JSON-RPC call to the server.
     *
     * @param string|null $token  Bearer token.
     * @param string      $method JSON-RPC method.
     * @param array       $params Params.
     * @param array       $extra  Extra headers (lower-case names).
     * @return array status, headers, json
     */
    private function rpc(?string $token, string $method, array $params = [], array $extra = []): array {
        $headers = $extra + ['content-type' => 'application/json'];
        if ($token !== null) {
            $headers['authorization'] = 'Bearer ' . $token;
        }
        $a = (new mcp_server())->handle(
            'POST',
            $headers,
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params])
        );
        return ['status' => $a['status'], 'headers' => $a['headers'], 'json' => json_decode((string) $a['body'], true)];
    }

    /**
     * No or a bad token: 401 with the resource_metadata pointer; ?token= is not an input at all.
     */
    public function test_unauthenticated(): void {
        $this->resetAfterTest();
        $r = $this->rpc(null, 'initialize');
        $this->assertSame(401, $r['status']);
        $this->assertStringContainsString('resource_metadata="' . mcp_metadata::prm_url() . '"', $r['headers']['WWW-Authenticate']);
        $r = $this->rpc('nope', 'tools/list');
        $this->assertSame(401, $r['status']);
        $this->assertStringContainsString('invalid_token', $r['headers']['WWW-Authenticate']);
    }

    /**
     * Transport rules: GET 405, foreign Origin 403, batch 400, notification 202, unknown method, header mismatch.
     */
    public function test_transport(): void {
        $this->resetAfterTest();
        [$t] = $this->token('read write');
        $this->assertSame(405, (new mcp_server())->handle('GET', ['authorization' => 'Bearer ' . $t], '')['status']);
        $this->assertSame(403, $this->rpc($t, 'tools/list', [], ['origin' => 'https://evil.example'])['status']);
        $batch = (new mcp_server())->handle(
            'POST',
            ['authorization' => 'Bearer ' . $t],
            '[{"jsonrpc":"2.0","id":1,"method":"ping"}]'
        );
        $this->assertSame(400, $batch['status']);
        $note = (new mcp_server())->handle(
            'POST',
            ['authorization' => 'Bearer ' . $t],
            '{"jsonrpc":"2.0","method":"notifications/initialized"}'
        );
        $this->assertSame(202, $note['status']);
        $this->assertNull($note['body']);
        $r = $this->rpc($t, 'resources/list');
        $this->assertSame(-32601, $r['json']['error']['code']);
        $r = $this->rpc(
            $t,
            'tools/list',
            ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']],
            ['mcp-protocol-version' => '2026-07-28', 'mcp-method' => 'tools/call']
        );
        $this->assertSame(400, $r['status']);
        $this->assertSame(-32020, $r['json']['error']['code']);
        $this->assertArrayNotHasKey('Mcp-Session-Id', $r['headers']);
    }

    /**
     * Initialize answers the requested legacy version; tools/list respects the token's scope; unknown tool -32602.
     */
    public function test_initialize_and_tools(): void {
        $this->resetAfterTest();
        [$t] = $this->token('read write');
        [$ro] = $this->token('read');
        $r = $this->rpc($t, 'initialize', ['protocolVersion' => '2025-06-18']);
        $this->assertSame('2025-06-18', $r['json']['result']['protocolVersion']);
        $all = $this->rpc($t, 'tools/list')['json']['result']['tools'];
        $read = $this->rpc($ro, 'tools/list')['json']['result']['tools'];
        $this->assertNotEmpty($all);
        $this->assertLessThanOrEqual(count($all), count($read));
        foreach ($read as $tool) {
            $this->assertSame('read', $tool['_meta']['ai.goldnat/scope']);
        }
        $names = array_column($all, 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names);
        $r = $this->rpc($t, 'tools/call', ['name' => 'moodle.noSuchTool', 'arguments' => (object) []]);
        $this->assertSame(-32602, $r['json']['error']['code']);
    }

    /**
     * Scope rule of the shared path: read tools for any token, every other tool needs write (or admin).
     */
    public function test_scope_rule(): void {
        $this->assertTrue(tool_gateway::scope_allows('read', 'read'));
        $this->assertFalse(tool_gateway::scope_allows('write', 'read'));
        $this->assertFalse(tool_gateway::scope_allows('delete', 'read'));
        $this->assertTrue(tool_gateway::scope_allows('delete', 'read write'));
    }

    /**
     * RFC 8707 resource and the Origin guard.
     */
    public function test_resource_and_origin(): void {
        $this->resetAfterTest();
        $this->assertTrue(mcp_metadata::resource_allowed(''));
        $this->assertTrue(mcp_metadata::resource_allowed(mcp_metadata::endpoint_url()));
        $this->assertTrue(mcp_metadata::resource_allowed(mcp_metadata::endpoint_url() . '/'));
        $this->assertFalse(mcp_metadata::resource_allowed('https://evil.example/mcp'));
        $this->assertTrue(mcp_metadata::origin_allowed(mcp_metadata::site_origin()));
        $this->assertFalse(mcp_metadata::origin_allowed('https://evil.example'));
        $as = mcp_metadata::authorization_server();
        $this->assertSame(['S256'], $as['code_challenge_methods_supported']);
        $this->assertArrayNotHasKey('registration_endpoint', $as);
    }

    /**
     * CIMD: URL rules and document validation (no fetch).
     */
    public function test_cimd_rules(): void {
        $this->assertTrue(cimd::is_url('https://claude.ai/oauth/claude-code-client-metadata'));
        $this->assertFalse(cimd::is_url('http://claude.ai/client.json'));
        $this->assertFalse(cimd::is_url('https://claude.ai/'));
        $this->assertFalse(cimd::is_url('https://claude.ai/a/../b'));
        $this->assertStringStartsWith('cimd-', cimd::token_client_id('https://claude.ai/c.json'));
        $url = 'https://a.example/c.json';
        $this->assertFalse(cimd::validate_document($url, ['client_id' => 'https://b.example/c.json', 'client_name' => 'x',
            'redirect_uris' => ['https://a.example/cb']])['ok']);
        $this->assertFalse(cimd::validate_document($url, ['client_id' => $url, 'client_name' => 'x',
            'redirect_uris' => ['http://a.example/cb']])['ok']);
        $this->assertTrue(cimd::validate_document($url, ['client_id' => $url, 'client_name' => 'x',
            'redirect_uris' => ['http://127.0.0.1/cb']])['ok']);
        $this->assertFalse(cimd::fetch('https://127.0.0.1/c.json')['ok']);
    }

    /**
     * Approved apps: create with a secret (only its hash stored), client authentication, delete.
     */
    public function test_approved_apps(): void {
        global $DB;
        $this->resetAfterTest();
        $app = approved_apps::create('n8n', ['https://n8n.example/rest/oauth2-credential/callback'], ['read', 'write'], true, 2);
        $this->assertTrue(approved_apps::is_app_id($app['client_id']));
        $this->assertSame(
            hash('sha256', $app['client_secret']),
            $DB->get_field('local_aiconnect_clients', 'secret_hash', ['client_id' => $app['client_id']])
        );
        $this->assertNotNull(approved_apps::client_auth_error($app['client_id'], ''));
        $this->assertNotNull(approved_apps::client_auth_error($app['client_id'], 'wrong'));
        $this->assertNull(approved_apps::client_auth_error($app['client_id'], $app['client_secret']));
        $this->assertNull(approved_apps::client_auth_error('claude', ''));
        $this->assertArrayHasKey('error', approved_apps::create('x', ['http://n8n.example/cb'], ['read'], false, 2));
        $this->assertSame(0, approved_apps::delete($app['client_id']));
        $this->assertFalse($DB->record_exists('local_aiconnect_clients', ['client_id' => $app['client_id']]));
        $this->assertSame(-1, approved_apps::delete($app['client_id']));
    }
}
