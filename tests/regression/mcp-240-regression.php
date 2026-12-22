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
 * Regression of the native MCP endpoint + Approved apps (2.4.0).
 *
 * Mirrors tests/regression/mcp-1140-regression.php of the Drupal module and the XenForo / WordPress MCP suites:
 * transport (initialize, server/discover, tools/list, tools/call, notifications, GET 405, batch, header mismatch,
 * unsupported version, unknown method / tool, foreign Origin), auth (401 + resource_metadata, invalid_token, ?token=
 * ignored, PRM / AS metadata, read-only token step-up), confirmation (pending result, MRTR input_required,
 * accept-retry never runs, tampered / foreign state refused, the fixture tool never ran), audit rows channel mcp /
 * rest, OAuth (resource → invalid_target, iss on the redirect, CIMD refusals before sign-in), Approved apps (secret
 * shown once, Basic / post client auth, refresh with the client in the Basic header only, wrong secret 401,
 * delete → 401).
 *
 * Real Bearer tokens, real HTTP calls, a real Moodle login for the consent page, throw-away users / role / app and the
 * throw-away tool plugin local_aicv2qa (destructive tools whose side effect is a counter). Never the admin.
 *
 * Run: tests/regression/run-mcp-240.sh <moodle dirroot> <site url>. Exit code 0 = every check passed.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// The Moodle root comes from the command line, so config.php can only be included after parsing it.
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState
$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(root|base)=(.+)$/', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    }
}
if (empty($opts['root']) || empty($opts['base'])) {
    fwrite(STDERR, "usage: php mcp-240-regression.php --root=<moodle dirroot> --base=<site url>\n");
    exit(2);
}
require($opts['root'] . '/config.php');
require_once($CFG->dirroot . '/user/lib.php');

use local_aiconnect\local\approved_apps;
use local_aiconnect\local\cimd;

$base = rtrim($opts['base'], '/');
$plugin = $base . '/local/aiconnect';
$mcpurl = $plugin . '/mcp.php';
$prmurl = $mcpurl . '/.well-known/oauth-protected-resource';
$issuer = $plugin . '/oauth.php';
$bp = parse_url($base);
$siteorigin = $bp['scheme'] . '://' . $bp['host'] . (empty($bp['port']) ? '' : ':' . $bp['port']);
$tag = 'aimcp' . substr(bin2hex(random_bytes(4)), 0, 6);
$res = ['pass' => 0, 'fail' => 0];
$made = ['users' => [], 'roles' => [], 'apps' => []];

$check = static function (string $label, bool $ok, $extra = null) use (&$res): void {
    $res[$ok ? 'pass' : 'fail']++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label
        . ($ok || $extra === null ? '' : ' -> ' . substr(is_string($extra) ? $extra : json_encode(
            $extra,
            JSON_UNESCAPED_SLASHES
        ), 0, 400)) . "\n";
};
$settingnames = ['ratelimit_minute', 'ratelimit_hour', 'public_base_url', 'mcp_enabled', 'mcp_cimd_enabled', 'mcp_origins'];
$saved = [];
foreach ($settingnames as $n) {
    $saved[$n] = get_config('local_aiconnect', $n);
}
set_config('ratelimit_minute', 5000, 'local_aiconnect');
set_config('ratelimit_hour', 50000, 'local_aiconnect');
set_config('public_base_url', '', 'local_aiconnect');
set_config('mcp_enabled', 1, 'local_aiconnect');
set_config('mcp_cimd_enabled', 1, 'local_aiconnect');
set_config('mcp_origins', '', 'local_aiconnect');

