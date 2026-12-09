# User confirmation v2 (2.3.0): standing permissions + signed runtime

Spec: `CONFIRMATION-FLOW-SPEC.md` §10–§18 — the same wire contract as AI Connect for XenForo 1.2.93, the WordPress
bridge 1.3.0 and the Drupal module 1.13.0. Code: `classes/local/grant_policy.php`, `grant_manager.php`,
`runtime_signature.php`, `confirmation.php` (gate), pages `aiactions.php`, `aipermissions.php`, `grantrequest.php`,
API `grants.php`, admin page `admin/signatures.php`. Tests: `tests/regression/confirmation-v2-regression.php`
(run with `tests/regression/run-confirmation-v2.sh <dirroot> <site url>`), PHPUnit `tests/grant_policy_test.php`,
`tests/confirmation_test.php`.

The paid add-ons (Teacher, Student, Admin, Questionnaire, Certificate, Attendance, BigBlueButton, H5P) need no change:
their destructive tools declare `confirmation` and run through the core's gate (`module_base::execute_tool()` →
`confirmation::gate()`), so they get inline approval, grants and the signature check with this core.

## What a signed runtime (goldnat) must sign for a Moodle site

Headers `X-Servio-Runtime: goldnat`, `-Kid`, `-Ts`, `-Nonce`, `-Sig` = base64url(Ed25519 over)

```
servio-runtime-v1 \n METHOD \n host \n path?query \n ts \n nonce \n sha256_hex(body) \n sha256_hex(Authorization)
```

| Part | What this site compares with |
|---|---|
| METHOD | the request method, upper case |
| host | the `Host` header it receives, **or** the host[:port] of the site's public address: *AI Connect › Public base URL*, else `$CFG->wwwroot`. Lower case. A reverse proxy that changes `Host` is fine. |
| path?query | `REQUEST_URI` exactly as received, with the site's folder and the query string. Moodle in a folder (`https://example.org/moodle`): `/moodle/local/aiconnect/v1/tools/moodle.deleteUser`, `/moodle/local/aiconnect/tools.php?tool=moodle.deleteUser`, `/moodle/local/aiconnect/grants.php`, `/moodle/local/aiconnect/grants.php?action=revoke`, `/moodle/local/aiconnect/confirmations.php?id=conf_…`. When a proxy strips the folder, the folder of the public address + the URI is accepted too. Sign the URL string you pass to the HTTP client (manifest `server.url` + `/{tool}`, `confirmation.grants.*`, `status_url`). |
| body | the raw request bytes (`""` for GET). |
| Authorization | the header value exactly as the Bearer check reads it (`getallheaders()`, then `HTTP_AUTHORIZATION`, then `REDIRECT_HTTP_AUTHORIZATION`). Moodle's tool endpoints only accept the token in this header. |

Checks: runtime listed in *Trusted AI apps* and known · kid known (pinned `d441e5ef4fe2046d`, refreshed from the constant
URL `https://goldnat.ai/api/servio/runtime-keys.json` with Moodle's `\curl` — no redirect, 10 s, 64 KiB, cached 24 h in
the plugin config, an unknown kid looks once per 10 min, any failure keeps the pinned key; SEC-16/16b stay green: the
URL is a constant, never request data) · `|now − ts| ≤ 300` · nonce unseen for 10 min (table `local_aiconnect_rtnonce`,
only a hash) · signature valid.

A missing signature = a generic call (link flow). An invalid one is handled as unsigned and writes one row to the
confirmation log (`signature_refused`, at most 5 per second), shown to administrators on *Site administration › Plugins
› Local plugins › AI Connect: refused app signatures* — reason + the canonical parts the site used; never a token,
secret, signature or nonce.

**Hosts that strip the Authorization header.** Bearer calls fail there with or without a signature (401). On Apache
with PHP-FPM/CGI pass it on (`CGIPassAuth On` or `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1`).

**Sodium.** Moodle 4.2+ requires PHP's sodium extension, so Ed25519 is always available. Verification is lazy: only
calls to a tool that needs confirmation and the grants API are verified (one nonce row each).

## Effects of a valid signature

