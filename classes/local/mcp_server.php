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
 * Native remote MCP endpoint (servio-mcp-v1), 2.4.0.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\local;

use local_aiconnect\middleware\auth_middleware;
use local_aiconnect\module\module_registry;

/**
 * The MCP endpoint {plugin}/mcp.php (also reachable as /api/aiconnect-mcp where the site maps it).
 *
 * - Streamable HTTP, JSON responses only, stateless; dual-era: MCP 2026-07-28 (server/discover, per-request _meta,
 *   MCP-Protocol-Version / Mcp-Method / Mcp-Name validated) and the legacy initialize handshake (2025-11-25,
 *   2025-06-18, 2025-03-26). No sessions, no SSE.
 * - Bearer token from the Authorization header only (never ?token=); no or a bad token answers 401 with
 *   WWW-Authenticate resource_metadata (RFC 9728).
 * - tools/call runs {@see tool_gateway::call()} — exactly the path of the REST tool endpoint (token, user block, rate
 *   limit, scope, the confirmation gate, standing grants, the tool's own Moodle checks). The audit row says channel
 *   "mcp". Nothing here decides permissions on its own.
 * - A tool that needs the user's confirmation never runs from MCP: the 202 envelope becomes a tool result (or an MRTR
 *   URL elicitation to the site's AI actions page); the retry only asks the gate for the status.
 */
