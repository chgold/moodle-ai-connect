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
 * OAuth2 authorization, token, revoke and helper endpoints.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState -- bootstrap.php loads config.php (also when local/aiconnect is a symlink).
require(__DIR__ . '/bootstrap.php');

use local_aiconnect\controller\oauth_controller;
use local_aiconnect\lib\http;
use local_aiconnect\middleware\auth_middleware;

/**
 * True when the request body (form or JSON) has a grant_type, i.e. it is an OAuth token request.
 *
 * @return bool
 */
function local_aiconnect_oauth_body_has_grant(): bool {
    if (optional_param('grant_type', '', PARAM_ALPHANUMEXT) !== '') {
        return true;
    }
    if (stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false) {
        $body = json_decode((string) file_get_contents('php://input'), true);
        return is_array($body) && !empty($body['grant_type']);
    }
    return false;
}

http::send_cors_headers();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// 2.4.0: {issuer} = {plugin}/oauth.php. RFC 8414 / OIDC discovery documents and path-style endpoints
// ({issuer}/authorize, {issuer}/revoke, {issuer}/token, {issuer}/jwks) for MCP clients that build URLs from the issuer.
$pathinfo = (string) ($_SERVER['PATH_INFO'] ?? '');
if (
    $pathinfo === '/.well-known/oauth-authorization-server' || $pathinfo === '/.well-known/openid-configuration'
        || $pathinfo === '/jwks'
) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    header('Access-Control-Allow-Origin: *');
    echo json_encode(
        $pathinfo === '/jwks' ? ['keys' => []] : \local_aiconnect\local\mcp_metadata::authorization_server(),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    exit;
}
$pathaction = ['/authorize' => 'authorize', '/revoke' => 'revoke', '/token' => 'token'][$pathinfo] ?? '';

try {
    $action = optional_param('action', $pathaction, PARAM_ALPHANUMEXT);
    if ($action === '' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && local_aiconnect_oauth_body_has_grant()) {
        // The token_url printed in prompts up to 2.3.1 is /api/aiconnect-oauth without ?action=token, and agents
        // (goldnat) refresh there: a POST that carries grant_type is a token request (RFC 6749 section 3.2).
        $action = 'token';
    }
    if ($action === '') {
        throw new \moodle_exception('missingparam', 'error', '', 'action');
    }

    // Per-IP rate limit on OAuth endpoints — token and revoke get a higher
    // budget: clients legitimately retry token exchanges, and RFC 7009 callers
    // (e.g. goldnat) revoke refresh + access from one server IP per disconnect.
    $highbudget = in_array($action, ['token', 'revoke'], true);
    $perminute = $highbudget ? 20 : 10;
    $perhour   = $highbudget ? 200 : 60;
    auth_middleware::check_ip_rate_limit('oauth_' . $action, $perminute, $perhour);

    $ctrl   = new oauth_controller();

    switch ($action) {
        case 'authorize':
            $ctrl->authorize();
            break;
        case 'token':
            header('Content-Type: application/json; charset=utf-8');
            $ctrl->token();
            break;
        case 'revoke':
            header('Content-Type: application/json; charset=utf-8');
            $ctrl->revoke();
            break;
        case 'deny':
            $ctrl->deny();
            break;
        case 'generate_token':
            header('Content-Type: application/json; charset=utf-8');
            $ctrl->generate_token();
            break;
        default:
            http::oauth_error(400, 'unsupported_action');
    }
} catch (\moodle_exception $e) {
    http::oauth_error(400, 'invalid_request', $e->getMessage());
} catch (\Throwable $e) {
    debugging('local_aiconnect oauth error: ' . $e->getMessage(), DEBUG_DEVELOPER);
    http::oauth_error(500, 'server_error', 'Internal server error');
}
