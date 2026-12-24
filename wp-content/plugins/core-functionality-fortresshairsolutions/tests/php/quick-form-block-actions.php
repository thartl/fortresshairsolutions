<?php
/** Standalone isolated tests: php tests/php/quick-form-block-actions.php (no WordPress/database). */
namespace {
	$values = [];
	$allowed = true;
	$nonce_valid = true;
	function add_action( ...$args ) {}
	function add_filter( ...$args ) {}
	function is_email( $email ) { return filter_var( $email, FILTER_VALIDATE_EMAIL ); }
	function get_option( $key, $default = false ) { return $GLOBALS['values'][ $key ] ?? $default; }
	function update_option( $key, $value, $autoload ) {
		if ( $autoload !== false ) { throw new \RuntimeException( 'Autoload enabled.' ); }
		$GLOBALS['values'][ $key ] = $value;
	}
	function current_user_can( $cap ) { return $GLOBALS['allowed'] && $cap === 'manage_options'; }
	function esc_html__( $text, $domain ) { return $text; }
	function wp_die( $message, $title, $args ) { throw new \RuntimeException( 'HTTP ' . $args['response'] ); }
	function check_admin_referer( $action ) {
		if ( ! $GLOBALS['nonce_valid'] || $action !== 'pwire_qform_email_block' ) { throw new \RuntimeException( 'nonce rejected' ); }
	}
	function wp_unslash( $value ) { return stripslashes( $value ); }
	function admin_url( $path ) { return 'https://example.invalid/wp-admin/' . $path; }
	function wp_safe_redirect( $url ) { throw new \RuntimeException( 'redirect' ); }
	require dirname( __DIR__, 2 ) . '/includes/native-blocks/src/quick-form/email-blocks.php';
	function check( $ok, $message ) { if ( ! $ok ) { throw new \RuntimeException( $message ); } }
	function action_result() {
		try { \PWire\NativeBlocks\QuickForm\handle_email_block_action(); }
		catch ( \RuntimeException $e ) { return $e->getMessage(); }
		throw new \RuntimeException( 'Handler did not terminate.' );
	}
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = [ 'email' => ' EXAMPLE.ORG ', 'block_type' => 'domain', 'operation' => 'block' ];
	$allowed = false;
	check( action_result() === 'HTTP 403' && ! $values, 'Permission gate failed.' );
	$allowed = true;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	check( action_result() === 'HTTP 405' && ! $values, 'POST gate failed.' );
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$nonce_valid = false;
	check( action_result() === 'nonce rejected' && ! $values, 'Nonce gate failed.' );
	$nonce_valid = true;
	check( action_result() === 'redirect', 'Domain block failed.' );
	check( \PWire\NativeBlocks\QuickForm\get_blocked_domains() === [ 'example.org' ], 'Normalization failed.' );
	foreach ( [ 'one@example.org', 'TWO@EXAMPLE.ORG' ] as $email ) {
		check( \PWire\NativeBlocks\QuickForm\is_email_domain_blocked( $email ), 'Domain match failed.' );
	}
	foreach ( [ 'one@sub.example.org', 'one@other.org', 'one@notexample.org', 'invalid' ] as $email ) {
		check( ! \PWire\NativeBlocks\QuickForm\is_email_domain_blocked( $email ), 'Overbroad domain match.' );
	}
	foreach ( [ '*.example.org', '@example.org', 'https://example.org', 'user@example.org', '-bad.org', 'bad-.org', 'bad..org', 'localhost', 'example.org/path' ] as $domain ) {
		$_POST['email'] = $domain;
		check( action_result() === 'HTTP 400', 'Invalid domain accepted.' );
	}
	$_POST = [ 'email' => 'person@gmail.com', 'operation' => 'block' ];
	check( action_result() === 'redirect', 'Legacy address action failed.' );
	check( \PWire\NativeBlocks\QuickForm\is_email_blocked( 'PERSON@gmail.com' ), 'Address match failed.' );
	check( ! \PWire\NativeBlocks\QuickForm\is_email_blocked( 'other@gmail.com' ), 'Other address blocked.' );
	$_POST = [ 'email' => 'example.org', 'block_type' => 'domain', 'operation' => 'remove' ];
	check( action_result() === 'redirect' && ! \PWire\NativeBlocks\QuickForm\is_email_domain_blocked( 'one@example.org' ), 'Domain removal failed.' );
	check( \PWire\NativeBlocks\QuickForm\is_email_blocked( 'person@gmail.com' ), 'Domain removal affected address list.' );
	echo "PASS: domain matching, validation, address compatibility, independent removal, POST, nonce, permissions, non-autoload.\n";
}
