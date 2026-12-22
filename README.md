# AI Connect for Moodle (`local_aiconnect`)

> Lets each user connect the AI assistant they already use (Claude, ChatGPT,
> Gemini, Copilot, Grok, Perplexity, Meta AI, DeepSeek, …) to Moodle over
> OAuth 2.0 + PKCE. The assistant works **as the user who approved it** and
> with that user's Moodle permissions. Tools are published in a JSON manifest
> (the open [Servio](https://github.com/chgold/servio) protocol), so no
> per-assistant setup is needed.

- **Component:** `local_aiconnect`
- **Type:** local plugin
- **Release:** `2.3.2` (`$plugin->version = 2026121300`)
- **Maturity:** `MATURITY_STABLE`
- **License:** GNU GPL v3 or later (see `LICENSE`)
- **Edition:** free. All tools in this plugin are **read-only**.
- **Made by:** Goldnat (<https://goldnat.ai>). Not an official Moodle product.

This plugin is the reverse of Moodle's built-in AI subsystem: it does not add
AI features inside Moodle. It gives an external assistant, chosen by the user,
controlled read access to Moodle.

## Compatibility

| | |
|---|---|
| Moodle | requires 4.3+ (`$plugin->requires = 2023100900`) |
| Tested on | GitHub CI (moodle-plugin-ci): Moodle 4.4 (PHP 8.3, MariaDB), 4.5 LTS (PHP 8.1 PostgreSQL, PHP 8.3 MariaDB), 5.0 (PHP 8.2 MariaDB, PHP 8.4 PostgreSQL) — `$plugin->supported = [404, 500]` |
| Not tested yet | Moodle 5.1+, MySQL |
| PHP | 8.1–8.4 tested |

---

## Tools (40, all `read` scope)

Every call runs as the token owner and goes through Moodle's own capability
and visibility checks (`require_login`-equivalent, `cm_info::uservisible`,
module `:view` capabilities). A student's assistant sees that student's
courses and grades, not anyone else's.

| Module | Tools |
|--------|-------|
| `moodle` (core, 6) | `getCourses`, `getCourse`, `getEnrollments`, `getAssignments`, `getGrades`, `getUserProfile` |
| `content` (7) | `getCourseModules`, `getModuleContent`, `getCourseFiles`, `downloadCourseFile`, `getForumDiscussions`, `getForumPosts`, `searchForumPosts` |
| `learning` (5) | `searchCourseContent`, `getBook`, `getLesson`, `getWiki`, `getGlossary` |
| `bigbluebutton` (10) — only if `mod_bigbluebuttonbn` is installed | `listCourseMeetings`, `searchMeetings`, `getMeetingDetails`, `getMeetingStatus`, `getMeetingParticipants`, `getJoinUrl`, `getMeetingAttendanceReport`, `listRecordings`, `getRecordingDetails`, `getRecordingPlaybackUrl` |
| `hvp` (12) — only if the H5P activity module (`mod_h5pactivity`) is enabled | `getContentByCourse`, `getContent`, `searchContent`, `getContentByType`, `listContentTypes`, `getContentParameters`, `getContentEmbedCode`, `getContentResults`, `getUserAttempts`, `getAttemptDetails`, `getCourseAnalytics`, `exportContent` |

Tools that depend on a missing activity module are left out of the manifest
entirely, and a direct call returns `424 Failed Dependency`.

### Pages for users

- **AI Connect for Moodle** (`/local/aiconnect/info.php`) — manifest URL, a
  ready-to-paste connection prompt, and the list of tools this site offers.
- **My AI Connect Tokens** — every connection of the user, with revoke.
- **My AI permissions** — standing permissions the user gave an AI app.
- **AI actions** — actions of the paid add-ons that change data wait here for
  the user's confirmation.

### Paid add-ons (separate plugins, yearly licence)

Write tools live in separate plugins that require this one:

| Plugin | Component | For |
|--------|-----------|-----|
| AI Connect Teacher | `local_aiconnectteacher` | gradebook, assignments, enrolments, course content |
| AI Connect Student | `local_aiconnectstudent` | own deadlines, submissions, feedback, profile |
| AI Connect Admin | `local_aiconnectadmin` | site administration tasks |

Details: <https://plugins.goldnat.ai/moodle>

---

## Installation

1. Install the ZIP from **Site administration → Plugins → Install plugins**,
   or unpack it into `local/aiconnect` (the folder must be named `aiconnect`).

2. Visit **Site administration → Notifications** — Moodle runs
   `db/install.xml` and `db/install.php`. No other steps; an "AI Connect for
   Moodle" link appears in the top navigation bar for users who may connect.

3. Optional settings under **Site administration → Plugins → Local plugins →
   AI Connect for Moodle**.

   | Setting | Default | Notes |
   |---------|---------|-------|
   | `public_base_url` | empty | Override auto-detected URL when behind a reverse proxy |
   | `allowed_origins` | empty | CSV CORS whitelist; `*` allows any origin |
   | `enforce_https` | `0` | Force `https://` for OAuth `redirect_uri` |
   | `ratelimit_minute` | `50` | Requests per minute per token |
   | `ratelimit_hour` | `1000` | Requests per hour per token |

---

## Capabilities & roles

Defined in `db/access.php`:

| Capability | Default archetypes |
|------------|--------------------|
| `local/aiconnect:view` | user, student, teacher |
| `local/aiconnect:use` | student, teacher, editingteacher, manager (held in a course is enough) |
| `local/aiconnect:usepro` | editingteacher, manager |
| `local/aiconnect:standinggrant` | manager — may give an AI app a standing permission instead of confirming each action |

---

## Endpoints

| Method | URL | Purpose |
|--------|-----|---------|
| `GET`  | `/local/aiconnect/manifest.php` | Servio manifest (public) |
| `GET`  | `/local/aiconnect/info.php` | Human-readable info & token generator |
| `GET`/`POST` | `/local/aiconnect/oauth.php?action=authorize` | OAuth 2 consent (a normal Moodle page; approve posts back with `sesskey`) |
| `POST` | `/local/aiconnect/oauth.php?action=deny` | Deny button of the consent page — issues nothing and never redirects |
| `POST` | `/local/aiconnect/oauth.php?action=token` | Token grant |
| `POST` | `/local/aiconnect/oauth.php?action=revoke` | RFC 7009 token revocation — no auth; `token` (access or refresh, revokes the whole pair) + optional `token_type_hint`; always 200, 400 only when `token` is missing. Advertised in the manifest as `auth.revocation_url` |
| `POST` | `/local/aiconnect/oauth.php?action=generate_token` | Connection prompt of the info page (logged-in user with `local/aiconnect:use`, `sesskey`) |
| `POST` | `/local/aiconnect/v1/tools/{tool}` | Execute a tool |
| `POST` | `/local/aiconnect/tools.php` | Same, with `?tool=` query parameter |
| `GET`  | `/local/aiconnect/confirmations.php?id={confirmation_id}` | Status (and, once, the result) of an action waiting for the user — Bearer token of the same user |
| `GET`/`POST` | `/local/aiconnect/aiactions.php` | **AI actions** page: the signed-in user confirms or rejects what an agent asked (session + `sesskey`; a request with an `Authorization` header is refused) |
| `POST` | `/local/aiconnect/mcp.php` | **Remote MCP endpoint** (2.4.0) — JSON-RPC, Bearer token in the `Authorization` header only; without a token `401` + `WWW-Authenticate: Bearer resource_metadata=…` |
| `GET`  | `/local/aiconnect/mcp.php/.well-known/oauth-protected-resource` | RFC 9728 Protected Resource Metadata (public) |
| `GET`  | `/local/aiconnect/oauth.php/.well-known/oauth-authorization-server` | RFC 8414 Authorization Server Metadata (also `…/openid-configuration`); issuer = `/local/aiconnect/oauth.php`, authorization endpoint `…/oauth.php/authorize` |
| `GET`/`POST` | `/local/aiconnect/admin/apps.php` | **Approved apps** (administrators): OAuth apps such as n8n allowed to connect |

### Remote MCP endpoint (2.4.0)

Paste **`https://your-moodle/local/aiconnect/mcp.php`** into Claude (Settings → Connectors → Add custom connector), ChatGPT
or any MCP client. The client gets "401 sign-in needed", opens Moodle's own consent page, the user signs in and approves,
and every tool then runs as that user with that user's Moodle capabilities — the same path as the tool endpoint (scope,
rate limit, user confirmation, standing permissions, the tool's own checks). A tool that needs the user's confirmation
answers "pending confirmation" with the link to the AI actions page; it never runs from MCP. MCP 2026-07-28 (stateless) and
the 2025 versions (`initialize`), JSON only, no sessions. Clients that identify themselves with a Client ID Metadata
Document (Claude) need no setup: the document is read safely (https on port 443, public addresses only, no redirect, 5 s,
64 KB) and only its own callback addresses are accepted. Needs PATH_INFO ("slash arguments") on the web server, as Moodle
itself does.

**Approved apps** (Site administration → Plugins → Local plugins → AI Connect Approved apps): apps such as n8n that sign in
with OAuth but cannot introduce themselves. Enter the exact callback URL(s) (https; http only on 127.0.0.1 / localhost) and
the permission levels; optionally create a client secret (shown once, only a hash is stored). In n8n use the "MCP OAuth2
API" credential: Authorization URL `…/local/aiconnect/oauth.php/authorize`, Access Token URL `…/local/aiconnect/oauth.php`,
PKCE on. Deleting an app stops all its connections at once. Settings: endpoint on/off, CIMD on/off, allowed CIMD hosts,
allowed browser origins.

---

## Quickstart with `curl`

```bash
# 1. Public manifest
curl -s http://localhost:8088/local/aiconnect/manifest.php | jq .

# 2. Generate a token (must be logged in as a user with local/aiconnect:use).
#    The info.php page exposes a Generate Token button that does the same.

# 3. List enrolled courses
TOKEN="mdl_xxxxxxxxxxxxxxxx"
curl -s -X POST "http://localhost:8088/local/aiconnect/v1/tools/moodle.getCourses" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"limit": 10}' | jq .

# 4. Get current user profile
curl -s -X POST "http://localhost:8088/local/aiconnect/v1/tools/moodle.getUserProfile" \
  -H "Authorization: Bearer $TOKEN" \
  -d '{}' | jq .

```

---

## Database schema

Defined declaratively in `db/install.xml`.

```
local_aiconnect_clients        OAuth2 clients (one per registered AI agent)
  ├─ client_id     (unique)
  ├─ client_name
  ├─ redirect_uris (newline separated)
  ├─ scopes
  └─ timecreated

local_aiconnect_codes          Short-lived PKCE authorization codes (TTL=10m)
  ├─ code          (unique)
  ├─ client_id
  ├─ userid        (FK → mdl_user.id)
  ├─ scope
  ├─ code_challenge
  ├─ redirect_uri
  ├─ expiry
  └─ used

local_aiconnect_tokens         Access (TTL=1h) and refresh (TTL=30d) tokens
  ├─ token         (unique)
  ├─ tokentype     (access|refresh)
  ├─ client_id
  ├─ userid        (FK → mdl_user.id)
  ├─ scope
  ├─ parenttoken
  ├─ expiry
  ├─ revoked
  └─ timecreated

local_aiconnect_ratelimits     Per-token rate-limit counters
  ├─ token
  ├─ windowtype    (minute|hour)
  ├─ windowstart
  └─ requestcount
  UNIQUE(token, windowtype)

local_aiconnect_token_registry Audit list of issued tokens (admin list + "My AI tokens")
  ├─ token_prefix  (first 16 chars only — never the full token)
  ├─ user_id       (FK → mdl_user.id)
  ├─ client_id, scope, source
  ├─ issued_at, expires_at, last_used_at
  ├─ ip_address, last_used_ip, last_used_ua
  └─ revoked_at, revoked_by

local_aiconnect_blocked        Users an admin blocked from the API
  ├─ userid
  ├─ blockedby
  └─ timecreated
```

A scheduled task (`\local_aiconnect\task\cleanup_expired_tokens`) runs daily
and removes tokens older than 7 days, consumed/expired codes, and stale
rate-limit rows.

---

## Security model

| Concern | Implementation |
|---------|----------------|
| Bootstrap | `bootstrap.php` loads Moodle's `config.php` (also when the plugin folder is a symlink). It does not call `require_login()`: user pages do that themselves, the API authenticates the Bearer token |
| OAuth flow | Authorization-code + **mandatory PKCE S256** (RFC 7636) |
| CSRF | `require_sesskey()` on every POST that mutates Moodle state |
| Token format | `bin2hex(random_bytes(32))` (256-bit entropy) |
| HTTPS | `redirect_uri` must use `https://` unless Moodle itself is on `http://` (configurable via `enforce_https`) |
| CORS | Disabled by default — whitelist origins via `allowed_origins` |
| Transactions | All multi-row writes use `$DB->start_delegated_transaction()` |
| Rate limit | DB-backed, per-token, minute + hour windows |
| Input validation | Moodle `PARAM_*` cleaners on every tool parameter |
| Write tools (add-ons) | Refused unless the token scope contains `write`; a tool without a declared scope is treated as `write` (fail-closed) |
| Permission ceiling (SEC-00) | Security: H5P / BigBlueButton tools return only what the user sees natively — hidden/restricted activities filtered (`cm_info::uservisible`), attempts own-only without `mod/h5pactivity:reviewattempts`, BBB attendance needs course report capability, join honours `:join`, groups and opening/closing time (2.2.2) |
| Privacy | `\local_aiconnect\privacy\provider` declares, exports and deletes every table with personal data: codes, tokens, rate-limit counters, the token registry (incl. IP address and user agent) and the block list (2.2.5) |
| External services | Data goes only to the AI assistant the user approved, and only when it calls a tool. If a paid add-on licence key is entered, the key, the site host name and the plugin version are checked against `goldnat.ai` once a day through Moodle's `\curl` class (proxy + curl security settings apply, 10 s timeout, no redirects, 64 KB cap). No user data is sent. Both are declared in the Privacy API |
| User confirmation (2.2.7) | Destructive tools of the add-ons (`confirmation` in the manifest) answer HTTP 202 `confirmation_required` and run only after the token's owner confirms on **AI actions** — bound to user + tool + SHA-256 of the arguments + client, 15-minute expiry, single use, executed once as that user; re-sending with `confirmation_id` only reports. Flow `user-confirm-v1` (Servio §6.5) |
| Cleanup | Daily scheduled task purges expired tokens & codes |
| Uninstall | `db/uninstall.php` drops every plugin table cleanly |

---

## Development

```bash
# Lint
find . -name '*.php' -not -path './.git/*' -exec php -l {} \;

# PHPCS (Moodle coding style, moodlehq/moodle-cs)
phpcs --standard=moodle local/aiconnect

# Full check as in CI (.github/workflows/moodle-plugin-ci.yml)
moodle-plugin-ci phpcs --max-warnings 0 local/aiconnect

# PHPUnit
cd /path/to/moodle
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --filter local_aiconnect
```

---

## Support

- Bugs and questions: please use the contact form at <https://goldnat.ai/contact> (please name the plugin and its version). This is our main channel for bug reports.
- GitHub issues: <https://github.com/chgold/moodle-ai-connect/issues> are also read, but the contact form gets a faster answer.
- Security issues: see `SECURITY.md` (please do not open a public issue)
- Documentation: <https://plugins.goldnat.ai/moodle>

## Repository

<https://github.com/chgold/moodle-ai-connect>
