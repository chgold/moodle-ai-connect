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
 * Native remote MCP endpoint (servio-mcp-v1): URLs, OAuth discovery documents, switches (2.4.0).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\local;

/**
 * URLs and documents of the MCP endpoint.
 *
 * - MCP endpoint (the address a user pastes into Claude / ChatGPT / n8n): {plugin}/mcp.php
 *   (a site that maps /api/aiconnect-* to the plugin may also offer {wwwroot}/api/aiconnect-mcp)
 * - Protected Resource Metadata (RFC 9728), sent in the 401 WWW-Authenticate resource_metadata parameter:
 *   {plugin}/mcp.php/.well-known/oauth-protected-resource
 * - Issuer + token endpoint: {plugin}/oauth.php; metadata (RFC 8414, OIDC-compatible shape) at
 *   {issuer}/.well-known/oauth-authorization-server and {issuer}/.well-known/openid-configuration;
 *   authorization endpoint {issuer}/authorize, revocation {issuer}/revoke.
 *
 * {plugin} = {wwwroot}/local/aiconnect (or the public_base_url setting + /local/aiconnect).
 * Spec: NATIVE-MCP-ENDPOINT-SPEC.md §2, §4 (same shape as the XenForo core 1.3.0+).
 */
class mcp_metadata {
    /**
     * @var string[] Scopes this server issues. Moodle has two levels: read, and write for every other tool (delete and
     * admin tools included — module_base::execute_tool() admits any non-read tool with write).
     */
    public const SCOPES = ['read', 'write'];

    /**
     * A setting of local_aiconnect.
     *
     * @param string $name    Setting name.
     * @param mixed  $default Value when not set.
     * @return mixed
     */
    private static function setting(string $name, $default) {
        $v = get_config('local_aiconnect', $name);
        return ($v === false || $v === null) ? $default : $v;
    }

    /**
     * Is the MCP endpoint switched on?
     *
     * @return bool
     */
    public static function enabled(): bool {
        return (bool) (int) self::setting('mcp_enabled', 1);
    }

    /**
     * Are Client ID Metadata Documents accepted?
     *
     * @return bool
     */
    public static function cimd_enabled(): bool {
        return self::enabled() && (bool) (int) self::setting('mcp_cimd_enabled', 1);
    }

