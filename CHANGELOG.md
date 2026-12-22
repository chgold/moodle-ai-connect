# Changelog

All notable changes to `local_aiconnect` are documented here. Format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
semantic versioning.


## [2.4.0] — 2026-12-22 (not released yet)

Includes 2.3.2.

### Added
- **Remote MCP endpoint** `/local/aiconnect/mcp.php`: one address to paste into Claude (Settings → Connectors → Add custom
  connector), ChatGPT, n8n or any MCP client. The user signs in to Moodle and approves; every tool runs as that user with
  that user's capabilities. MCP 2026-07-28 (stateless) and the 2025 versions (`initialize`), JSON only, no sessions.
- **Same path as the tool endpoint**: an MCP call goes through exactly the same checks (token, user block, rate limit,
  scope, user confirmation, standing permissions, the tool's own Moodle checks). A tool that needs the user's confirmation
  answers "pending confirmation" with the AI actions link and never runs from MCP; newer clients open the page for the
  user (URL elicitation), and their retry only reads the status.
- **Approved apps** admin page: an administrator approves an app such as n8n (exact callback URLs, permission levels,
  optional client secret shown once and stored only as a hash). Token endpoint client authentication `client_secret_basic`
  and `client_secret_post`; a refresh may carry the client in the Basic header only. Deleting an app stops all its
  connections at once. Approved apps are never listed in the public manifest.
- Apps identified by a **Client ID Metadata Document** (Claude and other MCP clients) are accepted without setup; the
  document is read safely (https/443, public addresses only, no redirect, 5 s, 64 KB). Can be switched off or limited to
  a host list.
- OAuth discovery: Protected Resource Metadata (RFC 9728), Authorization Server Metadata (RFC 8414 / OIDC shape) — S256
  only, no dynamic client registration, revocation endpoint, `iss` in the authorization response (RFC 9207), `resource`
  (RFC 8707) must be this site (else `invalid_target`). Path-style endpoints `oauth.php/authorize`, `/revoke`, `/token`.
- Tool-call log `local_aiconnect_audit`: one row per call on the tool endpoint and the MCP endpoint (channel rest / mcp,
  no arguments or results), id in the `X-Servio-Audit-Id` header, kept 90 days; covered by the privacy provider.

### Changed
- The authorize step checks the request (client, redirect address, PKCE, resource, scope) **before** asking the user to
  sign in, so a refused request shows an error and never leads to a sign-in page.
- A registered `http://127.0.0.1` / `localhost` callback is accepted (RFC 8252) — it still has to be registered exactly.

### Upgrade
- Database upgrade (2026122200): client columns, the tool-call log table, MCP settings.

## [2.3.2] — 2026-12-13 (not released yet)

Preparation for the Moodle Marketplace review (no new tools, no schema change).

### Changed
- Display name is now **AI Connect for Moodle** (plugin name, page titles, README). The component stays `local_aiconnect`.
- The consent screen of the OAuth authorize step is a normal Moodle page in the site theme; the AI app is shown by its
  real name ("Claude", "ChatGPT", ...). The approve form is unchanged (same fields, `sesskey`).
- **Deny** on the consent screen now shows an "Access denied" page (was a JSON error). It issues nothing and never
  redirects, also not to the client's redirect address.
- `info.php` rebuilt with Moodle's output API and language strings: no hard-coded English, the tool list comes from the
  site's own registry (it showed stale tool names), the documentation link points to
  https://plugins.goldnat.ai/moodle/guide (the old link answered 404). The token page uses language strings too.
- Licence check of paid add-ons goes through Moodle's `\curl` class (proxy and curl security settings apply; 10 s timeout,
  5 s connect timeout, no redirects, 64 KB cap) instead of raw `curl_init`.
- `$plugin->supported = [404, 404]`: the branches this release was tested on.

### Added
- Privacy API: the AI assistant the user connects and the licence server are declared as external locations.
- `.github/workflows/moodle-plugin-ci.yml` (code checks, PHPUnit and Behat on PostgreSQL and MariaDB, Moodle 4.4 / 4.5 / 5.0).
- `.gitattributes`: developer files (`lang/he`, `cli/`, `bin/`, `docs/`, `dist/`, test scripts) stay out of archives.

