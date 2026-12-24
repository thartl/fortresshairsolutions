<?php
/** Run with wp eval-file on a Local single-site installation, seeded while disabled. */
use PWire\NativeBlocks\QuickForm as Q;
use PWire\NativeBlocks\QuickForm\Blocklist as B;

if ( wp_get_environment_type() !== 'local' || is_multisite() || ! function_exists( "PWire\\NativeBlocks\\QuickForm\\Blocklist\\mode" ) ) {
	throw new RuntimeException( 'Requires a supported Local WordPress site.' );
}
if ( B\mode() !== 'disabled' || wp_next_scheduled( B\CRON_HOOK ) || empty( B\sync_state()['sha256'] ) ) {
	throw new RuntimeException( 'Requires disabled mode, no pending event and a previously synchronized list.' );
}
require_once __DIR__ . '/../../includes/native-blocks/build/quick-form/blocklist-admin.php';

final class Quick_Form_Test_Exit extends RuntimeException {}

$checked = 0;
$check = static function ( $ok, string $message ) use ( &$checked ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checked;
};
$ids = [];
$mail = $retrievals = $http = $mode_checks = 0;
$mode = 'disabled';
unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_CF_CONNECTING_IP'] );
$literal = '=qform-fixture\path';
add_action( 'wp_insert_post', static function ( $id, $post ) use ( &$ids ): void {
	if ( $post->post_type === 'pwire_qform_entry' ) {
		$ids[] = $id;
	}
}, 10, 2 );
add_filter( 'pre_wp_mail', static function () use ( &$mail ) {
	++$mail;
	return true;
} );
add_filter( 'pre_option_admin_email', static fn () => 'recipient@example.invalid' );
add_filter( 'pre_option_' . B\MODE_OPTION, static function () use ( &$mode, &$mode_checks ) {
	++$mode_checks;
	return $mode;
} );
add_filter( 'pre_option_' . B\ADDITIONS_OPTION, static fn () => $literal . "\n=qform-fixture" );
add_filter( 'pre_option_' . B\EXCLUSIONS_OPTION, '__return_empty_string' );
add_filter( 'pre_option_' . B\DATA_OPTION, static function ( $value ) use ( &$retrievals ) {
	++$retrievals;
	return $value;
} );
add_filter( 'pre_http_request', static function ( $value, $args, $url ) use ( &$http ) {
	if ( $url === B\SOURCE_URL ) {
		++$http;
		return new WP_Error( 'unexpected_test_http' );
	}
	return $value;
}, 10, 3 );

