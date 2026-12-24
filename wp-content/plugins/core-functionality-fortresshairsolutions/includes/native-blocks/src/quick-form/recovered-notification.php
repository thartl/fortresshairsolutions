<?php
/** Dispatch saved lead notifications after review or on explicit request. */
declare( strict_types=1 );

namespace PWire\NativeBlocks\QuickForm;

const LEAD_NOTIFICATION_ATTEMPT = 'pwire_lead_notification_attempt';
const LEAD_NOTIFICATION_SENT_AT = 'pwire_notification_sent_at';
const LEAD_NOTIFICATION_ACTION = 'pwire_qform_send_lead_notification';

function notify_on_spam_recovery( string $status, string $previous, \WP_Post $post ): void {
	if ( $post->post_type === 'pwire_qform_entry' && $previous === 'spam' && $status === 'pwire_lead' ) {
		send_saved_lead_notification( $post->ID );
	}
}

function lead_notification_attempt( int $entry_id ): array {
	$attempt = get_post_meta( $entry_id, LEAD_NOTIFICATION_ATTEMPT, true );
	return is_array( $attempt ) ? $attempt : [];
}

function lead_notification_was_sent( int $entry_id ): bool {
	// The recipient marker also covers notifications handled before timestamps were introduced.
	return (int) get_post_meta( $entry_id, LEAD_NOTIFICATION_SENT_AT, true ) > 0
		|| get_post_meta( $entry_id, 'pwire_notification_sent_to', true ) !== ''
		|| ( lead_notification_attempt( $entry_id )['status'] ?? '' ) === 'sent';
}

function can_send_saved_lead_notification( \WP_Post $post ): bool {
	return $post->post_type === 'pwire_qform_entry' && $post->post_status === 'pwire_lead'
		&& current_user_can( 'edit_post', $post->ID );
}

function render_saved_lead_notification( \WP_Post $post ): void {
	if ( ! can_send_saved_lead_notification( $post ) ) {
		return;
	}

	$result = isset( $_GET['qform_notification'] ) && is_string( $_GET['qform_notification'] )
		? sanitize_key( wp_unslash( $_GET['qform_notification'] ) ) : '';
	$messages = [
		'sent'        => 'The lead notification was sent.',
		'failed'      => 'The lead notification could not be sent. You can try again.',
		'busy'        => 'A notification is being sent for this entry. Try again shortly.',
		'stale'       => 'The notification changed since you opened this entry. Review its current status before sending again.',
		'unavailable' => 'This entry is no longer eligible for notification.',
	];
	if ( isset( $messages[ $result ] ) ) {
		$style = $result === 'sent' ? 'notice-success' : 'notice-warning';
		echo '<div class="notice inline ' . esc_attr( $style ) . '"><p>' . esc_html( $messages[ $result ] ) . '</p></div>';
	}

	$attempt = lead_notification_attempt( $post->ID )['status'] ?? '';
	if ( $attempt === 'sending' ) {
		echo '<p>The previous send is in progress or could not be confirmed. Check the mail log or inbox before resending.</p>';
	} elseif ( $attempt === 'failed' && $result !== 'failed' ) {
		echo '<p>The last notification attempt failed. You can try again.</p>';
	}

	$label = lead_notification_was_sent( $post->ID ) || $attempt === 'sending' ? 'Resend Notification' : 'Send Notification';
	echo '<p><button type="submit" class="button" form="pwire-saved-lead-notification">' . esc_html( $label ) . '</button></p>';
}

/** Keep the POST form outside the WordPress post editor form. */
function render_saved_lead_notification_form(): void {
	global $post;
	if ( ! $post instanceof \WP_Post || ! can_send_saved_lead_notification( $post ) ) {
		return;
	}
	$version = lead_notification_attempt( $post->ID )['id'] ?? '';
	echo '<form id="pwire-saved-lead-notification" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" hidden>';
	echo '<input type="hidden" name="action" value="' . esc_attr( LEAD_NOTIFICATION_ACTION ) . '">';
	echo '<input type="hidden" name="entry_id" value="' . esc_attr( (string) $post->ID ) . '">';
	echo '<input type="hidden" name="notification_version" value="' . esc_attr( $version ) . '">';
	wp_nonce_field( LEAD_NOTIFICATION_ACTION . '_' . $post->ID );
	echo '</form>';
}