    /**
     * Lines of a textarea setting: trimmed, lower case, empty lines dropped.
     *
     * @param string $name Setting name.
     * @return string[]
     */
    public static function lines(string $name): array {
        $out = [];
        foreach (preg_split('/[\r\n,]+/', (string) self::setting($name, '')) as $line) {
            $line = strtolower(trim((string) $line));
            if ($line !== '') {
                $out[] = rtrim($line, '/');
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Site name for documents and messages.
     *
     * @return string
     */
    public static function site_name(): string {
        $site = get_site();
        foreach ([(string) ($site->fullname ?? ''), (string) ($site->shortname ?? '')] as $name) {
            $name = trim(strip_tags(format_string($name, true, ['context' => \context_system::instance()])));
            if ($name !== '') {
                return $name;
            }
        }
        return 'Moodle';
    }

    /**
     * Public base URL of the site (no trailing slash).
     *
     * @return string
     */
    public static function site_base(): string {
        global $CFG;
        $cfg = (string) get_config('local_aiconnect', 'public_base_url');
        return rtrim($cfg !== '' ? $cfg : (string) $CFG->wwwroot, '/');
    }

    /**
     * Base URL of the plugin.
     *
     * @return string
     */
    public static function base(): string {
        return self::site_base() . '/local/aiconnect';
    }

    /**
     * The MCP endpoint URL.
     *
     * @return string
     */
    public static function endpoint_url(): string {
        return self::base() . '/mcp.php';
    }

    /**
     * The Protected Resource Metadata URL.
     *
     * @return string
     */
    public static function prm_url(): string {
        return self::endpoint_url() . '/.well-known/oauth-protected-resource';
    }

    /**
     * The issuer (= token endpoint).
     *
     * @return string
     */
    public static function issuer(): string {
        return self::base() . '/oauth.php';
    }

    /**
     * RFC 9728 Protected Resource Metadata.
     *
     * @return array
     */
    public static function protected_resource(): array {
        return [
            'resource'                 => self::endpoint_url(),
            'authorization_servers'    => [self::issuer()],
            'scopes_supported'         => self::SCOPES,
            'bearer_methods_supported' => ['header'],
            'resource_name'            => 'Goldnat AI Connect — ' . self::site_name(),
            'resource_documentation'   => 'https://plugins.goldnat.ai/moodle/guide',
        ];
    }

    /**
     * RFC 8414 Authorization Server Metadata (OIDC-compatible shape).
     *
     * @return array
     */
    public static function authorization_server(): array {
        return [
            'issuer'                                         => self::issuer(),
            'authorization_endpoint'                         => self::issuer() . '/authorize',
            'token_endpoint'                                 => self::issuer(),
            'revocation_endpoint'                            => self::issuer() . '/revoke',
            'response_types_supported'                       => ['code'],
            'response_modes_supported'                       => ['query'],
            'grant_types_supported'                          => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported'               => ['S256'],
            'token_endpoint_auth_methods_supported'          => ['none', 'client_secret_basic', 'client_secret_post'],
            'revocation_endpoint_auth_methods_supported'     => ['none'],
            'scopes_supported'                               => self::SCOPES,
            'client_id_metadata_document_supported'          => self::cimd_enabled(),
            'authorization_response_iss_parameter_supported' => true,
            'service_documentation'                          => 'https://plugins.goldnat.ai/moodle/guide',
            // OIDC discovery parsers require these three; no ID token is ever issued ("openid" is not a scope).
            'jwks_uri'                                       => self::issuer() . '/jwks',
            'subject_types_supported'                        => ['public'],
            'id_token_signing_alg_values_supported'          => ['RS256'],
        ];
    }

    /**
     * The manifest "mcp" block (public, no secrets).
     *
     * @return array
     */
    public static function manifest_block(): array {
        return [
            'endpoint'                    => self::endpoint_url(),
            'protocol_versions'           => array_merge([mcp_server::MODERN_VERSION], mcp_server::LEGACY_VERSIONS),
            'protected_resource_metadata' => self::prm_url(),
            'issuer'                      => self::issuer(),
        ];
    }

    /**
     * RFC 8707: is $resource one of this site's resources (MCP endpoint, plugin base or site URL)?
     *
     * Empty = not sent = fine. Scheme / host case-insensitive, one trailing slash ignored.
     *
     * @param string $resource Requested resource.
     * @return bool
     */
    public static function resource_allowed(string $resource): bool {
        $resource = trim($resource);
        if ($resource === '') {
            return true;
        }
        $given = self::normalise_url($resource);
        if ($given === null) {
            return false;
        }
        $ours = [self::endpoint_url(), self::base(), self::site_base(), self::site_base() . '/api/aiconnect-mcp'];
        foreach ($ours as $url) {
            if (self::normalise_url($url) === $given) {
                return true;
            }
        }
        return false;
    }

    /**
     * Normalised URL for comparison, or null when it is not an absolute URL.
     *
     * @param string $url URL.
     * @return string|null
     */
    public static function normalise_url(string $url): ?string {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host']) || isset($p['fragment'])) {
            return null;
        }
        $port = isset($p['port']) ? ':' . (int) $p['port'] : '';
        $path = isset($p['path']) ? rtrim((string) $p['path'], '/') : '';
        $qs = isset($p['query']) ? '?' . $p['query'] : '';
        return strtolower($p['scheme']) . '://' . strtolower($p['host']) . $port . $path . $qs;
    }

    /**
     * The site's own origin (scheme://host[:port]).
     *
     * @return string
     */
    public static function site_origin(): string {
        $p = parse_url(self::site_base());
        return strtolower(($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '')) . (isset($p['port']) ? ':'
            . (int) $p['port'] : '');
    }

    /**
     * DNS-rebinding guard: the site's own origin, or one on the admin's list.
     *
     * @param string $origin Origin header.
     * @return bool
     */
    public static function origin_allowed(string $origin): bool {
        $origin = strtolower(rtrim(trim($origin), '/'));
        if ($origin === '') {
            return true;
        }
        $allowed = self::lines('mcp_origins');
        $allowed[] = self::site_origin();
        return in_array($origin, $allowed, true);
    }
}
