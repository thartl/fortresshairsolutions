<?php
/** Optional scheduled deletion of old Quick Form spam entries. */
declare( strict_types=1 );

namespace PWire\NativeBlocks\QuickForm\SpamRetention;

use PWire\NativeBlocks\QuickForm\Blocklist;
use function PWire\NativeBlocks\QuickForm\spam_reason_labels;

const OPTION = 'pwire_quick_form_spam_retention';
const CRON_HOOK = 'pwire_quick_form_spam_cleanup';
const DEFAULT_DAYS = 90;
const CLEANUP_HOUR = 4;
const CLEANUP_MINUTE = 30;
const BATCH_SIZE = 100;
const NO_REASON = 'no_recorded_reason';
const MANUAL_REASON = 'manually_marked_spam';
const MANUAL_SPAM_AT = '_pwire_manual_spam_at';

function register_hooks(): void {
	add_action( CRON_HOOK, __NAMESPACE__ . '\\run_cleanup', 10, 0 );
	add_action( 'pre_post_update', __NAMESPACE__ . '\\record_manual_spam', 10, 2 );
	add_filter( 'pre_reschedule_event', __NAMESPACE__ . '\\reschedule_cleanup', 10, 3 );
	add_action( 'update_option_timezone_string', __NAMESPACE__ . '\\reconcile_schedule', 10, 0 );
	add_action( 'update_option_gmt_offset', __NAMESPACE__ . '\\reconcile_schedule', 10, 0 );
	add_action( 'admin_post_pwire_qform_spam_retention', __NAMESPACE__ . '\\handle_settings' );
}

/**
 * Record an existing entry's move to Spam before the new status is visible to cleanup.
 * Automatic spam is inserted directly in Spam, so it never goes through this update hook.
 */
function record_manual_spam( int $post_id, array $data ): void {
	if ( $data['post_type'] !== 'pwire_qform_entry' || $data['post_status'] !== 'spam' ) {
		return;
	}

	$old_status = get_post_status( $post_id );
	if ( $old_status && $old_status !== 'spam' ) {
		update_post_meta( $post_id, MANUAL_SPAM_AT, time() );
	}
}

function reason_choices(): array {
	return spam_reason_labels() + [
		NO_REASON     => 'No recorded spam reason',
		MANUAL_REASON => 'Manually marked as spam',
	];
}

function selected_reasons( array $reasons ): array {
	return array_values( array_intersect( array_keys( reason_choices() ), array_filter( $reasons, 'is_string' ) ) );
}

function settings(): array {
	$value = get_option( OPTION, [] );
	$reasons = isset( $value['reasons'] ) && is_array( $value['reasons'] ) ? selected_reasons( $value['reasons'] ) : [];
	return [
		'enabled' => ! empty( $reasons ) && ( $value['enabled'] ?? false ) === true,
		'reasons' => $reasons,
	];
}

/** An invalid override pauses cleanup until a positive whole number is supplied. */
function retention_days(): ?int {
	$days = apply_filters( 'pwire_quick_form_spam_retention_days', DEFAULT_DAYS );
	if ( ! is_int( $days ) && ! is_string( $days ) ) {
		return null;
	}
	$days = filter_var( $days, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
	return $days === false ? null : $days;
}

function reschedule_cleanup( $pre, object $event, bool $wp_error ) {
	if ( $pre !== null || $event->hook !== CRON_HOOK || $event->args !== [] ) {
		return $pre;
	}
	return settings()['enabled'] ? Blocklist\reschedule_daily_event( $event, $wp_error, CLEANUP_HOUR, CLEANUP_MINUTE ) : true;
}

function reconcile_schedule(): bool {
	if ( ! Blocklist\acquire_sync_lock() ) {
		return false;
	}
	try {
		return Blocklist\reconcile_daily_schedule( CRON_HOOK, settings()['enabled'], CLEANUP_HOUR, CLEANUP_MINUTE );
	} finally {
		Blocklist\release_sync_lock();
	}
}

function unschedule_cleanup(): bool {
	return Blocklist\unschedule_daily_event( CRON_HOOK );
}

function save_settings( bool $enabled, array $reasons ): string {
	$reasons = selected_reasons( $reasons );
	if ( $enabled && ! $reasons ) {
		return 'reasons_required';
	}
	if ( ! Blocklist\acquire_sync_lock() ) {
		return 'busy';
	}
	try {
		if ( ! Blocklist\put_nonautoloaded( OPTION, [ 'enabled' => $enabled, 'reasons' => $reasons ] ) ) {
			return 'settings_error';
		}
		return Blocklist\reconcile_daily_schedule( CRON_HOOK, $enabled, CLEANUP_HOUR, CLEANUP_MINUTE ) ? 'saved' : 'schedule_error';
	} finally {
		Blocklist\release_sync_lock();
	}
}

function handle_settings(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to manage spam cleanup.', 'pwire' ), '', [ 'response' => 403 ] );
	}
	if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
		wp_die( esc_html__( 'POST required.', 'pwire' ), '', [ 'response' => 405 ] );
	}
	check_admin_referer( 'pwire_qform_spam_retention', '_pwire_spam_retention_nonce' );

	$reasons = isset( $_POST['reasons'] ) && is_array( $_POST['reasons'] ) ? wp_unslash( $_POST['reasons'] ) : [];
	$result = save_settings( ( $_POST['enabled'] ?? '' ) === '1', $reasons );
	$url = admin_url( 'edit.php?post_type=pwire_qform_entry&page=pwire-qform-email-blocks' );
	wp_safe_redirect( add_query_arg( 'retention_result', $result, $url ) . '#pwire-spam-cleanup' );
	exit;
}