### Fixed
- Moodle coding style (moodle-cs): 0 errors and 0 warnings (was 277 errors / 129 warnings in the release files).
  Tool handlers are declared in lower case (`execute_getcourses`); tool names are unchanged. The extension property
  `$module_name` keeps its name because every add-on sets it.
- GPL header and `@copyright` in `db/access.php` and `mytokens/generate.php`.
- README: release, tool count (40), capabilities, compatibility, endpoints.
- `bootstrap.php` explains why it does not call `require_login()` (each entry point does its own check).

## [2.3.1] — 2026-12-09

### Fixed
- Error codes: a tool that is refused now answers like the site does — 403 `forbidden` (no permission, no access to the
  course), 404 `not_found` (the object does not exist or is hidden from you), 401 `unauthorized` (session expired) —
  instead of 400 `tool_error`. Moodle's own error code is kept in `reason`. Done once in the tool dispatcher, so it
  covers the core tools and every add-on (their own `*_not_found` / `*_denied` codes get 404 / 403 too).

## [2.3.0] — 2026-12-09

### Added
- **User confirmation v2** (same contract as AI Connect for XenForo 1.2.93, WordPress bridge 1.3.0, Drupal 1.13.0;
  `docs/confirmation-v2.md`). Actions that need the user's confirmation can now also be:
  - **approved inside goldnat** (inline card): a call that goldnat SIGNS (servio-runtime-v1, Ed25519) gets a one-time
    confirm secret in the `X-Servio-Confirm-Secret` response header; the user's Approve / Decline click is sent back with
    it. The app is recognised only by the signature — never by the token's client id — so the token from the site's own
    token page works, and another AI app holding the same token never gets the secret.
  - **approved and remembered**: for one hour, until the end of today (the user's time zone), for one conversation
    (24 h at most) or until the user removes it; for one tool or for all hard-to-undo actions. Actions that involve money
    are remembered only per tool. Grant tokens travel in headers only and are stored as HMAC.
- Capability **`local/aiconnect:standinggrant`** ("Let AI apps act without asking"): managers by default (and site
  administrators). Checked on every use. Users without it confirm every action one by one.
- Page **My AI permissions** (`aipermissions.php`): see, remove and add rules; history. On the confirm page: "Approve and
  remember for …", scope, and "also approve the other waiting requests this rule covers".
- Grant request page (`grantrequest.php`, the app's settings toggle) + grants API (`grants.php`: exchange, list, revoke)
  for signed calls only; exact redirect URI match, PKCE S256, one-time 5-minute code.
- Site settings: allow new permissions, emergency stop, "all hard-to-undo actions" permissions, "until I remove it"
  permissions, tools that always ask, e-mail on a new permission (off), trusted AI apps (goldnat).
- A Moodle notification (the bell, not an e-mail) tells the user when an app is given a permission; e-mail only when the
  administrator turns it on.
- Moodle events (grant created / removed / used / refused) + confirmation-log rows for every step; admin page
  "AI Connect: refused app signatures".
- OAuth client `goldnat` ("goldnat (goldnat.ai)") registered on install / upgrade.
- Stored results of a confirmed action carry `result_as_of` (a snapshot of when it ran).

### Changed
- The v1 setting "Allow users to let an agent act without asking" is replaced by the settings above (off stays off).
  v1 "let this agent run this tool without asking me" rows become "until I remove it" grants, honoured only for users
  with the new capability — teachers and students now confirm each such action again (nothing runs unasked).

### Tests
- `tests/regression/confirmation-v2-regression.php` 148/148 (signature, inline approval, grant tokens, category vs
  financial, permanent, switches, capability ceiling, revoke, pages, grant request, the paid add-ons' destructive tools,
  keys, audit); PHPUnit local_aiconnect 93/93.


## [2.2.15] — 2026-12-03

### Security
- **Licence: no blind fail-open any more.** Until now, when the licence server could not be reached, any
  key — also a made-up one that was never sold — unlocked the Pro add-ons, and that verdict was kept with no
  time limit. Now a Pro add-on stays on during an outage only if the same key was validated successfully for
  the same product within the grace window (72 hours at most). A key that was never validated, a key that
  was replaced, or a key the server answered "invalid / expired" gets no grace. After an outage the server is
  tried again every hour. The cached answer is bound to the key it was given for.
- New setting **Licence grace when the licence server is unreachable (hours)** (`license_grace_hours`,
  default 72): can be lowered (0 = off), values above 72 are treated as 72.
- **The `AICONNECT_EDITION=pro` environment variable is honoured only on a marked test server**
  (`AICONNECT_TEST_SERVER=1` must also be set in the server environment). On a customer site the variable
  alone unlocks nothing. Neither value can come from a site setting.
- Tests: new `license_grace_test` (fabricated key + server down → locked; recent success → grace;
  older than 72 h → locked; other key / other product → locked; setting lowers, never raises; old
  `error_cached` verdict ignored); `pro_loader_test` covers the env var with and without the marker.

## [2.2.14] — 2026-12-03

### Security
- **SEC-20: `module_registry::call_as()` never switches the session user in a web request.** The switch
  (CLI only — command tests, cron) now goes through Moodle's CLI-only `\core\cron::setup_user()`, which
  throws in a normal request, and restores the previous `$USER`, `$SESSION` and `$PAGE` in `finally`, also
  when the tool throws half-way. A web caller whose session user is not the acting user is still refused
  (`acting_user_mismatch`). New PHPUnit test `call_as_test` throws mid-call and proves the user is restored.
- **Licence: the site setting `local_aiconnect/edition = pro` no longer unlocks the Pro add-ons.** Any site
  administrator could set it, so it bypassed the licence. Each Pro add-on (Teacher, Student, Admin,
  BigBlueButton, H5P) now loads only with its own valid licence key. The `AICONNECT_EDITION=pro` environment
  variable stays for our test servers. Sites that used only the setting fall back to the free tools until a
  licence key is entered. New PHPUnit test `pro_loader_test` (no licence → free; valid licence → Pro; other
  product's licence → free; env var → Pro).

### Fixed
- `cli/seed_test_data.php` (developer seed script) creates its assignment with the Moodle 4.5 equivalent of
  "no additional attempts" — `attemptreopenmethod = none` was removed in Moodle 4.5; 4.3/4.4 keep `none`.

## [2.2.13] — 2026-12-03

### Added
- **`moodle.searchCourseContent`** — search the course material the user can see (activity names and
  descriptions, pages, book chapters, glossary entries) in one course or across all of the user's courses;
  returns the activity (`cmid`) and a short snippet per hit.
- **`moodle.getBook`, `moodle.getLesson`, `moodle.getWiki`, `moodle.getGlossary`** — readers for material
  that lives in child tables. Same rules as the activity pages: hidden book chapters only with
  `mod/book:viewhiddenchapters`; lesson content pages only (no question pages or answers), and a lesson
  that is closed, password-protected or depends on another lesson is refused for students; wikis through
  `wiki_user_can_view()` (group / individual-wiki rules); unapproved glossary entries only for their
  author or `mod/glossary:approve`.
- **`moodle.downloadCourseFile` reads documents**: DOCX, PPTX, ODT and ODP text (no external program,
  size-capped); PDF when `pdftotext` is installed on the server.
- **`module_registry::call_as($userid, $tool, $args, $options)`** — in-process gateway for on-site
  consumers with every layer of the REST path: unknown tool, allow-list, scope, acting user = session
  user, `local/aiconnect:use` (refuses guest / suspended / deleted users), the AI Connect user block, and
  a per-user rate limit.

### Changed
- **`moodle.getAssignments`** returns the caller's own `submission_status` (none / new / draft /
  submitted / reopened), `submitted_at`, `overdue`, `cutoffdate` and `cmid`; dates include the user's
  overrides; dated assignments come first (soonest first); new `due_after`, `limit` (max 100) and
  `offset`. Previously at most 20, with undated ones first.
- **Forum tools** (`getForumDiscussions`, `getForumPosts`, `searchForumPosts`) return the author's
  display name (`author`, as the forum page shows it; never e-mail).

## [2.2.12] — 2026-12-03

### Fixed
- **`bigbluebutton.getJoinUrl` could not be used from the meeting lists.** `listCourseMeetings` and
  `searchMeetings` returned only the activity id, while `getJoinUrl` required the course-module id, so
  agents passed the activity id and got "course module not found". The lists now also return `cmid`,
  and `getJoinUrl` accepts `bigbluebuttonbnid` (same access check) as well as `cmid`.
- **`hvp.getContentParameters` needed an id no tool returned.** It now accepts `h5pactivityid`, and
  `hvp.getContent` returns the deployed `h5pid`. The editor-only permission check is unchanged.
- **`bigbluebutton.getJoinUrl` answers room states as structured errors**: `meeting_not_open` /
  `meeting_closed` (409, with the opening / closing time) and `forbidden` (403) instead of a generic
  exception, so the agent can tell the user why it cannot join.
- **`bigbluebutton.getRecordingDetails` / `getRecordingPlaybackUrl`** answer an unknown or hidden recording
  with a structured `not_found` (404) instead of a generic exception (same answer for both cases).

## [2.2.11] — 2026-11-29

### Security
- **SEC-25: the tools now run the same view checks as Moodle's own pages.**
  Several read tools called the database or a Moodle API directly and skipped
  the checks the page does first (`require_login($course, false, $cm)` and the
  module's own rules). A student's agent could read things the student cannot
  open in Moodle:
  - `getCourse` returned a hidden course; now the course information rule
    (`can_view_course_info`) applies and a hidden course answers "invalid course".
  - `getCourses` / `getEnrollments` listed hidden courses the student is
    enrolled in; now the "My courses" rule applies.
  - `getAssignments` listed every assignment of any course id, hidden ones
    included; now the course must be accessible and only visible, available
    assignments are listed.
  - `getGrades` showed hidden grade items, hidden grades and items of hidden
    activities; now the user grade report rules apply (`moodle/grade:view`,
    `moodle/grade:viewhidden`).
  - `getForumDiscussions` / `getForumPosts` / `searchForumPosts` read hidden
    forums, other groups' discussions, timed posts and **private replies to
    other students**; now `mod/forum:viewdiscussion`, the activity's
    visibility and `forum_user_can_see_discussion()` /
    `forum_user_can_see_post()` decide, as on the forum pages.
  - `downloadCourseFile` read any file id of an accessible course, including
    **another student's assignment submission**; now only the content/intro
    files of an activity the user can see (what `getCourseFiles` lists).
  - `getCourseModules`, `getModuleContent`, `getCourseFiles` accepted a
    suspended enrolment and a hidden course; now the `require_login` rule
    (active enrolment, course visibility) and the module's `:view` capability
    apply.
  A refused target answers like a missing one, so the tool does not reveal it.

## [2.2.10] — 2026-11-20

### Changed
- **Official callback URLs for Claude and goldnat.** The default client
  `claude` (and the IDs that resolve to it, such as `claude-ai`) now also
  accepts Claude's official callback `https://claude.ai/api/mcp/auth_callback`
  (claude.ai, Claude Desktop, mobile), and `webmcp-master` / `goldnat` accept
  `https://goldnat.ai/oauth/callback`. Until now the default clients accepted
  only the out-of-band address. Nothing is removed, other clients are
  unchanged, and the address must still match exactly. Added on install and
  by the 2026112400 upgrade step.

## [2.2.9] — 2026-11-20

### Fixed
- **Students and teachers could not connect an agent at all.** The authorize
  endpoint (and the info page's "Generate token") checked
  `local/aiconnect:use` in the system context only. Teacher, editing teacher
  and student roles are assigned inside a course, so every teacher and
  student got `access_denied`. Now a user may connect when they hold the
  capability at site level **or in at least one of their courses** (or a
  category above it). What an agent may then do is still decided per tool by
  the user's own Moodle capabilities in the target course (SEC-00) —
  connecting grants nothing by itself.
- **Students get `local/aiconnect:use`.** New sites get it from the role
  archetype; on existing sites the upgrade adds it to student roles that have
  no setting for it yet (an administrator's explicit choice is kept). To keep
  students out, prohibit the capability for the student role.

### Security
- A refresh token no longer gives new tokens to a user who may no longer
  connect (role removed, account suspended or deleted).

## [2.2.8] — 2026-11-20

### Security
- **OAuth `redirect_uri` must be registered (OAuth 2.1 / RFC 9700).** The
  authorize endpoint accepted any https address as `redirect_uri`, so a
  crafted consent link could send the authorization code to a third party.
  Now the address must be one of the client's registered URIs (exact string
  match; a registered loopback `http://127.0.0.1/…` / `http://localhost/…`
  accepts any port, RFC 8252 §7.3). A refused request gets an error from the
  site itself — never a redirect.
- **Token exchange is bound to the authorization request.** `redirect_uri`
  must equal the one used at authorize (an out-of-band code may omit it) and
  a `client_id` that is sent must be the code's client.
- **`code_challenge_method=S256` was refused.** The parameter was read as
  letters only (`PARAM_ALPHA`), so `S256` became `S` and every client that
  sent the method (as RFC 7636 asks) got "Only S256 … is supported". It is now
  read with `PARAM_ALPHANUM`; omitting it still means S256.
- The default clients are registered with `urn:ietf:wg:oauth:2.0:oob`, the
  address every current connection (goldnat and the AI clients) uses, so
  existing connections keep working.

## [2.2.7] — 2026-11-20

### Security
- **User confirmation for destructive tools (`user-confirm-v1`).** A tool that
  declares `confirmation` (Admin, Teacher, Student, BigBlueButton and H5P
  add-ons: deleting users or content, suspending, password resets, role
  changes, site settings, …) no longer runs when an agent calls it. The call
  answers **HTTP 202** `confirmation_required` with a one-sentence `summary`
  and `user_message` in the user's language, `details`, a `confirm_url` on
  this site and a `status_url`. Nothing happens until the Moodle user who owns
  the token opens **AI actions** (`/local/aiconnect/aiactions.php`) and
  confirms. The page needs a logged-in session and `sesskey`; a request that
  carries an `Authorization` header (the agent's token) is refused, so an agent
  can never approve its own request.
- The approval is bound to user + tool + SHA-256 of the arguments + client,
  expires (15 minutes by default, setting `confirmation_ttl`), is single use
  (atomic claim) and runs the tool **once**, as that user, with every scope and
  Moodle permission check repeated. Re-sending with `confirmation_id` only
  reports (stored result, `already_executed`); other arguments → 409
  `confirmation_mismatch`; rejected / expired → 410; another user → 404. The
  same call repeated right after it ran returns the stored result instead of
  asking again (`confirmation_new: true` asks again). A blocked user, a revoked
  token or a suspended account cannot execute a confirmed action.
- Optional autonomy: on the confirm page the user may let one agent run one
  tool without asking; listed there with *Remove*; site switch
  `confirmation_autonomy`.
- The agent-side `confirm` flag is removed from the schema of gated tools and
  ignored. Manifest: per tool `confirmation` (`required` / `conditional`) and
  `risk`, top-level `capabilities.confirmation`, a `confirmation` block and
  `instructions`.

### Added
- Tables `local_aiconnect_pending`, `local_aiconnect_autonomy`,
  `local_aiconnect_conflog` (append-only audit log), declared in the Privacy
  API (export + delete). Moodle events `ai_action_requested`,
  `ai_action_confirmed`, `ai_action_rejected`. `confirmations.php` (status for
  the token owner). A navbar badge and a profile link show waiting actions.
  Hebrew strings (`lang/he`). The daily cleanup task expires waiting actions
  and drops decided ones after 30 days.

### Tests
- `tests/confirmation_test.php` (15 tests): queue without side effect,
  preview errors queue nothing, reuse, single use + replay refused, other user
  refused, duplicate window, reject, expiry, read scope / guest, conditional
  tools, blocked user, autonomy grant + site switch + revoke, Hebrew text,
  manifest, status endpoint, privacy delete + cleanup. Whole suite: 54 pass.

## [2.2.6] — 2026-11-20

### Fixed
- **A direct call to a tool whose Moodle plugin is missing now answers
  `424 Failed Dependency`** (Capability-Aware Manifest). Before, such a tool
  was left out of the dispatch index as well as the manifest, so the call
  ended as `404 Unknown tool` and the 424 branch could never run. The
  registry now indexes every registered tool; the manifest still hides the
  ones whose plugin is not installed or enabled. `tools.php` maps
  `failed_dependency` to HTTP 424 (it used to fall through to 400).
- **Licenses of the BigBlueButton and H5P add-ons are matched against the
  product that is sold** — `moodle-bigbluebutton-ai-connect-pro` and
  `moodle-hvp-ai-connect-pro`. The loader expected the free slugs, so a
  valid license for the paid add-on never unlocked its tools.

### Tests
- `tests/capability_license_test.php`: 424 for a capability-missing tool,
  manifest still hides it, unknown tools stay 404; every Pro add-on expects
  its paid slug; per add-on a license for its own slug unlocks it and the
  free slug, another add-on's slug, an expired license or no key do not.
- Three older tests were out of date (they expected 12 tools and called
  `enrollUser` as user 0); they now check the current tool set and run the
  Pro tool as the admin. Whole suite: 39 tests pass.

## [2.2.5] — 2026-11-16

### Privacy
- **Privacy API now covers every table with personal data.** The provider
  also declares, exports and deletes `local_aiconnect_token_registry`
  (`user_id`, issue IP address, last-used IP address and user agent,
  `revoked_by`) and `local_aiconnect_blocked` (`userid`, `blockedby`), and
  declares `local_aiconnect_ratelimits`. Deleting a user also removes the
  rate-limit counters of that user's tokens. When the deleted user is an admin
  who revoked tokens or blocked users, those fields are set to NULL instead of
  deleting the other user's record. Token values and prefixes are never
  exported.

### Documentation
- README rewritten for the current release: the 35 read-only tools, the
  paid add-ons as separate plugins, the full database schema and support
  links. Added `LICENSE` (GPL v3), `SECURITY.md` and GitHub issue templates.

### Tests
- `tests/privacy_provider_test.php`: metadata, contexts, user list, export and
  delete (single user, user list, whole context).

## [2.2.4] — 2026-11-15

### Security
- **Fail-closed scope (SEC-02, audit M1).** A tool registered without
  `required_scope` is now treated as `write` instead of `read`, so a read-only
  token can never reach it because a declaration was forgotten (all current
  tools already declare one). `get_tool_scope()` answers `write` for unknown
  tools, and a request context without a scope grants nothing.

### Fixed
- The lazy daily token cleanup printed its summary line (mtrace) in front of
  the JSON body of the API request that triggered it, breaking that response.
  It now reports only on the CLI.

### Tests
- `tests/module_base_test.php`: `test_undeclared_scope_fails_closed`.

## [2.2.2] — 2026-11-09

### Security
- **Security: SEC-00 permission ceiling for the H5P and BigBlueButton tools** — tools now return no more than the acting user can see in Moodle itself.
  - All `hvp.*` / `bigbluebutton.*` list/get tools apply the `require_login($course, false, $cm)` equivalent: course access with an *active* enrolment, `cm_info::uservisible` (hidden, stealth and availability-restricted activities are filtered from lists and answer "not found" on direct lookup) and `mod/{module}:view`.
  - `hvp.getContentResults` / `getUserAttempts` / `getAttemptDetails`: own attempts only, unless the user holds `mod/h5pactivity:reviewattempts` in that activity (Moodle's `manager::get_report()` rule incl. tracking + review mode); reviewers are limited to their groups in separate-groups mode. Foreign attempt ids answer "not found". `hvp.getCourseAnalytics` aggregates only what the user could review.
  - `hvp.getContentByType`: only content-bank items in contexts where the user has `moodle/contentbank:access` (plus course/category visibility) and that are public, own, or viewable via `moodle/contentbank:viewunlistedcontent`.
  - `hvp.getContentParameters`: raw parameters (contain the answers) now require edit rights on the owning context (`moodle/course:manageactivities` / `moodle/contentbank:manageanycontent`) instead of a site-wide gate.
  - `bigbluebutton.getMeetingAttendanceReport`: requires `report/participation:view` or `report/log:view` in the course (BBB has no own log capability; these reports are where Moodle shows other users' BBB activity), separate groups respected; everyone else is refused.
  - `bigbluebutton.getJoinUrl`: requires `instance::can_join()` (`mod/bigbluebuttonbn:join` + group membership, never recording-only), validates `groupid` like the native `get_join_url` web service and honours `openingtime`/`closingtime`. Returns Moodle's `bbb_view.php?action=join` URL so wait-for-moderator, user limit and join logging stay enforced by Moodle.
  - `bigbluebutton.listRecordings` / `getRecordingDetails` / `getRecordingPlaybackUrl`: users without `mod/bigbluebuttonbn:managerecordings` see only processed, non-headless recordings.

## [2.2.1] — 2026-11-09

### Security
- **RFC 7009 token revocation:** `oauth.php?action=revoke` (manifest `auth.revocation_url`) now takes `token` (access OR refresh) + optional `token_type_hint` as form-urlencoded or JSON, with no authentication. Either half revokes the whole access/refresh pair immediately and syncs the token registry (admin list + My Tokens). Unknown or already-revoked tokens return 200; a missing `token` returns 400 `invalid_request`. Previously only a Bearer header was honoured and refresh tokens survived revocation.
- Revoke endpoint per-IP rate limit raised to the token endpoint's budget (20/min, 200/h).

## [2.2.0] — 2026-07-03

### Added
- **Prompt generator:** `generate_token` endpoint now returns a complete AI agent prompt with connection instructions, tool list, and token refresh details (Servio Protocol format).

### Changed
- **Servio Protocol:** Token prefixes aligned to unified standard (`mdl_` → `xfa_`, `mdlr_` → `xfr_`).

## [1.1.0] — 2026-05-10

Production hardening release. Closes 12 audit findings.

### Added
- `db/install.xml` — declarative XMLDB schema with proper indexes
  (`client_id_idx`, `code_idx`, `token_idx`, `tokentype_revoked_idx`,
  `token_window_idx`, etc.).
- `db/upgrade.php` — `xmldb_local_aiconnect_upgrade` adds the new indexes on
  existing installations.
- `db/uninstall.php` — drops every plugin table and clears `config_plugins`.
- `db/tasks.php` + `classes/task/cleanup_expired_tokens.php` — daily cron job
  that purges expired tokens, consumed codes and stale rate-limit rows.
- `classes/lib/http.php` — CORS, JSON exit, OAuth error envelope, and
  `redirect_uri` scheme validation helpers.
- `classes/privacy/provider.php` — full GDPR metadata, export and delete
  implementation (system context).
- Admin settings: `allowed_origins` (CSV whitelist), `enforce_https`.
- PHPUnit test suite (`tests/manifest_test.php`, `oauth_test.php`,
  `tools_test.php`, `auth_test.php`, `rate_limit_test.php`) — 32 tests, 79
  assertions, all green.
- `cli/seed_test_data.php` — idempotent seeder that creates 3 courses, 3
  teachers, 5 students and 9 assignments for QA.
- `README.md`, `CHANGELOG.md`, `TEST_CREDENTIALS.md`, and full PHPDoc on
  every public class and method (Moodle PHPCS-compliant).

### Changed
- Bootstrap: a hardcoded absolute `config.php` path →
  portable `require(__DIR__ . '/../../config.php')` everywhere.
- Default CORS replaced from `Access-Control-Allow-Origin: *` to the
  configurable whitelist (disabled by default).
- Every multi-row DB write is now wrapped in
  `$DB->start_delegated_transaction()` with proper rollback.
- All tool parameters validated through Moodle's `clean_param()` /
  `PARAM_*` (replaces previous `PARAM_RAW`).
- POST `/token` and `/generate_token` enforce `require_sesskey()` (CSRF).
- `redirect_uri` must use `https://` (override per setting / dev mode).
- PKCE verification uses `hash_equals` (timing-safe) and emits proper
  base64url for the S256 challenge comparison.
- `fullname()` lookups go through `\core_user::get_user()` so the privacy
  fields are always present.
- Tool dispatcher catches `invalid_parameter_exception` separately so
  parameter errors don't trigger `debugging()` noise.

### Fixed
- `enrol_get_plugin('manual')->get_instance_by_courseid()` → replaced with
  the supported `$DB->get_record('enrol', …)` lookup (the previous call
  raised "Call to undefined method" on Moodle 4.3+).
- `tools.php` shim now resolves the tool name from
  `parse_url(REQUEST_URI, PHP_URL_PATH)` rather than the raw URI.

### Security
- HTTPS enforcement on OAuth `redirect_uri`.
- CSRF tokens (`sesskey`) on every state-changing POST.
- Per-token rate limit persisted to DB (was previously in-memory only).
- CORS whitelist (was `*`).

## [1.0.0] — 2026-04-19

Initial release.
