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
 * Tool module registry — the single dispatcher for AI Connect tools.
 *
 * Registers {@see core_module} always, and loads the separate Pro plugin's
 * module via {@see pro_loader} only when the site edition grants Pro.
 * Third-party plugins can register additional {@see module_base} subclasses
 * via {@see module_registry::on_init()}; the callback fires when the registry
 * is instantiated.
 *
 * @package    local_aiconnect
 * @copyright  2026 Goldt <https://github.com/chgold>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_aiconnect\module;

/**
 * Central registry that owns every {@see module_base} instance and routes
 * incoming tool calls to the correct module.
 */
class module_registry {
    /** @var array<int, module_base> Registered modules, in registration order. */
    private array $modules = [];

    /** @var array<string, module_base> Map of full tool name → owning module. */
    private array $toolindex = [];

    /** @var array<int, callable> Init hooks registered before construction. */
    private static array $initcallbacks = [];

    /**
     * Build the default registry (core + pro) and fire any extension hooks.
     */
    public function __construct() {
        $this->register(new core_module());
        $this->register(new content_module());
        $this->register(new learning_module());
        $this->register(new bigbluebutton_module());
        $this->register(new hvp_module());
        pro_loader::load($this);

        self::run_init_callbacks($this);
    }

    /**
     * Add a module to the registry and index its tools.
     *
     * @param module_base $module Module instance.
     */
    public function register(module_base $module): void {
        $this->modules[] = $module;
        // Index ALL tools, capability not checked: a capability-missing tool must
        // reach execute_tool() and answer 424 (Capability-Aware Manifest #803).
        // The manifest still uses get_tools(), which hides it.
        foreach ($module->get_registered_tools() as $shortname => $tool) {
            $this->toolindex[$tool['name']] = $module;
        }
    }

    /**
     * Collect tools from every module, filtered by scope.
     *
     * @param string $scope Caller scope (`read` or `read write`).
     * @return array<int, array> Tool definitions ready for the manifest.
     */
    public function get_all_tools(string $scope = 'read write'): array {
        $out = [];
        foreach ($this->modules as $module) {
            foreach ($module->get_tools($scope) as $tool) {
                $entry = [
                    'name'         => $tool['name'],
                    'description'  => $tool['description'],
                    'input_schema' => $tool['input_schema'],
                ];
                if (!empty($tool['confirmation'])) {
                    $entry['description'] .= \local_aiconnect\local\confirmation::description_suffix($tool['confirmation']);
                    $entry['confirmation'] = \local_aiconnect\local\confirmation::mode($tool['confirmation']);
                    $entry['risk'] = $tool['confirmation']['risk'];
                }
                $out[] = $entry;
            }
        }
        return $out;
    }

    /**
     * Dispatch a tool call to its module.
     *
     * @param string $toolname Fully-qualified tool name (e.g. moodle.getCourses).
     * @param array  $params   Decoded request body.
     * @param array  $context  Request context (must contain `userid`, optionally `scope`).
     * @return array Tool result.
     */
    public function execute(string $toolname, array $params, array $context = []): array {
        if (!str_contains($toolname, '.')) {
            return ['error' => 'tool_not_found', 'message' => "Invalid tool name: {$toolname}"];
        }
        if (!isset($this->toolindex[$toolname])) {
            return ['error' => 'tool_not_found', 'message' => "Unknown tool: {$toolname}"];
        }
        [, $shortname] = explode('.', $toolname, 2);
        try {
            $result = $this->toolindex[$toolname]->execute_tool($shortname, $params, $context);
        } catch (\Throwable $e) {
            // A module's own execute_tool() (add-ons override it for their permission maps) can throw before the
            // base class catches: a refusal still answers as the site does.
            $refusal = module_base::exception_refusal($e);
            if ($refusal === null) {
                throw $e;
            }
            return $refusal;
        }
        // One place for every module (core and add-ons): a refusal carries the site's status (401/403/404).
        return module_base::with_status($result);
    }

