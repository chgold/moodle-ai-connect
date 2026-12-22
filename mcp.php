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
 * Native remote MCP endpoint (2.4.0): the address a user pastes into Claude, ChatGPT or n8n.
 *
 * POST {plugin}/mcp.php — JSON-RPC (local_aiconnect\local\mcp_server), Bearer token in the Authorization header only.
 * GET  {plugin}/mcp.php/.well-known/oauth-protected-resource — RFC 9728 Protected Resource Metadata (public).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('NO_MOODLE_COOKIES', true);
define('AJAX_SCRIPT', true);

// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState -- bootstrap.php loads config.php (also when local/aiconnect is a symlink).
require(__DIR__ . '/bootstrap.php');

use local_aiconnect\local\mcp_metadata;
use local_aiconnect\local\mcp_server;

$pathinfo = (string) ($_SERVER['PATH_INFO'] ?? '');

if ($pathinfo === '/.well-known/oauth-protected-resource') {
    if (!mcp_metadata::enabled()) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['error' => 'not_found']);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    header('Access-Control-Allow-Origin: *');
    echo json_encode(mcp_metadata::protected_resource(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$headers = [];
foreach ($_SERVER as $key => $value) {
    if (is_string($value) && strpos($key, 'HTTP_') === 0) {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
    }
}
if (!isset($headers['authorization']) && !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
    $headers['authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
}
if (!isset($headers['authorization']) && function_exists('getallheaders')) {
    foreach (getallheaders() as $name => $value) {
        if (strtolower((string) $name) === 'authorization') {
            $headers['authorization'] = (string) $value;
        }
    }
}

try {
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    // The token owner becomes the active user only here, in this NO_MOODLE_COOKIES script (SEC-20).
    $actas = static function (int $userid): void {
        \core\session\manager::set_user(get_complete_user_data('id', $userid));
    };
    $body = $method === 'POST' ? (string) file_get_contents('php://input') : '';
    $answer = (new mcp_server($actas))->handle($method, $headers, $body);
} catch (\Throwable $e) {
    debugging('local_aiconnect mcp error: ' . $e->getMessage(), DEBUG_DEVELOPER);
    $answer = mcp_server::http(500, [], mcp_server::rpc_error(null, -32603, 'Internal error.'));
}

foreach ($answer['headers'] as $name => $value) {
    header($name . ': ' . str_replace(["\r", "\n"], '', (string) $value));
}
// After the headers: PHP turns any response that carries WWW-Authenticate into a 401 (the step-up answer is a 403).
http_response_code($answer['status']);
if ($answer['body'] !== null) {
    header('Content-Type: application/json; charset=utf-8');
    echo $answer['body'];
}
