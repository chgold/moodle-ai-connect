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
 * The one tool-call path of the REST tool endpoint and the native MCP endpoint (2.4.0).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\local;

use local_aiconnect\controller\tools_controller;
use local_aiconnect\middleware\auth_middleware;

/**
 * Shared tool-call path: tools.php (REST) and mcp.php (MCP) both call {@see self::call()}.
 *
 * Order (the first refusal wins, nothing runs): the token (Authorization header only) and the AI Connect user block
 * ({@see auth_middleware::validate_bearer()}), the per-token rate limit, the token owner becomes the active Moodle
 * user, then the module registry runs the tool: token scope, the plugin a tool needs, the user-confirmation gate,
 * standing grants and the tool's own Moodle checks. Every call that reaches a user is one audit row (channel rest or
 * mcp). Nothing differs by channel except the audit channel.
 */
class tool_gateway {
    /** @var array Refusal code → HTTP status (the tools.php table of 2.3.x). */
    public const STATUS = [
        'tool_not_found'                  => 404,
        'insufficient_scope'              => 403,
        'failed_dependency'               => 424,
        'missing_param'                   => 400,
        'confirmation_not_found'          => 404,
        'confirmation_mismatch'           => 409,
        'confirmation_in_progress'        => 409,
        'confirmation_rejected'           => 410,
        'confirmation_expired'            => 410,
        'confirmation_unavailable'        => 403,
        'confirmation_secret_used'        => 409,
        'confirmation_secret_invalid'     => 403,
        'confirmation_secret_not_allowed' => 403,
        'confirmation_decision_invalid'   => 400,
        'core_update_required'            => 501,
    ];

    /** @var string[] Refusals of the confirmation layer (they get the X-Servio-* response headers). */
    public const CONFIRMATION_ERRORS = [
        'confirmation_secret_used', 'confirmation_secret_invalid', 'confirmation_secret_not_allowed',
        'confirmation_mismatch', 'confirmation_rejected', 'confirmation_decision_invalid',
    ];

