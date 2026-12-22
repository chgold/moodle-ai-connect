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
 * Approved apps: OAuth clients an administrator registers by hand (2.4.0).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\local;

use local_aiconnect\service\token_registry;

/**
 * N8n and other automation tools sign in with OAuth but cannot introduce themselves (no Client ID Metadata Document),
 * and a request never registers a client or a redirect URI (no Dynamic Client Registration — SEC-22). The
 * administrator types the app's exact callback URL(s); the app then uses the normal authorization code + PKCE S256
 * flow, gets a refresh token and acts only as the user who approved it (capabilities, confirmation, audit unchanged).
 *
 * Client id "app-" + 24 hex. Optional client secret (confidential client): shown once, stored as SHA-256 only.
 * Token endpoint client authentication: client_secret_basic (HTTP Basic) or client_secret_post.
 */
class approved_apps {
    /** @var string Prefix of approved-app client ids. */
    public const PREFIX = 'app-';
    /** @var string Prefix of client secrets. */
    public const SECRET_PREFIX = 'mcs_';
    /** @var int Most callback URLs per app. */
    public const MAX_URIS = 5;
    /** @var int Longest callback URL. */
    public const MAX_URI_LENGTH = 500;

    /**
     * Is this an approved-app client id?
     *
     * @param string $clientid Client id.
     * @return bool
     */
    public static function is_app_id(string $clientid): bool {
        return (bool) preg_match('/^app-[a-f0-9]{24}$/', $clientid);
    }

    /**
     * SHA-256 of a secret.
     *
     * @param string $secret Secret.
     * @return string
     */
    public static function hash_secret(string $secret): string {
        return hash('sha256', $secret);
    }

