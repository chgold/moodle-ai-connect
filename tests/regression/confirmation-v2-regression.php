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
 * Regression of user confirmation v2 (2.3.0): standing grants + signed runtime.
 *
 * Mirrors tests/confirmation-v2-regression.php of the XenForo / WordPress cores and
 * tests/regression/confirmation-v2-regression.php of the Drupal module. Real Bearer tokens
 * and real HTTP calls to the site, real Moodle login sessions for the pages (sesskey),
 * throw-away users / course / roles, and the throw-away tool plugin local_aicv2qa (two
 * destructive tools, one financial tool, one with its own capability check; the side effect
 * is a counter, so every check proves whether something really ran). Plus the destructive
 * tools of the paid add-ons (Admin, Teacher, Student, Certificate, Questionnaire) through
 * the same core flow.
 *
 * The runtime's signature is made with a key pair created for this run. Its public key
 * reaches the web server only through the test key file written by
 * runtime_signature::write_test_keys() — command line only, in the private data folder, HMAC
 * with the site's private key, valid for 30 minutes, key ids "test-…".
 *
 * Run: tests/regression/run-confirmation-v2.sh <moodle dirroot> <site url>   (installs the
 * fixture plugin, runs this file as the web server user, removes the fixture). Never against
 * production. Exit code 0 = every check passed.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// The Moodle root comes from the command line, so config.php can only be included after parsing it.
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState
$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(root|base)=(.+)$/', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    }
}
if (empty($opts['root']) || empty($opts['base'])) {
    fwrite(STDERR, "usage: php confirmation-v2-regression.php --root=<moodle dirroot> --base=<site url>\n");
    exit(2);
}
require($opts['root'] . '/config.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/group/lib.php');
require_once($CFG->libdir . '/enrollib.php');
require_once($CFG->dirroot . '/calendar/lib.php');

use local_aiconnect\local\grant_policy;
use local_aiconnect\local\runtime_signature;

$base = rtrim($opts['base'], '/');
$bp = parse_url($base);
$sitehost = strtolower($bp['host']) . (empty($bp['port']) ? '' : ':' . $bp['port']);
$folder = rtrim((string) ($bp['path'] ?? ''), '/');
$tag = 'aicv' . substr(bin2hex(random_bytes(4)), 0, 6);
$res = ['pass' => 0, 'fail' => 0, 'group' => []];
$made = ['users' => [], 'tokens' => [], 'courses' => [], 'roles' => []];
$scratch = make_request_directory();
$b64 = static fn(string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
$toold = 'aicv2.deleteThing';
$toolp = 'aicv2.purgeThing';
$toolf = 'aicv2.refundThing';
$toolg = 'aicv2.guardedThing';

$check = static function (string $group, bool $ok, string $label, $extra = null) use (&$res): void {
    $res['group'][$group] = ($res['group'][$group] ?? 0) + 1;
    $res[$ok ? 'pass' : 'fail']++;
    echo ($ok ? '  ok   ' : '  FAIL ') . "[{$group}] {$label}"
        . ($ok || $extra === null ? '' : ' -> ' . substr(json_encode($extra, JSON_UNESCAPED_SLASHES), 0, 400)) . "\n";
};

// Saved settings (restored at the end).
$settingnames = ['grants_enabled', 'grants_kill_switch', 'grants_category', 'grants_permanent', 'grants_never',
    'grants_email', 'trusted_runtimes', 'ratelimit_minute', 'ratelimit_hour', 'public_base_url'];
$saved = [];
foreach ($settingnames as $n) {
    $saved[$n] = get_config('local_aiconnect', $n);
}
$set = static function (array $values): void {
    foreach ($values as $k => $v) {
        set_config($k, $v, 'local_aiconnect');
    }
};
$set(['grants_enabled' => 1, 'grants_kill_switch' => 0, 'grants_category' => 1, 'grants_permanent' => 1, 'grants_never' => '',
    'grants_email' => 0, 'trusted_runtimes' => 'goldnat', 'ratelimit_minute' => 5000, 'ratelimit_hour' => 50000,
    'public_base_url' => '']);

// The runtime's key pair of this run (+ a second pair that is NOT published).
$pair = sodium_crypto_sign_keypair();
$secretkey = sodium_crypto_sign_secretkey($pair);
$pubx = $b64(sodium_crypto_sign_publickey($pair));
$kid = 'test-' . substr(hash('sha256', $pubx), 0, 16);
$secretkey2 = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
$keyfile = runtime_signature::write_test_keys('goldnat', [$kid => $pubx], 1800);

// Fixtures.
$mkuser = static function (string $suffix, string $tz = '99') use ($tag, &$made): array {
    $pw = 'Pw-' . bin2hex(random_bytes(6)) . '!A1';
    $id = user_create_user((object) [
        'username' => $tag . $suffix, 'password' => $pw, 'firstname' => 'Reg', 'lastname' => $tag . $suffix,
        'email' => $tag . $suffix . '@example.invalid', 'auth' => 'manual', 'confirmed' => 1, 'timezone' => $tz,
        'mnethostid' => $GLOBALS['CFG']->mnet_localhost_id, 'lang' => 'en',
    ], true, false);
    $made['users'][] = (int) $id;
    return ['id' => (int) $id, 'username' => $tag . $suffix, 'password' => $pw];
};
$token = static function (int $userid, string $client = 'claude', string $scope = 'read write') use (&$made): string {
    global $DB;
    $t = 'cv2_' . bin2hex(random_bytes(32));
    $DB->insert_record('local_aiconnect_tokens', (object) [
        'token' => $t, 'tokentype' => 'access', 'client_id' => $client, 'userid' => $userid,
        'scope' => $scope, 'expiry' => time() + 7200, 'revoked' => 0, 'timecreated' => time(),
    ]);
    $made['tokens'][] = $t;
    return $t;
};
$syscontext = context_system::instance();
$managerrole = (int) $DB->get_field('role', 'id', ['shortname' => 'manager']);

$runs = static function (string $tool): int {
    global $DB;
    return (int) $DB->get_field('config_plugins', 'value', ['plugin' => 'local_aicv2qa', 'name' => 'runs_' . substr($tool, 6)]);
};
$row = static function (string $cid) {
    global $DB;
    return $DB->get_record('local_aiconnect_pending', ['confid' => $cid]);
};
$lastgrant = static function (int $uid) {
    global $DB;
    $r = $DB->get_records('local_aiconnect_grant', ['userid' => $uid], 'id DESC', '*', 0, 1);
    return $r ? reset($r) : null;
};
$lastrefusal = static function () {
    global $DB;
    $r = $DB->get_records('local_aiconnect_conflog', ['event' => 'signature_refused'], 'id DESC', '*', 0, 1);
    $r = $r ? reset($r) : null;
    return $r ? (json_decode((string) $r->detail, true) ?: []) + ['_id' => (int) $r->id] : [];
};
$refusalid = static fn(): int => (int) ($lastrefusal()['_id'] ?? 0);
// The refusal log keeps at most 5 rows per second: checks that read the reason wait a moment first.
$pace = static function (): void {
    usleep(1100000);
};

/*
 * One HTTP request, signed when asked.
 * $o: sign, key, kid, ts, nonce, runtime, sign_body, sign_host, sign_path, sign_auth, method, headers, host, reuse (array).
 */
$last = [];
$send = static function (
    string $tok,
    string $path,
    string $body,
    array $o = []
) use (
    $base,
    $sitehost,
    $folder,
    $secretkey,
    $kid,
    $b64,
    &$last
): array {
    $method = $o['method'] ?? 'POST';
    $auth = $tok !== '' ? 'Bearer ' . $tok : '';
    $headers = ['Content-Type' => 'application/json'] + ($o['headers'] ?? []);
    if ($auth !== '') {
        $headers['Authorization'] = $auth;
    }
    if (!empty($o['host'])) {
        $headers['Host'] = $o['host'];
    }
    if (!empty($o['reuse'])) {
        $headers += $o['reuse'];
    } else if (!empty($o['sign'])) {
        $ts = (string) ($o['ts'] ?? time());
        $nonce = $o['nonce'] ?? $b64(random_bytes(16));
        $canonical = "servio-runtime-v1\n" . $method . "\n" . ($o['sign_host'] ?? $sitehost) . "\n"
            . ($o['sign_path'] ?? $folder . $path) . "\n" . $ts . "\n" . $nonce . "\n"
            . hash('sha256', $o['sign_body'] ?? $body) . "\n" . hash('sha256', $o['sign_auth'] ?? $auth);
        $sig = $b64(sodium_crypto_sign_detached($canonical, $o['key'] ?? $secretkey));
        $sh = [
            'X-Servio-Runtime' => $o['runtime'] ?? 'goldnat',
            'X-Servio-Runtime-Kid' => $o['kid'] ?? $kid,
            'X-Servio-Runtime-Ts' => $ts,
            'X-Servio-Runtime-Nonce' => $nonce,
            'X-Servio-Runtime-Sig' => $sig,
        ];
        $headers += $sh;
        $last = $sh;
    }
    $lines = [];
    foreach ($headers as $k => $v) {
        $lines[] = $k . ': ' . $v;
    }
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $lines,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 90,
    ]);
    if ($method !== 'GET') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hsize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $hdrs = [];
    foreach (explode("\r\n", substr($raw, 0, $hsize)) as $line) {
        if (strpos($line, ':') !== false) {
            [$k, $v] = explode(':', $line, 2);
            $hdrs[strtolower(trim($k))] = trim($v);
        }
    }
    $text = substr($raw, $hsize);
    $json = json_decode($text, true);
    return ['code' => $code, 'h' => $hdrs, 'json' => is_array($json) ? $json : ['raw' => substr($text, 0, 300)], 'text' => $text];
};
$hdr = static fn(array $r, string $name): string => (string) ($r['h'][strtolower($name)] ?? '');
$data = static fn(array $r): array => (array) ($r['json']['data'] ?? $r['json']);
$err = static fn(array $r): string => (string) ($r['json']['data']['error'] ?? $r['json']['error'] ?? $r['json']['code'] ?? '');
$path = static fn(string $tool): string => '/local/aiconnect/v1/tools/' . $tool;
$call = static function (string $tok, string $tool, array $args, array $o = []) use ($send, $path): array {
    return $send($tok, $o['path'] ?? $path($tool), json_encode((object) $args), $o);
};
$secretof = static fn(array $r): string => (string) ($r['h']['x-servio-confirm-secret'] ?? '');
$cidof = static fn(array $r): string => (string) ($r['json']['confirmation_id'] ?? '');
$seq = random_int(100000, 900000);
$args = static function () use (&$seq): array {
    return ['thingid' => ++$seq];
};

