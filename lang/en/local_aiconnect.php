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
 * Language strings for local_aiconnect (English).
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname']           = 'AI Connect for Moodle';
$string['aiconnect:view']       = 'View AI Connect info page';
$string['aiconnect:use']        = 'Use AI Connect (generate tokens, use free tools)';
$string['aiconnect:usepro']     = 'Use AI Connect Pro tools (write operations)';
$string['settings_heading']     = 'AI Connect Settings';
$string['ratelimit_minute']     = 'Rate limit per minute';
$string['ratelimit_minute_desc'] = 'Maximum number of API requests allowed per minute per access token.';
$string['ratelimit_hour']       = 'Rate limit per hour';
$string['ratelimit_hour_desc']  = 'Maximum number of API requests allowed per hour per access token.';
$string['license_grace_hours']      = 'Licence grace when the licence server is unreachable (hours)';
$string['license_grace_hours_desc'] = 'If the licence server cannot be reached, a Pro add-on stays active only when its licence key was validated successfully within this many hours. Maximum 72; lower values are allowed, 0 turns the grace off. A key that was never validated is never unlocked.';
$string['public_base_url']      = 'Public base URL';
$string['public_base_url_desc'] = 'Override auto-detected URL when behind a reverse proxy. Leave empty to use $CFG->wwwroot.';
$string['allowed_origins']      = 'Allowed CORS origins';
$string['allowed_origins_desc'] = 'Comma-separated list of origins permitted in Access-Control-Allow-Origin. Use * to allow any origin (not recommended for production). Default: empty (CORS disabled).';
$string['enforce_https']        = 'Enforce HTTPS for redirect URIs';
$string['enforce_https_desc']   = 'When enabled, OAuth redirect_uri values must use https://. Automatically enforced whenever $CFG->wwwroot is https.';
$string['privacy:metadata:local_aiconnect_clients']            = 'Registered OAuth2 clients (AI agents).';
$string['privacy:metadata:local_aiconnect_clients:client_id']  = 'Stable identifier of the OAuth client.';
$string['privacy:metadata:local_aiconnect_codes']              = 'Short-lived OAuth2 authorization codes.';
$string['privacy:metadata:local_aiconnect_codes:userid']       = 'The Moodle user who granted consent.';
$string['privacy:metadata:local_aiconnect_tokens']             = 'OAuth2 access and refresh tokens.';
$string['privacy:metadata:local_aiconnect_tokens:userid']      = 'The Moodle user the token authenticates as.';
$string['privacy:metadata:local_aiconnect_tokens:scope']       = 'Scopes (permissions) granted to the token.';
$string['privacy:metadata:local_aiconnect_ratelimits']         = 'Per-token rate-limit counters.';
$string['task_cleanup_expired'] = 'Cleanup expired AI Connect tokens';
$string['admin_tokens_heading'] = 'AI Connect Token Registry';
$string['privacy:metadata:local_aiconnect_token_registry']                = 'Audit registry of every issued access token (prefix only).';
$string['privacy:metadata:local_aiconnect_token_registry:user_id']        = 'The Moodle user the registered token authenticated as.';
$string['privacy:metadata:local_aiconnect_token_registry:ip_address']     = 'Client IP address recorded at the moment of issuance.';
$string['privacy:metadata:local_aiconnect_token_registry:last_used_ip']   = 'Client IP address of the most recent successful API call.';
$string['privacy:metadata:local_aiconnect_token_registry:last_used_ua']   = 'User-Agent string of the most recent successful API call.';
$string['privacy:metadata:local_aiconnect_token_registry:issued_at']      = 'When the token was issued.';
$string['privacy:metadata:local_aiconnect_token_registry:last_used_at']   = 'When the token was last used.';
$string['privacy:metadata:local_aiconnect_token_registry:revoked_by']     = 'The user (admin or token owner) who revoked the token.';
$string['privacy:metadata:local_aiconnect_ratelimits:token']              = 'The token the request counter belongs to.';
$string['privacy:metadata:local_aiconnect_ratelimits:requestcount']       = 'Number of API requests made with the token in the current time window.';
$string['privacy:metadata:local_aiconnect_blocked']                       = 'Users an administrator has blocked from the AI Connect API.';
$string['privacy:metadata:local_aiconnect_blocked:userid']                = 'The blocked Moodle user.';
$string['privacy:metadata:local_aiconnect_blocked:blockedby']             = 'The administrator who blocked the user.';
$string['privacy:metadata:local_aiconnect_blocked:timecreated']           = 'When the user was blocked.';