    /**
     * One callback URL typed by the administrator: absolute https URL, or http on a loopback host (a tool on the same
     * computer, RFC 8252 §7.3); no fragment, no user-info, no wildcard, no whitespace, at most 500 characters.
     *
     * @param string $uri URL.
     * @return bool
     */
    public static function redirect_uri_valid(string $uri): bool {
        if ($uri === '' || strlen($uri) > self::MAX_URI_LENGTH || preg_match('/[\s*<>"\'\\\\]/', $uri)) {
            return false;
        }
        if (filter_var($uri, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        return cimd::redirect_uri_acceptable($uri);
    }

    /**
     * Split the textarea into valid and invalid URLs.
     *
     * @param string $text One URL per line.
     * @return array ['uris' => string[], 'invalid' => string[]]
     */
    public static function parse_uris(string $text): array {
        $uris = [];
        $invalid = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (self::redirect_uri_valid($line)) {
                if (!in_array($line, $uris, true)) {
                    $uris[] = $line;
                }
            } else {
                $invalid[] = $line;
            }
        }
        return ['uris' => $uris, 'invalid' => $invalid];
    }

    /**
     * Create an app.
     *
     * @param string   $name         App name.
     * @param string[] $uris         Callback URLs.
     * @param string[] $scopes       Permission levels.
     * @param bool     $confidential Create a client secret.
     * @param int      $createdby    Administrator.
     * @return array ['client_id', 'client_secret' ('' for a public app)] or ['error' => text].
     */
    public static function create(string $name, array $uris, array $scopes, bool $confidential, int $createdby): array {
        global $DB;
        $name = \core_text::substr(trim(strip_tags($name)), 0, 100);
        if ($name === '') {
            return ['error' => get_string('apps_error_name', 'local_aiconnect')];
        }
        $uris = array_values(array_filter($uris, function ($u) {
            return is_string($u) && self::redirect_uri_valid($u);
        }));
        if (!$uris) {
            return ['error' => get_string('apps_error_uris', 'local_aiconnect')];
        }
        if (count($uris) > self::MAX_URIS) {
            return ['error' => get_string('apps_error_too_many', 'local_aiconnect', self::MAX_URIS)];
        }
        $scopes = array_values(array_intersect(mcp_metadata::SCOPES, $scopes));
        if (!$scopes) {
            return ['error' => get_string('apps_error_scopes', 'local_aiconnect')];
        }
        $clientid = self::PREFIX . bin2hex(random_bytes(12));
        $secret = $confidential ? self::SECRET_PREFIX . bin2hex(random_bytes(24)) : '';
        $DB->insert_record('local_aiconnect_clients', (object) [
            'client_id'     => $clientid,
            'client_name'   => $name,
            'client_type'   => $confidential ? 'confidential' : 'public',
            'redirect_uris' => json_encode($uris, JSON_UNESCAPED_SLASHES),
            'scopes'        => implode(' ', $scopes),
            'secret_hash'   => $confidential ? self::hash_secret($secret) : null,
            'createdby'     => $createdby,
            'timecreated'   => time(),
            'timemodified'  => time(),
        ]);
        return ['client_id' => $clientid, 'client_secret' => $secret];
    }

    /**
     * All approved apps, newest first, with their count of live connections.
     *
     * @return array
     */
    public static function all(): array {
        global $DB;
        $rows = $DB->get_records_select(
            'local_aiconnect_clients',
            $DB->sql_like('client_id', ':p'),
            ['p' => self::PREFIX . '%'],
            'timecreated DESC'
        );
        $out = [];
        foreach ($rows as $row) {
            if (!self::is_app_id((string) $row->client_id)) {
                continue;
            }
            $row->redirect_uris = (array) json_decode((string) $row->redirect_uris, true);
            $row->live = $DB->count_records_select(
                'local_aiconnect_tokens',
                'client_id = :c AND tokentype = :t AND revoked = 0 AND expiry > :n',
                ['c' => $row->client_id, 't' => 'refresh', 'n' => time()]
            );
            $out[] = $row;
        }
        return $out;
    }

    /**
     * One app, or null.
     *
     * @param string $clientid Client id.
     * @return \stdClass|null
     */
    public static function get(string $clientid): ?\stdClass {
        global $DB;
        if (!self::is_app_id($clientid)) {
            return null;
        }
        return $DB->get_record('local_aiconnect_clients', ['client_id' => $clientid]) ?: null;
    }

    /**
     * Delete an app: every live token revoked (registry too), unused codes burned, the client row removed.
     *
     * @param string $clientid Client id.
     * @return int Tokens revoked, -1 when there is no such app.
     */
    public static function delete(string $clientid): int {
        global $DB;
        if (!self::get($clientid)) {
            return -1;
        }
        $access = $DB->get_fieldset_select(
            'local_aiconnect_tokens',
            'token',
            'client_id = :c AND tokentype = :t AND revoked = 0',
            ['c' => $clientid, 't' => 'access']
        );
        $count = $DB->count_records('local_aiconnect_tokens', ['client_id' => $clientid, 'revoked' => 0]);
        $DB->set_field('local_aiconnect_tokens', 'revoked', 1, ['client_id' => $clientid]);
        $DB->set_field('local_aiconnect_codes', 'used', 1, ['client_id' => $clientid]);
        $DB->delete_records('local_aiconnect_clients', ['client_id' => $clientid]);
        foreach ($access as $token) {
            try {
                token_registry::revoke((string) $token);
            } catch (\Throwable $e) {
                debugging('local_aiconnect approved app delete: registry sync failed', DEBUG_DEVELOPER);
            }
        }
        return $count;
    }

    /**
     * Client credentials of a token request: HTTP Basic (client_secret_basic, both parts form-urlencoded, RFC 6749
     * §2.3.1) or client_id / client_secret in the body (client_secret_post).
     *
     * @param string $bodyid     client_id of the body.
     * @param string $bodysecret client_secret of the body.
     * @return array ['client_id', 'client_secret', 'basic'] or ['error', 'error_description'].
     */
    public static function credentials_from_request(string $bodyid, string $bodysecret): array {
        $basic = self::basic_credentials();
        if ($basic === null) {
            return ['client_id' => $bodyid, 'client_secret' => $bodysecret, 'basic' => false];
        }
        if ($bodyid !== '' && $bodyid !== $basic[0]) {
            return ['error' => 'invalid_request',
                'error_description' => 'client_id in the body does not match the Authorization header.'];
        }
        return ['client_id' => $basic[0], 'client_secret' => $basic[1], 'basic' => true];
    }

    /**
     * Basic credentials of the request, or null.
     *
     * @return array|null [user, password]
     */
    private static function basic_credentials(): ?array {
        $header = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        if ($header === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strtolower((string) $name) === 'authorization') {
                    $header = trim((string) $value);
                }
            }
        }
        if ($header !== '') {
            if (stripos($header, 'basic ') !== 0) {
                return null;
            }
            $decoded = base64_decode(trim(substr($header, 6)), true);
            if ($decoded === false || strpos($decoded, ':') === false) {
                return null;
            }
            [$user, $pass] = explode(':', $decoded, 2);
            return [rawurldecode($user), rawurldecode($pass)];
        }
        $user = $_SERVER['PHP_AUTH_USER'] ?? '';
        if (is_string($user) && $user !== '') {
            return [rawurldecode($user), rawurldecode((string) ($_SERVER['PHP_AUTH_PW'] ?? ''))];
        }
        return null;
    }

    /**
     * Client authentication at the token endpoint: a client with a stored secret hash (confidential) must present
     * that secret, else invalid_client (401). Public clients need none.
     *
     * @param string $clientid Client id the request is for.
     * @param string $secret   Presented secret.
     * @return array|null ['error', 'error_description'] or null when fine.
     */
    public static function client_auth_error(string $clientid, string $secret): ?array {
        global $DB;
        $hash = $DB->get_field('local_aiconnect_clients', 'secret_hash', ['client_id' => $clientid]);
        if ($hash === false || $hash === null || (string) $hash === '') {
            return null;
        }
        if ($secret === '') {
            return ['error' => 'invalid_client',
                'error_description' => 'Client authentication required (client_secret_basic or client_secret_post).'];
        }
        if (!hash_equals((string) $hash, self::hash_secret($secret))) {
            return ['error' => 'invalid_client', 'error_description' => 'Client authentication failed.'];
        }
        return null;
    }
}