$http = static function (string $method, string $url, array $headers = [], ?string $body = null, ?string $jar = null): array {
    $lines = [];
    foreach ($headers as $k => $v) {
        $lines[] = $k . ': ' . $v;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $lines, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 90]);
    if ($jar !== null) {
        curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $h = [];
    foreach (explode("\r\n", substr($raw, 0, $hs)) as $line) {
        if (strpos($line, ':') !== false) {
            [$k, $v] = explode(':', $line, 2);
            $h[strtolower(trim($k))] = trim($v);
        }
    }
    $text = substr($raw, $hs);
    $json = json_decode($text, true);
    return ['code' => $code, 'h' => $h, 'json' => is_array($json) ? $json : [], 'text' => $text];
};
$rpc = static function (?string $tok, string $method, array $params = [], array $extra = []) use ($http, $mcpurl): array {
    $h = $extra + ['Content-Type' => 'application/json', 'MCP-Protocol-Version' => '2025-06-18'];
    if ($tok !== null) {
        $h['Authorization'] = 'Bearer ' . $tok;
    }
    return $http('POST', $mcpurl, $h, json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method,
        'params' => (object) $params]));
};
$modern = static function (
    string $tok,
    string $method,
    array $params = [],
    array $caps = [],
    array $hdr = []
) use (
    $http,
    $mcpurl
): array {
    $params['_meta'] = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => (object) $caps];
    $h = $hdr + ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $tok,
        'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method];
    if ($method === 'tools/call' && !isset($hdr['Mcp-Name'])) {
        $h['Mcp-Name'] = (string) ($params['name'] ?? '');
    }
    return $http('POST', $mcpurl, $h, json_encode(['jsonrpc' => '2.0', 'id' => 'm1', 'method' => $method, 'params' => $params]));
};
$rest = static function (string $tok, string $tool, array $args) use ($http, $plugin): array {
    return $http(
        'POST',
        $plugin . '/v1/tools/' . $tool,
        ['Authorization' => 'Bearer ' . $tok, 'Content-Type' => 'application/json'],
        json_encode((object) $args)
    );
};
$token = static function (int $userid, string $scope, string $client = 'claude'): string {
    global $DB;
    $t = 'mcp_' . bin2hex(random_bytes(32));
    $DB->insert_record('local_aiconnect_tokens', (object) ['token' => $t, 'tokentype' => 'access', 'client_id' => $client,
        'userid' => $userid, 'scope' => $scope, 'expiry' => time() + 7200, 'revoked' => 0, 'timecreated' => time()]);
    return $t;
};
$audit = static function (string $id) {
    global $DB;
    return $id === '' ? null : $DB->get_record('local_aiconnect_audit', ['audit_id' => $id]);
};
$runs = static function (): int {
    global $DB;
    return (int) $DB->get_field('config_plugins', 'value', ['plugin' => 'local_aicv2qa', 'name' => 'runs_deleteThing']);
};
$b64u = static fn(string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
// Moodle sets arg_separator.output to "&amp;": every query / form body is built with an explicit "&".
$qs = static fn(array $a): string => http_build_query($a, '', '&');

echo "AI Connect for Moodle — MCP endpoint regression against {$base} (tag {$tag})\n";
try {
    $syscontext = context_system::instance();
    $roleid = create_role('MCP regression ' . $tag, $tag . 'role', 'MCP regression');
    $made['roles'][] = $roleid;
    assign_capability('local/aiconnect:use', CAP_ALLOW, $roleid, $syscontext->id, true);
    $pw = 'Pw-' . bin2hex(random_bytes(6)) . '!A1';
    $mkuser = static function (string $suffix) use ($tag, $pw, $roleid, $syscontext, &$made): array {
        $id = (int) user_create_user((object) ['username' => $tag . $suffix, 'password' => $pw, 'firstname' => 'Reg',
            'lastname' => $tag . $suffix, 'email' => $tag . $suffix . '@example.invalid', 'auth' => 'manual', 'confirmed' => 1,
            'mnethostid' => $GLOBALS['CFG']->mnet_localhost_id, 'lang' => 'en'], true, false);
        role_assign($roleid, $id, $syscontext->id);
        $made['users'][] = $id;
        return ['id' => $id, 'username' => $tag . $suffix];
    };
    $u = $mkuser('member');
    $other = $mkuser('other');
    accesslib_clear_all_caches(true);
    $check('test user is not the admin', !is_siteadmin($u['id']) && $u['id'] > 2);
    $full = $token($u['id'], 'read write');
    $read = $token($u['id'], 'read');

    // Auth + discovery.
    $r = $rpc(null, 'initialize', ['protocolVersion' => '2025-06-18']);
    $wa = $r['h']['www-authenticate'] ?? '';
    $check(
        'no token → 401 + resource_metadata + scope',
        $r['code'] === 401
        && strpos($wa, 'resource_metadata="' . $prmurl . '"') !== false && strpos($wa, 'scope="read write"') !== false,
        $r['code'] . ' ' . $wa
    );
    $r = $rpc('mcp_bogus_' . bin2hex(random_bytes(6)), 'tools/list');
    $check('bogus token → 401 invalid_token', $r['code'] === 401 && strpos(
        $r['h']['www-authenticate'] ?? '',
        'invalid_token'
    ) !== false, $r['code']);
    $r = $http(
        'POST',
        $mcpurl . '?token=' . rawurlencode($full),
        ['Content-Type' => 'application/json'],
        json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
    );
    $check('?token= is never read → 401', $r['code'] === 401, $r['code']);
    $r = $http('GET', $prmurl);
    $check('PRM: resource = MCP URL, issuer, header only', $r['code'] === 200 && ($r['json']['resource'] ?? '') === $mcpurl
        && ($r['json']['authorization_servers'][0] ?? '') === $issuer
            && ($r['json']['bearer_methods_supported'] ?? null) === ['header'], $r['text']);
    foreach (['oauth-authorization-server', 'openid-configuration'] as $doc) {
        $r = $http('GET', $issuer . '/.well-known/' . $doc);
        $j = $r['json'];
        $check("AS metadata ({$doc}): issuer, S256 only, no DCR, iss, revocation, CIMD, client_secret_basic", $r['code'] === 200
            && ($j['issuer'] ?? '') === $issuer && ($j['code_challenge_methods_supported'] ?? null) === ['S256']
            && !array_key_exists('registration_endpoint', $j) && !empty($j['authorization_response_iss_parameter_supported'])
            && !empty($j['revocation_endpoint']) && ($j['client_id_metadata_document_supported'] ?? null) === true
            && in_array('client_secret_basic', $j['token_endpoint_auth_methods_supported'] ?? [], true), $r['text']);
    }
    $r = $http('GET', $plugin . '/manifest.php');
    $check('manifest has the mcp block', ($r['json']['mcp']['endpoint'] ?? '') === $mcpurl, $r['json']['mcp'] ?? null);

    // Transport.
    $r = $rpc($full, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) []]);
    $check('initialize (legacy) → version echoed, instructions', $r['code'] === 200
        && ($r['json']['result']['protocolVersion'] ?? '') === '2025-06-18'
        && strpos($r['json']['result']['instructions'] ?? '', 'pending_confirmation') !== false, $r['text']);
    $check('no Mcp-Session-Id', !isset($r['h']['mcp-session-id']));
    $r = $modern($full, 'server/discover');
    $check('server/discover (modern) → supportedVersions, resultType, serverInfo', $r['code'] === 200
        && in_array('2026-07-28', $r['json']['result']['supportedVersions'] ?? [], true)
        && ($r['json']['result']['resultType'] ?? '') === 'complete'
        && isset($r['json']['result']['_meta']['io.modelcontextprotocol/serverInfo']), $r['text']);
    $r = $http(
        'POST',
        $mcpurl,
        ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $full],
        json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])
    );
    $check('notification → 202 empty', $r['code'] === 202 && $r['text'] === '', $r['code']);
    $r = $http('GET', $mcpurl, ['Authorization' => 'Bearer ' . $full]);
    $check('GET → 405 Allow: POST', $r['code'] === 405 && stripos($r['h']['allow'] ?? '', 'POST') !== false, $r['code']);
    $r = $http(
        'POST',
        $mcpurl,
        ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $full],
        json_encode([['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']])
    );
    $check('batch → 400 -32600', $r['code'] === 400 && ($r['json']['error']['code'] ?? 0) === -32600, $r['text']);
    $r = $http('POST', $mcpurl, ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $full], '{not json');
    $check('parse error → 400 -32700', $r['code'] === 400 && ($r['json']['error']['code'] ?? 0) === -32700, $r['text']);
    $r = $modern($full, 'tools/list', [], [], ['Mcp-Method' => 'tools/call']);
    $check('Mcp-Method mismatch → 400 -32020', $r['code'] === 400 && ($r['json']['error']['code'] ?? 0) === -32020, $r['text']);
    $r = $http('POST', $mcpurl, ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $full,
        'MCP-Protocol-Version' => '2030-01-01', 'Mcp-Method' => 'tools/list'], json_encode(['jsonrpc' => '2.0', 'id' => 1,
        'method' => 'tools/list', 'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2030-01-01']]]));
    $check('unsupported version → 400 -32022', $r['code'] === 400 && ($r['json']['error']['code'] ?? 0) === -32022, $r['text']);
    $r = $modern($full, 'resources/list');
    $check('unknown method (modern) → 404 -32601', $r['code'] === 404 && ($r['json']['error']['code'] ?? 0) === -32601, $r['text']);
    $r = $rpc($full, 'tools/list', [], ['Origin' => 'https://evil.example']);
    $check('foreign Origin → 403', $r['code'] === 403, $r['code']);
    $r = $rpc($full, 'tools/list', [], ['Origin' => $siteorigin]);
    $check(
        'own Origin → 200 + CORS',
        $r['code'] === 200 && ($r['h']['access-control-allow-origin'] ?? '') === $siteorigin,
        $r['code']
    );

    // Tools.
    $r = $rpc($full, 'tools/list');
    $tools = $r['json']['result']['tools'] ?? [];
    $names = array_column($tools, 'name');
    $sorted = $names;
    sort($sorted, SORT_STRING);
    $man = array_column($http('GET', $plugin . '/manifest.php')['json']['tools'] ?? [], 'name');
    $check('tools/list: sorted, ⊆ manifest, has the fixture tool', count($tools) > 5 && $names === $sorted
        && !array_diff($names, $man) && in_array('aicv2.deleteThing', $names, true), count($tools) . ' tools');
    $del = null;
    foreach ($tools as $t) {
        if ($t['name'] === 'aicv2.deleteThing') {
            $del = $t;
        }
    }
    $check('gated tool: destructiveHint, confirmation meta, confirmation_id in schema', $del
        && $del['annotations']['destructiveHint'] === true && ($del['_meta']['ai.goldnat/confirmation'] ?? '') !== ''
        && isset($del['inputSchema']['properties']['confirmation_id']), $del['_meta'] ?? null);
    $r = $rpc($read, 'tools/list');
    $beyond = array_filter($r['json']['result']['tools'] ?? [], fn($t) => ($t['_meta']['ai.goldnat/scope'] ?? '') !== 'read');
    $check('read-only token → only read tools', !empty($r['json']['result']['tools']) && !$beyond, count($beyond));
    $runs0 = $runs();
    $args = ['thingid' => random_int(100000, 900000)];
    $r = $rpc($read, 'tools/call', ['name' => 'aicv2.deleteThing', 'arguments' => $args]);
    $rr = $rest($read, 'aicv2.deleteThing', $args);
    $check(
        'read-only token → write tool: MCP 403 insufficient_scope step-up, REST 403',
        $r['code'] === 403
        && strpos($r['h']['www-authenticate'] ?? '', 'insufficient_scope') !== false && $rr['code'] === 403,
        $r['code'] . ' / ' . $rr['code']
    );
    $r = $rpc($full, 'tools/call', ['name' => 'moodle.noSuchTool', 'arguments' => (object) []]);
    $check('unknown tool → -32602', ($r['json']['error']['code'] ?? 0) === -32602, $r['text']);
    $readtool = 'moodle.getUserProfile';
    $r = $rpc($full, 'tools/call', ['name' => $readtool, 'arguments' => (object) []]);
    $aid = (string) ($r['json']['result']['_meta']['ai.goldnat/auditId'] ?? '');
    $row = $audit($aid);
    $check(
        "read call ({$readtool}) → result, auditId = X-Servio-Audit-Id, audit row mcp / allowed",
        ($r['json']['result']['isError'] ?? true) === false && $aid !== '' && $aid === ($r['h']['x-servio-audit-id'] ?? '')
        && $row && $row->channel === 'mcp' && $row->outcome === 'allowed' && (int) $row->user_id === $u['id'],
        $r['text']
    );
    $rr = $rest($full, $readtool, []);
    $row = $audit((string) ($rr['h']['x-servio-audit-id'] ?? ''));
    $check('same read on REST → audit row channel rest', $rr['code'] === 200 && $row && $row->channel === 'rest', $rr['code']);

    // Confirmation: never executed from MCP.
    $r = $rpc($full, 'tools/call', ['name' => 'aicv2.deleteThing', 'arguments' => $args]);
    $res0 = $r['json']['result'] ?? [];
    $cid = (string) ($res0['structuredContent']['confirmation_id'] ?? '');
    $row = $audit((string) ($res0['_meta']['ai.goldnat/auditId'] ?? ''));
    $check(
        'gated tool → pending result, isError false, confirm_url on the site, audit pending / mcp',
        ($res0['isError'] ?? true) === false && ($res0['structuredContent']['status'] ?? '') === 'pending_confirmation'
        && preg_match('/^conf_[a-z0-9]{32}$/', $cid) && strpos($res0['structuredContent']['confirm_url'] ?? '', $base) === 0
        && $row && $row->outcome === 'pending' && $row->channel === 'mcp',
        $r['text']
    );
    $r = $rpc($full, 'tools/call', ['name' => 'aicv2.deleteThing', 'arguments' => $args + ['confirm' => true]]);
    $check(
        'agent confirm:true → still pending',
        ($r['json']['result']['structuredContent']['status'] ?? '') === 'pending_confirmation',
        $r['text']
    );
    $r = $rpc($full, 'tools/call', ['name' => 'aicv2.deleteThing', 'arguments' => $args + ['confirmation_id' => $cid]]);
    $check(
        're-call with confirmation_id → still pending',
        ($r['json']['result']['structuredContent']['status'] ?? '') === 'pending_confirmation',
        $r['text']
    );
    $r = $modern(
        $full,
        'tools/call',
        ['name' => 'aicv2.deleteThing', 'arguments' => $args],
        ['elicitation' => ['url' => (object) []]]
    );
    $state = (string) ($r['json']['result']['requestState'] ?? '');
    $check(
        'modern + elicitation.url → input_required URL elicitation',
        ($r['json']['result']['resultType'] ?? '') === 'input_required'
        && ($r['json']['result']['inputRequests']['goldnat_confirm']['params']['mode'] ?? '') === 'url' && $state !== '',
        $r['text']
    );
    $retry = static function (
        string $st,
        ?array $a = null,
        ?string $tok = null,
        string $action = 'accept'
    ) use (
        $modern,
        $full,
        $args
): array {
        return $modern($tok ?? $full, 'tools/call', ['name' => 'aicv2.deleteThing', 'arguments' => $a ?? $args,
            'requestState' => $st,
            'inputResponses' => ['goldnat_confirm' => ['action' => $action]]], ['elicitation' => ['url' => (object) []]]);
    };
    $r = $retry($state);
    $check(
        'accept-retry before the user confirmed → input_required again',
        ($r['json']['result']['resultType'] ?? '') === 'input_required',
        $r['text']
    );
    $r = $retry($state, null, null, 'decline');
    $check('decline → not-done tool result', ($r['json']['result']['isError'] ?? true) === false
        && strpos($r['json']['result']['content'][0]['text'] ?? '', 'Not done') === 0, $r['text']);
    $bad = substr($state, 0, -2) . (substr($state, -2) === 'AA' ? 'BB' : 'AA');
    $r = $retry($bad);
    $check('tampered requestState → -32602', ($r['json']['error']['code'] ?? 0) === -32602, $r['text']);
    $r = $retry($state, ['thingid' => $args['thingid'] + 1]);
    $check('requestState with other arguments → -32602', ($r['json']['error']['code'] ?? 0) === -32602, $r['text']);
    $r = $retry($state, null, $token($other['id'], 'read write'));
    $check('requestState of another user → -32602', ($r['json']['error']['code'] ?? 0) === -32602, $r['text']);
    $check('the destructive fixture tool never ran', $runs() === $runs0, $runs() . ' vs ' . $runs0);

    // OAuth: refusals before sign-in.
    $verifier = $b64u(random_bytes(48));
    $challenge = $b64u(hash('sha256', $verifier, true));
    $authz = static function (array $p, ?string $jar = null) use ($http, $issuer, $qs): array {
        return $http('GET', $issuer . '/authorize?' . $qs($p + ['response_type' => 'code', 'state' => 'st1',
            'scope' => 'read']), [], null, $jar);
    };
    $r = $authz(['client_id' => 'claude', 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256', 'resource' => 'https://evil.example/mcp']);
    $check('foreign resource → 400 invalid_target, no redirect', $r['code'] === 400 && empty($r['h']['location'])
        && ($r['json']['error'] ?? '') === 'invalid_target', $r['code'] . ' ' . substr($r['text'], 0, 160));
    foreach (
        ['CIMD on a private address' => 'https://127.0.0.1/c/client.json', 'CIMD over http' => 'http://example.invalid/client.json',
            'CIMD that cannot be read' => 'https://mcp-regression.invalid/client.json'] as $label => $url
    ) {
        $r = $authz(['client_id' => $url, 'redirect_uri' => 'https://example.invalid/cb', 'code_challenge' => $challenge,
            'code_challenge_method' => 'S256']);
        $check($label . ' → 400 invalid_client, no redirect', $r['code'] === 400 && empty($r['h']['location'])
            && ($r['json']['error'] ?? '') === 'invalid_client', $r['code'] . ' ' . substr($r['text'], 0, 160));
    }
    $check('CIMD document validation: client_id must equal the URL', !cimd::validate_document(
        'https://a.example/c.json',
        ['client_id' => 'https://b.example/c.json', 'client_name' => 'x', 'redirect_uris' => ['https://a.example/cb']]
    )['ok']);
    $r = $authz(['client_id' => 'claude', 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
        'code_challenge' => str_repeat('p', 50), 'code_challenge_method' => 'plain']);
    $check('PKCE plain → 400, no redirect', $r['code'] === 400 && empty($r['h']['location'])
        && strpos($r['text'], 'S256') !== false, $r['code'] . ' ' . substr($r['text'], 0, 160));

    // Approved app: real consent → code with iss → token with Basic → refresh → delete.
    $cb = 'http://localhost:5678/rest/oauth2-credential/callback';
    $app = approved_apps::create($tag . ' n8n', [$cb], ['read', 'write'], true, 0);
    $made['apps'][] = $app['client_id'];
    $check('app created: app- id + secret, only the hash stored', approved_apps::is_app_id($app['client_id'])
        && strpos($app['client_secret'], 'mcs_') === 0
        && $DB->get_field('local_aiconnect_clients', 'secret_hash', ['client_id' => $app['client_id']]) === hash(
            'sha256',
            $app['client_secret']
        ));
    $man = $http('GET', $plugin . '/manifest.php')['json'];
    $check('approved app not in the public manifest', !isset($man['auth']['registered_clients'][$app['client_id']]));
    $r = $authz(['client_id' => $app['client_id'], 'redirect_uri' => $cb, 'code_challenge' => $challenge,
        'code_challenge_method' => 'S256', 'scope' => 'read write delete']);
    $check('app asks for a level it was not given → 400 invalid_scope', $r['code'] === 400
        && ($r['json']['error'] ?? '') === 'invalid_scope', $r['code'] . ' ' . substr($r['text'], 0, 160));
    $jar = make_request_directory() . '/jar';
    $page = $http('GET', $base . '/login/index.php', [], null, $jar);
    preg_match('/name="logintoken" value="([^"]+)"/', $page['text'], $m);
    $http(
        'POST',
        $base . '/login/index.php',
        ['Content-Type' => 'application/x-www-form-urlencoded'],
        $qs(['username' => $u['username'], 'password' => $pw, 'logintoken' => $m[1] ?? '']),
        $jar
    );
    $q = ['client_id' => $app['client_id'], 'redirect_uri' => $cb, 'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'scope' => 'read write offline_access', 'resource' => $mcpurl, 'state' => 'n8n-state', 'response_type' => 'code'];
    $page = $http('GET', $issuer . '/authorize?' . $qs($q), [], null, $jar);
    preg_match('/name="sesskey" value="([^"]+)"/', $page['text'], $sk);
    $check(
        'consent page for the signed-in user (resource = MCP URL, offline_access ignored)',
        $page['code'] === 200 && !empty($sk[1]),
        $page['code'] . ' ' . substr(strip_tags($page['text']), 0, 160)
    );
    $post = ['sesskey' => $sk[1] ?? '', 'client_id' => $app['client_id'], 'code_challenge' => $challenge,
        'code_challenge_method' => 'S256', 'redirect_uri' => $cb, 'scope' => 'read write', 'state' => 'n8n-state',
            'approved' => 'true'];
    $r = $http(
        'POST',
        $issuer . '?action=authorize',
        ['Content-Type' => 'application/x-www-form-urlencoded'],
        $qs($post),
        $jar
    );
    $loc = $r['h']['location'] ?? '';
    parse_str((string) parse_url($loc, PHP_URL_QUERY), $lq);
    $check(
        'approve → redirect to the callback with code, state and iss (RFC 9207)',
        $r['code'] >= 300 && $r['code'] < 400
        && strpos($loc, $cb . '?') === 0 && !empty($lq['code']) && ($lq['state'] ?? '') === 'n8n-state'
            && ($lq['iss'] ?? '') === $issuer,
        $r['code'] . ' ' . $loc
    );
    $form = ['Content-Type' => 'application/x-www-form-urlencoded'];
    $basic = 'Basic ' . base64_encode(rawurlencode($app['client_id']) . ':' . rawurlencode($app['client_secret']));
    $codereq = ['grant_type' => 'authorization_code', 'code' => $lq['code'] ?? '', 'code_verifier' => $verifier,
        'redirect_uri' => $cb];
    $r = $http('POST', $issuer, $form, $qs($codereq + ['client_id' => $app['client_id']]));
    $check(
        'code exchange without the secret → 401 invalid_client + WWW-Authenticate Basic',
        $r['code'] === 401
        && ($r['json']['error'] ?? '') === 'invalid_client' && stripos($r['h']['www-authenticate'] ?? '', 'Basic') === 0,
        $r['text']
    );
    $r = $http('POST', $issuer, $form + ['Authorization' => 'Basic ' . base64_encode($app['client_id'] . ':wrong')], $qs($codereq));
    $check('wrong secret → 401 invalid_client', $r['code'] === 401 && ($r['json']['error'] ?? '') === 'invalid_client', $r['text']);
    $r = $http('POST', $issuer, $form + ['Authorization' => $basic], $qs($codereq + ['resource' => 'https://evil.example/mcp']));
    $check('token request with a foreign resource → 400 invalid_target', $r['code'] === 400
        && ($r['json']['error'] ?? '') === 'invalid_target', $r['text']);
    $r = $http('POST', $issuer, $form + ['Authorization' => $basic], $qs($codereq + ['resource' => $mcpurl]));
    $tok = $r['json'];
    $check('code exchange with client_secret_basic → tokens, no-store', $r['code'] === 200 && !empty($tok['access_token'])
        && !empty($tok['refresh_token']) && ($tok['scope'] ?? '') === 'read write' && stripos(
            $r['h']['cache-control'] ?? '',
            'no-store'
        ) !== false, $r['text']);
    $r = $rpc($tok['access_token'] ?? '', 'tools/call', ['name' => $readtool, 'arguments' => (object) []]);
    $row = $audit((string) ($r['json']['result']['_meta']['ai.goldnat/auditId'] ?? ''));
    $check(
        'app token works on MCP as the approving user; audit client = the app',
        ($r['json']['result']['isError'] ?? true) === false
        && $row && (int) $row->user_id === $u['id'] && $row->client_id === $app['client_id'],
        $r['text']
    );
    $r = $http('POST', $issuer, $form, $qs(['grant_type' => 'refresh_token', 'refresh_token' => $tok['refresh_token'] ?? '',
        'client_id' => $app['client_id']]));
    $check('refresh without the secret → 401', $r['code'] === 401, $r['text']);
    $r = $http('POST', $issuer, $form + ['Authorization' => $basic], $qs(['grant_type' => 'refresh_token',
        'refresh_token' => $tok['refresh_token'] ?? '']));
    $tok2 = $r['json'];
    $check('refresh with the client only in the Basic header → new tokens', $r['code'] === 200 && !empty($tok2['access_token'])
        && ($tok2['access_token'] ?? '') !== ($tok['access_token'] ?? ''), $r['text']);
    $r = $http('POST', $issuer, $form, $qs(['grant_type' => 'refresh_token', 'refresh_token' => $tok2['refresh_token'] ?? '',
        'client_id' => $app['client_id'], 'client_secret' => $app['client_secret']]));
    $tok3 = $r['json'];
    $check('refresh with client_secret_post → new tokens', $r['code'] === 200 && !empty($tok3['access_token']), $r['text']);
    $r = $authz(['client_id' => $app['client_id'], 'redirect_uri' => 'http://localhost:5678/other', 'code_challenge' => $challenge,
        'code_challenge_method' => 'S256']);
    $check('unregistered callback for the app → 400, no redirect', $r['code'] === 400 && empty($r['h']['location'])
        && strpos($r['text'], 'not registered') !== false, $r['code'] . ' ' . substr($r['text'], 0, 160));
    $n = approved_apps::delete($app['client_id']);
    $r = $rpc($tok3['access_token'] ?? '', 'tools/list');
    $check('delete app → its live tokens stop (401)', $n >= 1 && $r['code'] === 401, $n . ' / ' . $r['code']);
    $r = $http('POST', $issuer, $form + ['Authorization' => $basic], $qs(['grant_type' => 'refresh_token',
        'refresh_token' => $tok3['refresh_token'] ?? '']));
    $check('deleted app cannot refresh', $r['code'] >= 400, $r['code']);
} catch (\Throwable $e) {
    echo 'ABORTED: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    $res['fail']++;
} finally {
    foreach ($settingnames as $n) {
        if ($saved[$n] === false) {
            unset_config($n, 'local_aiconnect');
        } else {
            set_config($n, $saved[$n], 'local_aiconnect');
        }
    }
    foreach ($made['apps'] as $cid) {
        approved_apps::delete($cid);
    }
    if ($made['users']) {
        [$insql, $inparams] = $DB->get_in_or_equal($made['users']);
        foreach (['local_aiconnect_pending', 'local_aiconnect_conflog', 'local_aiconnect_tokens', 'local_aiconnect_codes'] as $t) {
            $DB->delete_records_select($t, "userid $insql", $inparams);
        }
        $DB->delete_records_select('local_aiconnect_audit', "user_id $insql", $inparams);
        $DB->delete_records_select('local_aiconnect_token_registry', "user_id $insql", $inparams);
        foreach ($made['users'] as $uid) {
            $user = $DB->get_record('user', ['id' => $uid]);
            if ($user && !$user->deleted) {
                delete_user($user);
            }
        }
    }
    foreach ($made['roles'] as $rid) {
        delete_role($rid);
    }
    unset_config('runs_deleteThing', 'local_aicv2qa');
    echo "RESULT: {$res['pass']} passed, {$res['fail']} failed\n";
}
exit($res['fail'] > 0 ? 1 : 0);
