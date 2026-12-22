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
 * OAuth Client ID Metadata Documents (CIMD) for the native MCP endpoint (2.4.0).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\local;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/filelib.php');

/**
 * An MCP client (Claude, Claude Code, ...) may send the https URL of a JSON document it publishes itself as its
 * client_id. The document IS the client's registration: its redirect_uris are the only ones accepted (exact match,
 * SEC-22); an authorization request never adds one.
 *
 * The document is read SSRF-safely (SEC-16 / 16b) with Moodle's curl class (curl_security_helper on): https on port
 * 443 only, every address of the host must be public (no private / reserved / loopback range) and the connection is
 * pinned to that checked address, no redirect, 5 s, at most 64 KiB. It is stored as a client row
 * "cimd-{first 32 hex of sha256(url)}" with the URL in metadata_url; timemodified = when it was read.
 */
class cimd {
    /** @var string Prefix of CIMD client rows. */
    public const PREFIX = 'cimd-';
    /** @var int A document younger than this is reused without a fetch. */
    public const FRESH_SECONDS = 3600;
    /** @var int A failed re-read may fall back to a copy younger than this. */
    public const STALE_OK_SECONDS = 86400;
    /** @var int Largest document. */
    public const MAX_BYTES = 65536;

    /**
     * Https URL with a path, no fragment / user-info / dot segments, at most 255 characters.
     *
     * @param string $clientid Client id as sent.
     * @return bool
     */
    public static function is_url(string $clientid): bool {
        if (strlen($clientid) > 255 || strpos($clientid, 'https://') !== 0 || preg_match('/[\s<>"\\\\]/', $clientid)) {
            return false;
        }
        $p = parse_url($clientid);
        if (!is_array($p) || empty($p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) {
            return false;
        }
        $path = (string) ($p['path'] ?? '');
        if ($path === '' || $path === '/') {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }
        return true;
    }

    /**
     * Internal client id of a CIMD URL.
     *
     * @param string $url Document URL.
     * @return string
     */
    public static function internal_id(string $url): string {
        return self::PREFIX . substr(hash('sha256', $url), 0, 32);
    }

    /**
     * The client id codes and tokens are bound to (a CIMD URL maps to its row, no fetch).
     *
     * @param string $clientid Client id as sent.
     * @return string
     */
    public static function token_client_id(string $clientid): string {
        return self::is_url($clientid) ? self::internal_id($clientid) : $clientid;
    }

    /**
     * Ids a request may never create or copy (CIMD rows, approved apps, URLs).
     *
     * @param string $clientid Client id.
     * @return bool
     */
    public static function is_reserved_id(string $clientid): bool {
        return strpos($clientid, self::PREFIX) === 0 || strpos($clientid, approved_apps::PREFIX) === 0
            || stripos($clientid, 'https://') === 0 || stripos($clientid, 'http://') === 0;
    }

    /**
     * Read (or reuse) the document, validate it, store / refresh the client row.
     *
     * @param string $url Document URL.
     * @return array ['ok' => true, 'id' => internal id] or ['ok' => false, 'error' => text].
     */
    public static function resolve(string $url): array {
        global $DB;
        if (!mcp_metadata::cimd_enabled()) {
            return ['ok' => false, 'error' => 'This site does not accept apps identified by a client metadata document.'];
        }
        if (!self::is_url($url)) {
            return ['ok' => false, 'error' => 'Invalid client_id.'];
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $hosts = mcp_metadata::lines('mcp_cimd_hosts');
        if ($hosts && !in_array($host, $hosts, true)) {
            return ['ok' => false, 'error' => 'This site does not accept apps published by ' . $host . '.'];
        }

        $id = self::internal_id($url);
        $row = $DB->get_record('local_aiconnect_clients', ['client_id' => $id], 'id, timemodified');
        $age = $row ? time() - (int) $row->timemodified : PHP_INT_MAX;
        if ($row && $age < self::FRESH_SECONDS) {
            return ['ok' => true, 'id' => $id];
        }

        $doc = self::fetch($url);
        if ($doc['ok']) {
            $doc = self::validate_document($url, $doc['doc']);
        }
        if (!$doc['ok']) {
            if ($row && $age < self::STALE_OK_SECONDS) {
                return ['ok' => true, 'id' => $id];
            }
            return $doc;
        }

        $fields = [
            'client_name'   => \core_text::substr($doc['client_name'] . ' (' . $host . ')', 0, 200),
            'client_type'   => 'public',
            'redirect_uris' => json_encode($doc['redirect_uris'], JSON_UNESCAPED_SLASHES),
            'scopes'        => implode(' ', mcp_metadata::SCOPES),
            'metadata_url'  => $url,
            'timemodified'  => time(),
        ];
        if ($row) {
            $DB->update_record('local_aiconnect_clients', (object) (['id' => $row->id] + $fields));
        } else {
            $DB->insert_record('local_aiconnect_clients', (object) (['client_id' => $id, 'timecreated' => time()] + $fields));
        }
        return ['ok' => true, 'id' => $id];
    }

    /**
     * SSRF-safe read of the document.
     *
     * @param string $url Document URL.
     * @return array ['ok' => true, 'doc' => array] or ['ok' => false, 'error' => text].
     */
    public static function fetch(string $url): array {
        $p = parse_url($url);
        $host = strtolower(trim((string) ($p['host'] ?? ''), '[]'));
        if (($p['scheme'] ?? '') !== 'https' || $host === '' || (isset($p['port']) && (int) $p['port'] !== 443)) {
            return ['ok' => false, 'error' => 'The app\'s client metadata document must be served over https on port 443.'];
        }
        // Every address of the host must be public; the connection is pinned to the first checked address so DNS
        // cannot change between the check and the request.
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (!filter_var($host, FILTER_VALIDATE_IP) && function_exists('dns_get_record')) {
            foreach ((array) @dns_get_record($host, DNS_AAAA) as $rec) {
                if (!empty($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
        if (!$ips) {
            return ['ok' => false, 'error' => 'The app\'s client metadata document could not be read.'];
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return ['ok' => false,
                    'error' => 'The app\'s client metadata document is on a private or reserved address (refused).'];
            }
        }
        $pin = $ips[0];
        // Moodle's curl class with its security helper (blocked hosts / ports, checked per hop); no redirect at all.
        $curl = new \curl();
        $curl->setopt([
            'CURLOPT_FOLLOWLOCATION' => 0,
            'CURLOPT_MAXREDIRS'      => 0,
            'CURLOPT_TIMEOUT'        => 5,
            'CURLOPT_CONNECTTIMEOUT' => 5,
            'CURLOPT_MAXFILESIZE'    => self::MAX_BYTES,
            'CURLOPT_PROTOCOLS'      => CURLPROTO_HTTPS,
            'CURLOPT_RESOLVE'        => [$host . ':443:' . (strpos($pin, ':') !== false ? '[' . $pin . ']' : $pin)],
            'CURLOPT_HTTPHEADER'     => ['Accept: application/json'],
        ]);
        $text = (string) $curl->get($url);
        $info = (array) $curl->get_info();
        $status = (int) ($info['http_code'] ?? 0);
        if ($curl->get_errno() || $curl->error) {
            return ['ok' => false, 'error' => 'The app\'s client metadata document could not be read.'];
        }
        if ($status >= 300 && $status < 400) {
            return ['ok' => false, 'error' => 'The app\'s client metadata document redirected (not allowed).'];
        }
        if ($status !== 200) {
            return ['ok' => false, 'error' => 'The app\'s client metadata document answered HTTP ' . $status . '.'];
        }
        if (strlen($text) > self::MAX_BYTES) {
            return ['ok' => false, 'error' => 'The app\'s client metadata document is too large.'];
        }
        $doc = json_decode($text, true);
        if (!is_array($doc) || ($doc !== [] && array_values($doc) === $doc)) {
            return ['ok' => false, 'error' => 'The app\'s client metadata document is not a JSON object.'];
        }
        return ['ok' => true, 'doc' => $doc];
    }

    /**
     * Validate a document (spec §4.5 step 2).
     *
     * @param string $url Document URL.
     * @param array  $doc Decoded document.
     * @return array ['ok' => true, 'client_name', 'redirect_uris'] or ['ok' => false, 'error'].
     */
    public static function validate_document(string $url, array $doc): array {
        if (!isset($doc['client_id']) || !is_string($doc['client_id']) || $doc['client_id'] !== $url) {
            return ['ok' => false,
                'error' => 'The client metadata document does not name itself (client_id differs from its URL).'];
        }
        $name = isset($doc['client_name']) && is_string($doc['client_name']) ? trim(strip_tags($doc['client_name'])) : '';
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '') {
            return ['ok' => false, 'error' => 'The client metadata document has no client_name.'];
        }
        $name = \core_text::substr($name, 0, 100);
        if (empty($doc['redirect_uris']) || !is_array($doc['redirect_uris']) || count($doc['redirect_uris']) > 20) {
            return ['ok' => false, 'error' => 'The client metadata document must list 1-20 redirect_uris.'];
        }
        $uris = [];
        foreach ($doc['redirect_uris'] as $uri) {
            if (!is_string($uri) || !self::redirect_uri_acceptable($uri)) {
                return ['ok' => false, 'error' => 'The client metadata document lists an unacceptable redirect URI.'];
            }
            $uris[] = $uri;
        }
        if (($doc['token_endpoint_auth_method'] ?? 'none') !== 'none') {
            return ['ok' => false, 'error' => 'Only public clients (token_endpoint_auth_method "none") are supported.'];
        }
        if (
            isset($doc['grant_types']) && (!is_array($doc['grant_types']) || !in_array(
                'authorization_code',
                $doc['grant_types'],
                true
            ))
        ) {
            return ['ok' => false, 'error' => 'The client metadata document does not use the authorization_code grant.'];
        }
        return ['ok' => true, 'client_name' => $name, 'redirect_uris' => array_values(array_unique($uris))];
    }

    /**
     * Absolute https URL, or http on a loopback host; no fragment / user-info.
     *
     * @param string $uri Redirect URI.
     * @return bool
     */
    public static function redirect_uri_acceptable(string $uri): bool {
        $p = parse_url($uri);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host']) || isset($p['fragment']) || isset($p['user'])) {
            return false;
        }
        $scheme = strtolower($p['scheme']);
        $loopback = ['127.0.0.1', '::1', 'localhost'];
        return $scheme === 'https' || ($scheme === 'http' && in_array(strtolower(trim($p['host'], '[]')), $loopback, true));
    }
}
