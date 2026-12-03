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
 * License client for the Pro tool-set (validates against the Servio license server).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\module;

defined('MOODLE_INTERNAL') || die();

/**
 * Resolves the Pro edition from a verified license key.
 *
 * Per-plugin validation: each Pro sibling plugin (teacher/student/admin) has
 * its own license_key stored under its own component. is_valid_for() reads
 * the plugin-scoped key + caches the slug-matched status per plugin.
 */
class license_client {
    /** @var string Default license validation endpoint. */
    private const API_URL = 'https://goldnat.ai/api/licenses/public/validate';

    /** @var string Config key holding the cached status JSON (per plugin). */
    private const CACHE_KEY = 'license_status';

    /** @var int Cache lifetime in seconds (24h — aligned with refund policy). */
    private const CACHE_TTL = 86400;

    /** @var int After a failed check (server unreachable), retry after this many seconds. */
    private const RETRY_AFTER_FAILURE = 3600;

    /** @var int Longest fail-open grace in hours; the site setting can only lower it. */
    public const GRACE_MAX_HOURS = 72;

    /** @var string[] Statuses that grant Pro. */
    private const VALID = ['valid', 'valid_no_updates'];

    /** @var string Status written when the licence server could not be reached. */
    private const UNREACHABLE = 'unreachable';

    /**
     * Slug-scoped grant check on a server answer. Requires a VALID status and the matching
     * plugin_slug so another plugin's licence can't unlock this one. An outage verdict never
     * grants by itself (2.2.15): see {@see in_grace()}.
     *
     * @param array|null $data Decoded validation response or cache.
     * @param string $expected_slug Slug this plugin expects on the response.
     * @return bool Whether Pro is granted for the expected slug.
     */
    private static function grants(?array $data, string $expected_slug): bool {
        if ($data === null) {
            return false;
        }
        return in_array($data['status'] ?? '', self::VALID, true)
            && ($data['plugin_slug'] ?? '') === $expected_slug;
    }

    /**
     * Grace window in seconds: the site setting local_aiconnect/license_grace_hours, clamped to 0..72 h.
     *
     * @return int
     */
    public static function grace_seconds(): int {
        $hours = get_config('local_aiconnect', 'license_grace_hours');
        $hours = ($hours === false || $hours === '' || $hours === null) ? self::GRACE_MAX_HOURS : (int)$hours;
        return max(0, min(self::GRACE_MAX_HOURS, $hours)) * 3600;
    }

    /**
     * Bounded fail-open: while the licence server cannot be reached, Pro stays on only if THIS key
     * was validated successfully for THIS product within the grace window. An unknown / fabricated
     * key, or a key that was never validated, gets nothing.
     *
     * @param array $verdict Cached verdict (already bound to the current key).
     * @param string $expected_slug Slug this plugin expects.
     * @return bool
     */
    private static function in_grace(array $verdict, string $expected_slug): bool {
        $at = (int)($verdict['last_valid_at'] ?? 0);
        if ($at <= 0 || ($verdict['last_valid_slug'] ?? '') !== $expected_slug) {
            return false;
        }
        return (time() - $at) <= self::grace_seconds();
    }

    /**
     * Whether the given Pro plugin has a valid license.
     *
     * @param string $component Moodle component name (e.g. 'local_aiconnectteacher').
     * @param string $expected_slug Servio slug this plugin expects (e.g. 'moodle-teacher-ai-connect').
     * @return bool True when a valid licence exists, or the server is unreachable and this key was
     *              validated for this product within the grace window.
     */
    public static function is_valid_for(string $component, string $expected_slug): bool {
        $key = trim((string)(getenv('AICONNECT_LICENSE_KEY')
            ?: get_config($component, 'license_key')));
        if ($key === '') {
            return false;
        }
        $keyhash = hash('sha256', $key);

        // A cached verdict belongs to the key it was given for; another key starts from nothing.
        $cached = self::read_cache($component);
        if ($cached !== null && ($cached['key_hash'] ?? '') !== $keyhash) {
            $cached = null;
        }

        if ($cached !== null && isset($cached['checked_at'])) {
            $age = time() - (int)$cached['checked_at'];
            if (($cached['status'] ?? '') === self::UNREACHABLE) {
                if ($age < self::RETRY_AFTER_FAILURE) {
                    return self::in_grace($cached, $expected_slug);
                }
            } else if ($age < self::CACHE_TTL) {
                return self::grants($cached, $expected_slug);
            }
        }

        $resp = self::call_server($key);
        if ($resp === null) {
            // Server unreachable: keep the last success (if any) and decide by the bounded grace.
            $verdict = [
                'status'          => self::UNREACHABLE,
                'key_hash'        => $keyhash,
                'last_valid_at'   => $cached['last_valid_at'] ?? null,
                'last_valid_slug' => $cached['last_valid_slug'] ?? null,
            ];
            self::write_cache($component, $verdict);
            return self::in_grace($verdict, $expected_slug);
        }

        $resp['key_hash'] = $keyhash;
        if (self::grants($resp, $expected_slug)) {
            $resp['last_valid_at'] = time();
            $resp['last_valid_slug'] = $expected_slug;
        } else {
            // A definitive "no" (invalid, expired, other product) ends any grace.
            $resp['last_valid_at'] = null;
            $resp['last_valid_slug'] = null;
        }
        self::write_cache($component, $resp);
        return self::grants($resp, $expected_slug);
    }

    /**
     * Legacy accessor kept for backward-compatible callers. Uses the teacher
     * slug as the historical default. New callers must use is_valid_for().
     *
     * @return string 'pro' or 'free'.
     */
    public static function resolve_edition(): string {
        return self::is_valid_for('local_aiconnect', 'moodle-teacher-ai-connect') ? 'pro' : 'free';
    }

    /**
     * @param string $component Moodle component the cache belongs to.
     * @return array|null Decoded cache or null when absent.
     */
    private static function read_cache(string $component): ?array {
        $raw = get_config($component, self::CACHE_KEY);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /**
     * @param string $component Moodle component to scope the cache to.
     * @param array $status Status payload to persist.
     */
    private static function write_cache(string $component, array $status): void {
        $status['checked_at'] = time();
        set_config(self::CACHE_KEY, json_encode($status), $component);
    }

    /**
     * @param string $key License key.
     * @return array|null Decoded server response, or null on any failure.
     */
    private static function call_server(string $key): ?array {
        $url = getenv('AICONNECT_LICENSE_URL') ?: self::API_URL;
        $payload = json_encode([
            'license_key'   => $key,
            'domain'        => self::current_domain(),
            'addon_version' => get_config('local_aiconnect', 'version') ?: '1.0.0',
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $result = curl_exec($ch);
        $errno  = curl_errno($ch);
        $code   = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $code < 200 || $code >= 300 || !is_string($result) || $result === '') {
            return null;
        }
        $decoded = json_decode($result, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return string Lowercased host of the site URL.
     */
    private static function current_domain(): string {
        global $CFG;
        $host = parse_url($CFG->wwwroot ?? '', PHP_URL_HOST);
        return strtolower($host ?: 'localhost');
    }
}