// Browser sessions (Moodle login form + sesskey).
$browser = static function (array $user) use ($base, $scratch): array {
    $jar = $scratch . '/jar-' . $user['id'];
    $get = static function (string $url, ?array $post = null, array $headers = []) use ($jar): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 90, CURLOPT_HTTPHEADER => $headers]);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post, '', '&'));
        }
        $raw = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $loc = preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $hs), $m) ? $m[1] : '';
        return ['code' => $code, 'html' => substr($raw, $hs), 'location' => $loc];
    };
    $page = $get($base . '/login/index.php');
    preg_match('/name="logintoken" value="([^"]+)"/', $page['html'], $m);
    $get($base . '/login/index.php', ['username' => $user['username'], 'password' => $user['password'],
        'logintoken' => $m[1] ?? '']);
    return ['get' => $get];
};
$sesskey = static fn(string $html): string => preg_match('/name="sesskey" value="([^"]+)"/', $html, $m) ? $m[1] : '';

echo "AI Connect for Moodle — confirmation v2 regression against {$base} (tag {$tag})\n";
$rc = 0;
try {
    $mgr = $mkuser('mgr', 'Asia/Jerusalem');      // Manager: may give standing grants.
    role_assign($managerrole, $mgr['id'], $syscontext->id);
    $plain = $mkuser('plain');                     // No standinggrant (a student / teacher).
    $other = $mkuser('other');
    role_assign($managerrole, $other['id'], $syscontext->id);
    $lim = $mkuser('lim');                         // Custom role: standinggrant only (no moodle/course:create).
    $limrole = create_role('CV2 granter ' . $tag, $tag . 'granter', 'confirmation v2 regression');
    $made['roles'][] = $limrole;
    assign_capability('local/aiconnect:standinggrant', CAP_ALLOW, $limrole, $syscontext->id, true);
    role_assign($limrole, $lim['id'], $syscontext->id);
    accesslib_clear_all_caches(true);

    $tmgr = $token($mgr['id']);
    $tmgr2 = $token($mgr['id'], 'chatgpt');
    $tplain = $token($plain['id']);
    $tother = $token($other['id']);
    $tlim = $token($lim['id']);

    // Section: Manifest.
    echo "Manifest\n";
    $m = json_decode((string) file_get_contents($base . '/local/aiconnect/manifest.php'), true);
    $c = $m['confirmation'] ?? [];
    $check(
        'manifest',
        ($c['version'] ?? 0) === 2 && ($c['flow'] ?? '') === 'user-confirm-v1',
        'confirmation.version = 2, flow user-confirm-v1'
    );
    $check('manifest', ($c['inline']['secret_header'] ?? '') === 'X-Servio-Confirm-Secret'
        && ($c['inline']['remember_header'] ?? '') === 'X-Servio-Remember', 'inline block (header names) as on XF / WP / Drupal');
    $check(
        'manifest',
        ($c['runtime_signature']['version'] ?? '') === 'servio-runtime-v1'
        && ($c['runtime_signature']['runtimes'] ?? []) === ['goldnat']
        && ($c['runtime_signature']['max_skew_seconds'] ?? 0) === 300
        && ($c['runtime_signature']['nonce_ttl_seconds'] ?? 0) === 600,
        'runtime_signature: servio-runtime-v1, runtimes [goldnat], 300 s, 600 s',
        $c['runtime_signature'] ?? null
    );
    $check(
        'manifest',
        ($c['grants']['financial_scopes'] ?? []) === ['tool']
        && in_array('category:destructive', $c['grants']['scopes'] ?? [], true)
        && in_array('permanent', $c['grants']['durations'] ?? [], true) && strpos($c['grants']['request_url'] ?? '', '?') !== false,
        'grants: scopes, financial per tool, durations, request_url takes "&" parameters'
    );
    $check(
        'manifest',
        in_array($toolf, $c['tools'] ?? [], true) && ($m['auth']['registered_clients']['goldnat'] ?? '') === 'goldnat (goldnat.ai)',
        'test tools are gated; client goldnat registered'
    );
    $check(
        'manifest',
        strpos(json_encode($m), 'csec_') === false && strpos(json_encode($m), 'sgr_') === false,
        'no secret in the manifest'
    );

    // Section: Signature.
    echo "Signature\n";
    $r = $call($tmgr, $toold, $args());
    $check(
        'signature',
        $r['code'] === 202 && $secretof($r) === '' && empty($r['json']['inline_approval']),
        'unsigned call: 202, no confirm secret, link flow',
        [$r['code'], $r['h']]
    );
    $check(
        'signature',
        strpos((string) $r['json']['confirm_url'], '/local/aiconnect/aiactions.php?id=conf_') !== false,
        'unsigned call keeps confirm_url'
    );
    $r = $call($tmgr, $toold, $args(), ['sign' => true]);
    $check(
        'signature',
        $r['code'] === 202 && preg_match('/^csec_[A-Za-z0-9_-]{43}$/', $secretof($r))
        && ($r['json']['inline_approval'] ?? false) === true && $hdr($r, 'Cache-Control') === 'no-store',
        'signed call: 202 + X-Servio-Confirm-Secret + inline_approval + no-store',
        $r['h']
    );
    $check('signature', strpos($r['text'], $secretof($r) ?: 'x-none') === false, 'the secret is not in the JSON body');
    $check(
        'signature',
        (string) $row($cidof($r))->runtime === 'goldnat' && strlen((string) $row($cidof($r))->confirmsecret) === 64
        && strpos((string) $row($cidof($r))->confirmsecret, 'csec_') === false,
        'only an HMAC of the secret is stored; runtime recorded'
    );
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'path' => '/local/aiconnect/tools.php?tool=' . $toold]);
    $check(
        'signature',
        $r['code'] === 202 && $secretof($r) !== '',
        'signed call to tools.php?tool=… (query string signed) is trusted'
    );
    $before = $refusalid();
    $pace();
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'sign_body' => '{"thingid":1}']);
    $check(
        'signature',
        $r['code'] === 202 && $secretof($r) === '' && ($lastrefusal()['reason'] ?? '') === 'bad_signature',
        'tampered body: not trusted, refusal logged (bad_signature)'
    );
    $pace();
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'sign_auth' => 'Bearer someone-else']);
    $check(
        'signature',
        $secretof($r) === '' && ($lastrefusal()['reason'] ?? '') === 'bad_signature',
        'tampered Authorization: not trusted'
    );
    $pace();
    $a1 = $args();
    $r = $call($tmgr, $toold, $a1, ['sign' => true]);
    $replay = $last;
    $r2 = $call($tmgr, $toold, $a1, ['reuse' => $replay]);
    $check(
        'signature',
        $secretof($r) !== '' && $secretof($r2) === '' && ($lastrefusal()['reason'] ?? '') === 'replay',
        'replay of the same signed request (same nonce): not trusted (replay)'
    );
    $pace();
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'ts' => time() - 400]);
    $check(
        'signature',
        $secretof($r) === '' && ($lastrefusal()['reason'] ?? '') === 'stale',
        'timestamp 400 s old: not trusted (stale)'
    );
    $pace();
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'ts' => time() + 400]);
    $check(
        'signature',
        $secretof($r) === '' && ($lastrefusal()['reason'] ?? '') === 'stale',
        'timestamp 400 s in the future: not trusted'
    );
    $pace();
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'kid' => 'test-0000000000000000']);
    $check(
        'signature',
        $secretof($r) === '' && ($lastrefusal()['reason'] ?? '') === 'unknown_kid',
        'unknown key id: not trusted (unknown_kid)'
    );
    $pace();
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'key' => $secretkey2]);
    $check(
        'signature',
        $secretof($r) === '' && ($lastrefusal()['reason'] ?? '') === 'bad_signature',
        'signed with another (unpublished) key: not trusted'
    );
    $pace();
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'runtime' => 'otherapp']);
    $check(
        'signature',
        $secretof($r) === '' && ($lastrefusal()['reason'] ?? '') === 'unknown_runtime',
        'another runtime name: not trusted'
    );
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'sign_host' => 'evil.example']);
    $check('signature', $secretof($r) === '', 'signed for another host: not trusted');
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'sign_path' => $folder . '/local/aiconnect/v1/tools/aicv2.purgeThing']);
    $check('signature', $secretof($r) === '', 'signed for another path: not trusted');
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'method' => 'POST', 'sign_body' => '']);
    $check('signature', $secretof($r) === '', 'body hash of an empty body on a POST with a body: not trusted');
    $log = $lastrefusal();
    $check('signature', isset($log['hosts'], $log['paths'], $log['method']) && !isset($log['sig']) && !isset($log['nonce'])
        && strpos(json_encode($log), $tmgr) === false, 'refusal log: canonical parts, no token / signature / nonce', $log);
    // Reverse proxy that strips the site's folder: the public address carries the folder.
    $set(['public_base_url' => $base . '/moodle']);
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'sign_path' => '/moodle' . $path($toold)]);
    $check('signature', $secretof($r) !== '', 'proxy stripped the folder: folder of the public address + URI is accepted');
    $set(['public_base_url' => '']);
    $set(['trusted_runtimes' => '']);
    $r = $call($tmgr, $toold, $args(), ['sign' => true]);
    $m2 = json_decode((string) file_get_contents($base . '/local/aiconnect/manifest.php'), true);
    $check(
        'signature',
        $secretof($r) === '' && ($m2['confirmation']['runtime_signature']['runtimes'] ?? null) === [],
        'site trusts no app (setting empty): signed call is a generic call; manifest runtimes []'
    );
    $set(['trusted_runtimes' => 'goldnat']);
    $r = $send(
        $tmgr,
        '/local/aiconnect/confirmations.php?id=' . $cidof($call($tmgr, $toold, $args())),
        '',
        ['method' => 'GET', 'sign' => true]
    );
    $check(
        'signature',
        $r['code'] === 200 && ($r['json']['data']['status'] ?? '') === 'pending',
        'signed status check (GET, empty body) works'
    );

    // Section: Inline.
    echo "Inline approval\n";
    $a = $args();
    $r = $call($tmgr, $toold, $a, ['sign' => true]);
    $cid = $cidof($r);
    $sec = $secretof($r);
    $n0 = $runs($toold);
    $r = $call(
        $tplain,
        $toold,
        $a + ['confirmation_id' => $cid],
        ['sign' => true, 'headers' => ['X-Servio-Confirm-Secret' => $sec]]
    );
    $check('inline', $r['code'] === 404 && $runs($toold) === $n0, 'another user with the secret: 404, nothing ran', $r['json']);
    $r = $call(
        $tmgr,
        $toold,
        ['thingid' => 1] + ['confirmation_id' => $cid],
        ['sign' => true, 'headers' => ['X-Servio-Confirm-Secret' => $sec]]
    );
    $check(
        'inline',
        $r['code'] === 409 && $err($r) === 'confirmation_mismatch' && $runs($toold) === $n0,
        'other arguments: 409 mismatch'
    );
    $r = $call(
        $tmgr2,
        $toold,
        $a + ['confirmation_id' => $cid],
        ['sign' => true, 'headers' => ['X-Servio-Confirm-Secret' => $sec]]
    );
    $check('inline', $r['code'] === 409 && $runs($toold) === $n0, 'same user, another connection: 409 mismatch');
    $r = $call($tmgr, $toold, $a + ['confirmation_id' => $cid], ['headers' => ['X-Servio-Confirm-Secret' => $sec]]);
    $check(
        'inline',
        $r['code'] === 403 && $err($r) === 'confirmation_secret_not_allowed' && $runs($toold) === $n0,
        'unsigned call with the secret: 403 confirmation_secret_not_allowed'
    );
    $r = $call($tmgr, $toold, $a + ['confirmation_id' => $cid], ['sign' => true,
        'headers' => ['X-Servio-Confirm-Secret' => 'csec_' . str_repeat('A', 43)]]);
    $check(
        'inline',
        $r['code'] === 403 && $err($r) === 'confirmation_secret_invalid' && $runs($toold) === $n0,
        'wrong secret: 403 invalid'
    );
    $r = $call($tmgr, $toold, $a + ['confirmation_id' => $cid], ['sign' => true,
        'headers' => ['X-Servio-Confirm-Secret' => $sec, 'X-Servio-Confirm-Decision' => 'maybe']]);
    $check(
        'inline',
        $r['code'] === 400 && $runs($toold) === $n0 && $row($cid)->status === 'pending',
        'unknown decision value: 400, nothing happens'
    );
    $r = $call($tmgr, $toold, $a + ['confirm' => true, 'confirm_secret' => $sec], ['sign' => true]);
    $check(
        'inline',
        $r['code'] === 202 && $runs($toold) === $n0,
        'confirm / confirm_secret as tool arguments are ignored (202 again)'
    );
    $newsec = $secretof($r);
    $check(
        'inline',
        $newsec !== '' && $newsec !== $sec && $cidof($r) === $cid,
        'every new 202 for the request rotates the secret (same confirmation_id)'
    );
    $r = $call($tmgr, $toold, $a + ['confirmation_id' => $cid], ['sign' => true, 'headers' => ['X-Servio-Confirm-Secret' => $sec]]);
    $check('inline', $r['code'] === 403 && $runs($toold) === $n0, 'the replaced (old) secret no longer works: 403');
    $r = $call($tmgr, $toold, $a + ['confirmation_id' => $cid], ['sign' => true,
        'headers' => ['X-Servio-Confirm-Secret' => $newsec, 'X-Servio-Confirm-Decision' => 'approve']]);
    $check('inline', $r['code'] === 200 && $runs($toold) === $n0 + 1
        && ($r['json']['data']['confirmation']['status'] ?? '') === 'executed'
        && ($r['json']['data']['done'] ?? '') === 'deleteThing', 'approve: 200, the action ran exactly once', $r['json']);
    $check(
        'inline',
        $row($cid)->confirmsecret === '' && $row($cid)->status === 'executed' && $hdr($r, 'X-Servio-Grant') === '',
        'the secret is erased; no grant without remember'
    );
    $r = $call(
        $tmgr,
        $toold,
        $a + ['confirmation_id' => $cid],
        ['sign' => true, 'headers' => ['X-Servio-Confirm-Secret' => $newsec]]
    );
    $check(
        'inline',
        $r['code'] === 409 && $err($r) === 'confirmation_secret_used' && $runs($toold) === $n0 + 1
        && strpos(json_encode($r['json']), 'status_url') !== false,
        'the same secret again: 409 secret_used + status_url, never runs twice'
    );
    $r = $call($tmgr, $toold, $a + ['confirmation_id' => $cid]);
    $check(
        'inline',
        $r['code'] === 200 && $runs($toold) === $n0 + 1 && !empty($r['json']['data']['confirmation']['already_executed']),
        'plain re-submission: stored result, not run again'
    );
    $a = $args();
    $r = $call($tmgr, $toold, $a, ['sign' => true]);
    $cid = $cidof($r);
    $r = $call($tmgr, $toold, $a + ['confirmation_id' => $cid], ['sign' => true,
        'headers' => ['X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Confirm-Decision' => 'reject']]);
    $check('inline', $r['code'] === 410 && $err($r) === 'confirmation_rejected' && $row($cid)->status === 'rejected'
        && $runs($toold) === $n0 + 1, 'decline: 410 confirmation_rejected, nothing ran');
    $r = $call($tmgr, $toold, $a, ['sign' => true]);
    $check('inline', $r['code'] === 202 && $cidof($r) !== $cid, 'after a decline the same call asks again (new request)');
    // A request first sent unsigned (link flow) and then re-sent signed becomes the runtime's request.
    $a = $args();
    $r = $call($tmgr, $toold, $a);
    $cid = $cidof($r);
    $r = $call($tmgr, $toold, $a, ['sign' => true]);
    $check(
        'inline',
        $cidof($r) === $cid && $secretof($r) !== '' && ($r['json']['reused'] ?? false) === true,
        'unsigned request re-sent signed: same request, now with a secret'
    );
    // Expired.
    $r2 = $call(
        $tmgr,
        $toold,
        $a + ['confirmation_id' => $cid],
        ['sign' => true, 'headers' => ['X-Servio-Confirm-Secret' => $secretof($r)]]
    );
    $check('inline', $r2['code'] === 200, 'approve (cleanup of the previous check)');
    $a = $args();
    $r = $call($tmgr, $toold, $a, ['sign' => true]);
    $cid = $cidof($r);
    $DB->set_field('local_aiconnect_pending', 'expiresat', time() - 5, ['confid' => $cid]);
    $nb = $runs($toold);
    $r = $call(
        $tmgr,
        $toold,
        $a + ['confirmation_id' => $cid],
        ['sign' => true, 'headers' => ['X-Servio-Confirm-Secret' => $secretof($r)]]
    );
    $check(
        'inline',
        $r['code'] === 410 && $err($r) === 'confirmation_expired' && $runs($toold) === $nb,
        'expired request: 410, nothing ran'
    );

    // Section: Grant token.
    echo "Approve and remember (grant token)\n";
    $a = $args();
    $r = $call($tmgr, $toold, $a, ['sign' => true]);
    $nb = $runs($toold);
    $r = $call($tmgr, $toold, $a + ['confirmation_id' => $cidof($r)], ['sign' => true, 'headers' => [
        'X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Remember' => 'scope=tool; duration=1h']]);
    $gtok = $hdr($r, 'X-Servio-Grant');
    $g = $lastgrant($mgr['id']);
    $check(
        'grant',
        $r['code'] === 200 && preg_match('/^sgr_[A-Za-z0-9_-]{43}$/', $gtok) && $runs($toold) === $nb + 1,
        'approve + remember: 200, ran once, grant token in X-Servio-Grant',
        $r['h']
    );
    $check(
        'grant',
        strpos($r['text'], $gtok) === false && ($r['json']['data']['confirmation']['grant']['scope'] ?? '') === 'tool',
        'token not in the body; body carries grant metadata'
    );
    $exp = strtotime($hdr($r, 'X-Servio-Grant-Expires'));
    $check('grant', abs($exp - (time() + 3600)) < 30, 'X-Servio-Grant-Expires = now + 1 h');
    $check(
        'grant',
        $g && $g->tool === $toold && $g->runtime === 'goldnat' && $g->grantedvia === 'inline_signed'
        && $g->tokenhash === grant_policy::hash_secret($gtok) && strpos(json_encode($g), $gtok) === false,
        'stored: tool, runtime goldnat, inline_signed, HMAC only'
    );
    $nb = $runs($toold);
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $gtok]]);
    $check(
        'grant',
        $r['code'] === 200 && $runs($toold) === $nb + 1 && empty($r['json']['data']['confirmation']),
        'remember then silent: the next signed call with the token runs without asking'
    );
    $check('grant', (int) $DB->get_field('local_aiconnect_grant', 'usecount', ['id' => $g->id]) === 1, 'use counted on the grant');
    $r = $call($tmgr, $toold, $args(), ['headers' => ['X-Servio-Grant' => $gtok]]);
    $check(
        'grant',
        $r['code'] === 202 && $hdr($r, 'X-Servio-Grant-Status') === 'unsigned',
        'grant token on an unsigned call: 202 + status unsigned'
    );
    $r = $call($tmgr, $toold, $args(), ['sign' => true]);
    $check('grant', $r['code'] === 202, 'a token-bound grant is used only with its token (signed call without it: 202)');
    $r = $call($tmgr, $toolp, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $gtok]]);
    $check('grant', $r['code'] === 202 && $hdr($r, 'X-Servio-Grant-Status') === 'not_covering', 'another tool: 202 + not_covering');
    $r = $call($tother, $toold, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $gtok]]);
    $check(
        'grant',
        $r['code'] === 202 && $hdr($r, 'X-Servio-Grant-Status') === 'other_client',
        'another user\'s token: 202 + other_client'
    );
    $r = $call($tmgr2, $toold, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $gtok]]);
    $check(
        'grant',
        $r['code'] === 202 && $hdr($r, 'X-Servio-Grant-Status') === 'other_client',
        'same user, another connection: other_client'
    );
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => 'sgr_' . str_repeat('x', 43)]]);
    $check('grant', $r['code'] === 202 && $hdr($r, 'X-Servio-Grant-Status') === 'invalid', 'an unknown token: invalid');
    $r = $call($tmgr, $toold, $args() + ['grant_token' => $gtok], ['sign' => true]);
    $check('grant', $r['code'] === 202, 'grant token as a tool argument is ignored');
    // Conversation duration.
    $a = $args();
    $r = $call($tmgr, $toolp, $a, ['sign' => true]);
    $r = $call($tmgr, $toolp, $a + ['confirmation_id' => $cidof($r)], ['sign' => true, 'headers' => [
        'X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Remember' => 'scope=tool; duration=conversation']]);
    $exp = strtotime($hdr($r, 'X-Servio-Grant-Expires'));
    $check(
        'grant',
        $hdr($r, 'X-Servio-Grant') !== '' && $exp <= time() + 86400 + 5 && $exp > time() + 86000,
        'conversation: 24 h at most'
    );
    $convtok = $hdr($r, 'X-Servio-Grant');
    // Today, in the user's time zone (Asia/Jerusalem).
    $a = $args();
    $r = $call($tmgr, $toolp, $a, ['sign' => true]);
    $r = $call($tmgr, $toolp, $a + ['confirmation_id' => $cidof($r)], ['sign' => true, 'headers' => [
        'X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Remember' => 'scope=tool; duration=today']]);
    $end = new DateTime('now', new DateTimeZone('Asia/Jerusalem'));
    $end->setTime(23, 59, 59);
    $check(
        'grant',
        abs(strtotime($hdr($r, 'X-Servio-Grant-Expires')) - max(time() + 60, $end->getTimestamp())) < 5,
        'today: 23:59:59 in the user\'s time zone'
    );

    // Section: Category vs financial.
    echo "Category grant and financial tools\n";
    $a = $args();
    $r = $call($tmgr, $toolf, $a, ['sign' => true]);
    $nb = $runs($toolf);
    $r = $call($tmgr, $toolf, $a + ['confirmation_id' => $cidof($r)], ['sign' => true, 'headers' => [
        'X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Remember' => 'scope=category:destructive; duration=1h']]);
    $check(
        'financial',
        $r['code'] === 200 && $runs($toolf) === $nb + 1 && $hdr($r, 'X-Servio-Grant') === ''
        && $hdr($r, 'X-Servio-Grant-Status') === 'refused:financial_per_tool_only',
        'financial tool + remember all destructive: runs once, nothing remembered (refused:financial_per_tool_only)',
        $r['h']
    );
    $a = $args();
    $r = $call($tmgr, $toold, $a, ['sign' => true]);
    $r = $call($tmgr, $toold, $a + ['confirmation_id' => $cidof($r)], ['sign' => true, 'headers' => [
        'X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Remember' => 'scope=category; duration=1h']]);
    $cattok = $hdr($r, 'X-Servio-Grant');
    $check(
        'category',
        $cattok !== '' && $lastgrant($mgr['id'])->tool === 'category:destructive',
        'remember for all destructive tools: category grant'
    );
    $nb = $runs($toolp);
    $r = $call($tmgr, $toolp, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $cattok]]);
    $check('category', $r['code'] === 200 && $runs($toolp) === $nb + 1, 'category grant covers another destructive tool');
    $nb = $runs($toolf);
    $r = $call($tmgr, $toolf, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $cattok]]);
    $check(
        'category',
        $r['code'] === 202 && $hdr($r, 'X-Servio-Grant-Status') === 'not_covering' && $runs($toolf) === $nb,
        'category grant never covers a financial tool (not_covering)'
    );
    $set(['grants_category' => 0]);
    $r = $call($tmgr, $toolp, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $cattok]]);
    $check('category', $r['code'] === 202, 'site switch "all destructive" off: category grant no longer covers');
    $set(['grants_category' => 1]);
    $a = $args();
    $r = $call($tmgr, $toolf, $a, ['sign' => true]);
    $r = $call($tmgr, $toolf, $a + ['confirmation_id' => $cidof($r)], ['sign' => true, 'headers' => [
        'X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Remember' => 'scope=tool; duration=1h']]);
    $fintok = $hdr($r, 'X-Servio-Grant');
    $nb = $runs($toolf);
    $r = $call($tmgr, $toolf, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $fintok]]);
    $check(
        'financial',
        $fintok !== '' && $r['code'] === 200 && $runs($toolf) === $nb + 1,
        'financial tool granted per tool: works'
    );

    // Section: Site switches + permanent.
    echo "Site switches and permanent grants\n";
    $a = $args();
    $r = $call($tmgr, $toold, $a, ['sign' => true]);
    $r = $call($tmgr, $toold, $a + ['confirmation_id' => $cidof($r)], ['sign' => true, 'headers' => [
        'X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Remember' => 'scope=tool; duration=permanent']]);
    $permtok = $hdr($r, 'X-Servio-Grant');
    $check(
        'permanent',
        $permtok !== '' && $hdr($r, 'X-Servio-Grant-Expires') === 'never' && (int) $lastgrant($mgr['id'])->expires === 0,
        'until revoked: Expires never, expires 0'
    );
    $set(['grants_permanent' => 0]);
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $permtok]]);
    $check(
        'permanent',
        $r['code'] === 202 && $hdr($r, 'X-Servio-Grant-Status') === 'off',
        'permanent switched off: existing permanent grant stops (off)'
    );
    $a = $args();
    $r = $call($tmgr, $toold, $a, ['sign' => true]);
    $r = $call($tmgr, $toold, $a + ['confirmation_id' => $cidof($r)], ['sign' => true, 'headers' => [
        'X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Remember' => 'scope=tool; duration=permanent']]);
    $check(
        'permanent',
        $r['code'] === 200 && $hdr($r, 'X-Servio-Grant-Status') === 'refused:permanent_off',
        'new permanent refused while off'
    );
    $m2 = json_decode((string) file_get_contents($base . '/local/aiconnect/manifest.php'), true);
    $check(
        'permanent',
        !in_array('permanent', $m2['confirmation']['grants']['durations'], true),
        'manifest drops "permanent" while off'
    );
    $set(['grants_permanent' => 1]);
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $permtok]]);
    $check('permanent', $r['code'] === 200, 'switched on again: the permanent grant works again');
    $set(['grants_kill_switch' => 1]);
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $permtok]]);
    $m2 = json_decode((string) file_get_contents($base . '/local/aiconnect/manifest.php'), true);
    $check(
        'stop',
        $r['code'] === 202 && $hdr($r, 'X-Servio-Grant-Status') === 'off' && $m2['confirmation']['grants']['enabled'] === false,
        'kill switch: no grant honoured (off), manifest grants.enabled false'
    );
    $set(['grants_kill_switch' => 0, 'grants_enabled' => 0]);
    $a = $args();
    $r = $call($tmgr, $toold, $a, ['sign' => true]);
    $r = $call($tmgr, $toold, $a + ['confirmation_id' => $cidof($r)], ['sign' => true, 'headers' => [
        'X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Remember' => 'scope=tool; duration=1h']]);
    $check(
        'stop',
        $r['code'] === 200 && $hdr($r, 'X-Servio-Grant-Status') === 'refused:grants_off',
        'new grants off: refused:grants_off'
    );
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $permtok]]);
    $check('stop', $r['code'] === 200, 'new grants off: existing grants keep working');
    $set(['grants_enabled' => 1, 'grants_never' => $toold]);
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $permtok]]);
    $check(
        'stop',
        $r['code'] === 202 && $hdr($r, 'X-Servio-Grant-Status') === 'not_covering',
        'tool on the never list: not_covering'
    );
    $set(['grants_never' => 'aicv2.*']);
    $r = $call($tmgr, $toolp, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $cattok]]);
    $check('stop', $r['code'] === 202, 'never list "module.*" covers the module');
    $set(['grants_never' => '']);

    // Section: Capability.
    echo "Who may grant (capability local/aiconnect:standinggrant) and the permission ceiling\n";
    $a = $args();
    $r = $call($tplain, $toold, $a, ['sign' => true]);
    $nb = $runs($toold);
    $r = $call($tplain, $toold, $a + ['confirmation_id' => $cidof($r)], ['sign' => true, 'headers' => [
        'X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Remember' => 'scope=tool; duration=1h']]);
    $check(
        'capability',
        $r['code'] === 200 && $runs($toold) === $nb + 1 && $hdr($r, 'X-Servio-Grant') === ''
        && $hdr($r, 'X-Servio-Grant-Status') === 'refused:no_permission',
        'user without the capability: inline approve works, nothing remembered (refused:no_permission)'
    );
    $check('capability', !has_capability('local/aiconnect:standinggrant', $syscontext, $plain['id'])
        && has_capability('local/aiconnect:standinggrant', $syscontext, $mgr['id']), 'default: managers only');
    $r = $call($tplain, $toolg, $args(), ['sign' => true]);
    $check(
        'ceiling',
        in_array($r['code'], [400, 403], true)
        && $DB->count_records('local_aiconnect_pending', ['userid' => $plain['id'], 'tool' => $toolg]) === 0,
        'tool\'s own capability check refuses at the preview (no request queued)',
        [$r['code'], $r['json']]
    );
    // A grant never widens: "lim" may grant but lacks moodle/course:create.
    $a = $args();
    $r = $call($tlim, $toold, $a, ['sign' => true]);
    $r = $call($tlim, $toold, $a + ['confirmation_id' => $cidof($r)], ['sign' => true, 'headers' => [
        'X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Remember' => 'scope=category; duration=1h']]);
    $limtok = $hdr($r, 'X-Servio-Grant');
    $nb = $runs($toolg);
    $r = $call($tlim, $toolg, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $limtok]]);
    $check(
        'ceiling',
        $limtok !== '' && $r['code'] >= 400 && $runs($toolg) === $nb,
        'a category grant never widens the user\'s permissions (guarded tool still refused, nothing ran)',
        [$r['code'], $r['json']]
    );
    $nb = $runs($toolp);
    $r = $call($tlim, $toolp, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $limtok]]);
    $check('ceiling', $r['code'] === 200 && $runs($toolp) === $nb + 1, 'the same grant covers a tool the user may run');
    role_unassign($limrole, $lim['id'], $syscontext->id);
    accesslib_clear_all_caches(true);
    $r = $call($tlim, $toolp, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $limtok]]);
    $check(
        'capability',
        $r['code'] === 202 && $hdr($r, 'X-Servio-Grant-Status') === 'off',
        'capability taken away: the user\'s grant stops at once (off)'
    );
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'path' => $path($toold), 'headers' => ['X-Servio-Grant' => $gtok],
        'host' => 'internal.example:8080', 'sign_host' => $sitehost]);
    $check(
        'signature',
        $r['code'] === 200,
        'reverse proxy changed the Host header: the public host is accepted',
        [$r['code'], $r['json']]
    );

    // Section: Revoke.
    echo "Revoke\n";
    $r = $send($tmgr, '/local/aiconnect/grants.php?action=revoke', '', ['headers' => ['X-Servio-Grant' => $convtok]]);
    $check(
        'revoke',
        $r['code'] === 403 && ($r['json']['error'] ?? '') === 'client_not_trusted',
        'revoke unsigned: 403 client_not_trusted'
    );
    $r = $send(
        $tother,
        '/local/aiconnect/grants.php?action=revoke',
        '',
        ['sign' => true, 'headers' => ['X-Servio-Grant' => $convtok]]
    );
    $check('revoke', $r['code'] === 400, 'revoke by another user (signed): refused');
    $r = $send(
        $tmgr,
        '/local/aiconnect/grants.php?action=revoke',
        '',
        ['sign' => true, 'headers' => ['X-Servio-Grant' => $convtok]]
    );
    $check(
        'revoke',
        $r['code'] === 200 && ($r['json']['revoked'] ?? false) === true,
        'the runtime revokes its token (conversation end)'
    );
    $r = $call($tmgr, $toolp, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $convtok]]);
    $check(
        'revoke',
        $r['code'] === 202 && $hdr($r, 'X-Servio-Grant-Status') === 'revoked',
        'next call after revoke: 202 + revoked'
    );

    // Section: Pages.
    echo "Site pages: approve and remember, waiting requests, permissions\n";
    $bm = $browser($mgr);
    $bp2 = $browser($plain);
    $bo = $browser($other);
    $a = $args();
    $cidp = $cidof($call($tplain, $toold, $a));
    $page = ($bp2['get'])($base . '/local/aiconnect/aiactions.php?id=' . $cidp);
    $check(
        'pages',
        strpos($page['html'], $cidp) !== false && strpos($page['html'], 'name="remember"') === false,
        'user without the capability: confirm page without "remember"'
    );
    $cidm = $cidof($call($tmgr, $toolf, $args()));
    $page = ($bm['get'])($base . '/local/aiconnect/aiactions.php?id=' . $cidm);
    $check(
        'pages',
        strpos($page['html'], 'name="remember"') !== false && strpos($page['html'], 'value="category"') === false,
        'financial tool: "remember" offered, the "all destructive" scope hidden'
    );
    $page = ($bo['get'])(
        $base . '/local/aiconnect/aiactions.php?id=' . $cidp,
        ['sesskey' => $sesskey($page['html']), 'id' => $cidp, 'do' => 'confirm']
    );
    $check('pages', $row($cidp)->status === 'pending', 'another signed-in user cannot decide the request');
    $page = ($bp2['get'])(
        $base . '/local/aiconnect/aiactions.php?id=' . $cidp,
        ['id' => $cidp, 'do' => 'confirm', 'sesskey' => 'wrong']
    );
    $check('pages', $row($cidp)->status === 'pending', 'decision without a valid sesskey is refused (SEC-23)');
    $page = ($bp2['get'])($base . '/local/aiconnect/aiactions.php?id=' . $cidp, null, ['Authorization: Bearer ' . $tplain]);
    $check('pages', $page['code'] === 403, 'page request with an Authorization header: 403');
    // Apply to the waiting requests (manager, client claude): three waiting deleteThing + one purgeThing + one financial.
    // Earlier checks left waiting requests of this user: expire them so the counts below are exact.
    $DB->set_field_select('local_aiconnect_pending', 'status', 'expired', "userid = ? AND status = 'pending'", [$mgr['id']]);
    $DB->delete_records('local_aiconnect_conflog', ['userid' => $mgr['id'], 'event' => 'confirmed_via_grant']);
    $w = [];
    for ($i = 0; $i < 3; $i++) {
        $w[] = $cidof($call($tmgr, $toold, $args()));
    }
    $wp = $cidof($call($tmgr, $toolp, $args()));
    $wf = $cidof($call($tmgr, $toolf, $args()));
    $wo = $cidof($call($tmgr2, $toold, $args()));
    $page = ($bm['get'])($base . '/local/aiconnect/aiactions.php?id=' . $w[0]);
    $check('waiting', strpos($page['html'], 'name="applywaiting"') !== false, '"also apply to the other waiting requests" offered');
    $nd = $runs($toold);
    $np = $runs($toolp);
    $nf = $runs($toolf);
    $post = ($bm['get'])($base . '/local/aiconnect/aiactions.php?id=' . $w[0], ['sesskey' => $sesskey($page['html']), 'id' => $w[0],
        'do' => 'confirm', 'remember' => '1h', 'scope' => 'category', 'applywaiting' => 1]);
    $check(
        'waiting',
        in_array($post['code'], [302, 303], true) && $row($w[0])->status === 'executed',
        'approve on the page: executed',
        $post['code']
    );
    $check(
        'waiting',
        $row($w[1])->status === 'executed' && $row($w[2])->status === 'executed' && $row($wp)->status === 'executed'
        && $runs($toold) === $nd + 3 && $runs($toolp) === $np + 1,
        'apply to waiting: the other covered requests ran once each',
        [$row($w[1])->status, $row($w[2])->status, $row($wp)->status, $runs($toold) - $nd, $runs($toolp) - $np,
        $lastgrant($mgr['id']), $DB->get_records('local_aiconnect_conflog', ['userid' => $mgr['id'], 'event' => 'grant_refused'])]
    );
    $check(
        'waiting',
        $row($wf)->status === 'pending' && $runs($toolf) === $nf,
        'a waiting financial request is NOT covered by a category rule'
    );
    $check('waiting', $row($wo)->status === 'pending', 'a waiting request of another connection is NOT covered');
    $pg = $lastgrant($mgr['id']);
    $check(
        'waiting',
        $pg->grantedvia === 'confirm_page' && $pg->tokenprefix === '' && $pg->clientkey === 'rest:claude'
        && $DB->count_records('local_aiconnect_conflog', ['event' => 'confirmed_via_grant', 'userid' => $mgr['id']]) === 3,
        'page grant: token-less, bound to the connection; each approved request logged (confirmed_via_grant)'
    );
    $nb = $runs($toold);
    $r = $call($tmgr, $toold, $args());
    $check(
        'waiting',
        $r['code'] === 200 && $runs($toold) === $nb + 1,
        'page grant: the next unsigned call of that connection runs without asking'
    );
    $r = $call($tmgr2, $toold, $args());
    $check('waiting', $r['code'] === 202, 'the page grant does not reach another connection of the same user');
    // Permissions page.
    $pp = ($bm['get'])($base . '/local/aiconnect/aipermissions.php');
    $check('pages', strpos($pp['html'], 'goldnat (goldnat.ai)') !== false && strpos($pp['html'], 'name="grantid"') !== false
        && strpos($pp['html'], 'sgr_') === false, 'permissions page lists grants ("goldnat (goldnat.ai)"), no secrets');
    $victim = (int) $pg->id;
    $otherpage = ($bo['get'])($base . '/local/aiconnect/aipermissions.php');
    ($bo['get'])(
        $base . '/local/aiconnect/aipermissions.php',
        ['sesskey' => $sesskey($otherpage['html']), 'do' => 'revoke', 'grantid' => $victim]
    );
    $check(
        'pages',
        (int) $DB->get_field('local_aiconnect_grant', 'revoked', ['id' => $victim]) === 0,
        'another user cannot remove the grant'
    );
    ($bm['get'])($base . '/local/aiconnect/aipermissions.php', ['sesskey' => 'wrong', 'do' => 'revoke', 'grantid' => $victim]);
    $check(
        'pages',
        (int) $DB->get_field('local_aiconnect_grant', 'revoked', ['id' => $victim]) === 0,
        'Remove without a valid sesskey is refused'
    );
    $post = ($bm['get'])(
        $base . '/local/aiconnect/aipermissions.php',
        ['sesskey' => $sesskey($pp['html']), 'do' => 'revoke', 'grantid' => $victim]
    );
    $check(
        'revoke',
        (int) $DB->get_field('local_aiconnect_grant', 'revoked', ['id' => $victim]) > 0,
        'the user removes the grant on the page'
    );
    $r = $call($tmgr, $toold, $args());
    $check('revoke', $r['code'] === 202, 'removed on the page: the next call asks again');
    $post = ($bm['get'])($base . '/local/aiconnect/aipermissions.php', ['sesskey' => $sesskey($pp['html']), 'do' => 'newrule',
        'clientid' => 'chatgpt', 'target' => $toolp, 'duration' => 'today']);
    $nr = $lastgrant($mgr['id']);
    $check(
        'pages',
        $nr->grantedvia === 'permissions_page' && $nr->clientkey === 'rest:chatgpt' && $nr->tool === $toolp,
        'new rule on the permissions page'
    );
    $nb = $runs($toolp);
    $r = $call($tmgr2, $toolp, $args());
    $check('pages', $r['code'] === 200 && $runs($toolp) === $nb + 1, 'the new rule works for that connection');
    $post = ($bm['get'])($base . '/local/aiconnect/aipermissions.php', ['sesskey' => $sesskey($pp['html']), 'do' => 'newrule',
        'clientid' => 'nosuchclient', 'target' => $toolp, 'duration' => 'today']);
    $check('pages', $lastgrant($mgr['id'])->id === $nr->id, 'a rule for an app the user is not connected to is refused');
    $pp2 = ($bp2['get'])($base . '/local/aiconnect/aipermissions.php');
    $check('pages', strpos($pp2['html'], 'name="target"') === false, 'user without the capability: no "new rule" form');

    // Section: Grant request.
    echo "Grant request (the app's settings toggle)\n";
    $verifier = $b64(random_bytes(32));
    $challenge = $b64(hash('sha256', $verifier, true));
    $q = ['servio' => 1, 'client_id' => 'claude', 'scope' => 'tool', 'tool' => $toold, 'duration' => '1h',
        'redirect_uri' => 'https://goldnat.ai/oauth/callback', 'state' => 'st' . $tag, 'code_challenge' => $challenge,
        'code_challenge_method' => 'S256'];
    $gr = static fn(array $over = []) => $base . '/local/aiconnect/grantrequest.php?' . http_build_query($over + $q, '', '&');
    $page = ($bm['get'])($gr());
    $check(
        'request',
        strpos($page['html'], 'name="grant_allow"') !== false && strpos($page['html'], 'goldnat (goldnat.ai)') !== false,
        'request page shows Allow / Don\'t allow and the app\'s name'
    );
    $bad = ($bm['get'])($gr(['redirect_uri' => 'https://evil.example/cb']));
    $check(
        'request',
        $bad['location'] === '' && strpos($bad['html'], 'name="grant_allow"') === false,
        'unregistered redirect_uri: error page, no redirect'
    );
    $bad = ($bm['get'])($gr(['redirect_uri' => 'urn:ietf:wg:oauth:2.0:oob']));
    $check(
        'request',
        strpos($bad['html'], 'name="grant_allow"') === false,
        'copy-the-code address only for the runtime\'s own client'
    );
    $bad = ($bm['get'])($gr(['code_challenge_method' => 'plain']));
    $check('request', strpos($bad['html'], 'name="grant_allow"') === false, 'PKCE other than S256: refused');
    $bad = ($bm['get'])($gr(['tool' => $toolf, 'scope' => 'category']));
    $check(
        'request',
        strpos($bad['html'], 'name="grant_allow"') !== false,
        'category request is offered (financial tools are never in it)'
    );
    $bad = ($bp2['get'])($gr());
    $check('request', strpos($bad['html'], 'name="grant_allow"') === false, 'user without the capability: request refused');
    $deny = ($bm['get'])($gr(), ['sesskey' => $sesskey($page['html']), 'do' => 'deny']);
    $check('request', strpos($deny['location'], 'https://goldnat.ai/oauth/callback?') === 0
        && strpos($deny['location'], 'error=access_denied') !== false
        && strpos($deny['location'], 'state=st' . $tag) !== false, 'Don\'t allow: redirect with error=access_denied&state');
    $allow = ($bm['get'])($gr(), ['sesskey' => 'wrong', 'do' => 'allow']);
    $check('request', $allow['location'] === '', 'Allow without a valid sesskey: refused');
    $allow = ($bm['get'])($gr(), ['sesskey' => $sesskey($page['html']), 'do' => 'allow']);
    parse_str((string) parse_url($allow['location'], PHP_URL_QUERY), $back);
    $code = (string) ($back['grant_code'] ?? '');
    $check(
        'request',
        preg_match('/^sgc_[A-Za-z0-9_-]{43}$/', $code) && ($back['state'] ?? '') === 'st' . $tag,
        'Allow: redirect with grant_code + state'
    );
    $r = $call($tmgr, $toold, $args(), ['sign' => true]);
    $check('request', $r['code'] === 202, 'a grant that was not exchanged yet lets nothing run');
    $body = json_encode(['grant_code' => $code, 'code_verifier' => $verifier]);
    $r = $send($tmgr, '/local/aiconnect/grants.php', $body);
    $check(
        'request',
        $r['code'] === 403 && ($r['json']['error'] ?? '') === 'client_not_trusted',
        'exchange unsigned: 403 client_not_trusted'
    );
    $r = $send(
        $tmgr,
        '/local/aiconnect/grants.php',
        json_encode(['grant_code' => $code, 'code_verifier' => 'wrong-' . $verifier]),
        ['sign' => true]
    );
    $check('request', $r['code'] === 400, 'wrong verifier: 400 invalid_grant');
    $r = $send($tother, '/local/aiconnect/grants.php', $body, ['sign' => true]);
    $check('request', $r['code'] === 400, 'exchange by another user (signed): 400');
    $r = $send($tmgr2, '/local/aiconnect/grants.php', $body, ['sign' => true]);
    $check('request', $r['code'] === 400, 'exchange through another connection: 400');
    $r = $send($tmgr, '/local/aiconnect/grants.php', $body, ['sign' => true]);
    $reqtok = $hdr($r, 'X-Servio-Grant');
    $check('request', $r['code'] === 200 && preg_match('/^sgr_/', $reqtok) && strpos($r['text'], $reqtok) === false
        && ($r['json']['grant']['tool'] ?? '') === $toold, 'signed exchange: 200, token only in the header', $r['json']);
    $r = $send($tmgr, '/local/aiconnect/grants.php', $body, ['sign' => true]);
    $check('request', $r['code'] === 400, 'the grant code is single use');
    $nb = $runs($toold);
    $r = $call($tmgr, $toold, $args(), ['sign' => true, 'headers' => ['X-Servio-Grant' => $reqtok]]);
    $check('request', $r['code'] === 200 && $runs($toold) === $nb + 1, 'the requested grant works on signed calls');
    $r = $send($tmgr, '/local/aiconnect/grants.php', '', ['method' => 'GET', 'sign' => true]);
    $check(
        'request',
        $r['code'] === 200 && count($r['json']['grants'] ?? []) >= 1 && strpos($r['text'], 'sgr_') === false,
        'signed list: this connection\'s grants, no secrets'
    );
    $r = $send($tmgr, '/local/aiconnect/grants.php', '', ['method' => 'GET']);
    $check('request', $r['code'] === 403, 'unsigned list: 403');

    // Section: Add-ons.
    echo "Paid add-ons: destructive tools through the core flow\n";
    $victimuser = $mkuser('victim');
    $r = $call($tmgr, 'moodle.suspendUser', ['userid' => $victimuser['id']], ['sign' => true]);
    $check(
        'addons',
        $r['code'] === 202 && $secretof($r) !== '',
        'Admin add-on moodle.suspendUser: 202 + inline secret',
        [$r['code'], $r['json']]
    );
    $r = $call($tmgr, 'moodle.suspendUser', ['userid' => $victimuser['id'], 'confirmation_id' => $cidof($r)], ['sign' => true,
        'headers' => ['X-Servio-Confirm-Secret' => $secretof($r)]]);
    $check(
        'addons',
        $r['code'] === 200 && (int) $DB->get_field('user', 'suspended', ['id' => $victimuser['id']]) === 1,
        'Admin add-on: inline approve suspends the user once',
        [$r['code'], $r['json']]
    );
    // Teacher: removeGroupMember in a throw-away course.
    $course = create_course((object) ['fullname' => 'CV2 ' . $tag, 'shortname' => 'cv2' . $tag, 'category' => 1]);
    $made['courses'][] = (int) $course->id;
    $teacher = $mkuser('teacher');
    $student = $mkuser('student');
    $enrol = enrol_get_plugin('manual');
    $inst = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual']);
    $enrol->enrol_user($inst, $teacher['id'], (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']));
    $enrol->enrol_user($inst, $student['id'], (int) $DB->get_field('role', 'id', ['shortname' => 'student']));
    $groupid = groups_create_group((object) ['courseid' => $course->id, 'name' => 'CV2 group']);
    groups_add_member($groupid, $student['id']);
    $tteacher = $token($teacher['id']);
    $r = $call($tteacher, 'moodle.removeGroupMember', ['groupid' => $groupid, 'userid' => $student['id']], ['sign' => true]);
    $check(
        'addons',
        $r['code'] === 202 && $secretof($r) !== '',
        'Teacher add-on moodle.removeGroupMember: 202 + inline secret',
        [$r['code'], $r['json']]
    );
    $r = $call(
        $tteacher,
        'moodle.removeGroupMember',
        ['groupid' => $groupid, 'userid' => $student['id'], 'confirmation_id' => $cidof($r)],
        ['sign' => true,
            'headers' => ['X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Remember' => 'scope=tool; duration=1h']]
    );
    $check(
        'addons',
        $r['code'] === 200 && !groups_is_member($groupid, $student['id'])
        && $hdr($r, 'X-Servio-Grant-Status') === 'refused:no_permission',
        'Teacher add-on: approve removes the member once; a teacher may not remember (no capability)',
        [$r['code'], $r['h']]
    );
    // Student: deletePersonalEvent.
    $tstudent = $token($student['id']);
    $ev = \calendar_event::create((object) ['name' => 'CV2 ' . $tag, 'eventtype' => 'user', 'userid' => $student['id'],
        'courseid' => 0, 'groupid' => 0, 'modulename' => 0, 'instance' => 0, 'timestart' => time() + 86400,
        'timeduration' => 0, 'format' => FORMAT_HTML, 'description' => ''], false);
    $r = $call($tstudent, 'moodle.deletePersonalEvent', ['eventid' => (int) $ev->id], ['sign' => true]);
    $check(
        'addons',
        $r['code'] === 202 && $secretof($r) !== '',
        'Student add-on moodle.deletePersonalEvent: 202 + inline secret',
        [$r['code'], $r['json']]
    );
    $r = $call(
        $tstudent,
        'moodle.deletePersonalEvent',
        ['eventid' => (int) $ev->id, 'confirmation_id' => $cidof($r)],
        ['sign' => true, 'headers' => ['X-Servio-Confirm-Secret' => $secretof($r), 'X-Servio-Confirm-Decision' => 'reject']]
    );
    $check(
        'addons',
        $r['code'] === 410 && $DB->record_exists('event', ['id' => $ev->id]),
        'Student add-on: decline keeps the event'
    );
    $r = $call($tstudent, 'moodle.deletePersonalEvent', ['eventid' => (int) $ev->id]);
    $check('addons', $r['code'] === 202 && $secretof($r) === '', 'Student add-on unsigned: link flow (no secret)');
    // Certificate + Questionnaire add-ons (fixtures of the DEV clone).
    $issue = $DB->get_records('customcert_issues', null, 'id DESC', 'id', 0, 1);
    if ($issue) {
        $issueid = (int) reset($issue)->id;
        $r = $call($tmgr, 'certificate_pro.deleteIssuedCertificate', ['issueid' => $issueid], ['sign' => true]);
        $check(
            'addons',
            $r['code'] === 202 && $secretof($r) !== '',
            'Certificate add-on deleteIssuedCertificate: 202 + inline secret',
            [$r['code'], $r['json']]
        );
        $r = $call(
            $tmgr,
            'certificate_pro.deleteIssuedCertificate',
            ['issueid' => $issueid, 'confirmation_id' => $cidof($r)],
            ['sign' => true, 'headers' => ['X-Servio-Confirm-Secret' => $secretof($r)]]
        );
        $check(
            'addons',
            $r['code'] === 200 && !$DB->record_exists('customcert_issues', ['id' => $issueid]),
            'Certificate add-on: approve deletes the issue once',
            [$r['code'], $r['json']]
        );
    }
    $qnr = $DB->get_records('questionnaire', null, 'id ASC', 'id', 0, 1);
    if ($qnr) {
        $qargs = ['questionnaireid' => (int) reset($qnr)->id, 'subject' => 'CV2 ' . $tag, 'message' => 'test'];
        $r = $call($tmgr, 'questionnaire_pro.sendReminderToNonRespondents', $qargs, ['sign' => true]);
        $check(
            'addons',
            $r['code'] === 202 && $secretof($r) !== '',
            'Questionnaire add-on sendReminderToNonRespondents: 202 + inline secret',
            [$r['code'], $r['json']]
        );
        if ($r['code'] === 202) {
            $r = $call(
                $tmgr,
                'questionnaire_pro.sendReminderToNonRespondents',
                $qargs + ['confirmation_id' => $cidof($r)],
                ['sign' => true,
                'headers' => ['X-Servio-Confirm-Secret' => $secretof($r),
                'X-Servio-Confirm-Decision' => 'reject']]
            );
            $check('addons', $r['code'] === 410, 'Questionnaire add-on: decline sends nothing (410)');
        }
    }

    // Section: Keys.
    echo "Keys\n";
    $x = runtime_signature::PINNED['goldnat']['d441e5ef4fe2046d'];
    $check(
        'keys',
        runtime_signature::valid_key('d441e5ef4fe2046d', $x),
        'pinned production key of goldnat is valid (kid = first 16 hex of sha256(x))'
    );
    unset_config('runtime_keys_goldnat', 'local_aiconnect');
    $keys = runtime_signature::keys_of('goldnat', true);
    $cache = json_decode((string) get_config('local_aiconnect', 'runtime_keys_goldnat'), true);
    $check(
        'keys',
        isset($keys['d441e5ef4fe2046d']) && !empty($cache['fetched']),
        'refresh from the fixed https URL works and is cached (24 h)',
        $cache
    );
    $tried = (int) $cache['tried'];
    runtime_signature::public_key('goldnat', 'feedfacefeedface');
    $cache = json_decode((string) get_config('local_aiconnect', 'runtime_keys_goldnat'), true);
    $check('keys', (int) $cache['tried'] === $tried, 'an unknown key id does not ask the key server again within 10 minutes');
    $doc = json_decode((string) file_get_contents($keyfile), true);
    $doc['mac'] = str_repeat('0', 64);
    file_put_contents($keyfile, json_encode($doc));
    $r = $call($tmgr, $toold, $args(), ['sign' => true]);
    $check('keys', $secretof($r) === '', 'a test key file without the site\'s HMAC is ignored');
    $doc['expires'] = time() + 7200;
    file_put_contents($keyfile, json_encode($doc));
    $r = $call($tmgr, $toold, $args(), ['sign' => true]);
    $check('keys', $secretof($r) === '', 'a test key file that claims more than one hour is ignored');
    runtime_signature::write_test_keys('goldnat', [$kid => $pubx], 1800);
    $r = $call($tmgr, $toold, $args(), ['sign' => true]);
    $check('keys', $secretof($r) !== '', 'the regular test key file (command line, at most one hour) works again');

    // Section: Audit.
    echo "Audit\n";
    $ids = $made['users'];
    [$insql, $inparams] = $DB->get_in_or_equal($ids);
    $events = $DB->get_fieldset_select('local_aiconnect_conflog', 'DISTINCT event', "userid $insql", $inparams);
    $need = ['requested', 'confirmed_inline', 'rejected_inline', 'secret_mismatch', 'secret_replay', 'secret_refused',
        'grant_token_issued', 'autonomous_execute', 'grant_token_refused', 'grant_refused', 'autonomy_granted', 'autonomy_revoked',
        'grant_revoked_runtime', 'confirmed_via_grant', 'grant_requested', 'executed'];
    $missing = array_values(array_diff($need, $events));
    $check('audit', !$missing, 'every decision, grant, use, refusal and removal is in the confirmation log', $missing);
    $logs = $DB->get_fieldset_select(
        'logstore_standard_log',
        'DISTINCT eventname',
        "relateduserid $insql AND component = 'local_aiconnect'",
        $inparams
    );
    $needev = ['\\local_aiconnect\\event\\grant_created', '\\local_aiconnect\\event\\grant_revoked',
        '\\local_aiconnect\\event\\grant_used', '\\local_aiconnect\\event\\grant_refused',
        '\\local_aiconnect\\event\\ai_action_confirmed', '\\local_aiconnect\\event\\ai_action_rejected'];
    $check(
        'audit',
        !array_diff($needev, $logs),
        'Moodle events in the standard log (grant created / removed / used / refused)',
        array_values(array_diff($needev, $logs))
    );
    $notes = $DB->get_records_select(
        'notifications',
        "useridto $insql AND component = 'local_aiconnect' AND eventtype = 'grantcreated'",
        $inparams
    );
    $check(
        'audit',
        count($notes) > 0 && strpos(json_encode(array_values($notes)), 'sgr_') === false,
        'the user gets a Moodle notification (bell) on a new grant, no secret in it'
    );
    $check(
        'audit',
        $DB->record_exists('message_providers', ['component' => 'local_aiconnect', 'name' => 'grantcreated'])
        && (int) get_config('message', 'email_provider_local_aiconnect_grantcreated_locked') === 1,
        'message provider "grantcreated": popup by default, e-mail locked off',
        [get_config('message', 'email_provider_local_aiconnect_grantcreated_locked')]
    );
    $dump = json_encode([
        array_values($DB->get_records_select('local_aiconnect_conflog', "userid $insql", $inparams)),
        array_values($DB->get_records_select(
            'local_aiconnect_pending',
            "userid $insql",
            $inparams,
            '',
            'id, resultjson, previewjson, argsjson, details'
        )),
        array_values($DB->get_records_select(
            'logstore_standard_log',
            "relateduserid $insql AND component = 'local_aiconnect'",
            $inparams,
            '',
            'id, other'
        )),
    ]);
    $check(
        'audit',
        !preg_match('/(sgr_|csec_|sgc_)[A-Za-z0-9_-]{20}/', $dump) && strpos($dump, $tmgr) === false,
        'no grant token, confirm secret, grant code or access token in the tables or the log'
    );
} catch (\Throwable $e) {
    echo 'ABORTED: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    $res['fail']++;
} finally {
    // Cleanup.
    foreach ($settingnames as $n) {
        if ($saved[$n] === false) {
            unset_config($n, 'local_aiconnect');
        } else {
            set_config($n, $saved[$n], 'local_aiconnect');
        }
    }
    runtime_signature::write_test_keys('goldnat', []);
    if ($made['users']) {
        [$insql, $inparams] = $DB->get_in_or_equal($made['users']);
        foreach (['local_aiconnect_pending', 'local_aiconnect_grant', 'local_aiconnect_conflog', 'local_aiconnect_tokens'] as $t) {
            $DB->delete_records_select($t, "userid $insql", $inparams);
        }
        $DB->delete_records_select('local_aiconnect_conflog', "event = 'signature_refused' AND userid $insql", $inparams);
        foreach ($made['users'] as $uid) {
            $u = $DB->get_record('user', ['id' => $uid]);
            if ($u && !$u->deleted) {
                delete_user($u);
            }
        }
    }
    foreach ($made['courses'] as $cid) {
        delete_course($cid, false);
    }
    foreach ($made['roles'] as $rid) {
        delete_role($rid);
    }
    foreach (['deleteThing', 'purgeThing', 'refundThing', 'guardedThing'] as $t) {
        unset_config('runs_' . $t, 'local_aicv2qa');
    }
    echo "\n";
    ksort($res['group']);
    foreach ($res['group'] as $g => $n) {
        echo "  {$g}: {$n}\n";
    }
    echo "RESULT: {$res['pass']} passed, {$res['fail']} failed\n";
    echo "Cleaned up (users, course, role, tokens, requests, grants, log rows, key file, settings).\n";
}
exit($res['fail'] > 0 ? 1 : 0);