    /** @var int Minimum in-process calls per user per minute (an assistant answer may need ~25). */
    public const INPROCESS_MIN_PER_MINUTE = 150;

    /**
     * Run a tool in-process as a site user, with every layer the REST path applies.
     *
     * For on-site consumers (e.g. an assistant plugin) that call tools without a
     * bearer token. Layers, in order — the first refusal wins and nothing runs:
     *   1. not_found     — unknown tool (tool_not_found, 404);
     *   2. allowed       — optional allow-list of names or "module.*" (tool_not_allowed, 403);
     *   3. scope         — tool scope vs the granted scope, default "read" (insufficient_scope, 403);
     *   4. acting user   — in a web request the user must be the session user
     *                      (acting_user_mismatch, 403); only CLI switches the user, via
     *                      run_as_cli_user() (restored in finally, SEC-20);
     *   5. access        — local/aiconnect:use, not guest / suspended / deleted
     *                      ({@see \local_aiconnect\local\connect_access::can_connect()}) (access_denied, 403);
     *   6. block         — AI Connect user block (user_blocked, 403);
     *   7. rate limit    — own per-user bucket "inproc:u:{id}" (rate_limit_exceeded, 429);
     *   8. the tool      — Moodle's own rules for that user (enrolment, visibility, :view).
     *
     * @param int    $userid   Acting user id.
     * @param string $toolname Fully-qualified tool name.
     * @param array  $params   Tool arguments.
     * @param array  $options  allowed (string[]), scope (string, default 'read'), clientid (string).
     * @return array Tool result; refusals carry error + message + statusCode + layer.
     */
    public function call_as(int $userid, string $toolname, array $params, array $options = []): array {
        global $USER;
        $refuse = static function (string $layer, string $error, int $status, string $message): array {
            return ['error' => $error, 'message' => $message, 'statusCode' => $status, 'layer' => $layer];
        };
        if (!str_contains($toolname, '.') || !isset($this->toolindex[$toolname])) {
            return $refuse('not_found', 'tool_not_found', 404, "Unknown tool: {$toolname}");
        }
        if (array_key_exists('allowed', $options) && !self::is_allowed($toolname, (array) $options['allowed'])) {
            return $refuse('allowed', 'tool_not_allowed', 403, 'This tool is not allowed for this caller.');
        }
        $scope = (string) ($options['scope'] ?? 'read');
        $toolscope = $this->get_tool_scope($toolname);
        if ($toolscope !== 'read' && !preg_match('/\b(write|admin)\b/', $scope)) {
            return $refuse('scope', 'insufficient_scope', 403, 'This tool requires write scope.');
        }
        $switch = false;
        if ($userid <= 0) {
            return $refuse('access', 'access_denied', 403, 'This user may not use AI Connect.');
        }
        if ((int) ($USER->id ?? 0) !== $userid) {
            if (!(defined('CLI_SCRIPT') && CLI_SCRIPT)) {
                return $refuse('acting_user', 'acting_user_mismatch', 403, 'Tools run only as the signed-in user.');
            }
            $switch = true;
        }
        if (!\local_aiconnect\local\connect_access::can_connect($userid)) {
            return $refuse('access', 'access_denied', 403, 'This user may not use AI Connect.');
        }
        if (\local_aiconnect\service\user_blocking::is_user_blocked($userid)) {
            return $refuse('block', 'user_blocked', 403, 'User is blocked from API access.');
        }
        $perminute = max(self::INPROCESS_MIN_PER_MINUTE, (int) get_config('local_aiconnect', 'ratelimit_minute'));
        $perhour = max(1000, (int) get_config('local_aiconnect', 'ratelimit_hour'));
        $over = \local_aiconnect\middleware\auth_middleware::consume_window('inproc:u:' . $userid, $perminute, $perhour);
        if ($over !== null) {
            return $refuse('rate_limit', 'rate_limit_exceeded', 429, 'Too many tool calls; try again in a minute.');
        }
        $context = [
            'userid'   => $userid,
            'scope'    => $scope,
            'clientid' => (string) ($options['clientid'] ?? 'inprocess'),
            'inprocess' => true,
        ];
        if (!$switch) {
            return $this->execute($toolname, $params, $context);
        }
        return $this->run_as_cli_user($userid, function () use ($toolname, $params, $context): array {
            return $this->execute($toolname, $params, $context);
        });
    }

