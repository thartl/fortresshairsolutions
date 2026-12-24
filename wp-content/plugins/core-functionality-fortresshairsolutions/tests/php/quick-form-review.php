<?php
/** Run with WP-CLI on Local. Mail is intercepted and fixture entries are removed. */
use PWire\NativeBlocks\QuickForm as Q;
use PWire\NativeBlocks\QuickForm\SpamRetention as R;

if ( wp_get_environment_type() !== 'local' ) {
	throw new RuntimeException( 'Local WordPress required.' );
}

require_once ABSPATH . 'wp-admin/includes/post.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

$checks = 0;
$check = static function ( $ok, string $label ) use ( &$checks ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	++$checks;
};

$ids = [];
$messages = [];
$mail_ok = true;
$attempt_mail = static function ( $pre, $mail ) use ( &$messages, &$mail_ok ) {
	$messages[] = $mail;
	return $mail_ok;
};
add_filter( 'pre_wp_mail', $attempt_mail, 10, 2 );

$original_user = wp_get_current_user();
$GLOBALS['current_user'] = new WP_User();
$GLOBALS['current_user']->ID = PHP_INT_MAX;
$GLOBALS['current_user']->allcaps = [
	'edit_posts' => true,
	'edit_others_posts' => true,
	'edit_published_posts' => true,
	'publish_posts' => true,
];

$fixture = static function ( string $label, string $status = 'spam' ) use ( &$ids ): int {
	$id = Q\maybe_store_entry( [
		'fields'      => [ 'name' => $label, 'email' => 'fixture@example.invalid', 'message' => 'Please review <fixture>.' ],
		'meta'        => [
			'pwire_reason'                 => 'content_blocked',
			'pwire_is_spam'                => 1,
			'pwire_spam_status'            => 'Content blocklist match',
			'pwire_notify_to'              => 'notifications@example.invalid',
			'pwire_quick_form_field_labels' => [ 'message' => 'Saved message label' ],
		],
		'post_status' => $status,
	] );
	if ( ! $id ) {
		throw new RuntimeException( 'Could not create Quick Form fixture.' );
	}
	$ids[] = $id;
	return $id;
};
$set_status = static function ( int $id, string $status ) use ( $check ): void {
	$check( wp_update_post( [ 'ID' => $id, 'post_status' => $status ] ) === $id && get_post_status( $id ) === $status, 'Could not change fixture status.' );
};