- 202 carries `X-Servio-Confirm-Secret` (+ `inline_approval: true` in the body, `Cache-Control: no-store`).
- Re-send the same call + `confirmation_id` with `X-Servio-Confirm-Secret`, `X-Servio-Confirm-Decision: approve|reject`,
  optional `X-Servio-Remember: scope=tool|category; duration=1h|today|conversation|permanent` → 200 / 410 / 403 / 409;
  an unknown decision value → 400; a new grant token only in `X-Servio-Grant` (+ `X-Servio-Grant-Expires`).
- `X-Servio-Grant` is honoured only on signed calls. `X-Servio-Grant-Status`: `invalid | unsigned | other_client |
  revoked | expired | not_covering | off | refused:<reason>`.
- `POST/GET grants.php`, `POST grants.php?action=revoke`: signed calls only (unsigned → 403 `client_not_trusted`).
- The user sees "goldnat (goldnat.ai)" on the pages and in the notification, whatever the token's client id.

## Site side

- **Capability `local/aiconnect:standinggrant`** ("Let AI apps act without asking", system context, RISK_DATALOSS).
  Default: the **manager** archetype; site administrators have it anyway. Checked when a grant is created **and on every
  use**.
- **Effect on existing users (upgrade from ≤ 2.2.15):** until now every user could tick "From now on, let this agent run
  this tool without asking me" (v1 autonomy). Those rows are moved to the new table as "until I remove it" grants, but
  they are honoured only for users who hold the new capability. Teachers, students and other users without it confirm
  every such action one by one again — safe: nothing runs unasked. An administrator who wants teachers to keep this can
  allow the capability for the Teacher role (Site administration › Users › Permissions › Define roles). If the v1 site
  switch "Allow users to let an agent act without asking" was off, "Allow new standing permissions" is off after the
  upgrade.
- Settings (*Site administration › Plugins › Local plugins › AI Connect*): `grants_enabled` (on), `grants_kill_switch`
  (off), `grants_category` (on), `grants_permanent` (on), `grants_never` (list, `module.*` allowed), `grants_email` (off),
  `trusted_runtimes` (`goldnat`).
- "Today" ends at 23:59:59 in the **user's** time zone (Moodle profile; site default otherwise).
- **Notification of a new grant, no e-mail by default:** a Moodle notification (the bell, message provider
  `grantcreated`, popup on by default, e-mail not allowed for it) — "goldnat (goldnat.ai) may now run … without asking
  you. Until: …". A notification is not an e-mail. An e-mail is sent only when the administrator turns on
  `grants_email`.
- **Audit:** every step in `local_aiconnect_conflog` (requested, confirmed, confirmed_inline, rejected_inline,
  secret_mismatch, secret_replay, secret_refused, autonomy_granted, grant_token_issued, grant_requested, grant_refused,
  autonomous_execute, grant_token_refused, autonomy_revoked, grant_revoked_runtime, confirmed_via_grant,
  signature_refused, …) + Moodle events in the standard log (`grant_created`, `grant_revoked`, `grant_used`,
  `grant_refused`, `ai_action_requested/confirmed/rejected`).
- User pages: `/local/aiconnect/aiactions.php` (waiting requests; "Approve and remember for: this time only / one hour /
  until the end of today / until I remove it", scope "only this action / all hard-to-undo actions" — the latter hidden
  for a financial tool — and "also approve the other waiting requests this rule covers"),
  `/local/aiconnect/aipermissions.php` (permissions in force, Remove, New rule, recent changes),
  `/local/aiconnect/grantrequest.php` (the app's settings toggle). Every decision is a POST with `sesskey` (SEC-23);
  a request with an Authorization header is refused.
- Grant request: `client_id` = the user's connection (any registered client); the one-time code (5 min, PKCE S256)
  only travels to a redirect URI registered for the runtime's own OAuth client (`goldnat` / `webmcp-master`:
  `https://goldnat.ai/oauth/callback`), exact match, never a redirect on an invalid request. The core registers the
  OAuth client `goldnat` ("goldnat (goldnat.ai)") on install / upgrade.
- Test keys: only from `$CFG->dataroot/local_aiconnect/runtime-test-keys.json`, written by
  `runtime_signature::write_test_keys()` — which refuses to run outside the command line — with an HMAC of the site's
  private key, valid at most one hour, key ids `test-…`. No setting or request can enable one.
