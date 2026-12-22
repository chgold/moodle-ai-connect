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
 * One row per AI tool call (REST tool endpoint and native MCP endpoint), 2.4.0.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\local;

/**
 * Tool-call audit table local_aiconnect_audit: written by {@see tool_gateway} for both channels (rest, mcp).
 *
 * The audit id (aud_ + 24 hex) goes back to the client in the X-Servio-Audit-Id header and, on MCP, in
 * _meta["ai.goldnat/auditId"]. Rows older than 90 days are removed lazily. No tool arguments or results are stored.
 */
class audit_log {
    /** @var int Days a row is kept. */
    public const RETENTION_DAYS = 90;

    /**
     * Record one call. Never throws: a failed write returns ''.
     *
     * @param int    $userid   The token's user.
     * @param string $clientid The token's client.
     * @param string $channel  Channel: rest or mcp.
     * @param string $tool     Tool name as called.
     * @param string $outcome  One of allowed, pending, denied, rate_limited, failed.
     * @param int    $status   HTTP status of the Servio answer.
     * @param string $code     Machine code of a refusal / failure.
     * @param string $confid   Confirmation id of a gated call.
     * @return string The audit id, or '' when the row could not be written.
     */
    public static function record(
        int $userid,
        string $clientid,
        string $channel,
        string $tool,
        string $outcome,
        int $status,
        string $code = '',
        string $confid = ''
    ): string {
        global $DB;
        try {
            $id = 'aud_' . bin2hex(random_bytes(12));
            $DB->insert_record('local_aiconnect_audit', (object) [
                'audit_id'    => $id,
                'user_id'     => max(0, $userid),
                'client_id'   => \core_text::substr($clientid, 0, 100),
                'channel'     => \core_text::substr($channel, 0, 20),
                'tool'        => \core_text::substr($tool, 0, 120),
                'outcome'     => \core_text::substr($outcome, 0, 20),
                'httpstatus'  => max(0, $status),
                'errorcode'   => \core_text::substr($code, 0, 64),
                'confid'      => \core_text::substr($confid, 0, 40),
                'timecreated' => time(),
            ]);
            if (random_int(1, 200) === 1) {
                $DB->delete_records_select('local_aiconnect_audit', 'timecreated < ?', [time() - self::RETENTION_DAYS * DAYSECS]);
            }
            return $id;
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Outcome word for a Servio answer.
     *
     * @param int $status HTTP status.
     * @return string allowed | pending | denied | rate_limited | failed.
     */
    public static function outcome_for(int $status): string {
        if ($status >= 200 && $status < 300) {
            return $status === 202 ? 'pending' : 'allowed';
        }
        if ($status === 429) {
            return 'rate_limited';
        }
        if (in_array($status, [401, 403, 404], true)) {
            return 'denied';
        }
        return 'failed';
    }
}
