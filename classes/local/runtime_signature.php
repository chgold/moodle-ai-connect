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
 * Signed runtime (servio-runtime-v1).
 *
 * A trusted client runtime (goldnat) proves that a call really comes from it with an
 * Ed25519 signature over the request, independent of the access token: users connect
 * with the token of the site's own token page, and the same token could be pasted into
 * any other AI app — which must never get the one-time confirm secret. An OAuth client
 * id proves nothing, so the signature is the ONLY way to be a trusted runtime.
 *
 * Request headers:
 *   X-Servio-Runtime        runtime name ("goldnat")
 *   X-Servio-Runtime-Kid    key id = first 16 hex chars of sha256(x), x = public key (base64url text)
 *   X-Servio-Runtime-Ts     unix seconds; |now - ts| <= 300
 *   X-Servio-Runtime-Nonce  16 random bytes, base64url; accepted once within 10 minutes
 *   X-Servio-Runtime-Sig    base64url(Ed25519 signature) over
 *     "servio-runtime-v1\n" METHOD "\n" host "\n" path?query "\n" ts "\n" nonce "\n"
 *     sha256_hex(body) "\n" sha256_hex(Authorization header value)
 *
 * What this Moodle site puts into the string:
 *   host  the Host header it receives, OR the host[:port] of the site's public address
 *         (AI Connect setting "Public base URL", else $CFG->wwwroot). Lower case. So a
 *         reverse proxy that changes Host does not break it.
 *   path  REQUEST_URI exactly as received, with the site's folder and the query string
 *         (e.g. /moodle/local/aiconnect/v1/tools/moodle.deleteThing or
 *         /moodle/local/aiconnect/tools.php?tool=…). When a proxy strips the site's
 *         folder, the folder of the public address + that URI is accepted too.
 *   body  the raw request body (php://input; "" for GET).
 *   auth  the Authorization header exactly as the Bearer check reads it
 *         (getallheaders(), then HTTP_AUTHORIZATION, then REDIRECT_HTTP_AUTHORIZATION).
 *
 * Keys: pinned below + refreshed from the fixed URL KEYS_URL (https, a constant — never
 * request data) with Moodle's \curl class: no redirect, 10 s, 64 KiB, cached 24 h in the
 * plugin config; an unknown key id triggers one look at most every 10 minutes; any
 * failure keeps the pinned keys.
 *
 * A missing signature = an ordinary (generic) call. A present but INVALID signature is
 * never trusted: the call is handled as unsigned and one row is written to the
 * confirmation log (event signature_refused) with the canonical parts this site used —
 * no token, no secret, no signature, no nonce.
 *
 * Moodle requires ext-sodium (4.2+), so Ed25519 is always available; the check stays in
 * place for safety (no sodium = nothing is trusted, link flow only).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\local;

/**
 * Verifier of servio-runtime-v1 request signatures.
 */
class runtime_signature {
    /** @var string Signature format. */
    public const VERSION = 'servio-runtime-v1';
    /** @var int Max |now - ts|. */
    public const MAX_SKEW = 300;
    /** @var int Seconds a nonce is remembered. */
    public const NONCE_TTL = 600;
    /** @var string Nonce table. */
    public const NONCE_TABLE = 'local_aiconnect_rtnonce';

    /** @var string The fixed key document of the goldnat runtime (https, constant). */
    public const KEYS_URL = 'https://goldnat.ai/api/servio/runtime-keys.json';
    /** @var int Key cache lifetime. */
    public const KEYS_TTL = 86400;
    /** @var int Least time between two looks at the key document. */
    public const KEYS_RETRY = 600;
    /** @var int Largest key document. */
    public const KEYS_MAX_BYTES = 65536;
    /** @var int Timeout of the key fetch. */
    public const KEYS_TIMEOUT = 10;

    /** @var array<string,array<string,string>> Public keys shipped with the plugin: runtime => [kid => x]. */
    public const PINNED = [
        'goldnat' => [
            'd441e5ef4fe2046d' => '-kFdPokO4pJA3BwzOGJvNboV7XJMZHbi5_vCEg6PJ4Q',
        ],
    ];

    /** @var array<string,string> What a user sees as the app's name for a signed call. */
    public const LABELS = ['goldnat' => 'goldnat (goldnat.ai)'];

    /** @var array<string,string[]> The runtime's own OAuth clients (grant-request redirect URIs). */
    public const CLIENTS = ['goldnat' => ['goldnat', 'webmcp-master']];

    /** @var string File (in the private data folder) a command-line test writes for at most one hour. */
    public const TEST_KEYS_FILE = 'runtime-test-keys.json';

    /** @var array|null Result for the current HTTP request (a nonce is consumed once). */
    private static ?array $memo = null;

    /** @var array|null Test seam: request parts instead of the superglobals (CLI only). */
    private static ?array $request = null;

    /**
     * Runtimes this plugin knows a key for.
     *
     * @return string[]
     */
    public static function known_runtimes(): array {
        return array_keys(self::PINNED);
    }

    /**
     * Display name of a runtime.
     *
     * @param string $runtime Runtime.
     * @return string
     */
    public static function label(string $runtime): string {
        return self::LABELS[$runtime] ?? $runtime;
    }

    /**
     * OAuth client ids that belong to the runtime itself.
     *
     * @param string $runtime Runtime.
     * @return string[]
     */
    public static function clients_of(string $runtime): array {
        return self::CLIENTS[$runtime] ?? [$runtime];
    }

    /**
     * Can this server verify Ed25519 signatures at all?
     *
     * @return bool
     */
    public static function available(): bool {
        return function_exists('sodium_crypto_sign_verify_detached');
    }

    /**
     * The runtime that validly signed the current HTTP request ('' = none).
     *
     * @param int $userid Calling user (for the refusal log).
     * @return string
     */
    public static function current(int $userid = 0): string {
        return self::verify($userid)['runtime'];
    }

    /**
     * Verify the current request once.
     *
     * @param int $userid Calling user (for the refusal log).
     * @return array ['runtime' => '' | name, 'reason' => '' | unsigned | why it was refused]
     */
    public static function verify(int $userid = 0): array {
        if (self::$memo === null) {
            try {
                self::$memo = self::do_verify(self::request_parts(), $userid);
            } catch (\Throwable $e) {
                // Fail closed: an error in the check is never a trusted call.
                self::$memo = ['runtime' => '', 'reason' => 'error'];
            }
        }
        return self::$memo;
    }

    /**
     * Forget the result of this request (tests: one PHP process, several requests).
     *
     * @param array|null $request Request parts for the next verify() (CLI only), or null.
     */
    public static function reset(?array $request = null): void {
        if ($request !== null && PHP_SAPI !== 'cli') {
            throw new \coding_exception('Request parts can only be injected from the command line.');
        }
        self::$memo = null;
        self::$request = $request;
    }

    /**
     * The parts of the current request the signature covers.
     *
     * @return array headers (lower-case names), method, uri, body, host, authorization
     */
    private static function request_parts(): array {
        if (self::$request !== null) {
            return self::$request + ['headers' => [], 'method' => 'POST', 'uri' => '/', 'body' => '', 'host' => '',
                'authorization' => ''];
        }
        $headers = [];
        foreach (['runtime' => '', 'kid' => '_KID', 'ts' => '_TS', 'nonce' => '_NONCE', 'sig' => '_SIG'] as $k => $suffix) {
            $headers[$k] = (string) ($_SERVER['HTTP_X_SERVIO_RUNTIME' . $suffix] ?? '');
        }
        $body = '';
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET' && $method !== 'HEAD') {
            $body = (string) file_get_contents('php://input');
        }
        return [
            'headers'       => $headers,
            'method'        => $method,
            'uri'           => (string) ($_SERVER['REQUEST_URI'] ?? '/'),
            'body'          => $body,
            'host'          => (string) ($_SERVER['HTTP_HOST'] ?? ''),
            'authorization' => self::authorization(),
        ];
    }

    /**
     * The Authorization header value exactly as the Bearer check reads it ('' when none).
     *
     * @return string
     */
    public static function authorization(): string {
        $headers = function_exists('getallheaders') ? (array) getallheaders() : [];
        $h = $headers['Authorization'] ?? $headers['authorization'] ?? null;
        if ($h === null) {
            $h = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        }
        return (string) $h;
    }

    /**
     * The check itself.
     *
     * @param array $req    Request parts.
     * @param int   $userid Calling user.
     * @return array
     */
    private static function do_verify(array $req, int $userid): array {
        $h = [];
        foreach (['runtime', 'kid', 'ts', 'nonce', 'sig'] as $k) {
            $h[$k] = substr(trim((string) ($req['headers'][$k] ?? '')), 0, 512);
        }
        if ($h['runtime'] === '' && $h['sig'] === '') {
            return ['runtime' => '', 'reason' => 'unsigned'];
        }
        $runtime = strtolower($h['runtime']);
        $method = strtoupper((string) $req['method']);
        $auth = (string) $req['authorization'];
        $body = (string) $req['body'];
        $hosts = self::host_candidates((string) $req['host']);
        $paths = self::path_candidates((string) $req['uri']);
        // Diagnosis without secrets: what THIS site puts into the string.
        $info = [
            'runtime'       => substr($runtime, 0, 40),
            'kid'           => substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $h['kid']), 0, 40),
            'method'        => $method,
            'hosts'         => $hosts,
            'paths'         => array_map([self::class, 'safe_path'], $paths),
            'body_bytes'    => strlen($body),
            'body_sha256'   => substr(hash('sha256', $body), 0, 12),
            'authorization' => $auth === '' ? 'none' : (stripos($auth, 'Bearer ') === 0 ? 'bearer' : 'other'),
        ];

        if (!self::available()) {
            return self::refuse('no_sodium', $info, $userid);
        }
        if (!isset(self::PINNED[$runtime]) || !in_array($runtime, grant_policy::trusted_runtimes(), true)) {
            return self::refuse('unknown_runtime', $info, $userid);
        }
        if (
            !preg_match('/^[0-9]{9,11}$/', $h['ts']) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $h['nonce'])
            || !preg_match('/^[A-Za-z0-9_-]{86}={0,2}$/', $h['sig']) || !preg_match('/^[A-Za-z0-9_-]{4,40}$/', $h['kid'])
        ) {
            return self::refuse('malformed', $info, $userid);
        }
        $skew = time() - (int) $h['ts'];
        $info['skew'] = $skew;
        if (abs($skew) > self::MAX_SKEW) {
            return self::refuse('stale', $info, $userid);
        }
        $public = self::public_key($runtime, $h['kid']);
        if ($public === null) {
            return self::refuse('unknown_kid', $info, $userid);
        }
        $sig = self::b64d($h['sig']);
        if (strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return self::refuse('malformed', $info, $userid);
        }
        $tail = "\n" . $h['ts'] . "\n" . $h['nonce'] . "\n" . hash('sha256', $body) . "\n" . hash('sha256', $auth);
        $ok = false;
        foreach ($hosts as $host) {
            foreach ($paths as $path) {
                $msg = self::VERSION . "\n" . $method . "\n" . $host . "\n" . $path . $tail;
                try {
                    if (sodium_crypto_sign_verify_detached($sig, $msg, $public)) {
                        $ok = true;
                        break 2;
                    }
                } catch (\Throwable $e) {
                    return self::refuse('malformed', $info, $userid);
                }
            }
        }
        if (!$ok) {
            return self::refuse('bad_signature', $info, $userid);
        }
        if (!self::consume_nonce($runtime, $h['nonce'])) {
            return self::refuse('replay', $info, $userid);
        }
        return ['runtime' => $runtime, 'reason' => ''];
    }

    /**
     * Refuse + log.
     *
     * @param string $reason Reason.
     * @param array  $info   Canonical parts (no secrets).
     * @param int    $userid Calling user.
     * @return array
     */
    private static function refuse(string $reason, array $info, int $userid): array {
        self::log($reason, $info, $userid);
        return ['runtime' => '', 'reason' => $reason];
    }

    /**
     * Host and folder of the site's public address.
     *
     * @return array ['host' => 'host[:port]' lower case, 'path' => '/folder' or '']
     */
    private static function base_parts(): array {
        global $CFG;
        $cfg = (string) get_config('local_aiconnect', 'public_base_url');
        $p = parse_url($cfg !== '' ? $cfg : (string) $CFG->wwwroot) ?: [];
        $host = strtolower((string) ($p['host'] ?? ''));
        if ($host !== '' && !empty($p['port'])) {
            $host .= ':' . (int) $p['port'];
        }
        return ['host' => $host, 'path' => rtrim((string) ($p['path'] ?? ''), '/')];
    }

    /**
     * Lower-case host[:port] values the runtime may have called.
     *
     * @param string $hostheader Host header as received.
     * @return string[]
     */
    public static function host_candidates(string $hostheader): array {
        $out = [];
        $host = strtolower(trim($hostheader));
        if ($host !== '' && preg_match('/^[a-z0-9.\-\[\]:]{1,255}$/', $host)) {
            $out[] = $host;
        }
        $base = self::base_parts();
        if ($base['host'] !== '') {
            $out[] = $base['host'];
        }
        return array_values(array_unique($out));
    }

    /**
     * Path?query as received; + the site's folder when a proxy stripped it.
     *
     * @param string $uri REQUEST_URI.
     * @return string[]
     */
    public static function path_candidates(string $uri): array {
        if ($uri === '' || $uri[0] !== '/') {
            $uri = '/' . ltrim($uri, '/');
        }
        $out = [$uri];
        $base = self::base_parts();
        if ($base['path'] !== '' && strpos($uri, $base['path'] . '/') !== 0) {
            $out[] = $base['path'] . $uri;
        }
        return array_values(array_unique($out));
    }

    /**
     * The path for the log: a token-like query value never reaches it.
     *
     * @param string $path Path.
     * @return string
     */
    public static function safe_path(string $path): string {
        $path = (string) preg_replace('/([?&](?:token|access_token|key|code|grant_code|code_verifier)=)[^&]*/i', '$1…', $path);
        return substr($path, 0, 300);
    }

    /**
     * True = first use of this nonce (only a hash of runtime + nonce is kept, for NONCE_TTL).
     *
     * @param string $runtime Runtime.
     * @param string $nonce   Nonce.
     * @return bool
     */
    private static function consume_nonce(string $runtime, string $nonce): bool {
        global $DB;
        try {
            if (mt_rand(1, 50) === 1) {
                self::cleanup();
            }
            $DB->insert_record(self::NONCE_TABLE, (object) [
                'noncehash' => hash('sha256', $runtime . "\n" . $nonce),
                'expires'   => time() + self::NONCE_TTL,
            ]);
            return true;
        } catch (\Throwable $e) {
            // Unique index hit (replay) or no table (upgrade not run): never trusted.
            return false;
        }
    }

    /**
     * Drop expired nonces (cron + now and then).
     */
    public static function cleanup(): void {
        global $DB;
        try {
            $DB->delete_records_select(self::NONCE_TABLE, 'expires < ?', [time()]);
        } catch (\Throwable $e) {
            // Table missing before the upgrade ran.
            return;
        }
    }

    /**
     * Raw 32-byte public key of $runtime with id $kid, or null.
     *
     * @param string $runtime Runtime.
     * @param string $kid     Key id.
     * @return string|null
     */
    public static function public_key(string $runtime, string $kid): ?string {
        $keys = self::keys_of($runtime, false);
        if (!isset($keys[$kid])) {
            // Unknown key id: the runtime may have rotated its key — one (rate limited) look.
            $keys = self::keys_of($runtime, true);
        }
        if (!isset($keys[$kid])) {
            return null;
        }
        $raw = self::b64d($keys[$kid]);
        return strlen($raw) === 32 ? $raw : null;
    }

    /**
     * Keys of a runtime: pinned + cached document (+ CLI test keys).
     *
     * @param string $runtime    Runtime.
     * @param bool   $unknownkid The caller met a key id it does not know.
     * @return array<string,string> kid => x
     */
    public static function keys_of(string $runtime, bool $unknownkid = false): array {
        $keys = self::PINNED[$runtime] ?? [];
        if (!$keys) {
            return [];
        }
        $cache = json_decode((string) get_config('local_aiconnect', 'runtime_keys_' . $runtime), true);
        $cache = is_array($cache) ? $cache : [];
        $now = time();
        $age = $now - (int) ($cache['fetched'] ?? 0);
        $tried = $now - (int) ($cache['tried'] ?? 0);
        if (($age > self::KEYS_TTL || $unknownkid) && $tried > self::KEYS_RETRY) {
            $cache = self::refresh($runtime, $cache);
        }
        foreach ((array) ($cache['keys'] ?? []) as $kid => $x) {
            if (is_string($x) && self::valid_key((string) $kid, $x)) {
                $keys[(string) $kid] = $x;
            }
        }
        return $keys + self::test_keys($runtime);
    }

    /**
     * Fetch the runtime's key document and cache it. Any failure keeps the keys we had.
     *
     * @param string $runtime Runtime.
     * @param array  $cache   Current cache.
     * @return array New cache.
     */
    private static function refresh(string $runtime, array $cache): array {
        $now = time();
        $cache['tried'] = $now;
        // Remember the attempt first: a slow key server is asked at most once per KEYS_RETRY.
        set_config('runtime_keys_' . $runtime, json_encode($cache), 'local_aiconnect');
        if ($runtime !== 'goldnat') {
            return $cache;
        }
        $doc = self::fetch_key_document();
        if (is_array($doc)) {
            $keys = [];
            foreach ((array) ($doc['keys'] ?? []) as $k) {
                if (
                    is_array($k) && count($keys) < 8 && ($k['alg'] ?? '') === 'Ed25519' && ($k['use'] ?? 'sig') === 'sig'
                    && is_string($k['kid'] ?? null) && is_string($k['x'] ?? null) && self::valid_key($k['kid'], $k['x'])
                ) {
                    $keys[$k['kid']] = $k['x'];
                }
            }
            if ($keys) {
                $cache['keys'] = $keys;
                $cache['fetched'] = $now;
                set_config('runtime_keys_' . $runtime, json_encode($cache), 'local_aiconnect');
            }
        }
        return $cache;
    }

    /**
     * GET the goldnat key document.
     *
     * The address is the constant KEYS_URL (https) — never request data. Moodle's \curl
     * (curl_security_helper stays on), no redirect, KEYS_TIMEOUT seconds, at most
     * KEYS_MAX_BYTES read (CURLOPT_MAXFILESIZE + a transfer-progress abort + a length check).
     *
     * @return array|null The decoded document, or null.
     */
    private static function fetch_key_document(): ?array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        try {
            $curl = new \curl();
            $curl->setopt([
                'CURLOPT_FOLLOWLOCATION' => 0,
                'CURLOPT_MAXREDIRS'      => 0,
                'CURLOPT_TIMEOUT'        => self::KEYS_TIMEOUT,
                'CURLOPT_CONNECTTIMEOUT' => 5,
                'CURLOPT_MAXFILESIZE'    => self::KEYS_MAX_BYTES,
                'CURLOPT_NOPROGRESS'     => 0,
                'CURLOPT_PROGRESSFUNCTION' => static function ($ch, $dltotal, $dlnow) {
                    return $dlnow > self::KEYS_MAX_BYTES ? 1 : 0;
                },
            ]);
            $text = $curl->get(self::KEYS_URL, [], ['CURLOPT_HTTPHEADER' => ['Accept: application/json']]);
            $info = $curl->get_info();
            if ($curl->get_errno() || (int) ($info['http_code'] ?? 0) !== 200) {
                // Not reachable, not 200, or it tried to redirect.
                return null;
            }
            $text = (string) $text;
            if ($text === '' || strlen($text) > self::KEYS_MAX_BYTES) {
                return null;
            }
            $doc = json_decode($text, true);
            return is_array($doc) ? $doc : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * X is 32 bytes base64url and kid = first 16 hex chars of sha256(x).
     *
     * @param string $kid Key id.
     * @param string $x   Public key, base64url.
     * @return bool
     */
    public static function valid_key(string $kid, string $x): bool {
        return (bool) preg_match('/^[A-Za-z0-9_-]{43}$/', $x) && strlen(self::b64d($x)) === 32
            && hash_equals(substr(hash('sha256', $x), 0, 16), $kid);
    }

    /**
     * Folder of the test key file: the site's private data folder (never web-reachable).
     *
     * @return string
     */
    private static function test_keys_path(): string {
        global $CFG;
        return rtrim((string) $CFG->dataroot, '/') . '/local_aiconnect/' . self::TEST_KEYS_FILE;
    }

    /**
     * Authentication code of a test key file (keyed with the site's private key).
     *
     * @param string $runtime Runtime.
     * @param int    $expires Expiry.
     * @param array  $keys    Keys.
     * @return string
     */
    private static function test_keys_mac(string $runtime, int $expires, array $keys): string {
        ksort($keys, SORT_STRING);
        return hash_hmac(
            'sha256',
            "aiconnect-runtime-test-keys\n" . $runtime . "\n" . $expires . "\n" . json_encode($keys),
            grant_policy::site_key()
        );
    }

    /**
     * Keys of the regression tests.
     *
     * They come only from a small file that a command-line script wrote (write_test_keys()
     * refuses to run in a web request): in the private data folder, valid at most one
     * hour, with an HMAC made with the site's private key — so a file that got there any
     * other way is ignored — and only key ids that start with "test-". No setting or
     * request can switch a test key on.
     *
     * @param string $runtime Runtime.
     * @return array<string,string> "test-…" => x
     */
    private static function test_keys(string $runtime): array {
        $out = [];
        try {
            $file = self::test_keys_path();
            if (!is_file($file) || filesize($file) > 4096) {
                return [];
            }
            $doc = json_decode((string) file_get_contents($file), true);
            $now = time();
            $expires = (int) ($doc['expires'] ?? 0);
            if (
                !is_array($doc) || ($doc['runtime'] ?? '') !== $runtime || $expires <= $now || $expires > $now + HOURSECS
                || !is_array($doc['keys'] ?? null) || !is_string($doc['mac'] ?? null)
                || !hash_equals(self::test_keys_mac($runtime, $expires, $doc['keys']), $doc['mac'])
            ) {
                return [];
            }
            foreach ($doc['keys'] as $kid => $x) {
                $kid = (string) $kid;
                if (strpos($kid, 'test-') === 0 && is_string($x) && self::valid_key(substr($kid, 5), $x) && count($out) < 4) {
                    $out[$kid] = $x;
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /**
     * Write (or with no keys: remove) the test key file. Command line only.
     *
     * @param string $runtime Runtime the keys stand for.
     * @param array  $keys    "test-<kid>" => x (base64url public key).
     * @param int    $ttl     Seconds the file is valid (at most 3600).
     * @return string Path of the file.
     */
    public static function write_test_keys(string $runtime, array $keys, int $ttl = 900): string {
        if (PHP_SAPI !== 'cli') {
            throw new \coding_exception('Test keys can only be written from the command line.');
        }
        $file = self::test_keys_path();
        if (!$keys) {
            if (is_file($file)) {
                unlink($file);
            }
            return $file;
        }
        make_writable_directory(dirname($file));
        $expires = time() + max(60, min(HOURSECS, $ttl));
        file_put_contents($file, json_encode([
            'runtime' => $runtime,
            'expires' => $expires,
            'keys'    => $keys,
            'mac'     => self::test_keys_mac($runtime, $expires, $keys),
        ]));
        @chmod($file, 0644);
        return $file;
    }

    /**
     * Base64url decode ('' on failure).
     *
     * @param string $v Value.
     * @return string
     */
    public static function b64d(string $v): string {
        $raw = base64_decode(strtr(rtrim($v, '='), '-_', '+/'), true);
        return $raw === false ? '' : $raw;
    }

    /**
     * One audit row per refused signature (at most five per second).
     *
     * Reason, runtime, kid and the canonical parts this site used. No token, secret,
     * signature or nonce.
     *
     * @param string $reason Reason.
     * @param array  $info   Canonical parts.
     * @param int    $userid Calling user.
     */
    private static function log(string $reason, array $info, int $userid): void {
        global $DB;
        try {
            $now = time();
            if ($DB->count_records_select(confirmation::LOG, "event = 'signature_refused' AND timecreated >= ?", [$now]) >= 5) {
                return;
            }
            confirmation::log('signature_refused', '', $userid, '', '', ['reason' => $reason] + $info);
        } catch (\Throwable $e) {
            debugging('local_aiconnect: runtime signature refused (' . $reason . ')', DEBUG_DEVELOPER);
        }
    }

    /**
     * Recent refused signatures (newest first), for the administrators' page.
     *
     * @param int $limit Max rows.
     * @return array<int,\stdClass>
     */
    public static function recent_refusals(int $limit = 50): array {
        global $DB;
        return array_values($DB->get_records(confirmation::LOG, ['event' => 'signature_refused'], 'id DESC', '*', 0, $limit));
    }
}