// My Tokens user page.
$string['mytokens_heading']            = 'My AI Connect Tokens';
$string['mytokens_none']               = 'You have no tokens matching this filter.';
$string['mytokens_filter_all']         = 'All';
$string['mytokens_filter_active']      = 'Active';
$string['mytokens_filter_unused']      = 'Unused';
$string['mytokens_filter_inactive']    = 'Inactive';
$string['mytokens_filter_expired']     = 'Expired';
$string['mytokens_filter_revoked']     = 'Revoked';
$string['mytokens_col_prefix']         = 'Token prefix';
$string['mytokens_col_source']         = 'Source';
$string['mytokens_col_scope']          = 'Scope';
$string['mytokens_col_issued']         = 'Issued';
$string['mytokens_col_lastused']       = 'Last used';
$string['mytokens_col_lastip']         = 'Last IP';
$string['mytokens_col_lastua']         = 'Last client';
$string['mytokens_col_state']          = 'State';
$string['mytokens_col_actions']        = 'Actions';
$string['mytokens_revoke']             = 'Revoke';
$string['mytokens_revoke_all_unused']  = 'Revoke all unused';
$string['mytokens_revoke_all_inactive'] = 'Revoke all inactive';
$string['mytokens_revoke_all']         = 'Revoke all (DANGER)';
$string['mytokens_revoke_confirm']     = 'Are you sure you want to revoke this token? This cannot be undone.';
$string['mytokens_revoke_all_confirm'] = 'Are you sure you want to revoke ALL selected tokens? This cannot be undone.';
$string['mytokens_revoked_ok']         = 'Token revoked successfully.';
$string['mytokens_revoked_bulk_ok']    = '{$a} token(s) revoked successfully.';
$string['mytokens_state_active']       = '🟢 Active';
$string['mytokens_state_unused']       = '🟡 Unused';
$string['mytokens_state_inactive']     = '🟠 Inactive';
$string['mytokens_state_expired']      = '⚫ Expired';
$string['mytokens_state_revoked']      = '🔴 Revoked';
$string['mytokens_never']              = 'Never';

// Admin token page extras.
$string['admin_tokens_filter_unused']   = 'Unused';
$string['admin_tokens_filter_inactive'] = 'Inactive';
$string['admin_tokens_bulk_unused']     = 'Revoke all unused';
$string['admin_tokens_bulk_inactive']   = 'Revoke all inactive';
$string['admin_tokens_bulk_all']        = 'Revoke ALL active (DANGER)';
$string['admin_tokens_col_lastip']      = 'Last IP';
$string['admin_tokens_col_lastua']      = 'Last UA';

// Admin blocked-users page.
$string['admin_blocked_heading']          = 'AI Connect Blocked Users';
$string['admin_blocked_desc']             = 'Users listed here are blocked from accessing the AI Connect API regardless of token validity. Blocked users receive HTTP 403 on every request.';
$string['admin_blocked_none']             = 'No users are currently blocked.';
$string['admin_blocked_userid_label']     = 'Moodle user ID to block:';
$string['admin_blocked_block_btn']        = 'Block user';
$string['admin_blocked_unblock_btn']      = 'Unblock';
$string['admin_blocked_col_user']         = 'User';
$string['admin_blocked_col_blockedby']    = 'Blocked by';
$string['admin_blocked_col_since']        = 'Blocked since';
$string['admin_blocked_col_action']       = 'Action';
$string['admin_blocked_confirm_block']    = 'Block this user from AI Connect API access?';
$string['admin_blocked_confirm_unblock']  = 'Unblock this user and restore API access?';
$string['admin_blocked_blocked_ok']       = 'User has been blocked from AI Connect.';
$string['admin_blocked_unblocked_ok']     = 'User has been unblocked and may access AI Connect again.';
$string['admin_blocked_user_notfound']    = 'User not found — please check the Moodle user ID.';

