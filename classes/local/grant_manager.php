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
 * Standing grants ("approve and remember") of the user confirmation flow (v2).
 *
 * A grant lets ONE user's ONE connection run one tool (or every destructive tool)
 * without asking, for a limited time or until the user removes it. Rules: grant_policy.
 * Storage: table local_aiconnect_grant (one row per grant; a grant token and a grant
 * code are stored as HMAC only).
 *
 * A grant only skips the confirmation step: the tool still runs as the user, with the
 * token's scope, the user's Moodle capabilities, course/activity access and the tool's
 * own checks.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\local;

/**
 * Grants store.
 */
class grant_manager {
    /** @var string Grants table. */
    public const TABLE = 'local_aiconnect_grant';

    /** @var string[] Events shown in the user's grant history. */
    public const HISTORY_EVENTS = ['autonomy_granted', 'grant_token_issued', 'autonomy_revoked', 'grant_revoked_runtime',
        'grant_refused', 'grant_token_refused', 'grant_requested'];

    /**
     * Time zone of a user (Moodle profile, else the site's default).
     *
     * @param int $userid User.
     * @return string
     */
    public static function user_timezone(int $userid): string {
        global $DB;
        $user = $DB->get_record('user', ['id' => $userid], 'id, timezone');
        try {
            return \core_date::get_user_timezone($user ?: null);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * May this user be offered "approve and remember" for this tool now?
     *
     * @param int    $userid User.
     * @param string $tool   Tool.
     * @param string $risk   Risk.
     * @return bool
     */
    public static function offered_for(int $userid, string $tool, string $risk): bool {
        return grant_policy::user_may_grant($userid) && grant_policy::refusal($tool, $risk, 'tool', '1h') === null;
    }

    /**
     * Create a grant for the connection (and runtime) of a request.
     *
     * @param int    $userid     The user.
     * @param array  $row        tool, risk, clientkey, clientid, runtime.
     * @param string $scope      'tool' or 'category'.
     * @param string $duration   '1h', 'today', 'conversation' or 'permanent'.
     * @param string $via        confirm_page, inline_signed, permissions_page, grant_request.
     * @param bool   $withtoken  Bind the grant to a new grant token (signed runtime only).
     * @return array grant_id, token (or null), expires, error (when refused)
     */
    public static function create_grant(
        int $userid,
        array $row,
        string $scope,
        string $duration,
        string $via,
        bool $withtoken
    ): array {
        global $DB;
        $tool = (string) $row['tool'];
        $risk = (string) ($row['risk'] ?? 'destructive');
        $client = \core_text::substr((string) $row['clientkey'], 0, 120);
        $clientid = (string) ($row['clientid'] ?? '');
        $runtime = \core_text::substr((string) ($row['runtime'] ?? ''), 0, 40);
        $fail = static function (string $error) use ($userid, $tool, $clientid): array {
            confirmation::log('grant_refused', '', $userid, $tool, $clientid, ['reason' => $error]);
            self::trigger('grant_refused', 0, $userid, $tool, $clientid, ['reason' => $error]);
            return ['grant_id' => 0, 'token' => null, 'expires' => 0, 'error' => $error];
        };
        if (!grant_policy::user_may_grant($userid)) {
            return $fail('no_permission');
        }
        $refusal = grant_policy::refusal($scope === 'category' ? '' : $tool, $risk, $scope, $duration);
        if ($refusal === null && $scope === 'category' && grant_policy::never_grantable($tool) && $tool !== '') {
            // The request's own tool is on the "never" list: it never runs under any grant.
            $refusal = 'never_grantable';
        }
        if ($refusal === null && $client === '') {
            $refusal = 'no_client';
        }
        if ($refusal === null && $withtoken && $runtime === '') {
            $refusal = 'client_not_trusted';
        }
        if ($refusal !== null) {
            return $fail($refusal);
        }
        $now = time();
        $target = grant_policy::grant_target($tool, $scope);
        $expires = grant_policy::expires_for($duration, $now, self::user_timezone($userid));
        $id = 0;
        $token = null;
        try {
            if (!$withtoken) {
                // A token-less grant of the same user + connection + runtime + target is extended.
                $rows = $DB->get_records_select(
                    self::TABLE,
                    "userid = ? AND clientkey = ? AND tool = ? AND COALESCE(runtime, '') = ? AND revoked = 0
                     AND state = 'active' AND COALESCE(tokenhash, '') = '' AND (expires = 0 OR expires > ?)",
                    [$userid, $client, $target, $runtime, $now],
                    'id DESC',
                    'id',
                    0,
                    1
                );
                $id = $rows ? (int) reset($rows)->id : 0;
            }
            if ($id) {
                $DB->update_record(self::TABLE, (object) ['id' => $id, 'scopetype' => $scope, 'duration' => $duration,
                    'expires' => $expires]);
            } else {
                $insert = (object) [
                    'userid'      => $userid,
                    'tool'        => \core_text::substr($target, 0, 120),
                    'clientkey'   => $client,
                    'clientid'    => \core_text::substr($clientid, 0, 128),
                    'runtime'     => $runtime,
                    'scopetype'   => $scope,
                    'duration'    => $duration,
                    'timegranted' => $now,
                    'grantedvia'  => \core_text::substr($via, 0, 40),
                    'expires'     => $expires,
                    'revoked'     => 0,
                    'state'       => 'active',
                    'tokenhash'   => '',
                    'tokenprefix' => '',
                    'codehash'    => '',
                    'codechallenge' => '',
                    'codeexpires' => 0,
                    'usecount'    => 0,
                    'lastused'    => 0,
                    'lastusedip'  => '',
                ];
                if ($withtoken) {
                    $token = grant_policy::new_secret('sgr_');
                    $insert->tokenhash = grant_policy::hash_secret($token);
                    $insert->tokenprefix = substr($token, 0, 10);
                }
                $id = (int) $DB->insert_record(self::TABLE, $insert);
            }
        } catch (\Throwable $e) {
            debugging('local_aiconnect: grant not stored: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return $fail('not_created');
        }
        if (!$id) {
            return $fail('not_created');
        }
        $event = $withtoken ? 'grant_token_issued' : 'autonomy_granted';
        $detail = ['grant_id' => $id, 'duration' => $duration, 'via' => $via] + ($runtime !== '' ? ['runtime' => $runtime] : []);
        confirmation::log($event, '', $userid, $target, $clientid, $detail);
        self::trigger('grant_created', $id, $userid, $target, $clientid, $detail);
        self::notify_grant($userid, $id, $target, $client, $runtime, $expires);
        return ['grant_id' => $id, 'token' => $token, 'expires' => $expires];
    }

    /**
     * Trigger a Moodle event (logstore) for a grant step. Never blocks the step.
     *
     * @param string $name     grant_created | grant_revoked | grant_used | grant_refused.
     * @param int    $grantid  Grant id (0 when none).
     * @param int    $userid   Owner.
     * @param string $tool     Tool / target.
     * @param string $clientid Client.
     * @param array  $other    Extra (no secrets).
     */
    public static function trigger(
        string $name,
        int $grantid,
        int $userid,
        string $tool,
        string $clientid,
        array $other = []
    ): void {
        try {
            $class = '\\local_aiconnect\\event\\' . $name;
            $class::create([
                'objectid'      => $grantid ?: null,
                'context'       => \context_user::instance($userid),
                'relateduserid' => $userid,
                'other'         => ['tool' => $tool, 'clientid' => $clientid] + array_map(
                    static fn($v) => is_scalar($v) ? $v : json_encode($v),
                    $other
                ),
            ])->trigger();
        } catch (\Throwable $e) {
            debugging('local_aiconnect: grant event ' . $name . ' failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * A new grant is a safety signal against a hijacked session.
     *
     * No e-mail by default: the user gets a Moodle notification (the bell — message
     * provider "grantcreated", popup only; e-mail is not allowed for it) that says
     * "{app} may now run {tool} without asking you — Manage". When the site owner turns
     * on "E-mail on a new grant", an e-mail is sent as well. Never blocks the grant.
     *
     * @param int    $userid   User.
     * @param int    $grantid  Grant.
     * @param string $target   Tool or category.
     * @param string $client   Connection key.
     * @param string $runtime  Runtime ('' = none).
     * @param int    $expires  Expiry (0 = until removed).
     */
    private static function notify_grant(
        int $userid,
        int $grantid,
        string $target,
        string $client,
        string $runtime,
        int $expires
    ): void {
        global $DB;
        try {
            $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0]);
            if (!$user) {
                return;
            }
            $lang = confirmation::user_lang($userid);
            $label = self::client_label($runtime, $client);
            $sm = get_string_manager();
            $sentence = self::grant_sentence($label, $target, $lang);
            $until = $expires > 0 ? userdate($expires, '', \core_date::get_user_timezone($user))
                : $sm->get_string('perm_until_revoked', 'local_aiconnect', null, $lang);
            $url = new \moodle_url('/local/aiconnect/aipermissions.php');
            $subject = $sm->get_string('grant_notice_subject', 'local_aiconnect', null, $lang);
            $body = $sentence . ' ' . $sm->get_string('grant_notice_until', 'local_aiconnect', $until, $lang) . ' '
                . $sm->get_string('grant_notice_manage', 'local_aiconnect', $url->out(false), $lang);

            $message = new \core\message\message();
            $message->component = 'local_aiconnect';
            $message->name = 'grantcreated';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->subject = $subject;
            $message->fullmessage = $body;
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = s($sentence) . ' '
                . s($sm->get_string('grant_notice_until', 'local_aiconnect', $until, $lang));
            $message->smallmessage = $sentence;
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = $sm->get_string('perm_heading', 'local_aiconnect', null, $lang);
            message_send($message);

            if (grant_policy::email_on_grant()) {
                email_to_user($user, \core_user::get_noreply_user(), $subject, $body);
            }
        } catch (\Throwable $e) {
            // A failed notification never blocks the grant.
            debugging('local_aiconnect: grant notice failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Sentence "{client} may now run {what} without asking you.".
     *
     * @param string $client Label.
     * @param string $target Tool or category.
     * @param string $lang   Language.
     * @return string
     */
    public static function grant_sentence(string $client, string $target, string $lang): string {
        $sm = get_string_manager();
        if ($target === grant_policy::CATEGORY_DESTRUCTIVE) {
            return $sm->get_string('grant_sentence_category', 'local_aiconnect', $client, $lang);
        }
        return $sm->get_string('grant_sentence_tool', 'local_aiconnect', (object) ['client' => $client, 'tool' => $target], $lang);
    }

    /**
     * The app's name a user sees: the signed runtime ("goldnat (goldnat.ai)"), else the
     * registered name of the OAuth client.
     *
     * @param string $runtime   Runtime ('' = none).
     * @param string $clientkey Connection key "rest:client_id".
     * @return string
     */
    public static function client_label(string $runtime, string $clientkey): string {
        global $DB;
        if ($runtime !== '') {
            return runtime_signature::label($runtime);
        }
        $parts = explode(':', $clientkey, 2);
        $id = $parts[1] ?? $parts[0];
        if ($parts[0] === 'rest' && $id !== '') {
            $name = $DB->get_field('local_aiconnect_clients', 'client_name', ['client_id' => $id]);
            if (is_string($name) && $name !== '') {
                return $name;
            }
        }
        return $id !== '' ? $id : '-';
    }

    /**
     * The grant that lets this call run without asking, or null.
     *
     * @param int         $userid  Calling user.
     * @param string      $tool    Full tool name.
     * @param string      $client  Connection key.
     * @param string      $risk    'financial' or 'destructive'.
     * @param string      $token   Value of X-Servio-Grant ('' = none).
     * @param string|null $status  Out: value for X-Servio-Grant-Status when a presented token was not used.
     * @param string      $runtime The runtime that signed the call ('' = unsigned).
     * @return \stdClass|null
     */
    public static function usable_grant(
        int $userid,
        string $tool,
        string $client,
        string $risk,
        string $token,
        ?string &$status,
        string $runtime
    ): ?\stdClass {
        global $DB;
        $status = null;
        try {
            if ($token !== '') {
                $checked = self::check_presented_token($userid, $tool, $client, $risk, $token, $runtime);
                if ($checked instanceof \stdClass) {
                    return $checked;
                }
                $status = $checked;
            }
            if (grant_policy::killed() || !grant_policy::user_may_grant($userid) || grant_policy::never_grantable($tool)) {
                return null;
            }
            [$insql, $params] = $DB->get_in_or_equal([$tool, grant_policy::CATEGORY_DESTRUCTIVE]);
            $rows = $DB->get_records_select(
                self::TABLE,
                "userid = ? AND clientkey = ? AND tool $insql AND revoked = 0 AND state = 'active'
                 AND COALESCE(tokenhash, '') = ''",
                array_merge([$userid, $client], $params),
                'id DESC',
                '*',
                0,
                10
            );
        } catch (\Throwable $e) {
            // Table missing before the upgrade ran: no grant.
            return null;
        }
        $now = time();
        foreach ($rows as $row) {
            // A grant given to a signed runtime is used only by calls that runtime signs.
            if ((string) $row->runtime !== '' && (string) $row->runtime !== $runtime) {
                continue;
            }
            if (grant_policy::in_force($row, $now) && grant_policy::covers($row, $tool, $risk)) {
                return $row;
            }
        }
        return null;
    }

    /**
     * A grant token in X-Servio-Grant.
     *
     * @param int    $userid  User.
     * @param string $tool    Tool.
     * @param string $client  Connection key.
     * @param string $risk    Risk.
     * @param string $token   Token.
     * @param string $runtime Runtime of the call.
     * @return \stdClass|string The grant row when usable for THIS call, else a status:
     *     invalid | unsigned | other_client | revoked | off | expired | not_covering.
     */
    private static function check_presented_token(
        int $userid,
        string $tool,
        string $client,
        string $risk,
        string $token,
        string $runtime
    ) {
        global $DB;
        if (!grant_policy::looks_like($token, 'sgr_')) {
            return 'invalid';
        }
        if ($runtime === '') {
            // Honoured only on a call signed by a trusted runtime (the runtime keeps the token).
            return 'unsigned';
        }
        $row = $DB->get_record(self::TABLE, ['tokenhash' => grant_policy::hash_secret($token)]);
        if (!$row) {
            return 'invalid';
        }
        if ((int) $row->userid !== $userid || (string) $row->clientkey !== $client || (string) $row->runtime !== $runtime) {
            confirmation::log(
                'grant_token_refused',
                '',
                (int) $row->userid,
                $tool,
                (string) $row->clientid,
                ['grant_id' => (int) $row->id, 'by_user' => $userid]
            );
            return 'other_client';
        }
        if (!empty($row->revoked)) {
            return 'revoked';
        }
        if (grant_policy::killed() || !grant_policy::user_may_grant($userid)) {
            return 'off';
        }
        if (!grant_policy::in_force($row, time())) {
            return empty($row->expires) ? 'off' : 'expired';
        }
        if (grant_policy::never_grantable($tool) || !grant_policy::covers($row, $tool, $risk)) {
            return 'not_covering';
        }
        return $row;
    }

    /**
     * A run under a grant: counted on the grant + an audit row + a Moodle event.
     *
     * @param \stdClass $grant Grant row.
     * @param string    $tool  Tool.
     * @param string    $event Audit event ('' = count only).
     * @param string    $confid Confirmation id ('' when none).
     */
    public static function use_grant(
        \stdClass $grant,
        string $tool,
        string $event = 'autonomous_execute',
        string $confid = ''
    ): void {
        global $DB;
        $DB->execute(
            'UPDATE {' . self::TABLE . '} SET usecount = usecount + 1, lastused = ?, lastusedip = ? WHERE id = ?',
            [time(), \core_text::substr((string) getremoteaddr(), 0, 45), (int) $grant->id]
        );
        if ($event !== '') {
            confirmation::log(
                $event,
                $confid,
                (int) $grant->userid,
                $tool,
                (string) $grant->clientid,
                ['grant_id' => (int) $grant->id]
            );
            self::trigger('grant_used', (int) $grant->id, (int) $grant->userid, $tool, (string) $grant->clientid);
        }
    }

    /**
     * One grant row of a user (any state), or null.
     *
     * @param int $grantid Grant.
     * @param int $userid  Owner.
     * @return \stdClass|null
     */
    public static function load(int $grantid, int $userid): ?\stdClass {
        global $DB;
        $row = $DB->get_record(self::TABLE, ['id' => $grantid, 'userid' => $userid]);
        return $row ?: null;
    }

    /**
     * Revoke one of the user's grants: the next call asks again.
     *
     * @param int    $grantid Grant.
     * @param int    $userid  Owner.
     * @param string $via     'user_page' or 'runtime'.
     * @return bool True when a live grant of this user was revoked.
     */
    public static function revoke_grant(int $grantid, int $userid, string $via = 'user_page'): bool {
        global $DB;
        $row = self::load($grantid, $userid);
        if (!$row || !empty($row->revoked)) {
            return false;
        }
        $claim = time();
        $DB->execute(
            'UPDATE {' . self::TABLE . '} SET revoked = ? WHERE id = ? AND userid = ? AND revoked = 0',
            [$claim, $grantid, $userid]
        );
        if ((int) $DB->get_field(self::TABLE, 'revoked', ['id' => $grantid]) === 0) {
            return false;
        }
        $event = $via === 'runtime' ? 'grant_revoked_runtime' : 'autonomy_revoked';
        confirmation::log($event, '', $userid, (string) $row->tool, (string) $row->clientid, ['grant_id' => $grantid]);
        self::trigger('grant_revoked', $grantid, $userid, (string) $row->tool, (string) $row->clientid, ['via' => $via]);
        return true;
    }

    /**
     * The runtime revokes its own grant token (conversation end, toggle off).
     *
     * @param int    $userid Token owner.
     * @param string $client Connection key.
     * @param string $token  Grant token.
     * @return bool
     */
    public static function revoke_by_token(int $userid, string $client, string $token): bool {
        global $DB;
        if (!grant_policy::looks_like($token, 'sgr_')) {
            return false;
        }
        $row = $DB->get_record(self::TABLE, ['tokenhash' => grant_policy::hash_secret($token)]);
        if (!$row || (int) $row->userid !== $userid || (string) $row->clientkey !== $client) {
            return false;
        }
        return !empty($row->revoked) || self::revoke_grant((int) $row->id, $userid, 'runtime');
    }

    /**
     * The user's grants in force (newest first).
     *
     * @param int         $userid User.
     * @param string|null $client Only this connection key (null = all).
     * @return array<int,\stdClass>
     */
    public static function list_grants(int $userid, ?string $client = null): array {
        global $DB;
        try {
            $sql = "userid = ? AND revoked = 0 AND state = 'active' AND (expires = 0 OR expires > ?)";
            $params = [$userid, time()];
            if ($client !== null) {
                $sql .= ' AND clientkey = ?';
                $params[] = $client;
            }
            return array_values($DB->get_records_select(self::TABLE, $sql, $params, 'id DESC', '*', 0, 100));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * The user's other WAITING requests that a grant covers.
     *
     * Pending and not expired, same connection (and same runtime for a runtime's grant):
     * the same tool for a per-tool grant; every destructive tool for a category grant (a
     * financial tool only by its own per-tool grant); never a tool on the "never" list.
     *
     * @param int             $userid    User.
     * @param \stdClass|array $grant     Grant row or hypothetical_grant().
     * @param string          $excludeid Confirmation to leave out.
     * @return array<int,\stdClass> Pending rows, oldest first.
     */
    public static function covered_waiting(int $userid, $grant, string $excludeid = ''): array {
        global $DB;
        $g = (array) $grant;
        $now = time();
        if ($userid <= 0 || grant_policy::killed() || !grant_policy::in_force($g, $now)) {
            return [];
        }
        $rows = $DB->get_records_select(
            confirmation::TABLE,
            "userid = ? AND clientkey = ? AND status = 'pending' AND expiresat > ? AND confid <> ?",
            [$userid, (string) $g['clientkey'], $now, $excludeid],
            'id ASC',
            '*',
            0,
            100
        );
        $out = [];
        foreach ($rows as $r) {
            if ((string) ($g['runtime'] ?? '') !== '' && (string) $r->runtime !== (string) $g['runtime']) {
                continue;
            }
            $risk = (string) $r->risk !== '' ? (string) $r->risk : 'destructive';
            if (grant_policy::never_grantable((string) $r->tool) || !grant_policy::covers($g, (string) $r->tool, $risk)) {
                continue;
            }
            $out[] = $r;
        }
        return $out;
    }

    /**
     * The grant "Approve and remember" would create for a request (to count what it would cover).
     *
     * @param \stdClass $action Pending row.
     * @param string    $scope  'tool' or 'category'.
     * @return array
     */
    public static function hypothetical_grant(\stdClass $action, string $scope): array {
        return [
            'tool'      => grant_policy::grant_target((string) $action->tool, $scope === 'category' ? 'category' : 'tool'),
            'clientkey' => (string) $action->clientkey,
            'runtime'   => (string) ($action->runtime ?? ''),
            'revoked'   => 0,
            'state'     => 'active',
            'expires'   => time() + HOURSECS,
        ];
    }

    /**
     * Registered redirect URIs of an OAuth client (exact strings).
     *
     * @param string $clientid Client.
     * @return string[]
     */
    public static function registered_uris(string $clientid): array {
        global $DB;
        $raw = $DB->get_field('local_aiconnect_clients', 'redirect_uris', ['client_id' => $clientid]);
        return $raw === false ? [] : \local_aiconnect\lib\redirect_uri::registered_list((string) $raw);
    }

    /**
     * The runtime a grant REQUEST is for, or ''.
     *
     * The request is a page in the user's browser — it cannot be signed. The one-time
     * code may only travel to an address registered for the runtime's OWN OAuth client
     * (exact match), and only a call that runtime signs can exchange it. The copy-the-code
     * address is accepted only when the request's client IS the runtime's client.
     *
     * @param string $clientid    Client of the user's connection.
     * @param string $redirecturi Redirect URI of the request.
     * @return string
     */
    public static function grant_request_runtime(string $clientid, string $redirecturi): string {
        if ($clientid === '' || $redirecturi === '') {
            return '';
        }
        foreach (grant_policy::verifiable_runtimes() as $runtime) {
            foreach (runtime_signature::clients_of($runtime) as $own) {
                if (!in_array($redirecturi, self::registered_uris($own), true)) {
                    continue;
                }
                if ($clientid === $own || stripos($redirecturi, 'https://') === 0) {
                    return $runtime;
                }
            }
        }
        return '';
    }

    /**
     * The user allowed a grant request of a trusted runtime.
     *
     * A grant row waits in state 'awaiting_exchange' with a one-time grant code
     * (5 minutes, PKCE S256); the runtime exchanges it with a SIGNED call.
     *
     * @param int    $userid    User.
     * @param string $clientid  Connection client.
     * @param string $tool      Tool ('' for category).
     * @param string $risk      Risk of the tool.
     * @param string $scope     'tool' or 'category'.
     * @param string $duration  Duration.
     * @param string $challenge PKCE S256 challenge.
     * @param string $runtime   Runtime.
     * @return array code (or null), grant_id, error
     */
    public static function create_grant_request(
        int $userid,
        string $clientid,
        string $tool,
        string $risk,
        string $scope,
        string $duration,
        string $challenge,
        string $runtime
    ): array {
        global $DB;
        $fail = static fn(string $e): array => ['code' => null, 'grant_id' => 0, 'error' => $e];
        if (!grant_policy::user_may_grant($userid)) {
            return $fail('no_permission');
        }
        if ($runtime === '' || !in_array($runtime, grant_policy::verifiable_runtimes(), true)) {
            return $fail('client_not_trusted');
        }
        $refusal = grant_policy::refusal($scope === 'category' ? '' : $tool, $risk, $scope, $duration);
        if ($refusal !== null) {
            return $fail($refusal);
        }
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge)) {
            return $fail('bad_challenge');
        }
        $now = time();
        $code = grant_policy::new_secret('sgc_');
        $target = grant_policy::grant_target($tool, $scope);
        $id = (int) $DB->insert_record(self::TABLE, (object) [
            'userid'        => $userid,
            'tool'          => \core_text::substr($target, 0, 120),
            'clientkey'     => 'rest:' . \core_text::substr($clientid, 0, 100),
            'clientid'      => \core_text::substr($clientid, 0, 128),
            'runtime'       => \core_text::substr($runtime, 0, 40),
            'scopetype'     => $scope,
            'duration'      => $duration,
            'timegranted'   => $now,
            'grantedvia'    => 'grant_request',
            'expires'       => grant_policy::expires_for($duration, $now, self::user_timezone($userid)),
            'revoked'       => 0,
            'state'         => 'awaiting_exchange',
            'tokenhash'     => '',
            'tokenprefix'   => '',
            'codehash'      => grant_policy::hash_secret($code),
            'codechallenge' => $challenge,
            'codeexpires'   => $now + grant_policy::GRANT_CODE_TTL,
            'usecount'      => 0,
            'lastused'      => 0,
            'lastusedip'    => '',
        ]);
        if (!$id) {
            return $fail('not_created');
        }
        confirmation::log('grant_requested', '', $userid, $target, $clientid, ['grant_id' => $id, 'runtime' => $runtime]);
        return ['code' => $code, 'grant_id' => $id, 'error' => null];
    }

    /**
     * The runtime exchanges the one-time grant code for the grant token.
     *
     * Same user + same connection as the access token, the runtime the user approved,
     * PKCE verifier, single use (atomic state change).
     *
     * @param int    $userid   Token owner.
     * @param string $clientid Token client.
     * @param string $code     Grant code.
     * @param string $verifier PKCE verifier.
     * @param string $runtime  Signed runtime.
     * @return array token + row, or error
     */
    public static function exchange_grant_code(
        int $userid,
        string $clientid,
        string $code,
        string $verifier,
        string $runtime
    ): array {
        global $DB;
        $bad = ['error' => 'invalid_grant'];
        if (!grant_policy::looks_like($code, 'sgc_') || $runtime === '') {
            return $bad;
        }
        $row = $DB->get_record(self::TABLE, ['codehash' => grant_policy::hash_secret($code), 'state' => 'awaiting_exchange']);
        if (
            !$row || (int) $row->userid !== $userid || 'rest:' . $clientid !== (string) $row->clientkey
            || (string) $row->runtime !== $runtime
        ) {
            return $bad;
        }
        if ((int) $row->codeexpires < time() || !grant_policy::user_may_grant($userid) || grant_policy::killed()) {
            return $bad;
        }
        $expected = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if ($verifier === '' || !hash_equals((string) $row->codechallenge, $expected)) {
            return $bad;
        }
        $token = grant_policy::new_secret('sgr_');
        $DB->execute(
            'UPDATE {' . self::TABLE . "} SET state = 'active', codehash = '', tokenhash = ?, tokenprefix = ?
              WHERE id = ? AND state = 'awaiting_exchange'",
            [grant_policy::hash_secret($token), substr($token, 0, 10), (int) $row->id]
        );
        $now = $DB->get_record(self::TABLE, ['id' => (int) $row->id]);
        if (!$now || $now->state !== 'active' || !hash_equals((string) $now->tokenhash, grant_policy::hash_secret($token))) {
            return $bad;
        }
        $detail = ['grant_id' => (int) $row->id, 'via' => 'grant_request', 'runtime' => $runtime];
        confirmation::log('grant_token_issued', '', $userid, (string) $row->tool, (string) $row->clientid, $detail);
        self::trigger('grant_created', (int) $row->id, $userid, (string) $row->tool, (string) $row->clientid, $detail);
        self::notify_grant($userid, (int) $row->id, (string) $row->tool, (string) $row->clientkey, $runtime, (int) $row->expires);
        return ['token' => $token, 'row' => $now];
    }

    /**
     * A grant row without secrets (grants API).
     *
     * @param \stdClass $row Row.
     * @return array
     */
    public static function public_grant(\stdClass $row): array {
        $category = (string) $row->tool === grant_policy::CATEGORY_DESTRUCTIVE;
        $iso = static fn($t) => (int) $t > 0 ? gmdate('c', (int) $t) : null;
        return [
            'grant_id'     => (int) $row->id,
            'scope'        => $category ? grant_policy::CATEGORY_DESTRUCTIVE : 'tool',
            'tool'         => $category ? null : (string) $row->tool,
            'duration'     => (string) $row->duration,
            'token_bound'  => (string) $row->tokenprefix !== '',
            'created_at'   => $iso($row->timegranted),
            'expires_at'   => $iso($row->expires),
            'last_used_at' => $iso($row->lastused),
            'use_count'    => (int) $row->usecount,
        ];
    }

    /**
     * Latest grant events of one user (permissions page history).
     *
     * @param int $userid User.
     * @param int $limit  Max rows.
     * @return array<int,\stdClass>
     */
    public static function history(int $userid, int $limit = 20): array {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal(self::HISTORY_EVENTS);
        return array_values($DB->get_records_select(
            confirmation::LOG,
            "userid = ? AND event $insql",
            array_merge([$userid], $params),
            'id DESC',
            '*',
            0,
            $limit
        ));
    }

    /**
     * Drop revoked / expired grants and unused grant codes after 30 days.
     */
    public static function cleanup(): void {
        global $DB;
        try {
            $cut = time() - confirmation::KEEP_DAYS * DAYSECS;
            $DB->delete_records_select(
                self::TABLE,
                "(revoked > 0 AND revoked < ?) OR (expires > 0 AND expires < ?)
                 OR (state = 'awaiting_exchange' AND codeexpires < ?)",
                [$cut, $cut, $cut]
            );
        } catch (\Throwable $e) {
            return;
        }
    }
}
