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
 * Site administration settings page for local_aiconnect.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_aiconnect', get_string('pluginname', 'local_aiconnect'));
    $ADMIN->add('localplugins', $settings);

    $ADMIN->add('localplugins', new admin_externalpage(
        'local_aiconnect_tokens',
        get_string('admin_tokens_heading', 'local_aiconnect'),
        new moodle_url('/local/aiconnect/admin/tokens.php'),
        'moodle/site:config'
    ));

    $ADMIN->add('localplugins', new admin_externalpage(
        'local_aiconnect_blocked',
        get_string('admin_blocked_heading', 'local_aiconnect'),
        new moodle_url('/local/aiconnect/admin/blocked.php'),
        'moodle/site:config'
    ));

    $ADMIN->add('localplugins', new admin_externalpage(
        'local_aiconnect_signatures',
        get_string('admin_signatures_heading', 'local_aiconnect'),
        new moodle_url('/local/aiconnect/admin/signatures.php'),
        'moodle/site:config'
    ));

    $ADMIN->add('localplugins', new admin_externalpage(
        'local_aiconnect_apps',
        get_string('apps_heading', 'local_aiconnect'),
        new moodle_url('/local/aiconnect/admin/apps.php'),
        'moodle/site:config'
    ));

    $ADMIN->add('localplugins', new admin_externalpage(
        'local_aiconnect_emergency',
        get_string('admin_emergency_heading', 'local_aiconnect'),
        new moodle_url('/local/aiconnect/admin/emergency-revoke.php'),
        'moodle/site:config'
    ));

    $settings->add(new admin_setting_configtext(
        'local_aiconnect/public_base_url',
        get_string('public_base_url', 'local_aiconnect'),
        get_string('public_base_url_desc', 'local_aiconnect'),
        '',
        PARAM_URL
    ));

    $settings->add(new admin_setting_configtext(
        'local_aiconnect/allowed_origins',
        get_string('allowed_origins', 'local_aiconnect'),
        get_string('allowed_origins_desc', 'local_aiconnect'),
        '',
        PARAM_RAW_TRIMMED
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_aiconnect/enforce_https',
        get_string('enforce_https', 'local_aiconnect'),
        get_string('enforce_https_desc', 'local_aiconnect'),
        0
    ));

    $settings->add(new admin_setting_configtext(
        'local_aiconnect/ratelimit_minute',
        get_string('ratelimit_minute', 'local_aiconnect'),
        get_string('ratelimit_minute_desc', 'local_aiconnect'),
        '50',
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'local_aiconnect/license_grace_hours',
        get_string('license_grace_hours', 'local_aiconnect'),
        get_string('license_grace_hours_desc', 'local_aiconnect'),
        '72',
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'local_aiconnect/confirmation_ttl',
        get_string('confirmation_ttl', 'local_aiconnect'),
        get_string('confirmation_ttl_desc', 'local_aiconnect'),
        '900',
        PARAM_INT
    ));

    // User confirmation v2 (2.3.0): standing AI permissions + apps that sign their requests.
    $settings->add(new admin_setting_heading(
        'local_aiconnect/grants_heading',
        get_string('grants_heading', 'local_aiconnect'),
        get_string('grants_heading_desc', 'local_aiconnect')
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_aiconnect/grants_enabled',
        get_string('grants_enabled', 'local_aiconnect'),
        get_string('grants_enabled_desc', 'local_aiconnect'),
        1
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_aiconnect/grants_kill_switch',
        get_string('grants_kill_switch', 'local_aiconnect'),
        get_string('grants_kill_switch_desc', 'local_aiconnect'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_aiconnect/grants_category',
        get_string('grants_category', 'local_aiconnect'),
        get_string('grants_category_desc', 'local_aiconnect'),
        1
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_aiconnect/grants_permanent',
        get_string('grants_permanent', 'local_aiconnect'),
        get_string('grants_permanent_desc', 'local_aiconnect'),
        1
    ));
    $settings->add(new admin_setting_configtextarea(
        'local_aiconnect/grants_never',
        get_string('grants_never', 'local_aiconnect'),
        get_string('grants_never_desc', 'local_aiconnect'),
        '',
        PARAM_RAW_TRIMMED
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_aiconnect/grants_email',
        get_string('grants_email', 'local_aiconnect'),
        get_string('grants_email_desc', 'local_aiconnect'),
        0
    ));
    $settings->add(new admin_setting_configtext(
        'local_aiconnect/trusted_runtimes',
        get_string('trusted_runtimes', 'local_aiconnect'),
        get_string('trusted_runtimes_desc', 'local_aiconnect'),
        'goldnat',
        PARAM_RAW_TRIMMED
    ));

    $settings->add(new admin_setting_configtext(
        'local_aiconnect/ratelimit_hour',
        get_string('ratelimit_hour', 'local_aiconnect'),
        get_string('ratelimit_hour_desc', 'local_aiconnect'),
        '1000',
        PARAM_INT
    ));

    // 2.4.0: native remote MCP endpoint.
    $settings->add(new admin_setting_heading(
        'local_aiconnect/mcp_heading',
        get_string('mcp_heading', 'local_aiconnect'),
        get_string('mcp_heading_desc', 'local_aiconnect', s(\local_aiconnect\local\mcp_metadata::endpoint_url()))
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_aiconnect/mcp_enabled',
        get_string('mcp_enabled', 'local_aiconnect'),
        get_string('mcp_enabled_desc', 'local_aiconnect'),
        1
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_aiconnect/mcp_cimd_enabled',
        get_string('mcp_cimd_enabled', 'local_aiconnect'),
        get_string('mcp_cimd_enabled_desc', 'local_aiconnect'),
        1
    ));
    $settings->add(new admin_setting_configtextarea(
        'local_aiconnect/mcp_cimd_hosts',
        get_string('mcp_cimd_hosts', 'local_aiconnect'),
        get_string('mcp_cimd_hosts_desc', 'local_aiconnect'),
        '',
        PARAM_RAW_TRIMMED
    ));
    $settings->add(new admin_setting_configtextarea(
        'local_aiconnect/mcp_origins',
        get_string('mcp_origins', 'local_aiconnect'),
        get_string('mcp_origins_desc', 'local_aiconnect'),
        '',
        PARAM_RAW_TRIMMED
    ));
}