function handle_saved_lead_notification(): void {
	if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
		wp_die( esc_html__( 'POST required.', 'pwire' ), '', [ 'response' => 405 ] );
	}
	$entry_id = isset( $_POST['entry_id'] ) && is_string( $_POST['entry_id'] ) ? absint( $_POST['entry_id'] ) : 0;
	$post     = $entry_id ? get_post( $entry_id ) : null;
	if ( ! $post || ! can_send_saved_lead_notification( $post ) ) {
		wp_die( esc_html__( 'You are not allowed to send this notification.', 'pwire' ), '', [ 'response' => 403 ] );
	}
	check_admin_referer( LEAD_NOTIFICATION_ACTION . '_' . $entry_id );

	$version = isset( $_POST['notification_version'] ) && is_string( $_POST['notification_version'] )
		? wp_unslash( $_POST['notification_version'] ) : null;
	$result = $version === null ? 'stale' : send_saved_lead_notification( $entry_id, $version );
	$url = add_query_arg( [ 'post' => $entry_id, 'action' => 'edit', 'qform_notification' => $result ], admin_url( 'post.php' ) );
	wp_safe_redirect( $url );
	exit;
}

/** A manual send supplies the version from the entry screen. Automatic sends omit it. */
function send_saved_lead_notification( int $entry_id, ?string $manual_version = null ): string {
	global $wpdb;
	if ( $entry_id <= 0 ) {
		return 'unavailable';
	}
	$lock = 'pwire_qfn_' . substr( hash( 'sha256', DB_NAME . '|' . $wpdb->posts . '|' . $entry_id ), 0, 48 );
	if ( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) !== '1' ) {
		return 'busy';
	}

	try {
		wp_cache_delete( $entry_id, 'posts' );
		wp_cache_delete( $entry_id, 'post_meta' );
		$post = get_post( $entry_id );
		if ( ! $post || $post->post_type !== 'pwire_qform_entry' || $post->post_status !== 'pwire_lead' ) {
			return 'unavailable';
		}
		$attempt = lead_notification_attempt( $entry_id );
		if ( $manual_version !== null ) {
			if ( ! hash_equals( $attempt['id'] ?? '', $manual_version ) ) {
				return 'stale';
			}
		} elseif ( lead_notification_was_sent( $entry_id ) || ( $attempt['status'] ?? '' ) === 'sending' ) {
			return 'skipped';
		}

		[ $order ] = get_submission_field_config_parts();
		$field_keys = array_unique( array_merge( array_keys( get_entry_field_labels( $entry_id ) ), $order ) );
		$fields = [];
		foreach ( $field_keys as $key ) {
			if ( is_string( $key ) && metadata_exists( 'post', $entry_id, 'pwire_' . $key ) ) {
				$value = get_post_meta( $entry_id, 'pwire_' . $key, true );
				if ( is_string( $value ) ) {
					$fields[ $key ] = $value;
				}
			}
		}
		$client = [];
		foreach ( [ 'ip_remote' => 'ip_remote', 'ip_cf' => 'ip_cf', 'ua' => 'user_agent', 'referer' => 'referer', 'origin' => 'origin' ] as $key => $meta ) {
			$client[ $key ] = (string) get_post_meta( $entry_id, 'pwire_' . $meta, true );
		}
		$source_id = absint( get_post_meta( $entry_id, 'pwire_source_post', true ) );

		// Persist the attempt before contacting the mailer. A duplicate click carries an older version.
		$claim = [ 'id' => wp_generate_uuid4(), 'status' => 'sending' ];
		if ( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock ) ) !== '1'
			|| ! update_post_meta( $entry_id, LEAD_NOTIFICATION_ATTEMPT, $claim ) ) {
			return 'busy';
		}
		try {
			$sent = send_notification_email( $fields, $client, $entry_id, $source_id, true );
		} catch ( \Throwable $error ) {
			return 'unconfirmed';
		}
		$attempt = array_replace( $claim, [ 'status' => $sent ? 'sent' : 'failed' ] );
		update_post_meta( $entry_id, LEAD_NOTIFICATION_ATTEMPT, $attempt, $claim );
		return $sent ? 'sent' : 'failed';
	} finally {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}
