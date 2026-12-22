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
 * WebMCP manifest builder.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\controller;

use local_aiconnect\module\module_registry;
use moodle_url;

/**
 * Produces the JSON manifest published at /local/aiconnect/manifest.php.
 */
class manifest_controller {
    /** @var module_registry Source of truth for the tool catalogue. */
    private module_registry $registry;

    /**
     * Create the controller.
     *
     * @param module_registry|null $registry Override (test seam); built fresh when null.
     */
    public function __construct(?module_registry $registry = null) {
        $this->registry = $registry ?? new module_registry();
    }

    /**
     * Resolve the public base URL, honouring the `public_base_url` setting.
     *
     * @return string Base URL without trailing slash.
     */
    private function base_url(): string {
        $cfg = (string) get_config('local_aiconnect', 'public_base_url');
        if ($cfg !== '') {
            return rtrim($cfg, '/');
        }
        return rtrim((new moodle_url('/'))->out(false), '/');
    }

    /**
     * Fetch registered OAuth clients keyed by client_id with the display name as value.
     *
     * Used to populate `auth.registered_clients` so AI agents can discover
     * accepted client identifiers directly from the manifest.
     *
     * @return array<string, string> Map of client_id => client_name (empty when DB unavailable).
     */
    private function registered_clients(): array {
        global $DB;

        try {
            $records = $DB->get_records_sql(
                'SELECT client_id, client_name FROM {local_aiconnect_clients} ORDER BY id ASC'
            );
        } catch (\Throwable $e) {
            return [];
        }

        $clients = [];
        foreach ($records as $record) {
            $clientid = (string) ($record->client_id ?? '');
            // Approved apps (app-…) and CIMD rows (cimd-…) are not public clients anyone may use (2.4.0).
            if ($clientid === '' || \local_aiconnect\local\cimd::is_reserved_id($clientid)) {
                continue;
            }
            $clients[$clientid] = (string) ($record->client_name ?? $clientid);
        }
        return $clients;
    }

    /**
     * Build the manifest payload.
     *
     * @return array Manifest array ready to be JSON-encoded.
     */
    public function get(): array {
        $base = $this->base_url() . '/local/aiconnect';

        $auth = [
            'type'                  => 'oauth2',
            'flow'                  => 'authorization_code',
            'pkce_required'         => true,
            'code_challenge_method' => 'S256',
            'authorization_url'     => "$base/oauth.php?action=authorize",
            'token_url'             => "$base/oauth.php?action=token",
            'revocation_url'        => "$base/oauth.php?action=revoke",
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
            'scopes'                => [
                'read'   => 'Read courses, grades, assignments',
                'write'  => 'Manage enrollments, grades (Pro)',
                'delete' => 'Delete operations (Pro)',
            ],
        ];

        $clients = $this->registered_clients();
        if (!empty($clients)) {
            $auth['registered_clients'] = $clients;
        }

        $tools = $this->registry->get_all_tools('read write');
        $confirmation = \local_aiconnect\local\confirmation::manifest_block($tools);

        $manifest = [
            'schema_version' => '1.0',
            'name'           => 'moodle-plugin',
            'version'        => $this->plugin_release(),
            'description'    => 'AI Connect for Moodle — access courses, grades, assignments and manage learning via AI agents',
            'api_version'    => 'v1',
            'capabilities'   => ['tools' => true, 'resources' => false, 'prompts' => false,
                'confirmation' => $confirmation !== null],
            'server'         => [
                'url'         => "$base/v1/tools",
                'description' => 'Base URL — POST to {url}/{tool_name} with Bearer token',
            ],
            'auth'  => $auth,
            'tools' => $tools,
        ];
        // 2.4.0: native remote MCP endpoint (public, no secrets).
        if (\local_aiconnect\local\mcp_metadata::enabled()) {
            $manifest['mcp'] = \local_aiconnect\local\mcp_metadata::manifest_block();
        }
        if ($confirmation !== null) {
            $manifest['confirmation'] = $confirmation;
            $manifest['instructions'] = \local_aiconnect\local\confirmation::INSTRUCTIONS;
        }
        return $manifest;
    }

    /**
     * Release string of this plugin, read from version.php (never hardcoded).
     *
     * @return string
     */
    private function plugin_release(): string {
        $info = \core_plugin_manager::instance()->get_plugin_info('local_aiconnect');
        return ($info && !empty($info->release)) ? (string) $info->release : '';
    }
}