    /**
     * Run a callback as another user — CLI only (SEC-20).
     *
     * A web request never switches the session user: call_as() refuses a mismatch
     * (acting_user_mismatch) before it gets here, and Moodle's CLI-only API
     * {@see \core\cron::setup_user()} throws a coding_exception in a normal request,
     * so a token can never turn into a browser session. In CLI (command tests, cron)
     * there is no cookie session at all. The previous $USER, $SESSION and $PAGE are
     * restored in `finally`, also when the tool throws half-way.
     *
     * @param int      $userid Acting user id.
     * @param callable $fn     Work to run as that user; returns the tool result.
     * @return array Tool result.
     */
    private function run_as_cli_user(int $userid, callable $fn): array {
        global $USER, $SESSION, $PAGE;
        if (!(defined('CLI_SCRIPT') && CLI_SCRIPT)) {
            throw new \coding_exception('call_as switches the user only in CLI scripts.');
        }
        $target = get_complete_user_data('id', $userid);
        if (!$target) {
            return ['error' => 'access_denied', 'message' => 'This user may not use AI Connect.',
                'statusCode' => 403, 'layer' => 'access'];
        }
        $prevuser = $USER;
        $prevsession = $SESSION;
        $prevpage = $PAGE;
        \core\cron::setup_user($target);
        try {
            return $fn();
        } finally {
            \core\cron::setup_user($prevuser);
            $SESSION = $prevsession;
            $PAGE = $prevpage;
        }
    }

    /**
     * Whether a tool is in an allow-list of names or "module.*" prefixes.
     *
     * @param string $toolname Fully-qualified tool name.
     * @param array  $allowed  Allowed entries.
     * @return bool
     */
    public static function is_allowed(string $toolname, array $allowed): bool {
        foreach ($allowed as $entry) {
            $entry = (string) $entry;
            if ($entry === $toolname) {
                return true;
            }
            if (str_ends_with($entry, '.*') && str_starts_with($toolname, substr($entry, 0, -1))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Return the required_scope for a single tool.
     *
     * Used by the GET endpoint guard to enforce read-only access via HTTP GET.
     *
     * @param string $toolname Fully-qualified tool name (e.g. moodle.getCourses).
     * @return string|null 'read'|'write', or null when the tool is not found.
     */
    public function get_tool_scope(string $toolname): ?string {
        if (!str_contains($toolname, '.') || !isset($this->toolindex[$toolname])) {
            return null;
        }
        [, $shortname] = explode('.', $toolname, 2);
        return $this->toolindex[$toolname]->get_tool_scope($shortname);
    }

    /**
     * Registered modules, in registration order.
     *
     * @return array<int, module_base> Currently registered modules.
     */
    public function get_modules(): array {
        return $this->modules;
    }

    /**
     * Register an extension callback executed when a new registry is built.
     *
     * Third-party plugins can call this from their {@code lib.php} or a
     * service-init hook to add modules without modifying core code.
     *
     * @param callable $callback Receives the registry instance.
     */
    public static function on_init(callable $callback): void {
        self::$initcallbacks[] = $callback;
    }

    /**
     * Reset registered callbacks. Test-only helper.
     */
    public static function reset_callbacks(): void {
        self::$initcallbacks = [];
    }

    /**
     * Fire all registered init callbacks against the freshly built registry.
     *
     * @param self $registry The registry being initialised.
     */
    private static function run_init_callbacks(self $registry): void {
        foreach (self::$initcallbacks as $callback) {
            $callback($registry);
        }
    }
}
