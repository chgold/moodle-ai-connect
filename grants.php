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
 * Grants API of a signed runtime (user confirmation v2 §14.3 / §18).
 *
 *   POST grants.php                 {grant_code, code_verifier} → 200, body = grant metadata,
 *                                   the grant token ONLY in the X-Servio-Grant header.
 *   GET  grants.php                 → this connection's grants for this user (no secrets).
 *   POST grants.php?action=revoke   with X-Servio-Grant → revoked at once.
 *
 * Bearer token of the user + a valid servio-runtime-v1 signature of a trusted runtime.
 * Unsigned (or invalid signature) → 403 client_not_trusted. A wrong / reused / expired code,
 * a wrong verifier, another user or another connection → 400 invalid_grant.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('NO_MOODLE_COOKIES', true);
define('AJAX_SCRIPT', true);

// Early auth gate — must run before Moodle init to prevent redirect-to-login.
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState -- Bearer check before Moodle starts, so an API call never gets a login redirect.
(function () {
    $authheader = isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
    if (strncmp($authheader, 'Bearer ', 7) !== 0) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        header('WWW-Authenticate: Bearer realm="AI Connect"');
        echo json_encode(['error' => 'unauthorized', 'message' => 'Bearer token required']);
        exit;
    }
})();

require(__DIR__ . '/bootstrap.php');

use local_aiconnect\lib\http;
use local_aiconnect\local\confirmation;
use local_aiconnect\local\grant_manager;
use local_aiconnect\local\grant_policy;
use local_aiconnect\local\runtime_signature;
use local_aiconnect\middleware\auth_middleware;

http::send_cors_headers();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($method !== 'GET' && $method !== 'POST') {
    http::json_exit(405, ['error' => 'method_not_allowed']);
}

try {
    $auth = auth_middleware::require_bearer();
    auth_middleware::check_rate_limit($auth['token']);
    $userid = (int) $auth['userid'];
    $clientid = (string) ($auth['clientid'] ?? '');
    $clientkey = confirmation::client_key($clientid);

    $runtime = runtime_signature::current($userid);
    if ($runtime === '' || !in_array($runtime, grant_policy::verifiable_runtimes(), true)) {
        http::json_exit(403, ['error' => 'client_not_trusted',
            'message' => 'Only an app that signs its requests (confirmation.runtime_signature) may use this endpoint.']);
    }

    $action = optional_param('action', '', PARAM_ALPHA);
    if ($method === 'POST' && $action === 'revoke') {
        $token = substr(trim((string) ($_SERVER['HTTP_X_SERVIO_GRANT'] ?? '')), 0, 512);
        $ok = grant_manager::revoke_by_token($userid, $clientkey, $token);
        if (!$ok) {
            http::json_exit(400, ['error' => 'invalid_grant', 'message' => 'Unknown grant token for this connection.']);
        }
        echo json_encode(['success' => true, 'revoked' => true], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($method === 'GET') {
        $out = [];
        foreach (grant_manager::list_grants($userid, $clientkey) as $g) {
            if ((string) $g->runtime === '' || (string) $g->runtime === $runtime) {
                $out[] = grant_manager::public_grant($g);
            }
        }
        echo json_encode(['success' => true, 'grants' => $out], JSON_UNESCAPED_SLASHES);
        exit;
    }

    $raw = (string) file_get_contents('php://input');
    $body = $raw === '' ? [] : json_decode($raw, true);
    if (!is_array($body)) {
        http::json_exit(400, ['error' => 'invalid_request', 'message' => 'Request body must be a JSON object']);
    }
    $made = grant_manager::exchange_grant_code(
        $userid,
        $clientid,
        (string) ($body['grant_code'] ?? ''),
        (string) ($body['code_verifier'] ?? ''),
        $runtime
    );
    if (empty($made['token'])) {
        http::json_exit(400, ['error' => 'invalid_grant',
            'message' => 'The grant code is unknown, used, expired or belongs to another user or connection.']);
    }
    header(grant_policy::HEADER_GRANT . ': ' . $made['token']);
    $expires = (int) $made['row']->expires;
    header(grant_policy::HEADER_GRANT_EXPIRES . ': ' . ($expires > 0 ? gmdate('c', $expires) : 'never'));
    echo json_encode(['success' => true, 'grant' => grant_manager::public_grant($made['row'])], JSON_UNESCAPED_SLASHES);
} catch (\moodle_exception $e) {
    http::json_exit(400, ['error' => 'invalid_request', 'message' => $e->getMessage()]);
} catch (\Throwable $e) {
    debugging('local_aiconnect grants error: ' . $e->getMessage(), DEBUG_DEVELOPER);
    http::json_exit(500, ['error' => 'server_error', 'message' => 'Internal server error']);
}
