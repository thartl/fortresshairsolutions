<?php
/** Community blocklist settings and schedule management. */
declare( strict_types=1 );

namespace PWire\NativeBlocks\QuickForm\Blocklist;

function register_admin_hooks(): void {
	add_action( 'admin_post_pwire_qform_blocklist', __NAMESPACE__ . '\\handle_settings' );
}

function reconcile_upgrade(): bool {
	if ( (string) get_option( SCHEDULE_VERSION_OPTION, '' ) === SCHEDULE_VERSION ) {
		return true;
	}
	return reconcile_schedule() && put_nonautoloaded( SCHEDULE_VERSION_OPTION, SCHEDULE_VERSION );
}

function normalize_rule_input( string $value ): ?string {
	if ( strlen( $value ) > 65536 || preg_match( '//u', $value ) !== 1
		|| preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) !== 0 ) {
		return null;
	}
	$lines = preg_split( '/\r\n|\n|\r/', $value, -1, PREG_SPLIT_NO_EMPTY );
	$count = 0;
	foreach ( $lines as $line ) {
		if ( strlen( $line ) > MAX_LINE_BYTES || ( trim( $line, " \t" ) !== '' && ++$count > 1000 ) ) {
			return null;
		}
	}
	return implode( "\n", parse_rules( $value ) );
}

function handle_settings(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to manage Spam Protection.', 'pwire' ), '', [ 'response' => 403 ] );
	}
	if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
		wp_die( esc_html__( 'POST required.', 'pwire' ), '', [ 'response' => 405 ] );
	}
	check_admin_referer( 'pwire_qform_blocklist' );
	$operation = $_POST['operation'] ?? '';
	$notice = [];
	switch ( $operation ) {
		case 'sync':
			$sync = synchronize( false, true );
			$outcome = $sync['result'];
			if ( $outcome === 'error' ) {
				$notice['blocklist_error'] = $sync['error'];
			}
			break;
		case 'reconcile':
			$outcome = reconcile_schedule() && put_nonautoloaded( SCHEDULE_VERSION_OPTION, SCHEDULE_VERSION ) ? 'scheduled' : 'schedule_error';
			break;
		case 'save':
			$outcome = save_settings();
			break;
		default:
			wp_die( esc_html__( 'Invalid blocklist operation.', 'pwire' ), '', [ 'response' => 400 ] );
	}
	$url = admin_url( 'edit.php?post_type=pwire_qform_entry&page=pwire-qform-email-blocks' );
	wp_safe_redirect( add_query_arg( [ 'blocklist_result' => $outcome ] + $notice, $url ) );
	exit;
}

function save_settings(): string {
	$mode = $_POST['mode'] ?? '';
	$additions = isset( $_POST['additions'] ) && is_string( $_POST['additions'] )
		? normalize_rule_input( wp_unslash( $_POST['additions'] ) ) : null;
	$exclusions = isset( $_POST['exclusions'] ) && is_string( $_POST['exclusions'] )
		? normalize_rule_input( wp_unslash( $_POST['exclusions'] ) ) : null;
	if ( $additions === null || $exclusions === null || ! in_array( $mode, [ 'disabled', 'detect', 'enforce' ], true ) ) {
		return 'invalid_rules';
	}
	if ( ! acquire_sync_lock() ) {
		return 'settings_busy';
	}
	try {
		if ( $mode === 'enforce' && mode() !== 'enforce' && ( $_POST['confirm_enforcement'] ?? '' ) !== '1' ) {
			return 'confirm_enforcement';
		}
		foreach ( [ ADDITIONS_OPTION => $additions, EXCLUSIONS_OPTION => $exclusions, MODE_OPTION => $mode ] as $option => $value ) {
			if ( ! owns_sync_lock() || ! put_nonautoloaded( $option, $value ) ) {
				return 'settings_error';
			}
		}
		return reconcile_schedule_locked() && put_nonautoloaded( SCHEDULE_VERSION_OPTION, SCHEDULE_VERSION )
			? 'saved' : 'saved_schedule_error';
	} finally {
		release_sync_lock();
	}
}