// Admin emergency-disconnect page.
$string['admin_emergency_heading']        = 'AI Connect Emergency Disconnect';
$string['admin_emergency_warning_title']  = 'DANGER — Destructive action';
$string['admin_emergency_desc']           = 'This will immediately revoke ALL active tokens for ALL users site-wide. Users will need to re-authorise to obtain new tokens. This action cannot be undone.';
$string['admin_emergency_active_count']   = 'Active (non-revoked) tokens in registry: <strong>{$a}</strong>';
$string['admin_emergency_btn']            = '⚡ Emergency Revoke All Tokens';
$string['admin_emergency_confirm_js']     = 'DANGER: This will revoke ALL tokens for ALL users. This cannot be undone. Continue?';
$string['admin_emergency_confirm_js2']    = 'Are you absolutely sure? Every user will lose API access immediately.';
$string['admin_emergency_revoked']        = '{$a} token(s) have been revoked. All API access is now disabled.';
$string['admin_emergency_none']           = 'No active tokens found — nothing to revoke.';
$string['admin_emergency_back']           = '← Back to Token Registry';
$string['mytokens_generate_title']  = 'Generate a New AI Connect Token';
$string['mytokens_generate_desc']   = 'Create an access token to connect your AI client (Claude, ChatGPT, Gemini, etc.) to this Moodle.';
$string['mytokens_generate_button'] = '⚡ Generate Token';
$string['mytokens_manifest_url']    = 'Manifest URL';
$string['mytokens_generated_ok']    = 'Token generated successfully. Copy it now — it will not be shown again.';

// User confirmation flow (user-confirm-v1), 2.2.7.
$string['aiactions_autonomy'] = 'From now on, let {$a->client} run {$a->tool} without asking me';
$string['aiactions_cannot'] = 'This action can no longer be decided (it was already decided or it expired).';
$string['aiactions_client'] = 'AI client';
$string['aiactions_confirm'] = 'Confirm and run';
$string['aiactions_created'] = 'Requested';
$string['aiactions_done'] = 'Confirmed. The action ran once.';
$string['aiactions_event'] = 'Event';
$string['aiactions_expires'] = 'Expires';
$string['aiactions_failed'] = 'Confirmed, but the action failed. Details below.';
$string['aiactions_grant_remove'] = 'Remove';
$string['aiactions_grant_removed'] = 'Permission removed. The agent will ask again next time.';
$string['aiactions_grants'] = 'Agents you allowed to act without asking';
$string['aiactions_heading'] = 'AI actions';
$string['aiactions_intro'] = 'An AI agent connected to your account asked to do something that changes or removes data. Nothing happens until you confirm it here.';
$string['aiactions_log'] = 'History';
$string['aiactions_none'] = 'Nothing is waiting for you.';
$string['aiactions_notfound'] = 'This action was not found, or it belongs to another user.';
$string['aiactions_post_only'] = 'Decisions can only be sent with the buttons on this page.';
$string['aiactions_recent'] = 'Recent decisions';
$string['aiactions_reject'] = 'Reject';
$string['aiactions_rejected'] = 'Rejected. Nothing was done.';
$string['aiactions_risk'] = 'Type';
$string['aiactions_risk_destructive'] = 'Changes or removes data';
$string['aiactions_risk_financial'] = 'Involves money';
$string['aiactions_status'] = 'Status';
$string['aiactions_status_executed'] = 'Done';
$string['aiactions_status_executing'] = 'Running';
$string['aiactions_status_expired'] = 'Expired';
$string['aiactions_status_failed'] = 'Failed';
$string['aiactions_status_pending'] = 'Waiting for you';
$string['aiactions_status_rejected'] = 'Rejected';
$string['aiactions_summary'] = 'What the agent asked';
$string['aiactions_technical'] = 'Technical details';
$string['aiactions_tool'] = 'Tool';
$string['aiactions_waiting'] = 'Waiting for your decision';
$string['aiactions_waiting_count'] = '{$a} AI actions wait for your confirmation';
$string['aiactions_what'] = 'What will happen';
$string['confirm_generic'] = 'Run the action "{$a}"';
$string['confirm_user_message'] = '{$a} — nothing has been done yet. Open the link, check the details and approve or decline.';
$string['confirmation_autonomy'] = 'Allow users to let an agent act without asking';
$string['confirmation_autonomy_desc'] = 'When enabled, a user may tick "From now on, let this agent run this tool without asking me" on the AI actions page. Turn it off to require a confirmation for every call.';
$string['confirmation_ttl'] = 'Confirmation time limit (seconds)';
$string['confirmation_ttl_desc'] = 'How long an action waits for the user\'s confirmation before it expires (60 to 86400 seconds, default 900).';
$string['eventaiactionconfirmed'] = 'AI action confirmed by the user';
$string['eventaiactionrejected'] = 'AI action rejected by the user';
$string['eventaiactionrequested'] = 'AI action waiting for confirmation';
$string['privacy:metadata:local_aiconnect_autonomy'] = 'Permissions a user gave an AI client to run one tool without asking.';
$string['privacy:metadata:local_aiconnect_autonomy:userid'] = 'The user who gave the permission.';
$string['privacy:metadata:local_aiconnect_conflog'] = 'History of the confirmation steps (requested, confirmed, rejected, executed).';
$string['privacy:metadata:local_aiconnect_conflog:actorid'] = 'The user who caused the event.';
$string['privacy:metadata:local_aiconnect_conflog:event'] = 'What happened.';
$string['privacy:metadata:local_aiconnect_conflog:ip'] = 'IP address of the request.';
$string['privacy:metadata:local_aiconnect_conflog:userid'] = 'The user the action belongs to.';
$string['privacy:metadata:local_aiconnect_pending'] = 'Actions an AI agent asked for that need the user\'s confirmation.';
$string['privacy:metadata:local_aiconnect_pending:argsjson'] = 'The details of the requested action.';
$string['privacy:metadata:local_aiconnect_pending:resultjson'] = 'The result of the action after it ran.';
$string['privacy:metadata:local_aiconnect_pending:status'] = 'Whether the action waits, ran, was rejected or expired.';
$string['privacy:metadata:local_aiconnect_pending:summary'] = 'The sentence shown to the user.';
$string['privacy:metadata:local_aiconnect_pending:timecreated'] = 'When it was requested.';
$string['privacy:metadata:local_aiconnect_pending:timedecided'] = 'When the user decided.';
$string['privacy:metadata:local_aiconnect_pending:tool'] = 'The tool the agent wanted to run.';
$string['privacy:metadata:local_aiconnect_pending:userid'] = 'The user who must confirm.';

