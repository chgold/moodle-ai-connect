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
 * Abstract base class for AI Connect tool modules.
 *
 * Subclasses register a set of WebMCP tools and provide an `execute_{toolname}`
 * method for each. Tools are scope-gated (read/write) and may be flagged as
 * Pro-only. The base class handles dispatch, scope filtering and error
 * marshalling so subclasses focus purely on Moodle queries.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\module;

use local_aiconnect\local\confirmation;

/**
 * Base class for a self-contained group of WebMCP tools.
 */
abstract class module_base {
    /**
     * @var string Confirmation flow this core supports (Pro add-ons check it before
     *             relying on the gate; an older core without it must refuse their gated tools).
     */
    public const CONFIRMATION_FLOW = 'user-confirm-v1';

    /**
     * @var string Module namespace prefix (e.g. "moodle" → "moodle.getCourses"). Part of the extension
     *             API: every add-on module sets it, so the name keeps its underscore.
     */
    protected string $module_name = ''; // phpcs:ignore moodle.NamingConventions.ValidVariableName.MemberNameUnderscore

    /** @var array<string, array> Registered tools keyed by short name. */
    protected array $tools = [];

    /**
     * Build the module and register its tools.
     */
    public function __construct() {
        $this->register_tools();
    }

    /**
     * Subclasses must populate $this->tools by calling register_tool().
     */
    abstract protected function register_tools(): void;

    /**
     * Register a single tool with this module.
     *
     * @param string $name   Short name (without module prefix).
     * @param array  $config Tool config: description, input_schema, required_scope, pro_only.
     */
    protected function register_tool(string $name, array $config): void {
        $fullname = $this->module_name . '.' . $name;
        $this->tools[$name] = [
            'name'                => $fullname,
            'description'         => $config['description'] ?? '',
            'input_schema'        => $config['input_schema'] ?? ['type' => 'object', 'properties' => new \stdClass()],
            // Fail closed (SEC-02): a tool without a declared scope is a
            // write tool, so a read-only token never reaches it by accident.
            'required_scope'      => self::normalise_scope($config['required_scope'] ?? null),
            'pro_only'            => $config['pro_only'] ?? false,
            'requires_capability' => $config['requires_capability'] ?? null,
        ];
        $scope = $this->tools[$name]['required_scope'];
        $conf = confirmation::normalise($config['confirmation'] ?? null, $scope);
        if ($conf !== null) {
            $this->tools[$name]['confirmation'] = $conf;
            if ($conf['required'] === true) {
                $this->tools[$name]['input_schema'] = confirmation::strip_confirm_from_schema(
                    (array) $this->tools[$name]['input_schema']
                );
            }
        }
    }

    /**
     * Capability gate for the manifest (Protocol: Capability-Aware Manifest v1, #803).
     *
     * A tool that declares requires_capability (e.g. mod_quiz, mod_bigbluebuttonbn,
     * mod_hvp) is only exposed when the underlying Moodle plugin is installed AND
     * enabled on this site. Core tools (null key) are always available. This is the
     * platform-side hasCapability() the protocol delegates to the plugin.
     *
     * @param string|null $key Frankenstyle plugin key, or null for core tools.
     * @return bool True when the capability is present (or not required).
     */
    public static function has_capability_key(?string $key): bool {
        global $DB;
        if ($key === null || $key === '') {
            return true;
        }
        [$type, $name] = array_pad(explode('_', $key, 2), 2, '');
        if ($type === '' || $name === '') {
            return false;
        }
        $plugins = \core_component::get_plugin_list($type);
        if (!isset($plugins[$name])) {
            return false;
        }
        if ($type === 'mod') {
            return (bool) $DB->get_field('modules', 'visible', ['name' => $name]);
        }
        return true;
    }

