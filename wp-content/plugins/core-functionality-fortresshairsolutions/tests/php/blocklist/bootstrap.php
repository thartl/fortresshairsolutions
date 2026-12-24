<?php
declare(strict_types=1);
// Minimal WordPress boundary doubles. These do not emulate the DB/object-cache internals.
const DB_NAME = 'test';
$GLOBALS['options'] = [];
$GLOBALS['autoload'] = [];
$GLOBALS['reads'] = [];
$GLOBALS['writes'] = [];
$GLOBALS['scheduled'] = [];
$GLOBALS['http_calls'] = [];
$GLOBALS['locked'] = false;
$GLOBALS['lock_busy'] = false;
$GLOBALS['response'] = [];
$GLOBALS['fail_write'] = '';
$GLOBALS['lose_lock'] = false;
class WP_Error {
    public function __construct(private string $code) {}
    public function get_error_code(): string { return $this->code; }
}
class MockDB {
    public string $options = 'wp_options';
    public function prepare(string $q, string ...$args): string { return $q . (str_contains($q, 'SELECT autoload') ? '|' . $args[0] : ''); }
    public function get_var(string $q): ?string {
        if (str_contains($q, 'SELECT autoload')) {
            $key = explode('|', $q)[1];
            return isset($GLOBALS['options'][$key]) ? (($GLOBALS['autoload'][$key] ?? true) ? 'on' : 'off') : null;
        }
        if (str_contains($q, 'GET_LOCK')) {
            if ($GLOBALS['lock_busy']) return '0';
            $GLOBALS['locked'] = true;
            return '1';
        }
        if (str_contains($q, 'IS_USED_LOCK')) return $GLOBALS['locked'] && !$GLOBALS['lose_lock'] ? '1' : '0';
        if (str_contains($q, 'RELEASE_LOCK')) { $GLOBALS['locked'] = false; return '1'; }
        throw new RuntimeException('Unexpected query: ' . $q);
    }
}
$GLOBALS['wpdb'] = new MockDB();
function get_option($key, $default = false) { $GLOBALS['reads'][] = $key; return $GLOBALS['options'][$key] ?? $default; }
function update_option($key, $value, $autoload = null) {
    $GLOBALS['writes'][] = $key;
    if ($GLOBALS['fail_write'] === $key) return false;
    $changed = !array_key_exists($key, $GLOBALS['options']) || $GLOBALS['options'][$key] !== $value;
    if ($changed) { $GLOBALS['options'][$key] = $value; $GLOBALS['autoload'][$key] = $autoload; }
    return $changed;
}
function wp_set_option_autoload($key, $value) { if (($GLOBALS['fail_autoload'] ?? '') === $key) return false; $GLOBALS['autoload'][$key] = $value; return true; }
function wp_safe_remote_get($url, $args) { $GLOBALS['http_calls'][] = [$url, $args]; return $GLOBALS['response']; }
function is_wp_error($v) { return $v instanceof WP_Error; }
function sanitize_key($v) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($v)); }
function wp_remote_retrieve_response_code($r) { return $r['status'] ?? ''; }
function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; }
function wp_remote_retrieve_header($r, $name) { return $r['headers'][$name] ?? ''; }
function add_action(...$args) { $GLOBALS['actions'][] = $args; }
function add_filter(...$args) { $GLOBALS['filters'][] = $args; }
function wp_timezone(): DateTimeZone { return new DateTimeZone($GLOBALS['timezone'] ?? 'America/Toronto'); }
function wp_next_scheduled($hook) { return wp_get_scheduled_event($hook)->timestamp ?? false; }
function wp_get_scheduled_event($hook) {
    if (!$GLOBALS['scheduled']) return false;
    $timestamp = min(array_keys($GLOBALS['scheduled']));
    return (object) ['hook'=>$hook, 'timestamp'=>$timestamp, 'schedule'=>$GLOBALS['scheduled'][$timestamp], 'args'=>[]];
}
function wp_schedule_event($time, $freq, $hook, $args = [], $error = false) {
    if (!empty($GLOBALS['schedule_failed'])) return false;
    $GLOBALS['scheduled'][$time] = $freq;
    return true;
}
function wp_unschedule_event($time, $hook, $args = [], $error = false) {
    unset($GLOBALS['scheduled'][$time]);
    return true;
}
function wp_clear_scheduled_hook(...$args) {
    if (!empty($GLOBALS['cron_error'])) return new WP_Error('cron');
    $GLOBALS['scheduled'] = [];
    return 1;
}
function get_current_blog_id() { return $GLOBALS['blog_id'] ?? 1; }
require_once __DIR__ . '/../../../includes/native-blocks/src/quick-form/blocklist-updater.php';
require_once __DIR__ . '/../../../includes/native-blocks/src/quick-form/blocklist-matcher.php';
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $GLOBALS['assertions'] = ($GLOBALS['assertions'] ?? 0) + 1;
}
/** Synthetic shape approximates the inspected upstream: 67k lines, ~0.9 MB, ~6.4% Unicode. */
function fixture(int $count = 67026, string $prefix = 'zz'): string {
    $lines = [];
    for ($i = 0; $i < $count; ++$i) {
        $lines[] = ($i % 16 === 0 ? 'é' : '') . $prefix . sprintf('%08x', $i) . 'rule';
    }
    return implode("\n", $lines) . "\n";
}
