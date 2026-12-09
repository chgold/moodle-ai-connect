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
 * User confirmation v2: the rules of standing grants and inline approval.
 *
 * The rules in one place (CONFIRMATION-FLOW-SPEC.md §10–§18), the same as AI Connect
 * for XenForo 1.2.93, the WordPress bridge 1.3.0 and the Drupal module 1.13.0:
 *
 *  - Scope: 'tool' (one tool) or 'category' (every DESTRUCTIVE tool). A FINANCIAL tool
 *    is grantable only per tool — never by a category grant.
 *  - Duration: '1h' / 'today' (23:59:59 in the user's time zone) / 'conversation'
 *    (24 h at most; the runtime drops the token when the conversation ends) /
 *    'permanent' (until the user removes it; site setting, default on).
 *  - Site settings: new grants on/off, kill switch (no grant honoured, nothing
 *    deleted), category grants, permanent grants, a "never" tool list, e-mail on a new
 *    grant (default off) and the trusted runtimes (default: goldnat).
 *  - Who may give (and use) grants: the capability local/aiconnect:standinggrant
 *    (system context; manager archetype by default; site administrators always). It is
 *    checked when a grant is created AND on every use.
 *  - A trusted runtime is recognised ONLY by the signature of its request
 *    (runtime_signature) — never by the OAuth client id of the token.
 *  - Secrets (grant tokens "sgr_…", confirm secrets "csec_…", grant codes "sgc_…") are
 *    random 256-bit values; only their HMAC is stored. They travel in HTTP headers,
 *    never in a tool argument or a JSON body, so a runtime can keep them from the model.
 *
 * A grant only skips the confirmation step: token scope, the user's Moodle capabilities,
 * course/activity access (SEC-25) and the tool's own checks run on every call.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\local;

/**
 * Grant rules + the response headers of the current call.
 */
class grant_policy {
    /** @var string Request/response header: grant token. */
    public const HEADER_GRANT = 'X-Servio-Grant';
    /** @var string Response header: why a presented grant token was not used. */
    public const HEADER_GRANT_STATUS = 'X-Servio-Grant-Status';
    /** @var string Response header: expiry of a new grant token (ISO 8601 or "never"). */
    public const HEADER_GRANT_EXPIRES = 'X-Servio-Grant-Expires';
    /** @var string Request/response header: one-time confirm secret. */
    public const HEADER_SECRET = 'X-Servio-Confirm-Secret';
    /** @var string Request header: approve | reject. */
    public const HEADER_DECISION = 'X-Servio-Confirm-Decision';
    /** @var string Request header: "scope=tool|category; duration=1h|today|conversation|permanent". */
    public const HEADER_REMEMBER = 'X-Servio-Remember';

    /** @var string[] Grant scopes. */
    public const SCOPES = ['tool', 'category'];
    /** @var string[] Durations ('once' = no grant). */
    public const DURATIONS = ['once', '1h', 'today', 'conversation', 'permanent'];
    /** @var string Stored target of a category grant. */
    public const CATEGORY_DESTRUCTIVE = 'category:destructive';
    /** @var int Longest "conversation" grant. */
    public const CONVERSATION_MAX = 86400;
    /** @var int Lifetime of a one-time grant code. */
    public const GRANT_CODE_TTL = 300;
    /** @var string Capability to give and use standing grants. */
    public const CAPABILITY = 'local/aiconnect:standinggrant';

    /** @var array<string,string> Response headers the gate wants on the answer of this call. */
    private static array $headers = [];

    /**
     * One boolean plugin setting with its default.
     *
     * @param string $name    Setting.
     * @param bool   $default Default when never saved.
     * @return bool
     */
    private static function flag(string $name, bool $default): bool {
        $v = get_config('local_aiconnect', $name);
        if ($v === false || $v === null || $v === '') {
            return $default;
        }
        return (bool) (int) $v;
    }

    /**
     * May users create NEW grants? (existing ones keep working).
     *
     * @return bool
     */
    public static function grants_enabled(): bool {
        return self::flag('grants_enabled', true);
    }

    /**
     * Kill switch: no grant of any kind is honoured. Nothing is deleted.
     *
     * @return bool
     */
    public static function killed(): bool {
        return self::flag('grants_kill_switch', false);
    }

    /**
     * Are "all destructive tools" grants allowed?
     *
     * @return bool
     */
    public static function category_allowed(): bool {
        return self::flag('grants_category', true);
    }

    /**
     * Are "until I remove it" grants allowed? Switching it off stops existing permanent grants at once.
     *
     * @return bool
     */
    public static function permanent_allowed(): bool {
        return self::flag('grants_permanent', true);
    }

    /**
     * E-mail the user on a new grant? (default off; the popup notification is always sent).
     *
     * @return bool
     */
    public static function email_on_grant(): bool {
        return self::flag('grants_email', false);
    }

    /**
     * Full tool names that may never be granted ("module.*" covers a module).
     *
     * @return string[]
     */
    public static function never_list(): array {
        $raw = (string) get_config('local_aiconnect', 'grants_never');
        return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $raw) ?: [])));
    }

    /**
     * Is this tool on the "never" list?
     *
     * @param string $tool Full tool name.
     * @return bool
     */
    public static function never_grantable(string $tool): bool {
        foreach (self::never_list() as $n) {
            if ($n === $tool || (substr($n, -2) === '.*' && strpos($tool, substr($n, 0, -1)) === 0)) {
                return true;
            }
        }
        return false;
    }

    /**
     * May this user give and use standing grants right now? Checked on every call.
     *
     * @param int $userid User.
     * @return bool
     */
    public static function user_may_grant(int $userid): bool {
        global $DB;
        if ($userid <= 0 || isguestuser($userid)) {
            return false;
        }
        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0], 'id, suspended');
        if (!$user || !empty($user->suspended)) {
            return false;
        }
        return has_capability(self::CAPABILITY, \context_system::instance(), $userid);
    }

    /**
     * Runtime names the site owner trusts (setting, default goldnat).
     *
     * @return string[]
     */
    public static function trusted_runtimes(): array {
        $raw = get_config('local_aiconnect', 'trusted_runtimes');
        $raw = ($raw === false || $raw === null) ? 'goldnat' : strtolower((string) $raw);
        return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $raw) ?: [])));
    }

    /**
     * Trusted runtimes that can actually be verified here (listed + known key + Ed25519 available).
     *
     * @return string[]
     */
    public static function verifiable_runtimes(): array {
        if (!runtime_signature::available()) {
            return [];
        }
        return array_values(array_intersect(self::trusted_runtimes(), runtime_signature::known_runtimes()));
    }

    /**
     * Why this grant may NOT be created (null = it may).
     *
     * @param string $tool     Full tool name ('' for a category request).
     * @param string $risk     'financial' or 'destructive'.
     * @param string $scope    'tool' or 'category'.
     * @param string $duration One of DURATIONS (not 'once').
     * @return string|null Reason code.
     */
    public static function refusal(string $tool, string $risk, string $scope, string $duration): ?string {
        if (self::killed() || !self::grants_enabled()) {
            return 'grants_off';
        }
        if (!in_array($scope, self::SCOPES, true)) {
            return 'bad_scope';
        }
        if ($duration === 'once' || !in_array($duration, self::DURATIONS, true)) {
            return 'bad_duration';
        }
        if ($duration === 'permanent' && !self::permanent_allowed()) {
            return 'permanent_off';
        }
        if ($scope === 'category') {
            if ($risk === 'financial') {
                return 'financial_per_tool_only';
            }
            if (!self::category_allowed()) {
                return 'category_off';
            }
        }
        if ($tool !== '' && self::never_grantable($tool)) {
            return 'never_grantable';
        }
        return null;
    }

    /**
     * The value stored in the grant's tool column.
     *
     * @param string $tool  Full tool name.
     * @param string $scope 'tool' or 'category'.
     * @return string
     */
    public static function grant_target(string $tool, string $scope): string {
        return $scope === 'category' ? self::CATEGORY_DESTRUCTIVE : $tool;
    }

    /**
     * Does a stored grant cover this call? A financial tool: only by an exact tool grant.
     *
     * @param \stdClass|array $grant Grant row (tool).
     * @param string          $tool  Full tool name.
     * @param string          $risk  Risk of the tool.
     * @return bool
     */
    public static function covers($grant, string $tool, string $risk): bool {
        $target = (string) ((array) $grant)['tool'];
        if ($target === $tool) {
            return true;
        }
        if ($risk === 'financial') {
            return false;
        }
        return $target === self::CATEGORY_DESTRUCTIVE && self::category_allowed();
    }

    /**
     * Expiry (unix time) of a new grant; 0 = until the user removes it.
     *
     * @param string $duration '1h', 'today', 'conversation' or 'permanent'.
     * @param int    $now      Current time.
     * @param string $timezone The user's time zone ('' = server default).
     * @return int
     */
    public static function expires_for(string $duration, int $now, string $timezone = ''): int {
        switch ($duration) {
            case '1h':
                return $now + HOURSECS;
            case 'conversation':
                return $now + self::CONVERSATION_MAX;
            case 'today':
                try {
                    $end = new \DateTime('@' . $now);
                    $end->setTimezone(new \DateTimeZone($timezone !== '' ? $timezone : date_default_timezone_get()));
                    $end->setTime(23, 59, 59);
                    return max($now + 60, $end->getTimestamp());
                } catch (\Throwable $e) {
                    return $now + HOURSECS;
                }
            default:
                return 0;
        }
    }

    /**
     * Is a stored grant in force by state, time and the permanent switch?
     *
     * @param \stdClass|array $grant Grant row.
     * @param int             $now   Time.
     * @return bool
     */
    public static function in_force($grant, int $now): bool {
        $g = (array) $grant;
        if (!empty($g['revoked']) || (string) ($g['state'] ?? 'active') !== 'active') {
            return false;
        }
        if (empty($g['expires'])) {
            return self::permanent_allowed();
        }
        return (int) $g['expires'] > $now;
    }

    /**
     * Parse X-Servio-Remember: "scope=tool; duration=1h".
     *
     * @param string $header Header value.
     * @return array|null ['scope', 'duration'] or null when absent / "once".
     */
    public static function parse_remember(string $header): ?array {
        $header = trim($header);
        if ($header === '') {
            return null;
        }
        $out = ['scope' => 'tool', 'duration' => 'once'];
        foreach (preg_split('/\s*[;,]\s*/', $header) ?: [] as $part) {
            if (strpos($part, '=') === false) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $part, 2));
            $k = strtolower($k);
            $v = strtolower(trim($v, '"'));
            if ($k === 'scope') {
                $out['scope'] = ($v === self::CATEGORY_DESTRUCTIVE || $v === 'group') ? 'category' : $v;
            } else if ($k === 'duration') {
                $out['duration'] = $v;
            }
        }
        return $out['duration'] === 'once' ? null : $out;
    }

    /**
     * New random secret: prefix + 43 base64url characters (256 bits).
     *
     * @param string $prefix 'sgr_', 'csec_' or 'sgc_'.
     * @return string
     */
    public static function new_secret(string $prefix): string {
        return $prefix . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * The site's private HMAC key (random, created once, kept in the plugin config).
     *
     * @return string
     */
    public static function site_key(): string {
        $key = (string) get_config('local_aiconnect', 'grant_hmac_key');
        if (strlen($key) < 32) {
            $key = bin2hex(random_bytes(32));
            set_config('grant_hmac_key', $key, 'local_aiconnect');
        }
        return $key;
    }

    /**
     * HMAC-SHA256 of a secret, keyed with the site key. The only thing stored.
     *
     * @param string $secret Secret.
     * @return string 64 hex chars.
     */
    public static function hash_secret(string $secret): string {
        return hash_hmac('sha256', 'servio-secret:' . $secret, self::site_key());
    }

    /**
     * Does the value have the form of one of our secrets?
     *
     * @param string $value  Value.
     * @param string $prefix Prefix.
     * @return bool
     */
    public static function looks_like(string $value, string $prefix): bool {
        return (bool) preg_match('/^' . preg_quote($prefix, '/') . '[A-Za-z0-9_-]{40,60}$/', $value);
    }

    /**
     * Ask for a response header on the answer of this call.
     *
     * @param string $name  Header.
     * @param string $value Value.
     */
    public static function set_response_header(string $name, string $value): void {
        self::$headers[$name] = $value;
    }

    /**
     * Take (and clear) the response headers the gate asked for.
     *
     * @return array<string,string>
     */
    public static function take_response_headers(): array {
        $out = self::$headers;
        self::$headers = [];
        return $out;
    }

    /**
     * Send the gate's response headers (+ Cache-Control: no-store when there are any).
     *
     * @param bool $always Also send no-store when there are none (202 answers).
     */
    public static function send_response_headers(bool $always = false): void {
        $h = self::take_response_headers();
        if (headers_sent()) {
            return;
        }
        foreach ($h as $name => $value) {
            header($name . ': ' . str_replace(["\r", "\n"], '', $value));
        }
        if ($h || $always) {
            header('Cache-Control: no-store');
        }
    }

    /**
     * Manifest blocks confirmation.inline / runtime_signature / grants (public, no secrets).
     *
     * Same shape as the XenForo, WordPress and Drupal cores, so a runtime needs no
     * per-platform code.
     *
     * @param string $api Public base of the plugin's API (…/local/aiconnect, no trailing slash).
     * @param int    $ttl Lifetime of a waiting request in seconds.
     * @return array
     */
    public static function manifest_block(string $api, int $ttl): array {
        // Browser pages live on the site's own address (the user's login session), like confirm_page.
        $pages = rtrim((new \moodle_url('/local/aiconnect'))->out(false), '/');
        $durations = ['once', '1h', 'today', 'conversation'];
        if (self::permanent_allowed()) {
            $durations[] = 'permanent';
        }
        $scopes = ['tool'];
        if (self::category_allowed()) {
            $scopes[] = self::CATEGORY_DESTRUCTIVE;
        }
        return [
            'inline' => [
                'secret_header'      => self::HEADER_SECRET,
                'decision_header'    => self::HEADER_DECISION,
                'remember_header'    => self::HEADER_REMEMBER,
                'secret_ttl_seconds' => $ttl,
                'trusted_runtime'    => true,
            ],
            'runtime_signature' => [
                'version'           => runtime_signature::VERSION,
                'required'          => true,
                'runtimes'          => self::verifiable_runtimes(),
                'max_skew_seconds'  => runtime_signature::MAX_SKEW,
                'nonce_ttl_seconds' => runtime_signature::NONCE_TTL,
            ],
            'grants' => [
                'enabled'          => !self::killed() && self::grants_enabled(),
                'header'           => self::HEADER_GRANT,
                'status_header'    => self::HEADER_GRANT_STATUS,
                'scopes'           => $scopes,
                'financial_scopes' => ['tool'],
                'durations'        => $durations,
                'trusted_runtime'  => true,
                // The query part lets a client append its parameters with "&" as on the other platforms.
                'request_url'      => $pages . '/grantrequest.php?servio=1',
                'exchange_url'     => $api . '/grants.php',
                'revoke_url'       => $api . '/grants.php?action=revoke',
                'manage_url'       => $pages . '/aipermissions.php',
            ],
        ];
    }
}