function render_settings(): void {
	$state = sync_state();
	$health = health_state();
	$mode = mode();
	$next = wp_next_scheduled( CRON_HOOK );
	$outcome = isset( $_GET['blocklist_result'] ) && is_string( $_GET['blocklist_result'] ) ? sanitize_key( $_GET['blocklist_result'] ) : '';
	$notices = [
		'saved' => 'Community blocklist settings saved.',
		'scheduled' => 'Synchronization schedule checked.',
		'updated' => 'Downloaded and verified an updated community list.',
		'unchanged' => 'The community list was checked and remains current.',
		'busy' => 'Synchronization could not acquire the database lock. Try again shortly.',
		'rate_limited' => 'Wait at least one minute between manual sync attempts.',
		'error' => 'Synchronization failed. See the status below and try again.',
		'schedule_error' => 'The schedule update failed. Use Repair schedule to try again.',
		'saved_schedule_error' => 'Settings saved. Use Repair schedule to finish updating the sync schedule.',
		'invalid_rules' => 'Settings rejected. Use valid UTF-8, at most 64 KiB and 1,000 rules per box, and at most 512 bytes per line.',
		'confirm_enforcement' => 'Confirm the enforcement choice before saving.',
		'settings_busy' => 'Settings could not acquire the database lock. Try saving again shortly.',
		'settings_error' => 'Settings could not all be verified. Review the saved values and retry.',
	];
	if ( $outcome === 'error' && isset( $_GET['blocklist_error'] ) && is_string( $_GET['blocklist_error'] ) ) {
		$error_code = preg_replace( '/[^a-z0-9_:-]/', '', wp_unslash( $_GET['blocklist_error'] ) );
		$notices['error'] .= ' Error code ' . substr( $error_code, 0, 80 ) . '.';
	}
	if ( isset( $notices[ $outcome ] ) ) {
		$success = in_array( $outcome, [ 'saved', 'scheduled', 'updated', 'unchanged' ], true );
		echo '<div class="notice ' . ( $success ? 'notice-success' : 'notice-warning' ) . '"><p>' . esc_html( $notices[ $outcome ] ) . '</p></div>';
	}
	$result = (string) ( $state['result'] ?? 'Never synchronized' );
	if ( $result === 'running' && time() - (int) ( $state['last_attempt'] ?? 0 ) > 120 ) {
		$result = 'Interrupted or unknown';
	}
	$last_success = (int) ( $state['last_success'] ?? 0 );
	$inconsistent = ! empty( $health['upstream_inconsistent'] ) && (int) $health['upstream_inconsistent'] >= $last_success;
	$availability = empty( $state['sha256'] ) || $inconsistent ? 'Unavailable. Local rules only.' : 'Last verified snapshot recorded.';
	if ( $last_success && time() - $last_success > STALE_AFTER ) {
		$availability .= ' Stale. Last successful check was over three days ago.';
	}
	if ( ( $mode !== 'disabled' && ! $next ) || ( $mode === 'disabled' && $next ) ) {
		echo '<div class="notice notice-warning"><p>Use Repair schedule to update the synchronization schedule.</p></div>';
	}
	if ( ! empty( $health['matcher_error'] ) ) {
		echo '<div class="notice notice-warning"><p>Matching failed open at ' . esc_html( wp_date( 'Y-m-d H:i:s T', (int) $health['matcher_error'] ) ) . '. Affected submissions continued through the normal lead path.</p></div>';
	}
	$date = static fn ( $timestamp ) => $timestamp ? wp_date( 'Y-m-d H:i:s T', (int) $timestamp ) : '—';
	$details = [
		'Upstream' => $availability,
		'Last result' => $result,
		'Last error' => (string) ( $state['error'] ?? '—' ),
		'Terms' => (string) ( $state['terms'] ?? '—' ),
		'Bytes' => (string) ( $state['bytes'] ?? '—' ),
		'SHA-256' => (string) ( $state['sha256'] ?? '—' ),
		'Last attempt' => $date( $state['last_attempt'] ?? null ),
		'Last successful check' => $date( $last_success ),
		'Last change' => $date( $state['last_changed'] ?? null ),
		'Daily sync time' => '3:30 a.m. (' . wp_timezone_string() . ')',
		'Next scheduled check' => $date( $next ),
	];
	?>
	<h2>Community blocklist</h2>
	<p>The blocklist scans active email and message fields for literal, case-insensitive substrings. Exact exclusions apply to both local and community rules. Manual email and domain blocks still run first.</p>
	<p>Detection records the first match and keeps the entry as a lead. Enforcing can misclassify legitimate enquiries and suppress their notifications.</p>
	<dl>
		<?php foreach ( $details as $label => $value ) : ?>
			<dt><strong><?php echo esc_html( $label ); ?></strong></dt><dd><?php echo esc_html( $value ); ?></dd>
		<?php endforeach; ?>
	</dl>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'pwire_qform_blocklist' ); ?>
		<input type="hidden" name="action" value="pwire_qform_blocklist">
		<button class="button" name="operation" value="sync">Sync now</button>
		<button class="button" name="operation" value="reconcile">Repair schedule</button>
	</form>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'pwire_qform_blocklist' ); ?>
		<input type="hidden" name="action" value="pwire_qform_blocklist">
		<input type="hidden" name="operation" value="save">
		<p><label for="pwire-blocklist-mode">Mode</label>
			<select id="pwire-blocklist-mode" name="mode">
				<?php foreach ( [ 'disabled' => 'Disabled', 'detect' => 'Detection only', 'enforce' => 'Enforce' ] as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $mode, $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<p><label><input type="checkbox" name="confirm_enforcement" value="1"> Confirm when changing to enforcement</label></p>
		<?php foreach ( [ 'additions' => [ ADDITIONS_OPTION, 'Local additions' ], 'exclusions' => [ EXCLUSIONS_OPTION, 'Exact exclusions' ] ] as $key => [ $option, $label ] ) : ?>
			<p><label for="pwire-blocklist-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?> (one literal per line)</label><br>
				<textarea class="large-text code" id="pwire-blocklist-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" rows="5"><?php echo esc_textarea( (string) get_option( $option, '' ) ); ?></textarea>
			</p>
		<?php endforeach; ?>
		<?php submit_button( 'Save community blocklist settings' ); ?>
	</form>
	<?php
}