try {
	$check( ! array_key_exists( B\DATA_OPTION, wp_load_alloptions() ), 'Raw option loaded with autoloaded options.' );
	$rendered = do_blocks( '<!-- wp:pwire/quick-form /-->' );
	$check( str_contains( $rendered, 'pwire_quick_form_submit' ) && $retrievals === 0 && $mode_checks === 0, 'Rendering retrieved blocklist state.' );

	$form = [
		'name' => 'Quick Form fixture',
		'email' => 'fixture@example.invalid',
		'message' => 'The test marker is ' . $literal,
		'pwire_delta_ms' => '5000',
	];
	$rest = static function ( array $payload ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwire/v1/quick-form/submit' );
		$request->set_body_params( $payload );
		return rest_do_request( $request );
	};

	$response = $rest( $form );
	$check( $response->get_status() === 200 && ! $response->get_data()['is_spam'] && $retrievals === 0 && $mail === 1, 'Disabled REST path changed.' );
	$mode = 'detect';
	$visited = $mode_checks;
	$response = $rest( [ 'pwire_hp' => 'filled' ] + $form );
	$check( $response->get_data()['is_spam'] && $retrievals === 0 && $mail === 1 && $mode_checks === $visited, 'Honeypot did not short circuit.' );
	$check( get_post_meta( end( $ids ), 'pwire_reason', true ) === 'honeypot', 'Earlier spam reason changed.' );
	$response = $rest( [ 'email' => '', 'message' => str_repeat( 'a', Q\QUICK_FORM_MESSAGE_MAX_BYTES + 1 ) ] + $form );
	$check( $response->get_status() === 400 && isset( $response->get_data()['errors']['message'] ) && $retrievals === 0, 'Validation did not reject oversized input before matching.' );

	$response = $rest( $form );
	$id = end( $ids );
	$check( $response->get_status() === 200 && ! $response->get_data()['is_spam'] && $retrievals === 1 && $mail === 2, 'Detection changed REST lead or notification semantics.' );
	$check( get_post_status( $id ) === 'pwire_lead' && get_post_meta( $id, 'pwire_is_spam', true ) === '0'
		&& get_post_meta( $id, 'pwire_spam_status', true ) === 'OK', 'Detection changed classification.' );
	$check( get_post_meta( $id, 'pwire_blocklist_match', true ) === $literal && str_contains( Q\describe_blocklist_match( $id ), 'Detected only' ), 'Literal match provenance was lost.' );

	$response = $rest( [ 'company' => $literal, 'message' => 'Please help with a dripping pipe under our sink.' ] + $form );
	$check( ! $response->get_data()['is_spam'] && ! get_post_meta( end( $ids ), 'pwire_blocklist_matched', true ), 'An unrelated field was scanned.' );

	// The mode override is in-process only. The stored site mode remains disabled.
	$mode = 'enforce';
	$before_mail = $mail;
	$response = $rest( $form );
	$id = end( $ids );
	$check( $response->get_status() === 200 && $response->get_data()['is_spam'] && get_post_status( $id ) === 'spam'
		&& get_post_meta( $id, 'pwire_reason', true ) === 'content_blocked' && $mail === $before_mail, 'Enforcement REST classification or mail suppression failed.' );

	$redirect = static function ( $location ) {
		throw new Quick_Form_Test_Exit( $location );
	};
	add_filter( 'wp_redirect', $redirect, 0 );
	$_POST = wp_slash( $form + [ 'pwire_return_success' => home_url( '/?quick_form_fixture=success' ) ] );
	try {
		do_action( 'admin_post_nopriv_pwire_quick_form_submit' );
		throw new RuntimeException( 'Admin-post handler did not redirect.' );
	} catch ( Quick_Form_Test_Exit $exit ) {
		$check( str_ends_with( $exit->getMessage(), 'quick_form_fixture=success' ), 'Enforcement admin-post did not follow the normal success redirect.' );
	}
	remove_filter( 'wp_redirect', $redirect, 0 );
	$check( get_post_status( end( $ids ) ) === 'spam' && $mail === $before_mail && $retrievals === 1 && $http === 0, 'Admin-post did not share cached matching and mail behavior.' );

	$mode = 'detect';
	do_action( 'activate_' . OSIM_CORE_PLUGIN_BASENAME, false );
	$event = wp_get_scheduled_event( B\CRON_HOOK );
	$check( $event && $event->schedule === 'daily' && wp_date( 'H:i', $event->timestamp ) === '03:30'
		&& $event->timestamp > time(), 'Activation did not schedule the next local 3:30 a.m. synchronization.' );
	$check( B\reconcile_schedule() && wp_next_scheduled( B\CRON_HOOK ) === $event->timestamp, 'Reconciliation duplicated or replaced the event.' );
	$mode = 'disabled';
	do_action( B\CRON_HOOK );
	$check( $http === 0 && B\reconcile_schedule() && ! wp_next_scheduled( B\CRON_HOOK ), 'Disabled cron performed HTTP or left an event.' );
	$mode = 'detect';
	$check( B\reconcile_schedule(), 'Could not schedule for deactivation test.' );
	do_action( 'deactivate_' . OSIM_CORE_PLUGIN_BASENAME, false );
	$check( ! wp_next_scheduled( B\CRON_HOOK ) && ! empty( B\sync_state()['sha256'] ), 'Deactivation did not preserve the snapshot and clear cron.' );
	$mode = 'disabled';

	add_filter( 'wp_die_handler', static fn () => static function ( $message, $title, $args ): void {
		throw new Quick_Form_Test_Exit( (string) ( $args['response'] ?? 500 ) );
	} );
	$rejects = static function ( string $code ) use ( $check ): void {
		try {
			B\handle_settings();
			throw new RuntimeException( 'Settings handler should have rejected request.' );
		} catch ( Quick_Form_Test_Exit $exit ) {
			$check( $exit->getMessage() === $code, 'Unexpected settings response. Expected ' . $code . ', received ' . $exit->getMessage() );
		}
	};
	$GLOBALS['current_user'] = new WP_User();
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$rejects( '403' );
	$GLOBALS['current_user']->ID = PHP_INT_MAX;
	$GLOBALS['current_user']->allcaps = [ 'manage_options' => true ];
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$rejects( '405' );
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_REQUEST = [];
	$rejects( '403' );
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'pwire_qform_blocklist' );
	$_POST = [ 'operation' => 'invalid' ];
	$rejects( '400' );
	$check( B\normalize_rule_input( " #tag\\path\r\n+literal " ) === "#tag\\path\n+literal"
		&& B\normalize_rule_input( "bad\0term" ) === null, 'Admin rules did not preserve literal text or reject controls.' );

	// Analyze only the test entries by starting immediately before the first fixture ID.
	$writes = 0;
	$watch = static function ( string $query ) use ( &$writes, $ids ): string {
		if ( preg_match( '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $query ) ) {
			++$writes;
		}
		if ( str_contains( $query, 'SELECT ID, post_status FROM' ) && str_contains( $query, 'pwire_qform_entry' ) ) {
			$query = str_replace( 'AND ID >', 'AND ID IN (' . implode( ',', array_map( 'intval', $ids ) ) . ') AND ID >', $query );
		}
		return $query;
	};
	add_filter( 'query', $watch );
	WP_CLI::runcommand( 'pwire quick-form blocklist analyze --status=all --format=csv --limit=' . count( $ids ) . ' --after-id=' . ( min( $ids ) - 1 ), [ 'launch' => false ] );
	remove_filter( 'query', $watch );
	$check( $writes === 0 && $http === 0 && $retrievals === 1, 'Historical analysis wrote data, fetched upstream or rebuilt the snapshot.' );
	fwrite( STDERR, "WordPress blocklist integration: $checked assertions passed.\n" );
} finally {
	B\unschedule_sync();
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}