class mcp_server {
    /** @var string Current MCP revision. */
    public const MODERN_VERSION = '2026-07-28';
    /** @var string[] Legacy revisions answered through initialize. */
    public const LEGACY_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];
    /** @var int Largest request body. */
    public const MAX_BODY = 1048576;
    /** @var string _meta key of the protocol version. */
    public const META_VERSION = 'io.modelcontextprotocol/protocolVersion';
    /** @var string _meta key of the client capabilities. */
    public const META_CLIENT_CAPS = 'io.modelcontextprotocol/clientCapabilities';
    /** @var string _meta key of the server info. */
    public const META_SERVER_INFO = 'io.modelcontextprotocol/serverInfo';
    /** @var string _meta key of the audit id. */
    public const META_AUDIT_ID = 'ai.goldnat/auditId';
    /** @var string Key of the confirmation elicitation. */
    public const ELICIT_KEY = 'goldnat_confirm';
    /** @var string HMAC prefix of the request state. */
    public const STATE_HMAC_PREFIX = 'servio-mcp-state:';
    /** @var string Audit channel of every call made here (the REST path writes 'rest'). */
    public const AUDIT_CHANNEL = 'mcp';

    /** @var array Token of the current request (validate_bearer() result). */
    private array $auth = [];

    /** @var callable|null Makes the token owner the active user (from the NO_MOODLE_COOKIES entry script mcp.php). */
    private $actas;

    /**
     * Create the server.
     *
     * @param callable|null $actas Switch to the token owner (mcp.php passes \core\session\manager::set_user()).
     */
    public function __construct(?callable $actas = null) {
        $this->actas = $actas;
    }

    /**
     * Handle one HTTP request to the MCP endpoint.
     *
     * @param string $method  HTTP method.
     * @param array  $headers Request headers, lower-case names.
     * @param string $body    Raw request body.
     * @return array{status: int, headers: array, body: ?string}
     */
    public function handle(string $method, array $headers, string $body): array {
        $method = strtoupper($method);
        $origin = (string) ($headers['origin'] ?? '');
        $cors = [];
        if ($origin !== '' && mcp_metadata::origin_allowed($origin)) {
            $cors = [
                'Access-Control-Allow-Origin'   => rtrim($origin, '/'),
                'Vary'                          => 'Origin',
                'Access-Control-Expose-Headers' => 'WWW-Authenticate, X-Servio-Audit-Id, Retry-After',
            ];
        }

        if ($method !== 'POST') {
            return self::http(
                405,
                $cors + ['Allow' => 'POST'],
                self::rpc_error(null, -32000, 'Method not allowed: this MCP endpoint accepts POST only (no SSE stream).')
            );
        }
        if ($origin !== '' && !$cors) {
            return self::http(403, [], self::rpc_error(null, -32000, 'Origin not allowed.'));
        }
        if (!mcp_metadata::enabled()) {
            return self::http(404, $cors, self::rpc_error(null, -32601, 'The MCP endpoint is switched off on this site.'));
        }

        // Auth: the Authorization header only — ?token= is never read here.
        $auth = auth_middleware::validate_bearer((string) ($headers['authorization'] ?? ''));
        if (!$auth['ok']) {
            if ($auth['status'] === 401) {
                $challenge = 'Bearer resource_metadata="' . mcp_metadata::prm_url() . '", scope="'
                    . implode(' ', mcp_metadata::SCOPES) . '"';
                if (!empty($auth['token_sent'])) {
                    $challenge .= ', error="invalid_token"';
                }
                return self::http(401, $cors + ['WWW-Authenticate' => $challenge], self::rpc_error(
                    null,
                    -32000,
                    'Authorization required.'
                ));
            }
            return self::http(403, $cors, self::rpc_error(null, -32000, (string) $auth['message']));
        }
        $this->auth = $auth;

        if (strlen($body) > self::MAX_BODY) {
            return self::http(413, $cors, self::rpc_error(null, -32600, 'Request body too large.'));
        }
        $msg = json_decode($body, true);
        if (!is_array($msg)) {
            return self::http(400, $cors, self::rpc_error(null, -32700, 'Parse error.'));
        }
        if ($msg !== [] && array_values($msg) === $msg) {
            return self::http(400, $cors, self::rpc_error(null, -32600, 'Batch requests are not supported.'));
        }
        $id = (array_key_exists('id', $msg) && (is_string($msg['id']) || is_int($msg['id']))) ? $msg['id'] : null;

        if (!isset($msg['method'])) {
            if ($id !== null && (array_key_exists('result', $msg) || array_key_exists('error', $msg))) {
                return self::http(202, $cors, null);
            }
            return self::http(400, $cors, self::rpc_error($id, -32600, 'Invalid request.'));
        }
        if (!is_string($msg['method']) || (isset($msg['jsonrpc']) && $msg['jsonrpc'] !== '2.0')) {
            return self::http(400, $cors, self::rpc_error($id, -32600, 'Invalid request.'));
        }
        if (!array_key_exists('id', $msg)) {
            return self::http(202, $cors, null);
        }
        if ($id === null) {
            return self::http(400, $cors, self::rpc_error(null, -32600, 'Invalid request id.'));
        }

        $rpcmethod = $msg['method'];
        $params = (isset($msg['params']) && is_array($msg['params'])) ? $msg['params'] : [];
        $meta = (isset($params['_meta']) && is_array($params['_meta'])) ? $params['_meta'] : [];
        $hversion = trim((string) ($headers['mcp-protocol-version'] ?? ''));
        $modern = isset($meta[self::META_VERSION]) && $rpcmethod !== 'initialize';

        if ($modern) {
            $mversion = (string) $meta[self::META_VERSION];
            if ($hversion === '') {
                return self::http(400, $cors, self::rpc_error(
                    $id,
                    -32020,
                    'Header mismatch: the MCP-Protocol-Version header is required.'
                ));
            }
            if ($hversion !== $mversion) {
                return self::http(
                    400,
                    $cors,
                    self::rpc_error(
                        $id,
                        -32020,
                        'Header mismatch: MCP-Protocol-Version header does not match _meta protocolVersion.'
                    )
                );
            }
            if ($mversion !== self::MODERN_VERSION) {
                return self::http(400, $cors, self::unsupported_version($id, $mversion));
            }
            $hmethod = (string) ($headers['mcp-method'] ?? '');
            if ($hmethod !== $rpcmethod) {
                return self::http(400, $cors, self::rpc_error($id, -32020, $hmethod === ''
                    ? 'Header mismatch: the Mcp-Method header is required.'
                    : 'Header mismatch: Mcp-Method header does not match the body method.'));
            }
            if ($rpcmethod === 'tools/call') {
                $hname = self::decode_header_value((string) ($headers['mcp-name'] ?? ''));
                if ($hname === null || !isset($params['name']) || $hname !== (string) $params['name']) {
                    return self::http(
                        400,
                        $cors,
                        self::rpc_error($id, -32020, 'Header mismatch: Mcp-Name header is missing or does not match params.name.')
                    );
                }
            }
        } else if ($hversion !== '' && !in_array($hversion, self::LEGACY_VERSIONS, true) && $rpcmethod !== 'initialize') {
            return self::http(400, $cors, self::unsupported_version($id, $hversion));
        }

        $caps = (isset($meta[self::META_CLIENT_CAPS]) && is_array($meta[self::META_CLIENT_CAPS]))
            ? $meta[self::META_CLIENT_CAPS] : [];

        switch ($rpcmethod) {
            case 'initialize':
                $requested = isset($params['protocolVersion']) ? (string) $params['protocolVersion'] : '';
                return self::http(200, $cors, self::rpc_result($id, [
                    'protocolVersion' => in_array($requested, self::LEGACY_VERSIONS, true) ? $requested : self::LEGACY_VERSIONS[0],
                    'capabilities'    => self::capabilities(),
                    'serverInfo'      => self::server_info(),
                    'instructions'    => self::instructions(),
                ]));
            case 'server/discover':
                return self::http(200, $cors, self::rpc_result($id, $this->finish([
                    'supportedVersions' => array_merge([self::MODERN_VERSION], self::LEGACY_VERSIONS),
                    'capabilities'      => self::capabilities(),
                    'instructions'      => self::instructions(),
                    'ttlMs'             => 300000,
                    'cacheScope'        => 'private',
                ], $modern)));
            case 'ping':
                return self::http(200, $cors, self::rpc_result($id, $this->finish([], $modern)));
            case 'tools/list':
                $result = ['tools' => $this->list_tools()];
                if ($modern) {
                    $result['ttlMs'] = 60000;
                    $result['cacheScope'] = 'private';
                }
                return self::http(200, $cors, self::rpc_result($id, $this->finish($result, $modern)));
            case 'tools/call':
                return $this->call_tool($id, $params, $modern, $caps, $cors, $headers);
        }
        return self::http($modern ? 404 : 200, $cors, self::rpc_error($id, -32601, 'Method not found: ' . $rpcmethod));
    }

    /**
     * Tools this token may call now (the manifest's tools within the token's scopes), by name.
     *
     * @return array
     */
    public function list_tools(): array {
        $registry = new module_registry();
        $out = [];
        foreach ($registry->get_all_tools('read write') as $d) {
            $name = (string) ($d['name'] ?? '');
            $declared = $registry->get_tool_scope($name) ?? 'write';
            if ($name === '' || !tool_gateway::scope_allows($declared, (string) $this->auth['scope'])) {
                continue;
            }
            $out[$name] = self::tool_definition($d, $declared);
        }
        ksort($out, SORT_STRING);
        return array_values($out);
    }

    /**
     * MCP tool definition of a manifest tool.
     *
     * @param array  $d     Manifest tool.
     * @param string $declared Declared scope of the tool.
     * @return array
     */
    public static function tool_definition(array $d, string $declared): array {
        $read = $declared === 'read';
        // The scope a token needs: Moodle has read and write (write admits delete and admin tools as well).
        $scope = $read ? 'read' : 'write';
        $gated = !empty($d['confirmation']);
        $title = self::title_of((string) $d['name']);
        $annotations = [
            'title'           => $title,
            'readOnlyHint'    => $read,
            'destructiveHint' => !$read && ($gated || in_array($declared, ['delete', 'admin'], true)),
            'openWorldHint'   => false,
        ];
        if ($read) {
            $annotations['idempotentHint'] = true;
        }
        $meta = ['ai.goldnat/scope' => $scope];
        if ($gated) {
            $meta['ai.goldnat/confirmation'] = (string) $d['confirmation'];
            $meta['ai.goldnat/risk'] = (string) ($d['risk'] ?? 'destructive');
        }
        return [
            'name'        => (string) $d['name'],
            'title'       => $title,
            'description' => (string) ($d['description'] ?? ''),
            'inputSchema' => self::input_schema(is_array($d['input_schema'] ?? null) ? $d['input_schema'] : [], $gated),
            'annotations' => $annotations,
            '_meta'       => $meta,
        ];
    }

    /**
     * Human title of a tool name: "moodle.getCourses" → "Get courses".
     *
     * @param string $name Tool name.
     * @return string
     */
    public static function title_of(string $name): string {
        $short = strpos($name, '.') !== false ? substr($name, strpos($name, '.') + 1) : $name;
        return ucfirst(strtolower(trim((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|[_\-.]+/', ' ', $short))));
    }

    /**
     * MCP inputSchema: root type object, empty properties as {}, gated tools get confirmation_id / confirmation_new.
     *
     * @param array $schema Tool input schema.
     * @param bool  $gated  Needs the user's confirmation.
     * @return array
     */
    public static function input_schema(array $schema, bool $gated): array {
        $schema = self::schema_objects($schema);
        if (!isset($schema['type'])) {
            $schema['type'] = 'object';
        }
        if ($gated) {
            $props = (isset($schema['properties']) && is_array($schema['properties'])) ? $schema['properties'] : [];
            if (!isset($props['confirmation_id'])) {
                $props['confirmation_id'] = [
                    'type'        => 'string',
                    'pattern'     => '^conf_[a-z0-9]{32}$',
                    'description' => 'Only after the user says they confirmed on the site: the confirmation_id you got with'
                        . ' pending_confirmation. It reports the result; it never runs the action by itself.',
                ];
            }
            if (!isset($props['confirmation_new'])) {
                $props['confirmation_new'] = [
                    'type'        => 'boolean',
                    'description' => 'true only when the user explicitly asks to do the very same thing again.',
                ];
            }
            $schema['properties'] = $props;
        }
        if (isset($schema['properties']) && is_array($schema['properties']) && !$schema['properties']) {
            $schema['properties'] = new \stdClass();
        }
        return $schema;
    }

    /**
     * Empty property maps become JSON objects, recursively.
     *
     * @param mixed $node Schema node.
     * @return mixed
     */
    private static function schema_objects($node) {
        if (!is_array($node)) {
            return $node;
        }
        foreach ($node as $key => $value) {
            if (in_array($key, ['properties', 'patternProperties', '$defs', 'definitions'], true) && is_array($value)) {
                if (!$value) {
                    $node[$key] = new \stdClass();
                    continue;
                }
                foreach ($value as $prop => $sub) {
                    $value[$prop] = (is_array($sub) && !$sub) ? new \stdClass() : self::schema_objects($sub);
                }
                $node[$key] = $value;
            } else if (is_array($value) && !in_array($key, ['required', 'enum', 'type', 'examples', 'default', 'const'], true)) {
                $node[$key] = self::schema_objects($value);
            }
        }
        return $node;
    }

    /**
     * Tools/call through the shared executor.
     *
     * @param int|string $id      JSON-RPC id.
     * @param array      $params  Call params.
     * @param bool       $modern  Modern era.
     * @param array      $caps    Client capabilities.
     * @param array      $cors    CORS headers.
     * @param array      $headers Request headers.
     * @return array
     */
    private function call_tool($id, array $params, bool $modern, array $caps, array $cors, array $headers): array {
        $name = isset($params['name']) && is_string($params['name']) ? $params['name'] : '';
        if ($name === '') {
            return self::http(200, $cors, self::rpc_error($id, -32602, 'Missing tool name (params.name).'));
        }
        $args = $params['arguments'] ?? [];
        if (!is_array($args) || ($args !== [] && array_values($args) === $args)) {
            return self::http(200, $cors, self::rpc_error($id, -32602, 'params.arguments must be an object.'));
        }

        // MRTR retry of a confirmation: the state must be ours, this user's, this client's, this call's.
        $retry = false;
        $decision = '';
        $callargs = $args;
        if (array_key_exists('requestState', $params)) {
            $cid = $this->verify_state((string) $params['requestState'], $name, $args);
            if ($cid === '') {
                return self::http(200, $cors, self::rpc_error($id, -32602, 'Invalid or expired requestState.'));
            }
            $retry = true;
            // Asks the gate for the status of its own request: the re-submission path reports, it never runs by itself.
            $callargs['confirmation_id'] = $cid;
            $answer = $params['inputResponses'][self::ELICIT_KEY] ?? null;
            $decision = is_array($answer) && isset($answer['action']) ? (string) $answer['action'] : '';
        }

        $hdr = static function (string $name) use ($headers): string {
            return substr(trim((string) ($headers[strtolower($name)] ?? '')), 0, 512);
        };
        $res = tool_gateway::call($this->auth, $name, $callargs, self::AUDIT_CHANNEL, [
            'grant_token'      => $hdr(grant_policy::HEADER_GRANT),
            'confirm_secret'   => $hdr(grant_policy::HEADER_SECRET),
            'confirm_decision' => $hdr(grant_policy::HEADER_DECISION),
            'remember'         => $hdr(grant_policy::HEADER_REMEMBER),
        ], $this->actas);
        $out = $cors;
        $auditid = (string) $res['audit_id'];
        if ($auditid !== '') {
            $out['X-Servio-Audit-Id'] = $auditid;
        }
        foreach (grant_policy::take_response_headers() as $h => $v) {
            $out[$h] = str_replace(["\r", "\n"], '', (string) $v);
        }

        if ($res['status'] === 429) {
            return self::http(429, $out + ['Retry-After' => '60'], self::rpc_error($id, -32000, 'Rate limit exceeded', [
                'code' => 'rate_limited', 'retry_after' => 60, 'limit' => $res['body']['limit'] ?? null,
            ]));
        }
        if ($res['kind'] === 'success') {
            return self::http(200, $out, self::rpc_result($id, $this->finish(self::success_result(
                $res['result'],
                $auditid,
                $modern
            ), $modern)));
        }
        if ($res['kind'] === 'pending') {
            $envelope = $res['body'];
            $urlelicitation = $modern && isset($caps['elicitation']) && is_array($caps['elicitation'])
                && isset($caps['elicitation']['url']);
            if ($urlelicitation && !($retry && in_array($decision, ['decline', 'cancel'], true))) {
                return self::http(200, $out, self::rpc_result($id, $this->finish(
                    $this->input_required($name, $args, $envelope),
                    $modern
                )));
            }
            return self::http(200, $out, self::rpc_result($id, $this->finish(self::pending_result($envelope, $auditid, $retry
                ? $decision : ''), $modern)));
        }

        $code = (string) $res['error'];
        if ($code === 'tool_not_found') {
            return self::http(200, $out, self::rpc_error($id, -32602, 'Unknown tool: ' . $name));
        }
        if ($code === 'insufficient_scope') {
            // Step-up: the consent screen can grant this scope to this user.
            $required = 'write';
            $out['WWW-Authenticate'] = 'Bearer error="insufficient_scope", scope="' . $required . '", resource_metadata="'
                . mcp_metadata::prm_url() . '", error_description="This tool needs the ' . $required . ' permission"';
            return self::http(403, $out, self::rpc_error(
                $id,
                -32000,
                $res['message'] !== '' ? $res['message'] : 'insufficient_scope',
                ['code' => 'insufficient_scope']
            ));
        }
        return self::http(200, $out, self::rpc_result($id, $this->finish(
            self::error_result(
                $code,
                $res['message'] !== '' ? $res['message'] : 'Tool execution failed',
                (int) $res['status'],
                $auditid
            ),
            $modern
        )));
    }

    /**
     * Tool result of a successful call.
     *
     * @param mixed  $result  Tool result.
     * @param string $auditid Audit id.
     * @param bool   $modern  Modern era.
     * @return array
     */
    private static function success_result($result, string $auditid, bool $modern): array {
        $text = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $out = ['content' => [['type' => 'text', 'text' => $text === false ? '' : $text]], 'isError' => false];
        if (is_array($result) && $result && (array_values($result) !== $result || $modern)) {
            $out['structuredContent'] = $result;
        }
        if ($auditid !== '') {
            $out['_meta'] = [self::META_AUDIT_ID => $auditid];
        }
        return $out;
    }

    /**
     * Tool result of a failed / refused call.
     *
     * @param string $code    Error code.
     * @param string $message Message.
     * @param int    $status  HTTP status of the Servio answer.
     * @param string $auditid Audit id.
     * @return array
     */
    private static function error_result(string $code, string $message, int $status, string $auditid): array {
        $out = [
            'content'           => [['type' => 'text', 'text' => 'Error ' . $code . ': ' . $message]],
            'structuredContent' => ['error' => ['code' => $code, 'message' => $message, 'status' => $status]],
            'isError'           => true,
        ];
        if ($auditid !== '') {
            $out['_meta'] = [self::META_AUDIT_ID => $auditid];
        }
        return $out;
    }

    /**
     * Tool result of a call that waits for the user's confirmation.
     *
     * @param array  $envelope Servio 202 envelope.
     * @param string $auditid  Audit id.
     * @param string $decision MRTR answer of the client (decline / cancel).
     * @return array
     */
    private static function pending_result(array $envelope, string $auditid, string $decision = ''): array {
        unset($envelope['data']);
        $usertext = (string) ($envelope['user_message'] ?? $envelope['summary'] ?? '');
        $url = (string) ($envelope['confirm_url'] ?? '');
        $lead = in_array($decision, ['decline', 'cancel'], true)
            ? 'Not done. The user did not open the confirmation page. The request stays waiting there until it expires;'
                . ' nothing runs unless the user approves it on the site.'
            : 'NOT DONE YET — this action needs the user\'s own confirmation on the site.';
        $text = $lead . "\n\n"
            . 'For the user: ' . $usertext . "\n"
            . 'Confirmation page: ' . $url . "\n\n"
            . 'Instructions for you (the AI): show the user the sentence and the link above, and never say the action was done. '
            . 'After the user says they confirmed, call this tool again with the same arguments plus confirmation_id="'
            . (string) ($envelope['confirmation_id'] ?? '') . '" to get the result. Do not call it again on your own.';
        $out = ['content' => [['type' => 'text', 'text' => $text]], 'structuredContent' => $envelope, 'isError' => false];
        if ($auditid !== '') {
            $out['_meta'] = [self::META_AUDIT_ID => $auditid];
        }
        return $out;
    }

    /**
     * MRTR InputRequiredResult with a URL elicitation to the confirm page.
     *
     * @param string $tool     Tool name.
     * @param array  $args     Arguments of the call.
     * @param array  $envelope Servio 202 envelope.
     * @return array
     */
    private function input_required(string $tool, array $args, array $envelope): array {
        $summary = rtrim((string) ($envelope['summary'] ?? ''), '. ');
        $ttl = max(60, min(900, (int) ($envelope['expires_in'] ?? 900)));
        return [
            'resultType'    => 'input_required',
            'inputRequests' => [
                self::ELICIT_KEY => [
                    'method' => 'elicitation/create',
                    'params' => [
                        'mode'    => 'url',
                        'url'     => (string) ($envelope['confirm_url'] ?? ''),
                        'message' => $summary . ' — nothing has been done yet. Open the page on ' . mcp_metadata::site_name()
                            . ' (signed in), check the details and approve or decline.',
                    ],
                ],
            ],
            'requestState'  => $this->make_state((string) ($envelope['confirmation_id'] ?? ''), $tool, $args, $ttl),
        ];
    }

    /**
     * SHA-256 of the canonical arguments (control keys removed).
     *
     * @param array $args Arguments.
     * @return string
     */
    private static function args_hash(array $args): string {
        unset($args['confirmation_id'], $args['confirmation_new']);
        $sort = function ($v) use (&$sort) {
            if (is_array($v)) {
                if (array_values($v) !== $v) {
                    ksort($v, SORT_STRING);
                }
                foreach ($v as $k => $x) {
                    $v[$k] = $sort($x);
                }
            }
            return $v;
        };
        return hash('sha256', (string) json_encode($sort($args), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Signed MRTR state: confirmation id + user + client + tool + args + expiry.
     *
     * @param string $cid  Confirmation id.
     * @param string $tool Tool name.
     * @param array  $args Arguments.
     * @param int    $ttl  Lifetime in seconds.
     * @return string
     */
    private function make_state(string $cid, string $tool, array $args, int $ttl): string {
        $payload = self::b64u((string) json_encode([
            'v'      => 1,
            'cid'    => $cid,
            'uid'    => (int) $this->auth['userid'],
            'client' => (string) $this->auth['clientid'],
            'tool'   => $tool,
            'ah'     => self::args_hash($args),
            'exp'    => time() + $ttl,
        ]));
        return $payload . '.' . self::b64u(hash_hmac('sha256', self::STATE_HMAC_PREFIX . $payload, self::state_key(), true));
    }

    /**
     * Verify an MRTR state; returns its confirmation id or ''.
     *
     * @param string $state State sent back by the client.
     * @param string $tool  Tool name of the retry.
     * @param array  $args  Arguments of the retry.
     * @return string
     */
    private function verify_state(string $state, string $tool, array $args): string {
        $parts = explode('.', $state);
        if (count($parts) !== 2 || strlen($state) > 2048) {
            return '';
        }
        $expect = self::b64u(hash_hmac('sha256', self::STATE_HMAC_PREFIX . $parts[0], self::state_key(), true));
        if (!hash_equals($expect, $parts[1])) {
            return '';
        }
        $data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        if (!is_array($data) || (int) ($data['v'] ?? 0) !== 1) {
            return '';
        }
        if (
            (int) ($data['exp'] ?? 0) < time()
                || (int) ($data['uid'] ?? -1) !== (int) $this->auth['userid']
                || (string) ($data['client'] ?? '') !== (string) $this->auth['clientid']
                || (string) ($data['tool'] ?? '') !== $tool
                || !hash_equals((string) ($data['ah'] ?? ''), self::args_hash($args))
        ) {
            return '';
        }
        $cid = (string) ($data['cid'] ?? '');
        return preg_match('/^conf_[a-z0-9]{32}$/', $cid) ? $cid : '';
    }

    /**
     * HMAC key of the request state (derived from the plugin's site key).
     *
     * @return string
     */
    private static function state_key(): string {
        return hash('sha256', 'aiconnect-mcp-state|' . grant_policy::site_key(), true);
    }

    /**
     * Base64url without padding.
     *
     * @param string $bin Bytes.
     * @return string
     */
    private static function b64u(string $bin): string {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /**
     * Decode an Mcp-Name header (plain or =?base64?…?=).
     *
     * @param string $value Header value.
     * @return string|null
     */
    public static function decode_header_value(string $value): ?string {
        if ($value === '') {
            return null;
        }
        if (strpos($value, '=?base64?') === 0 && substr($value, -2) === '?=') {
            $dec = base64_decode(substr($value, 9, -2), true);
            return $dec === false ? null : $dec;
        }
        return preg_match('/[\x00-\x1F\x7F]/', $value) ? null : $value;
    }

    /**
     * Server capabilities.
     *
     * @return array
     */
    private static function capabilities(): array {
        return ['tools' => ['listChanged' => false]];
    }

    /**
     * Server info.
     *
     * @return array
     */
    private static function server_info(): array {
        $info = \core_plugin_manager::instance()->get_plugin_info('local_aiconnect');
        return [
            'name'    => 'goldnat-ai-connect-moodle',
            'title'   => 'Goldnat AI Connect — ' . mcp_metadata::site_name(),
            'version' => ($info && !empty($info->release)) ? (string) $info->release : '',
        ];
    }

    /**
     * Instructions for the model.
     *
     * @return string
     */
    private static function instructions(): string {
        return 'You are connected to the Moodle site "' . mcp_metadata::site_name() . '" through Goldnat AI Connect. '
            . 'Every tool acts as the signed-in user, with exactly that user\'s Moodle permissions; the site checks each call. '
            . 'Some actions (deletions, grade or enrolment changes and similar) never run from your call alone: the tool answers'
            . ' pending_confirmation with a sentence for the user and a link to the site\'s confirmation page. '
            . 'Then nothing was done — show the user that sentence and the link, never say the action happened, and after the'
            . ' user says they confirmed call the same tool with the same arguments plus confirmation_id. '
            . 'Messages, e-mails and permanent deletions cannot be undone — say so.';
    }

    /**
     * Add resultType + serverInfo to a modern-era result.
     *
     * @param array $result Result.
     * @param bool  $modern Modern era.
     * @return array|\stdClass
     */
    private function finish(array $result, bool $modern) {
        if (!$modern) {
            return $result ? $result : new \stdClass();
        }
        if (!isset($result['resultType'])) {
            $result = ['resultType' => 'complete'] + $result;
        }
        $meta = isset($result['_meta']) && is_array($result['_meta']) ? $result['_meta'] : [];
        $meta[self::META_SERVER_INFO] = self::server_info();
        $result['_meta'] = $meta;
        return $result;
    }

    /**
     * JSON-RPC -32022: unsupported protocol version.
     *
     * @param int|string|null $id        Request id.
     * @param string          $requested Requested version.
     * @return string
     */
    private static function unsupported_version($id, string $requested): string {
        return self::rpc_error($id, -32022, 'Unsupported protocol version', [
            'supported' => array_merge([self::MODERN_VERSION], self::LEGACY_VERSIONS),
            'requested' => $requested,
        ]);
    }

    /**
     * JSON-RPC result body.
     *
     * @param int|string $id     Request id.
     * @param mixed      $result Result.
     * @return string
     */
    public static function rpc_result($id, $result): string {
        return (string) json_encode(
            ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    /**
     * JSON-RPC error body.
     *
     * @param int|string|null $id      Request id.
     * @param int             $code    Error code.
     * @param string          $message Message.
     * @param mixed           $data    Optional data.
     * @return string
     */
    public static function rpc_error($id, int $code, string $message, $data = null): string {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }
        $body = ['jsonrpc' => '2.0'];
        if ($id !== null) {
            $body['id'] = $id;
        }
        $body['error'] = $error;
        return (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * An HTTP answer (JSON, never cached).
     *
     * @param int         $status  HTTP status.
     * @param array       $headers Headers.
     * @param string|null $body    Body.
     * @return array{status: int, headers: array, body: ?string}
     */
    public static function http(int $status, array $headers, ?string $body): array {
        $headers['Cache-Control'] = 'no-store';
        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }
}