/** Merge bounded queries for the manual clock and the original submission clock. */
function candidate_ids( int $cutoff, array $reasons, int $after_id ): array {
	$ids = [];
	if ( in_array( MANUAL_REASON, $reasons, true ) ) {
		$ids = query_candidate_ids( $after_id, [
			'meta_query' => [
				[ 'key' => MANUAL_SPAM_AT, 'value' => [ 1, $cutoff - 1 ], 'compare' => 'BETWEEN', 'type' => 'UNSIGNED' ],
			],
		] );
	}

	$reason_query = [ 'relation' => 'OR' ];
	$automatic = array_values( array_diff( $reasons, [ NO_REASON, MANUAL_REASON ] ) );
	if ( $automatic ) {
		$reason_query[] = [ 'key' => 'pwire_reason', 'value' => $automatic, 'compare' => 'IN' ];
	}
	if ( in_array( NO_REASON, $reasons, true ) ) {
		$reason_query[] = [ 'key' => 'pwire_reason', 'compare' => 'NOT EXISTS' ];
		$reason_query[] = [ 'key' => 'pwire_reason', 'value' => '' ];
	}
	if ( count( $reason_query ) > 1 ) {
		// Date query components avoid site-timezone conversion on the UTC post_date_gmt column.
		$before = array_combine( [ 'year', 'month', 'day', 'hour', 'minute', 'second' ], explode( ' ', gmdate( 'Y m d H i s', $cutoff ) ) );
		$ids = array_merge( $ids, query_candidate_ids( $after_id, [
			'date_query' => [ [ 'column' => 'post_date_gmt', 'before' => $before, 'after' => [ 'year' => 1970 ] ] ],
			'meta_query' => [
				[ 'key' => MANUAL_SPAM_AT, 'compare' => 'NOT EXISTS' ],
				$reason_query,
			],
		] ) );
	}

	sort( $ids, SORT_NUMERIC );
	return array_slice( $ids, 0, BATCH_SIZE );
}

function query_candidate_ids( int $after_id, array $conditions ): array {
	$after_cursor = static function ( string $where, \WP_Query $query ): string {
		global $wpdb;
		$cursor = $query->get( 'pwire_quick_form_retention', null );
		return $cursor === null ? $where : $where . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $cursor );
	};
	add_filter( 'posts_where', $after_cursor, 10, 2 );
	try {
		$query = new \WP_Query( $conditions + [
			'post_type'                  => 'pwire_qform_entry',
			'post_status'                => 'spam',
			'fields'                     => 'ids',
			'posts_per_page'             => BATCH_SIZE,
			'orderby'                    => 'ID',
			'order'                      => 'ASC',
			'no_found_rows'              => true,
			'cache_results'              => false,
			'pwire_quick_form_retention' => $after_id,
		] );
		return $query->posts;
	} finally {
		remove_filter( 'posts_where', $after_cursor, 10 );
	}
}

