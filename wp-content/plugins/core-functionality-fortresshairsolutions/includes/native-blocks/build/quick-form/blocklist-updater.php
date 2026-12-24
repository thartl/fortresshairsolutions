<?php
/**
 * Quick Form community blocklist: local storage, validation and synchronization.
 * Architectural reference: Block List Updater (pluginkollektiv), GPL-2.0-or-later.
 * Original implementation for Quick Form. See the parent plugin documentation for attribution.
 */
declare(strict_types=1);

namespace PWire\NativeBlocks\QuickForm\Blocklist;

const SOURCE_URL = 'https://raw.githubusercontent.com/splorp/wordpress-comment-blocklist/master/blacklist.txt';
const DATA_OPTION = 'pwire_quick_form_community_blocklist';
const STATE_OPTION = 'pwire_quick_form_blocklist_sync_state';
const MODE_OPTION = 'pwire_quick_form_blocklist_mode';
const ADDITIONS_OPTION = 'pwire_quick_form_blocklist_additions';
const EXCLUSIONS_OPTION = 'pwire_quick_form_blocklist_exclusions';
const HEALTH_OPTION = 'pwire_quick_form_blocklist_health';
const SCHEDULE_VERSION_OPTION = 'pwire_quick_form_blocklist_schedule_version';
const SCHEDULE_VERSION = '2';
const MANUAL_INTERVAL = 60;
const STALE_AFTER = 3 * 86400;
const CRON_HOOK = 'pwire_quick_form_blocklist_sync';
const SYNC_HOUR = 3;
const SYNC_MINUTE = 30;
const MAX_BYTES = 4 * 1024 * 1024;
const MIN_BYTES = 500_000;
const MIN_TERMS = 40_000;
const MAX_TERMS = 150_000;
const MAX_LINE_BYTES = 512;

/** Pure validation. Keep the upstream text unchanged, including its line endings. */
function inspect_download(string $body, int $previous_bytes = 0, int $previous_terms = 0): array {
	$bytes = strlen($body);
	if ($bytes < MIN_BYTES || $bytes > MAX_BYTES) {
		return ['error' => 'unexpected_size'];
	}
	if (preg_match('//u', $body) !== 1 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body) === 1) {
		return ['error' => 'invalid_text'];
	}
	// Reject common HTML/error-document prefixes; rules themselves may contain punctuation.
	$prefix = ltrim(substr($body, 0, 512), "\xEF\xBB\xBF \t\r\n");
	if (preg_match('~^(?:<!doctype\s+html|<html\b|<\?xml|\{\s*"(?:message|error)")~i', $prefix) === 1) {
		return ['error' => 'unexpected_document'];
	}
	$terms = 0;
	$offset = 0;
	// Count without allocating a large array; tolerate CRLF, LF and CR.
	while ($offset < $bytes) {
		$length = strcspn($body, "\r\n", $offset);
		if ($length > MAX_LINE_BYTES) {
			return ['error' => 'oversized_line'];
		}
		if (trim(substr($body, $offset, $length)) !== '') {
			if (++$terms > MAX_TERMS) {
				return ['error' => 'too_many_terms'];
			}
		}
		$offset += $length;
		$offset += strspn($body, "\r\n", $offset);
	}
	if ($terms < MIN_TERMS || ($previous_bytes > 0 && $bytes < $previous_bytes * 0.7)
		|| ($previous_terms > 0 && $terms < $previous_terms * 0.7)) {
		return ['error' => 'implausible_reduction'];
	}
	return ['bytes' => $bytes, 'terms' => $terms, 'sha256' => hash('sha256', $body)];
}

/** Accept ASCII entity-tags for safe storage in the UTF-8 synchronization state. */
function valid_etag(mixed $value): ?string {
	return is_string($value) && strlen($value) <= 1024
		&& preg_match('/\A(?:W\/)?"[\x21\x23-\x7E]*"\z/D', $value) === 1
		? $value : null;
}

function mode(): string {
	$value = get_option(MODE_OPTION, 'disabled');
	return in_array($value, ['detect', 'enforce'], true) ? $value : 'disabled';
}

function sync_state(): array {
	$value = get_option(STATE_OPTION, []);
	return is_array($value) ? $value : [];
}

/** Call only on a matching, sync or explicit diagnostic path. */
function raw_blocklist(): string {
	$value = get_option(DATA_OPTION, '');
	return is_string($value) ? $value : '';
}

/** Requires WordPress 6.6+. Also fixes an existing incorrectly autoloaded row. */
function put_nonautoloaded(string $key, mixed $value): bool {
	update_option($key, $value, false);
	return ensure_nonautoloaded($key) && get_option($key, null) === $value;
}