try {
	$check( get_post_type_object( 'pwire_qform_entry' )->cap->create_posts === 'do_not_allow'
		&& get_post_type_object( 'post' )->cap->create_posts !== 'do_not_allow', 'Add Post must be restricted only for Form Entries.' );
	$check( get_post_status_object( 'pwire_archived' )->show_in_admin_status_list
		&& isset( Q\filter_entry_quick_edit_statuses( [], 'pwire_qform_entry', true, true )['pwire_archived'] ), 'Archived status is missing.' );
	$check( Q\add_sortable_entry_columns( [] )['pwire_spam_status'] === 'pwire_spam_status', 'Spam Status is not registered as sortable.' );

	$a = $fixture( 'Recovered notification bulk A' );
	$b = $fixture( 'Recovered notification bulk B' );
	$check( ! $messages, 'Inserting Spam sent mail.' );
	$result = bulk_edit_posts( [ 'post_type' => 'pwire_qform_entry', 'post' => [ $a, $b ], '_status' => 'pwire_lead' ] );
	$check( count( $result['updated'] ) === 2 && count( $messages ) === 2, sprintf(
		'Bulk Edit updated %d, sent %d, selected statuses now %s and %s.',
		count( $result['updated'] ), count( $messages ), get_post_status( $a ), get_post_status( $b )
	) );
	foreach ( [ $a, $b ] as $id ) {
		$check( get_post_status( $id ) === 'pwire_lead' && Q\lead_notification_was_sent( $id )
			&& (int) get_post_meta( $id, Q\LEAD_NOTIFICATION_SENT_AT, true ) > 0
			&& get_post_meta( $id, 'pwire_reason', true ) === 'content_blocked', 'Restored lead lost the original reason or successful-send record.' );
	}
	$mail = $messages[0];
	$check( in_array( 'notifications@example.invalid', (array) $mail['to'], true )
		&& str_contains( $mail['message'], 'Saved message label' )
		&& str_contains( $mail['message'], '&lt;fixture&gt;' )
		&& ! str_contains( $mail['subject'], 'likely spam' ), 'Recovered mail changed routing, fields, escaping or subject.' );

	$set_status( $a, 'spam' );
	$set_status( $a, 'pwire_lead' );
	$check( count( $messages ) === 2, 'Repeated Spam-to-Lead transition sent another notification.' );
	$version = Q\lead_notification_attempt( $a )['id'];
	$check( Q\send_saved_lead_notification( $a, $version ) === 'sent' && count( $messages ) === 3, 'Explicit resend did not work.' );
	$check( Q\send_saved_lead_notification( $a, $version ) === 'stale' && count( $messages ) === 3, 'A repeated click sent another notification.' );

	$mail_ok = false;
	$c = $fixture( 'Recovered notification failed' );
	$set_status( $c, 'pwire_lead' );
	$check( ! Q\lead_notification_was_sent( $c ) && Q\lead_notification_attempt( $c )['status'] === 'failed', 'Failed send was recorded as successful.' );
	$mail_ok = true;
	$check( Q\send_saved_lead_notification( $c, Q\lead_notification_attempt( $c )['id'] ) === 'sent', 'Failed notification could not be retried.' );

	$d = $fixture( 'Recovered notification archived' );
	$before = count( $messages );
	$set_status( $d, 'pwire_archived' );
	ob_start();
	Q\render_entry_status_metabox( get_post( $d ) );
	$status_box = new WP_HTML_Tag_Processor( ob_get_clean() );
	$check(
		$status_box->next_tag( [ 'tag_name' => 'SELECT' ] )
		&& $status_box->get_attribute( 'name' ) === 'post_status'
		&& $status_box->next_tag( [ 'tag_name' => 'INPUT', 'class_name' => 'button-primary' ] )
		&& $status_box->get_attribute( 'name' ) === 'save',
		'The primary Entry status button must save the selected status.'
	);
	$check( ! R\is_eligible( get_post( $d ), gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), [ 'content_blocked' ] )
		&& Q\send_saved_lead_notification( $d, '' ) === 'unavailable', 'Archived entry remains eligible for cleanup or notification.' );
	$set_status( $d, 'pwire_lead' );
	$check( count( $messages ) === $before, 'Restoring directly from Archived sent mail.' );
	$check( Q\send_saved_lead_notification( $d, '' ) === 'sent' && count( $messages ) === $before + 1, 'Manual first send was unavailable.' );

	$attempts = count( $messages );
	$stop = static fn () => static function ( $message, $title, $args ): void {
		throw new RuntimeException( 'wp_die ' . ( $args['response'] ?? 500 ) );
	};
	add_filter( 'wp_die_handler', $stop );
	try {
		foreach ( [ 'GET' => 'wp_die 405', 'POST' => 'wp_die 403' ] as $method => $expected ) {
			$_SERVER['REQUEST_METHOD'] = $method;
			$_POST = [ 'entry_id' => (string) $a ];
			$_REQUEST = [];
			try {
				Q\handle_saved_lead_notification();
				throw new RuntimeException( 'Invalid send request reached the dispatch.' );
			} catch ( RuntimeException $error ) {
				$check( $error->getMessage() === $expected && count( $messages ) === $attempts, 'Invalid request did not fail closed.' );
			}
		}
	} finally {
		remove_filter( 'wp_die_handler', $stop );
	}

	printf( "Quick Form review and recovery: %d assertions passed.\n", $checks );
} finally {
	remove_filter( 'pre_wp_mail', $attempt_mail, 10 );
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
	$GLOBALS['current_user'] = $original_user;
}