    /**
     * Run one tool call for an already validated token.
     *
     * @param array  $auth    Result of {@see auth_middleware::validate_bearer()} (ok=true).
     * @param string $tool    Fully-qualified tool name.
     * @param array  $args    Tool arguments.
     * @param string $channel Audit channel: rest | mcp.
     * @param array  $headers Confirmation v2 request headers (grant_token, confirm_secret, confirm_decision, remember).
     * @param callable|null $actas Makes the token owner the active Moodle user (passed by the NO_MOODLE_COOKIES entry
     *                             script — tools.php / mcp.php — so a token never becomes a browser session, SEC-20).
     * @return array status (HTTP), body (REST JSON body), result (the tool's array), kind (success | pending | error),
     *               error (code), message, audit_id.
     */
    public static function call(
        array $auth,
        string $tool,
        array $args,
        string $channel,
        array $headers = [],
        ?callable $actas = null
    ): array {
        $over = auth_middleware::consume_token_rate((string) $auth['token']);
        if ($over !== null) {
            $out = self::answer(429, $over, [], 'error', 'rate_limit_exceeded', 'Rate limit exceeded');
            return self::audited($out, $auth, $tool, $channel);
        }

        // An unknown tool answers as the registry does (no user switch needed).
        if (self::tool_scope($tool) === null) {
            $result = ['error' => 'tool_not_found', 'message' => str_contains($tool, '.')
                ? "Unknown tool: {$tool}" : "Invalid tool name: {$tool}"];
            $out = self::answer(
                404,
                ['success' => false, 'data' => $result],
                $result,
                'error',
                'tool_not_found',
                $result['message']
            );
            return self::audited($out, $auth, $tool, $channel);
        }

        // The token owner becomes the active Moodle user (NO_MOODLE_COOKIES leaves $USER as guest). Without the entry
        // script's switch nothing runs (fail closed).
        if ($actas === null) {
            $out = self::answer(
                500,
                ['error' => 'server_error', 'message' => 'Internal server error'],
                [],
                'error',
                'server_error',
                'Internal server error'
            );
            return self::audited($out, $auth, $tool, $channel);
        }
        $actas((int) $auth['userid']);

        $controller = new tools_controller();
        $result = $controller->execute($tool, $args, (int) $auth['userid'], (string) $auth['scope'], [
            'clientid'         => (string) ($auth['clientid'] ?? ''),
            'tokenprefix'      => substr((string) $auth['token'], 0, 16),
            'http'             => true,
            'grant_token'      => (string) ($headers['grant_token'] ?? ''),
            'confirm_secret'   => (string) ($headers['confirm_secret'] ?? ''),
            'confirm_decision' => (string) ($headers['confirm_decision'] ?? ''),
            'remember'         => (string) ($headers['remember'] ?? ''),
        ]);

        // X-Servio-Confirm-Secret / X-Servio-Grant / -Expires / -Status: headers only, never the JSON body.
        $isconfirmation = isset($result['envelope'])
            || in_array((string) ($result['error'] ?? ''), self::CONFIRMATION_ERRORS, true)
            || isset($result['confirmation']);

        if (($result['error'] ?? '') === 'confirmation_required' && isset($result['envelope'])) {
            $out = self::answer(202, $result['envelope'], $result, 'pending', '', (string) ($result['message'] ?? ''));
            $out['confirmation'] = $isconfirmation;
            return self::audited($out, $auth, $tool, $channel, (string) ($result['envelope']['confirmation_id'] ?? ''));
        }
        if (isset($result['error'])) {
            $code = (string) $result['error'];
            $status = self::STATUS[$code] ?? 400;
            if (
                isset($result['statusCode']) && is_int($result['statusCode'])
                    && $result['statusCode'] >= 400 && $result['statusCode'] < 600
            ) {
                $status = $result['statusCode'];
            }
            $out = self::answer(
                $status,
                ['success' => false, 'data' => $result],
                $result,
                'error',
                $code,
                (string) ($result['message'] ?? $code)
            );
            $out['confirmation'] = $isconfirmation;
            return self::audited($out, $auth, $tool, $channel);
        }
        $out = self::answer(200, ['success' => true, 'data' => $result], $result, 'success', '', '');
        $out['confirmation'] = $isconfirmation;
        return self::audited($out, $auth, $tool, $channel);
    }

    /**
     * Required scope of a tool (null when unknown).
     *
     * @param string $tool Fully-qualified tool name.
     * @return string|null
     */
    public static function tool_scope(string $tool): ?string {
        return (new tools_controller())->get_tool_scope($tool);
    }

    /**
     * Does a token scope string allow a tool of this required scope? Same rule as module_base::execute_tool().
     *
     * @param string|null $required Required scope of the tool (null = unknown tool → allowed, the call says not found).
     * @param string      $granted  Space separated scopes of the token.
     * @return bool
     */
    public static function scope_allows(?string $required, string $granted): bool {
        if ($required === null || $required === 'read') {
            return true;
        }
        return (bool) preg_match('/\b(write|admin)\b/', $granted);
    }

    /**
     * A result skeleton.
     *
     * @param int    $status  HTTP status.
     * @param array  $body    REST body.
     * @param array  $result  Tool result.
     * @param string $kind    success | pending | error.
     * @param string $error   Error code.
     * @param string $message Message.
     * @return array
     */
    private static function answer(int $status, array $body, array $result, string $kind, string $error, string $message): array {
        return ['status' => $status, 'body' => $body, 'result' => $result, 'kind' => $kind, 'error' => $error,
            'message' => $message, 'audit_id' => '', 'confirmation' => false];
    }

    /**
     * Write the audit row of a call.
     *
     * @param array  $out     Result.
     * @param array  $auth    Token identity.
     * @param string $tool    Tool name.
     * @param string $channel Audit channel.
     * @param string $confid  Confirmation id of a gated call.
     * @return array The result with audit_id.
     */
    private static function audited(array $out, array $auth, string $tool, string $channel, string $confid = ''): array {
        $out['audit_id'] = audit_log::record(
            (int) $auth['userid'],
            (string) ($auth['clientid'] ?? ''),
            $channel,
            $tool,
            audit_log::outcome_for($out['status']),
            $out['status'],
            $out['error'],
            $confid
        );
        return $out;
    }
}