/** Verify the persisted flag; WordPress returns false from its setter even if unchanged. */
function ensure_nonautoloaded(string $key): bool {
	global $wpdb;
	wp_set_option_autoload($key, false);
	$flag = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $key));
	return in_array($flag, ['off', 'no', 'auto-off'], true);
}

/** Per-site MySQL/MariaDB session advisory lock. Never acquires on frontend matching. */
function lock_name(): string {
	global $wpdb;
	return 'pwire_qfb_' . substr(hash('sha256', DB_NAME . '|' . $wpdb->options), 0, 48);
}

function acquire_sync_lock(): bool {
	global $wpdb;
	return (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', lock_name())) === '1';
}

function owns_sync_lock(): bool {
	global $wpdb;
	return (string) $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', lock_name())) === '1';
}

function release_sync_lock(): void {
	global $wpdb;
	$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', lock_name()));
}

/**
 * Called by cron or an explicitly authorized admin/CLI action. No frontend hooks here.
 * force bypasses conditional requests, not validation or the lock.
 */
function synchronize(bool $force = false, bool $manual = false): array {
	if (!acquire_sync_lock()) {
		return ['result' => 'busy', 'error' => 'sync_lock_unavailable'];
	}
	try {
		$state = sync_state();
		if ($manual && time() - (int) ($state['last_manual'] ?? 0) < MANUAL_INTERVAL) {
			return ['result' => 'rate_limited', 'error' => 'manual_sync_rate_limit'];
		}
		if ($manual) {
			$state['last_manual'] = time();
		}
		if (!owns_sync_lock()) {
			return ['result' => 'error', 'error' => 'sync_lock_lost'];
		}
		$state['last_attempt'] = time();
		$state['result'] = 'running';
		$state['error'] = null;
		if (!put_nonautoloaded(STATE_OPTION, $state)) {
			return ['result' => 'error', 'error' => 'state_write_failed'];
		}
		$finish = static function (string $result, ?string $error = null, array $changes = []) use (&$state): array {
			if (!owns_sync_lock()) {
				return ['result' => 'error', 'error' => 'sync_lock_lost'];
			}
			$state = array_merge($state, $changes, ['result' => $result, 'error' => $error, 'last_finished' => time()]);
			if ($error === null) {
				$state['last_success'] = time();
			}
			if (!put_nonautoloaded(STATE_OPTION, $state)) {
				return ['result' => 'error', 'error' => 'state_write_failed'];
			}
			return $state;
		};
		$old = raw_blocklist();
		$old_hash = $old === '' ? '' : hash('sha256', $old);
		$same_version = $old_hash !== '' && ($state['sha256'] ?? null) === $old_hash;
		$etag = !$force && $same_version ? valid_etag($state['etag'] ?? null) : null;
		$headers = ['Accept' => 'text/plain'];
		if ($etag !== null) {
			$headers['If-None-Match'] = $etag;
		}
		$response = wp_safe_remote_get(SOURCE_URL, [
			'headers' => $headers,
			'timeout' => 15,
			'redirection' => 0,
			'sslverify' => true,
			'limit_response_size' => MAX_BYTES + 1,
		]);
		if (is_wp_error($response)) {
			// Keep the stable error code only; avoid logging remote text or secrets.
			return $finish('error', 'http_transport:' . substr(sanitize_key($response->get_error_code()), 0, 64));
		}
		$status = (int) wp_remote_retrieve_response_code($response);
		if ($status === 304) {
			if ($etag === null || !$same_version) {
				return $finish('error', 'unexpected_304');
			}
			if (!owns_sync_lock()) {
				return ['result' => 'error', 'error' => 'sync_lock_lost'];
			}
			if (!ensure_nonautoloaded(DATA_OPTION)) {
				return $finish('error', 'autoload_verification_failed');
			}
			return $finish('unchanged');
		}
		if ($status !== 200) {
			return $finish('error', 'http_status:' . $status);
		}
		$body = wp_remote_retrieve_body($response);
		$info = inspect_download($body, (int) ($state['bytes'] ?? 0), (int) ($state['terms'] ?? 0));
		if (isset($info['error'])) {
			return $finish('error', $info['error']);
		}
		$changed = $info['sha256'] !== $old_hash;
		if (!owns_sync_lock()) {
			return ['result' => 'error', 'error' => 'sync_lock_lost'];
		}
		if ($changed && !put_nonautoloaded(DATA_OPTION, $body)) {
			return $finish('error', 'data_write_failed');
		}
		if (!$changed && !ensure_nonautoloaded(DATA_OPTION)) {
			return $finish('error', 'autoload_verification_failed');
		}
		return $finish($changed ? 'updated' : 'unchanged', null, $info + [
			'etag' => valid_etag(wp_remote_retrieve_header($response, 'etag')),
			'last_changed' => !$same_version ? time() : ($state['last_changed'] ?? time()),
		]);
	} finally {
		release_sync_lock();
	}
}

/** Register callbacks without reading settings on ordinary requests. */
function register_sync_hook(): void {
	add_action(CRON_HOOK, __NAMESPACE__ . '\\run_scheduled_sync');
	add_filter('pre_reschedule_event', __NAMESPACE__ . '\\reschedule_sync', 10, 3);
	add_action('update_option_timezone_string', __NAMESPACE__ . '\\reconcile_schedule', 10, 0);
	add_action('update_option_gmt_offset', __NAMESPACE__ . '\\reconcile_schedule', 10, 0);
}

function next_sync_timestamp(int $after, \DateTimeZone $timezone, int $hour = SYNC_HOUR, int $minute = SYNC_MINUTE): int {
	$local = (new \DateTimeImmutable('@' . $after))->setTimezone($timezone);
	$today = $local->setTime($hour, $minute);
	$next = $today > $local ? $today : $local->modify('+1 day')->setTime($hour, $minute);
	return $next->getTimestamp();
}

/** Override WP-Cron's fixed UTC interval for this hook only. */
function reschedule_sync($pre, object $event, bool $wp_error) {
	if ($pre !== null || $event->hook !== CRON_HOOK || $event->args !== []) {
		return $pre;
	}
	return mode() === 'disabled' ? true : reschedule_daily_event($event, $wp_error, SYNC_HOUR, SYNC_MINUTE);
}

function reschedule_daily_event(object $event, bool $wp_error, int $hour, int $minute) {
	$next = next_sync_timestamp(max(time(), $event->timestamp), wp_timezone(), $hour, $minute);
	return wp_schedule_event($next, 'daily', $event->hook, [], $wp_error);
}

function run_scheduled_sync(): void {
	if (mode() !== 'disabled') {
		synchronize();
	}
}

/** Call from authorized settings save and plugin activation/upgrade, never page rendering. */
function reconcile_schedule(): bool {
	if (!acquire_sync_lock()) {
		return false;
	}
	try {
		return reconcile_schedule_locked();
	} finally {
		release_sync_lock();
	}
}

/** Caller holds the same per-site lock used by synchronization. */
function reconcile_schedule_locked(): bool {
	if (!owns_sync_lock()) {
		return false;
	}
	return reconcile_daily_schedule(CRON_HOOK, mode() !== 'disabled', SYNC_HOUR, SYNC_MINUTE);
}

/** The caller serializes changes to its schedule. */
function reconcile_daily_schedule(string $hook, bool $enabled, int $hour, int $minute): bool {
	if (!$enabled) {
		return unschedule_daily_event($hook) && !wp_next_scheduled($hook);
	}
	$event = wp_get_scheduled_event($hook);
	$timezone = wp_timezone();
	$now = time();
	$next = next_sync_timestamp($now, $timezone, $hour, $minute);
	if ($event && $event->schedule === 'daily') {
		// Keep a valid overdue run so saving settings does not discard a due sync.
		if ($event->timestamp === $next || ($event->timestamp <= $now
			&& next_sync_timestamp($event->timestamp - 1, $timezone, $hour, $minute) === $event->timestamp)) {
			return true;
		}
	}
	if (wp_schedule_event($next, 'daily', $hook, [], true) !== true) {
		return false;
	}
	return !$event || $event->timestamp === $next || wp_unschedule_event($event->timestamp, $hook, [], true) === true;
}

/** Call from parent plugin deactivation. Keep data and preferences. */
function unschedule_sync(): bool {
	return unschedule_daily_event(CRON_HOOK);
}

function unschedule_daily_event(string $hook): bool {
	$result = wp_clear_scheduled_hook($hook, [], true);
	return !is_wp_error($result) && $result !== false;
}

/** Keep one fixed diagnostic per failure type. Never record fields, rules or exception text. */
function record_health_failure(string $code): void {
	if (!in_array($code, ['matcher_error', 'upstream_inconsistent'], true)) {
		return;
	}
	$health = health_state();
	$now = time();
	if ($now - (int) ($health[$code] ?? 0) >= 3600) {
		$health[$code] = $now;
		update_option(HEALTH_OPTION, $health, false);
	}
}

function health_state(): array {
	$value = get_option(HEALTH_OPTION, []);
	return is_array($value) ? $value : [];
}