function is_eligible( \WP_Post $post, string $cutoff, array $reasons ): bool {
	if ( $post->post_type !== 'pwire_qform_entry' || $post->post_status !== 'spam' ) {
		return false;
	}

	$manual_times = get_post_meta( $post->ID, MANUAL_SPAM_AT, false );
	if ( $manual_times ) {
		$manual_at = filter_var( $manual_times[0], FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
		return count( $manual_times ) === 1 && $manual_at !== false
			&& in_array( MANUAL_REASON, $reasons, true ) && $manual_at < strtotime( $cutoff . ' UTC' );
	}

	if ( $post->post_date_gmt <= '1970-01-01 00:00:00' || $post->post_date_gmt >= $cutoff ) {
		return false;
	}
	$stored_reasons = get_post_meta( $post->ID, 'pwire_reason', false );
	if ( count( $stored_reasons ) > 1 ) {
		return false;
	}
	$reason = $stored_reasons[0] ?? '';
	return $reason !== MANUAL_REASON && in_array( $reason === '' ? NO_REASON : $reason, $reasons, true );
}

function run_cleanup( ?int $now = null ): int {
	if ( ! Blocklist\acquire_sync_lock() ) {
		return 0;
	}
	try {
		// The cron rescheduler can have cached settings before this worker acquired the lock.
		wp_cache_delete( OPTION, 'options' );
		$settings = settings();
		$days = retention_days();
		$now ??= time();
		if ( ! $settings['enabled'] || $days === null || $days >= intdiv( $now, DAY_IN_SECONDS ) ) {
			return 0;
		}
		$cutoff = $now - $days * DAY_IN_SECONDS;
		$before = gmdate( 'Y-m-d H:i:s', $cutoff );
		$reasons = $settings['reasons'];
		$deleted = 0;
		$target_id = 0;
		// WordPress passes a fresh post row to this filter immediately before deletion.
		$guard = static function ( $result, \WP_Post $post ) use ( &$target_id, $before, $reasons ) {
			if ( (int) $post->ID !== $target_id || $result !== null ) {
				return $result;
			}
			wp_cache_delete( $target_id, 'post_meta' );
			return Blocklist\owns_sync_lock() && is_eligible( $post, $before, $reasons ) ? null : false;
		};
		add_filter( 'pre_delete_post', $guard, PHP_INT_MAX, 2 );
		try {
			$cursor = 0;
			do {
				$batch_start = $cursor;
				$ids = candidate_ids( $cutoff, $reasons, $cursor );
				foreach ( $ids as $id ) {
					$id = (int) $id;
					if ( $id <= $cursor ) {
						continue;
					}
					$cursor = $id;
					$post = get_post( $id );
					if ( ! $post || ! is_eligible( $post, $before, $reasons ) ) {
						continue;
					}
					$target_id = $id;
					if ( wp_delete_post( $target_id, true ) instanceof \WP_Post ) {
						++$deleted;
					}
				}
			} while ( count( $ids ) === BATCH_SIZE && $cursor > $batch_start && Blocklist\owns_sync_lock() );
		} finally {
			remove_filter( 'pre_delete_post', $guard, PHP_INT_MAX );
		}
		return $deleted;
	} finally {
		Blocklist\release_sync_lock();
	}
}

function render_settings(): void {
	$settings = settings();
	$days = retention_days();
	$next = wp_next_scheduled( CRON_HOOK );
	$result = isset( $_GET['retention_result'] ) && is_string( $_GET['retention_result'] ) ? sanitize_key( wp_unslash( $_GET['retention_result'] ) ) : '';
	$notices = [
		'saved'            => 'Spam cleanup settings saved.',
		'reasons_required' => 'Select at least one spam reason to enable automatic deletion.',
		'busy'             => 'Spam cleanup settings are locked. Try saving again shortly.',
		'settings_error'   => 'The spam cleanup settings could not be saved.',
		'schedule_error'   => 'Settings saved. Save again to repair the spam cleanup schedule.',
	];
	?>
	<h2 id="pwire-spam-cleanup">Spam cleanup</h2>
	<?php if ( isset( $notices[ $result ] ) ) : ?>
		<div class="notice <?php echo $result === 'saved' ? 'notice-success' : 'notice-warning'; ?>"><p><?php echo esc_html( $notices[ $result ] ); ?></p></div>
	<?php endif; ?>
	<?php if ( $days === null ) : ?>
		<p>Automatic deletion is paused. The retention filter must return a positive whole number of days.</p>
	<?php else : ?>
		<p>When enabled, Quick Form permanently deletes entries that are still in Spam, match a selected reason, and are older than <?php echo esc_html( (string) $days ); ?> days. The age is measured from the latest manual move to Spam for manually marked entries and from submission for other entries.</p>
	<?php endif; ?>
	<p>Cleanup is due daily at 4:30 a.m. in the site time zone.
		<?php if ( $next ) : ?>
			The next cleanup is due <?php echo esc_html( wp_date( 'Y-m-d H:i:s T', $next ) ); ?>.
		<?php endif; ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'pwire_qform_spam_retention', '_pwire_spam_retention_nonce' ); ?>
		<input type="hidden" name="action" value="pwire_qform_spam_retention">
		<p><label><input type="checkbox" role="switch" name="enabled" value="1" <?php checked( $settings['enabled'] ); ?>> Automatically delete selected spam</label></p>
		<fieldset>
			<legend>Spam reasons to delete</legend>
			<?php foreach ( reason_choices() as $reason => $label ) : ?>
				<label><input type="checkbox" name="reasons[]" value="<?php echo esc_attr( $reason ); ?>" <?php checked( in_array( $reason, $settings['reasons'], true ) ); ?>> <?php echo esc_html( $label ); ?></label><br>
			<?php endforeach; ?>
		</fieldset>
		<?php submit_button( 'Save spam cleanup settings' ); ?>
	</form>
	<?php
}