// User confirmation v2 (2.3.0): standing AI permissions + apps that sign their requests.
$string['aiconnect:standinggrant'] = 'Let AI apps act without asking (standing AI permissions)';
$string['messageprovider:grantcreated'] = 'An AI app may now act for you without asking';
$string['eventgrantcreated'] = 'Standing AI permission given';
$string['eventgrantrevoked'] = 'Standing AI permission removed';
$string['eventgrantused'] = 'AI action run under a standing permission';
$string['eventgrantrefused'] = 'Standing AI permission refused';
$string['grants_heading'] = 'Standing AI permissions';
$string['grants_heading_desc'] = 'Users who hold the capability "Let AI apps act without asking" (local/aiconnect:standinggrant — managers by default, and site administrators) may let an AI app run an action that normally needs their confirmation without asking — for one hour, until the end of the day, for one conversation or until they remove it. Everybody else confirms each such action one by one. A permission never gives more than the user\'s own Moodle permissions. Apps that sign their requests (goldnat) can also show the user an approval card inside the app.';
$string['grants_enabled'] = 'Allow new standing permissions';
$string['grants_enabled_desc'] = 'Users may answer "Approve and remember". Turning this off stops new permissions; existing ones keep working until they end or are removed (use the emergency switch below to stop them at once).';
$string['grants_kill_switch'] = 'Emergency stop: ignore every standing permission';
$string['grants_kill_switch_desc'] = 'When on, no standing permission is honoured: every action asks the user again. Nothing is deleted; turn it off to restore them.';
$string['grants_category'] = 'Allow "all hard-to-undo actions" permissions';
$string['grants_category_desc'] = 'Users may give one permission that covers every destructive tool. Actions that involve money are never covered by it — they are granted one tool at a time.';
$string['grants_permanent'] = 'Allow "until I remove it" permissions';
$string['grants_permanent_desc'] = 'When off, permissions end after one hour, the day or the conversation; existing "until I remove it" permissions stop at once.';
$string['grants_never'] = 'Tools that always ask';
$string['grants_never_desc'] = 'Full tool names (one per line or comma separated; "module.*" covers a whole tool group) that can never run under a standing permission.';
$string['grants_email'] = 'E-mail on a new permission';
$string['grants_email_desc'] = 'Off by default. The user always gets a notification in Moodle (the bell) when an AI app is given a permission; turn this on to also send an e-mail.';
$string['trusted_runtimes'] = 'Trusted AI apps';
$string['trusted_runtimes_desc'] = 'Apps recognised by the digital signature of their requests (not by their connection), separated by commas. Default: goldnat. Only these may show the user an approval card inside the app and keep "remember" permissions. Empty = users always confirm on this site.';
$string['admin_signatures_heading'] = 'AI Connect: refused app signatures';
$string['admin_signatures_intro'] = 'Requests that carried an app signature this site could not accept (wrong key, wrong time, replay, changed request). Such a request is handled like any other app: the user confirms on this site. The parts below are what this site used to check the signature; no token, secret or signature is stored.';
$string['admin_signatures_none'] = 'No refused signatures.';
$string['admin_signatures_reason'] = 'Reason';
$string['admin_signatures_parts'] = 'What the site checked';
$string['aiactions_remember_for'] = 'Approve and remember for {$a}:';
$string['aiactions_remember_once'] = 'This time only';
$string['aiactions_remember_1h'] = 'One hour';
$string['aiactions_remember_today'] = 'Until the end of today';
$string['aiactions_remember_permanent'] = 'Until I remove it';
$string['aiactions_scope_tool'] = 'Only this action ({$a})';
$string['aiactions_scope_category'] = 'All hard-to-undo actions (never actions that involve money)';
$string['aiactions_apply_waiting'] = 'Also approve the other waiting requests this rule covers (this action: {$a->tool}, all hard-to-undo actions: {$a->category})';
$string['aiactions_remembered'] = 'The app will not ask again for this until the permission ends. You can remove it on "My AI permissions".';
$string['aiactions_not_remembered'] = 'The action ran, but nothing was remembered ({$a}).';
$string['aiactions_applied'] = '{$a} other waiting requests were approved and ran.';
$string['perm_heading'] = 'My AI permissions';
$string['perm_intro'] = 'AI apps you let act without asking. Each permission covers one connection and never more than you may do yourself. Remove a permission and the app asks again from its next action.';
$string['perm_killed'] = 'The site administrator has paused all standing permissions. Every action asks you again.';
$string['perm_no_capability'] = 'Your role does not allow standing permissions: AI apps ask you before every action that changes or removes data.';
$string['perm_current'] = 'Permissions in force';
$string['perm_none'] = 'No AI app may act without asking you.';
$string['perm_what'] = 'What';
$string['perm_given'] = 'Given';
$string['perm_until'] = 'Until';
$string['perm_until_revoked'] = 'Until you remove it';
$string['perm_lastused'] = 'Last used (times)';
$string['perm_token_bound'] = 'Held by the app only';
$string['perm_new'] = 'New rule';
$string['perm_new_none'] = 'No connected AI app, or no action that needs your confirmation.';
$string['perm_add'] = 'Add rule';
$string['perm_rule_added'] = 'Rule added.';
$string['perm_history'] = 'Recent changes';
$string['perm_event_autonomy_granted'] = 'Permission given';
$string['perm_event_grant_token_issued'] = 'Permission given to the app';
$string['perm_event_autonomy_revoked'] = 'Permission removed';
$string['perm_event_grant_revoked_runtime'] = 'Permission ended by the app';
$string['perm_event_grant_refused'] = 'Permission refused';
$string['perm_event_grant_token_refused'] = 'Another connection tried to use a permission';
$string['perm_event_grant_requested'] = 'App asked for a permission';
$string['grant_sentence_tool'] = '{$a->client} may now run {$a->tool} without asking you.';
$string['grant_sentence_category'] = '{$a} may now run every hard-to-undo action without asking you.';
$string['grant_notice_subject'] = 'An AI app may now act without asking you';
$string['grant_notice_until'] = 'Until: {$a}.';
$string['grant_notice_manage'] = 'If this was not you, remove the permission now: {$a}';
$string['grantreq_heading'] = 'An AI app asks for a permission';
$string['grantreq_intro'] = '{$a} asks to act on this site without asking you each time.';
$string['grantreq_note'] = 'The app never gets more than you may do yourself. You can remove the permission at any time on "My AI permissions".';
$string['grantreq_conversation'] = 'This conversation (24 hours at most)';
$string['grantreq_allow'] = 'Allow';
$string['grantreq_deny'] = 'Don\'t allow';
$string['grantreq_invalid'] = 'This permission request cannot be used ({$a}). Nothing was changed.';
$string['grantreq_code'] = 'Permission given. Copy this one-time code into the app (valid for 5 minutes):';
$string['grantreq_denied'] = 'You did not allow it. Nothing was changed.';
$string['privacy:metadata:local_aiconnect_grant'] = 'Standing permissions a user gave an AI app to act without asking.';
$string['privacy:metadata:local_aiconnect_grant:userid'] = 'The user who gave the permission.';
$string['privacy:metadata:local_aiconnect_grant:tool'] = 'The action (or all hard-to-undo actions) the permission covers.';
$string['privacy:metadata:local_aiconnect_grant:clientid'] = 'The AI app connection.';
$string['privacy:metadata:local_aiconnect_grant:expires'] = 'When the permission ends.';
$string['privacy:metadata:local_aiconnect_grant:lastusedip'] = 'The IP address of the last use.';
$string['consent_approve'] = 'Allow';
$string['consent_denied'] = 'Nothing was shared and no access was given. You can close this window.';
$string['consent_denied_title'] = 'Access denied';
$string['consent_deny'] = 'Deny';
$string['consent_explain'] = 'The AI assistant will act as you, with your own Moodle permissions. You can revoke the connection at any time on the "My AI Connect Tokens" page.';
$string['consent_request'] = '<strong>{$a->client}</strong> asks to connect to this Moodle site as {$a->user}.';
$string['consent_scope'] = 'Requested access: {$a}';
$string['consent_title'] = 'Connect an AI assistant';
$string['info_copied'] = 'Copied';
$string['info_copy_btn'] = 'Copy prompt';
$string['info_docs'] = 'Full documentation';
$string['info_generate_btn'] = 'Generate connection prompt';
$string['info_generate_desc'] = 'Select the button below to create an access token and a ready-to-paste prompt for your AI assistant.';
$string['info_generate_failed'] = 'The connection prompt could not be generated.';
$string['info_generating'] = 'Generating...';
$string['info_login_desc'] = 'Log in to your Moodle account to create a connection prompt for your AI assistant.';
$string['info_manifest'] = 'Manifest URL (public)';
$string['info_mytokens_btn'] = 'Manage your tokens';
$string['info_mytokens_desc'] = 'Review or revoke the connections issued to your account.';
$string['info_network_error'] = 'Network error:';
$string['info_nocap'] = 'You are logged in as {$a}, but your account does not have the capability local/aiconnect:use that is needed to connect an AI assistant. Please contact a site administrator.';
$string['info_prompt_heading'] = 'Get your connection prompt';
$string['info_save_warning'] = 'Save this prompt now. The token is not shown again in full. Access is valid for 1 hour; the refresh token is valid for 30 days.';
$string['info_subtitle'] = 'Connect the AI assistant you already use to this Moodle site. It works only with what your own account may see and do.';
$string['info_tools_desc'] = 'This site offers {$a} tools to a connected AI assistant. Every call runs with the permissions of the user who connected it.';
$string['info_tools_heading'] = 'Available tools';
$string['privacy:metadata:aiassistant'] = 'The AI assistant (for example Claude, ChatGPT or Gemini) that a user connects on the consent screen. Each time the assistant calls a tool, the plugin sends it the result of that tool, read with the permissions of the user who connected it. Which data is sent depends on the tools the assistant calls.';
$string['privacy:metadata:aiassistant:assignments'] = 'Assignments, due dates, submission status and feedback the user may see.';
$string['privacy:metadata:aiassistant:courses'] = 'Courses, course content and activities the user may see.';
$string['privacy:metadata:aiassistant:email'] = 'The user\'s email address, when the assistant reads the user\'s profile.';
$string['privacy:metadata:aiassistant:files'] = 'Course files the user may download.';
$string['privacy:metadata:aiassistant:forumposts'] = 'Forum discussions and posts the user may see.';
$string['privacy:metadata:aiassistant:fullname'] = 'The user\'s full name.';
$string['privacy:metadata:aiassistant:grades'] = 'Grades the user may see.';
$string['privacy:metadata:aiassistant:userid'] = 'The user\'s ID on this site.';
$string['privacy:metadata:goldnatlicence'] = 'When a licence key of a paid add-on is entered, the site checks it against goldnat.ai once a day. No user data is sent.';
$string['privacy:metadata:goldnatlicence:domain'] = 'The host name of this site.';
$string['privacy:metadata:goldnatlicence:licensekey'] = 'The licence key entered by the administrator.';
$string['privacy:metadata:goldnatlicence:version'] = 'The installed version of this plugin.';
$string['generate_back'] = 'Back to My AI Connect Tokens';
$string['generate_created'] = 'Token created. Copy the prompt below - the tokens are not shown again.';
$string['generate_save_warning'] = 'Save this prompt now. The access token is valid for 1 hour and the refresh token for 30 days; your AI assistant refreshes the access token by itself.';
$string['info_tools_show'] = 'Show the tool names';
