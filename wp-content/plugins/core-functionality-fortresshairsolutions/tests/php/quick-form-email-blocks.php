<?php
/** Run on a disposable/local site with: wp eval-file <this-file>. Restores its test data. */
use function PWire\NativeBlocks\QuickForm\get_blocked_emails;
use function PWire\NativeBlocks\QuickForm\is_email_blocked;
use function PWire\NativeBlocks\QuickForm\normalize_blocked_email;
use function PWire\NativeBlocks\QuickForm\process_submission;
use function PWire\NativeBlocks\QuickForm\email_block_entry_link;

if ( wp_get_environment_type() !== 'local' ) {
	throw new RuntimeException( 'Local tests only.' );
}
$option = 'pwire_quick_form_blocked_emails';
$before = get_option( $option, null );
$domain_option = 'pwire_quick_form_blocked_domains';
$domains_before = get_option( $domain_option, null );
$ids = [];
$mail_count = 0;
$check = static function ( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};
$capture = static function ( $id, $post ) use ( &$ids ) {
	if ( $post->post_type === 'pwire_qform_entry' ) {
		$ids[] = $id;
	}
};
$mail = static function () use ( &$mail_count ) {
	++$mail_count;
	return true;
};
add_action( 'wp_insert_post', $capture, 10, 2 );
add_filter( 'pre_wp_mail', $mail );
try {
	update_option( $option, [ ' BLOCKED@example.invalid ', 'blocked@example.invalid', 'invalid' ], false );
	$check( get_blocked_emails() === [ 'blocked@example.invalid' ], 'Normalization/deduplication failed.' );
	$check( normalize_blocked_email( 'invalid' ) === '', 'Invalid address accepted.' );
	$check( is_email_blocked( ' BlOcKeD@example.invalid ' ), 'Case/space matching failed.' );
	$check( ! is_email_blocked( 'allowed@example.invalid' ) && ! is_email_blocked( '' ), 'Unrelated address blocked.' );
	$result = process_submission( [ 'email' => 'BLOCKED@example.invalid', 'pwire_delta_ms' => '5000' ] );
	$check( $result['success'] && $result['is_spam'], 'Blocked submission not accepted as spam.' );
	$id = end( $ids );
	$check( $id && get_post_status( $id ) === 'spam', 'Spam entry not saved.' );
	$check( get_post_meta( $id, 'pwire_reason', true ) === 'email_blocked', 'Wrong spam reason.' );
	$check( $mail_count === 0, 'Blocked submission sent mail.' );
	$check( email_block_entry_link( get_post( $id ) ) === '', 'Anonymous user sees admin action.' );
	update_option( $domain_option, [ ' EXAMPLE.ORG ', 'example.org' ], false );
	$check( \PWire\NativeBlocks\QuickForm\get_blocked_domains() === [ 'example.org' ], 'Domain normalization failed.' );
	foreach ( [ 'first@example.org', 'SECOND@EXAMPLE.ORG' ] as $email ) {
		$result = process_submission( [ 'email' => $email, 'pwire_delta_ms' => '5000' ] );
		$domain_id = end( $ids );
		$check( $result['success'] && $result['is_spam'] && get_post_status( $domain_id ) === 'spam', 'Domain submission not stored as spam.' );
		$check( get_post_meta( $domain_id, 'pwire_reason', true ) === 'domain_blocked', 'Wrong domain spam reason.' );
	}
	$check( $mail_count === 0, 'Domain submission sent mail.' );
	$check( ! \PWire\NativeBlocks\QuickForm\is_email_domain_blocked( 'first@sub.example.org' ), 'Subdomain blocked implicitly.' );
	$check( ! \PWire\NativeBlocks\QuickForm\is_email_domain_blocked( 'first@other.org' ), 'Unrelated domain blocked.' );
	update_option( $domain_option, [], false );
	$check( ! \PWire\NativeBlocks\QuickForm\is_email_domain_blocked( 'first@example.org' ), 'Domain unblock failed.' );
	$check( get_post_status( $domain_id ) === 'spam', 'Domain unblock reclassified entry.' );
	$check( is_email_blocked( 'blocked@example.invalid' ), 'Domain unblock removed address block.' );
	$check( ! array_key_exists( $domain_option, wp_load_alloptions() ), 'Domain option autoloaded.' );
	update_option( $option, [], false );
	$check( ! is_email_blocked( 'blocked@example.invalid' ), 'Unblocking failed.' );
	$check( get_post_status( $id ) === 'spam', 'Unblocking reclassified an entry.' );
	$check( ! array_key_exists( $option, wp_load_alloptions() ), 'Option is autoloaded.' );
	echo "PASS: matching, normalization, spam storage, notification suppression, permissions, unblocking, non-autoload.\n";
} finally {
	remove_action( 'wp_insert_post', $capture );
	remove_filter( 'pre_wp_mail', $mail );
	foreach ( array_unique( $ids ) as $id ) {
		wp_delete_post( $id, true );
	}
	if ( $domains_before === null ) {
		delete_option( $domain_option );
	} else {
		update_option( $domain_option, $domains_before, false );
	}
	if ( $before === null ) {
		delete_option( $option );
	} else {
		update_option( $option, $before, false );
	}
}