    /**
     * Execute a tool by short name.
     *
     * @param string $toolname Short name (without module prefix).
     * @param array  $params   Decoded request body.
     * @param array  $context  Request context (must contain `userid`, optionally `scope`).
     * @return array Tool result. Errors return ['error' => ..., 'message' => ...].
     */
    public function execute_tool(string $toolname, array $params, array $context = []): array {
        if (!isset($this->tools[$toolname])) {
            return ['error' => 'tool_not_found', 'message' => "Tool {$toolname} not found"];
        }

        $tool = $this->tools[$toolname];
        // No scope in the context means no grant at all (fail closed).
        $scope = (string) ($context['scope'] ?? '');
        // Any non-read tool ('write', 'admin', 'delete', ...) needs a write-capable
        // scope. Comparing only === 'write' let tools registered as 'admin' run
        // with a read-only token.
        if ($tool['required_scope'] !== 'read' && !preg_match('/\b(write|admin)\b/', $scope)) {
            return ['error' => 'insufficient_scope',
                    'message' => 'This tool requires write scope (Pro tier).'];
        }
        if (!self::has_capability_key($tool['requires_capability'] ?? null)) {
            return ['error' => 'failed_dependency', 'statusCode' => 424,
                    'message' => 'This tool requires a plugin that is not installed or enabled on this site.'];
        }

        // Handlers are declared in lower case (execute_getcourses) as Moodle's coding style asks;
        // PHP method names are case-insensitive, so the tool name keeps its camelCase.
        $method = 'execute_' . $toolname;
        if (!method_exists($this, $method)) {
            return ['error' => 'tool_not_implemented',
                    'message' => "Tool {$toolname} is registered but has no executor"];
        }

        // User confirmation (user-confirm-v1): a gated tool runs only after the
        // token's owner confirmed it on the AI actions page (or granted autonomy).
        if (!empty($tool['confirmation'])) {
            try {
                $answer = confirmation::gate($this, $toolname, $tool, $params, $context);
            } catch (\Throwable $e) {
                debugging('local_aiconnect confirmation gate failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
                return ['error' => 'confirmation_unavailable', 'statusCode' => 503,
                        'message' => 'The confirmation step is not available; nothing was done.'];
            }
            if ($answer !== null) {
                return $answer;
            }
            // Confirmed or autonomous: the agent's own flags are gone; the tool sees confirm=true.
            $params = confirmation::strip_args($params);
            $params['confirm'] = true;
        }

        try {
            return self::with_status($this->{$method}($params, $context));
        } catch (\invalid_parameter_exception $e) {
            return ['error' => 'tool_error', 'message' => $e->getMessage(), 'statusCode' => 400];
        } catch (\Throwable $e) {
            $refusal = self::exception_refusal($e);
            if ($refusal !== null) {
                return $refusal;
            }
            debugging('local_aiconnect module ' . $this->module_name . '.' . $toolname
                . ' failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return ['error' => 'tool_error', 'message' => $e->getMessage()];
        }
    }

    /** @var string[] Moodle error codes that mean "this object does not exist (for you)" — the site's "not found". */
    private const NOT_FOUND_ERRORCODES = ['invalidcourseid', 'invalidcoursemodule', 'invalidcmorid', 'invalidrecord',
        'invalidrecordunknown', 'invaliduser', 'invaliduserid', 'invalidcategoryid', 'unknowncategory', 'cannotfindcategory',
        'invalidforumid', 'invaliddiscussionid', 'invalidpostid', 'invalidquizid', 'invalidid', 'invalidcontext',
        'cannotfinduser', 'usernotavailable', 'coursehidden', 'invalidroleid', 'cannotfindcourse'];

    /** @var string[] Moodle error codes that mean "you may not do / see this" — the site's "no permission". */
    private const FORBIDDEN_ERRORCODES = ['nopermissions', 'accessdenied', 'nopermissiontoviewpage', 'noaccess',
        'requireloginerror', 'notenrolled', 'cannotviewprofile', 'sitepolicynotagreed', 'activityiscurrentlyhidden',
        'nopermissiontoshow', 'notingroup'];

    /**
     * The HTTP status a refusal code stands for — the answer the site itself gives (401 not signed in,
     * 403 no permission, 404 not found). Stable codes: unauthorized / forbidden / not_found, plus every
     * "<thing>_not_found", "<thing>_denied", "<thing>_not_allowed" a tool already returns.
     *
     * @param string $code Error code of a tool answer.
     * @return int|null 401 / 403 / 404, or null for any other error (left to the endpoint's table, 400 by default).
     */
    public static function status_for_error(string $code): ?int {
        if (preg_match('/^(unauthorized|login_required|not_logged_in|authentication_required)$/', $code)) {
            return 401;
        }
        if (preg_match('/^(not_?found|[a-z0-9_]+_not_found)$/', $code)) {
            return 404;
        }
        $forbidden = '/^(forbidden|no_?permission|permission_denied|access_denied|user_not_permitted|not_allowed'
            . '|[a-z0-9_]+_denied|[a-z0-9_]+_not_allowed)$/';
        if (preg_match($forbidden, $code)) {
            return 403;
        }
        return null;
    }

    /**
     * Add the HTTP status to a refusal that has none (see status_for_error()); any other answer unchanged.
     *
     * @param array $result Tool answer.
     * @return array
     */
    public static function with_status(array $result): array {
        if (isset($result['error']) && is_string($result['error']) && !isset($result['statusCode'])) {
            $status = self::status_for_error($result['error']);
            if ($status !== null) {
                $result['statusCode'] = $status;
            }
        }
        return $result;
    }

    /**
     * A Moodle exception that is a refusal, as the answer the site gives: not signed in (401), no permission
     * (403: required_capability_exception, require_login_exception, ...) or not found (404:
     * dml_missing_record_exception, invalidcourseid, ...). `reason` keeps Moodle's own error code.
     *
     * @param \Throwable $e Exception thrown by a tool.
     * @return array|null Error envelope, or null when the exception is not a refusal.
     */
    public static function exception_refusal(\Throwable $e): ?array {
        $errorcode = $e instanceof \moodle_exception ? (string) $e->errorcode : '';
        $message = $e->getMessage();
        if ($e instanceof \require_login_session_timeout_exception) {
            return ['error' => 'unauthorized', 'message' => $message, 'statusCode' => 401, 'reason' => $errorcode];
        }
        $notfound = $e instanceof \dml_missing_record_exception || in_array($errorcode, self::NOT_FOUND_ERRORCODES, true)
            || ($errorcode === 'generalexceptionmessage' && preg_match('/\bnot found\b/i', $message));
        if ($notfound) {
            return ['error' => 'not_found', 'message' => $message, 'statusCode' => 404, 'reason' => $errorcode ?: 'missingrecord'];
        }
        $forbidden = $e instanceof \required_capability_exception || $e instanceof \require_login_exception
            || in_array($errorcode, self::FORBIDDEN_ERRORCODES, true);
        if ($forbidden) {
            return ['error' => 'forbidden', 'message' => $message, 'statusCode' => 403, 'reason' => $errorcode];
        }
        return null;
    }

    /**
     * Return the tool list, optionally filtered by scope.
     *
     * @param string $scope Caller scope (`read` or `read write`).
     * @return array<string, array> Tools visible at this scope.
     */
    public function get_tools(string $scope = 'read write'): array {
        return array_filter($this->tools, static function ($tool) use ($scope) {
            if (!self::has_capability_key($tool['requires_capability'] ?? null)) {
                return false;
            }
            if ($tool['required_scope'] === 'read') {
                return true;
            }
            return str_contains($scope, 'write');
        });
    }

    /**
     * Every registered tool, capability NOT checked.
     *
     * Dispatch index only (module_registry) — never the manifest. A tool whose
     * capability is missing must still be routable so execute_tool() can answer
     * 424 Failed Dependency (#803) instead of 404 "Unknown tool".
     *
     * @return array<string, array> All tools keyed by short name.
     */
    public function get_registered_tools(): array {
        return $this->tools;
    }

    /**
     * Return the required_scope for a single registered tool.
     *
     * Used by the GET endpoint guard to reject write/admin tools
     * before executing them.
     *
     * @param string $shortname Short tool name (without module prefix).
     * @return string The declared scope; 'write' for unknown tools (fail closed).
     */
    public function get_tool_scope(string $shortname): string {
        return $this->tools[$shortname]['required_scope'] ?? 'write';
    }

    /**
     * Normalise a declared scope; anything missing or empty becomes 'write'.
     *
     * @param mixed $scope Declared required_scope.
     * @return string Scope name.
     */
    public static function normalise_scope($scope): string {
        if (!is_string($scope) || trim($scope) === '') {
            return 'write';
        }
        return trim($scope);
    }

    /**
     * Namespace prefix of this module's tools.
     *
     * @return string Module namespace prefix.
     */
    public function get_module_name(): string {
        return $this->module_name;
    }

    /**
     * Validate a required parameter using Moodle's PARAM_* cleaner.
     *
     * @param array  $params Raw input.
     * @param string $key    Parameter name.
     * @param string $type   PARAM_* constant.
     * @return mixed Cleaned value.
     * @throws \invalid_parameter_exception When the parameter is missing.
     */
    protected function clean_required(array $params, string $key, string $type) {
        if (!array_key_exists($key, $params)) {
            throw new \invalid_parameter_exception("Missing parameter: $key");
        }
        return clean_param($params[$key], $type);
    }

    /**
     * Validate an optional parameter using Moodle's PARAM_* cleaner.
     *
     * @param array  $params  Raw input.
     * @param string $key     Parameter name.
     * @param string $type    PARAM_* constant.
     * @param mixed  $default Default to return when the key is absent.
     * @return mixed Cleaned value or default.
     */
    protected function clean_optional(array $params, string $key, string $type, $default = null) {
        if (!array_key_exists($key, $params)) {
            return $default;
        }
        return clean_param($params[$key], $type);
    }

    /**
     * Build a friendly error response for a tool execute_XXX() method.
     *
     * Returns an array in the shape the tools_controller wraps as a 400:
     *   ['error' => 'error_key', 'message' => 'user-facing text', 'context' => [...]]
     *
     * @param string $key     Machine-readable error key (snake_case)
     * @param string $message User-facing message
     * @param array  $context Optional extra context fields (echoed back to the caller)
     * @return array
     */
    protected function error(string $key, string $message, array $context = []): array {
        $out = ['error' => $key, 'message' => $message];
        if ($context) {
            $out['context'] = $context;
        }
        return $out;
    }
}
