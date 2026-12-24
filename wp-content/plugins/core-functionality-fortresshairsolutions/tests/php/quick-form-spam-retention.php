<?php
/** Local WordPress integration test. Deletion is scoped to fixtures created by this run. */
use PWire\NativeBlocks\QuickForm\Blocklist as B;
use PWire\NativeBlocks\QuickForm\SpamRetention as R;

if ( wp_get_environment_type() !== 'local' ) {
	throw new RuntimeException( 'Requires a Local site.' );
}

require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';

$count = 0;
$check = static function ( $result, string $message ) use ( &$count ): void {
	if ( ! $result ) {
		throw new RuntimeException( $message );
	}
	++$count;
};
$cleanup_before = wp_next_scheduled( R\CRON_HOOK );
$sync_before = wp_next_scheduled( B\CRON_HOOK );
$simulated = [ 'enabled' => false, 'reasons' => [ 'content_blocked', 'honeypot', 'invalid_reason' ] ];
$policy = static function () use ( &$simulated ) { return $simulated; };

$original_user = wp_get_current_user();
$GLOBALS['current_user'] = new WP_User();
$GLOBALS['current_user']->ID = PHP_INT_MAX;
$GLOBALS['current_user']->allcaps = [
	'edit_posts'           => true,
	'edit_others_posts'    => true,
	'edit_published_posts' => true,
	'publish_posts'        => true,
];
$block_mail = static function () {
	throw new RuntimeException( 'Spam retention fixtures attempted to send mail.' );
};
$ids = [];
$now = time();
$fixture = static function ( int $age, ?string $reason, string $status = 'spam', string $type = 'pwire_qform_entry' ) use ( &$ids, $now ): int {
	$timestamp = $now - $age;
	$id = wp_insert_post( [
		'post_type'     => $type,
		'post_status'   => $status,
		'post_title'    => 'Quick Form retention fixture',
		'post_date'     => wp_date( 'Y-m-d H:i:s', $timestamp ),
		'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $timestamp ),
	], true );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( 'Could not create fixture.' );
	}
	$ids[] = $id;
	if ( $reason !== null ) {
		add_post_meta( $id, 'pwire_reason', $reason );
	}
	return $id;
};
$scope = static function ( WP_Query $query ) use ( &$ids ): void {
	if ( $query->get( 'pwire_quick_form_retention', null ) !== null ) {
		$query->set( 'post__in', $ids ?: [ 0 ] );
	}
};
$protect_existing = static function ( $result, WP_Post $post ) use ( &$ids ) {
	if ( ! in_array( (int) $post->ID, $ids, true ) ) {
		throw new RuntimeException( 'Test attempted to delete an entry outside its fixture scope.' );
	}
	return $result;
};
add_action( 'pre_get_posts', $scope, PHP_INT_MAX );
add_filter( 'pre_delete_post', $protect_existing, 1, 2 );
add_filter( 'pre_option_' . R\OPTION, $policy );
add_filter( 'pre_wp_mail', $block_mail );

try {
	$check( R\retention_days() === 90, 'Expected default retention of 90 days.' );
	$check( R\save_settings( true, [ 'invalid_reason' ] ) === 'reasons_required', 'Enabling without a valid reason was not rejected.' );
	$check( R\settings() === [ 'enabled' => false, 'reasons' => [ 'content_blocked', 'honeypot' ] ], 'Existing cleanup preferences changed.' );
	ob_start();
	R\render_settings();
	$checkboxes = new WP_HTML_Tag_Processor( ob_get_clean() );
	$manual_checkbox = false;
	while ( $checkboxes->next_tag( 'INPUT' ) ) {
		if ( $checkboxes->get_attribute( 'name' ) === 'reasons[]' && $checkboxes->get_attribute( 'value' ) === R\MANUAL_REASON ) {
			$manual_checkbox = $checkboxes->get_attribute( 'checked' ) === null;
		}
	}
	$check( $manual_checkbox && R\reason_choices()[ R\MANUAL_REASON ] === 'Manually marked as spam', 'Expected a separate, unchecked manual cleanup choice.' );

	$old = $fixture( 91 * DAY_IN_SECONDS, 'content_blocked' );
	$unclassified = $fixture( 91 * DAY_IN_SECONDS, null );
	$unselected = $fixture( 91 * DAY_IN_SECONDS, 'honeypot' );
	$boundary = $fixture( 90 * DAY_IN_SECONDS, 'content_blocked' );
	$recent = $fixture( 45 * DAY_IN_SECONDS, 'content_blocked' );
	$lead = $fixture( 91 * DAY_IN_SECONDS, 'content_blocked', 'pwire_lead' );
	$other_type = $fixture( 91 * DAY_IN_SECONDS, 'content_blocked', 'spam', 'post' );
	$conflicting = $fixture( 91 * DAY_IN_SECONDS, 'content_blocked' );
	add_post_meta( $conflicting, 'pwire_reason', 'honeypot' );
	$changing = $fixture( 91 * DAY_IN_SECONDS, 'content_blocked' );

	$check( R\run_cleanup( $now ) === 0 && get_post( $old ), 'Disabled cleanup did not preserve old spam.' );
	$simulated = [ 'enabled' => true, 'reasons' => [ 'content_blocked' ] ];

	$check( ! R\is_eligible( get_post( $lead ), gmdate( 'Y-m-d H:i:s', $now ), [ 'content_blocked' ] ), 'A lead passed the final deletion check.' );
	$change_status = static function ( $result, WP_Post $post ) use ( $changing ) {
		if ( (int) $post->ID === $changing ) {
			$post->post_status = 'pwire_lead';
		}
		return $result;
	};
	add_filter( 'pre_delete_post', $change_status, 5, 2 );
	$check( R\run_cleanup( $now ) === 1 && ! get_post( $old ), 'The 90-day cleanup did not delete exactly its eligible old fixture.' );
	foreach ( [ $unclassified, $unselected, $boundary, $recent, $lead, $other_type, $conflicting, $changing ] as $retained ) {
		$check( get_post( $retained ), 'Cleanup touched an ineligible or changed fixture.' );
	}

	$override = static fn () => 30;
	add_filter( 'pwire_quick_form_spam_retention_days', $override );
	$check( R\run_cleanup( $now ) === 2 && ! get_post( $recent ) && ! get_post( $boundary ), 'A 30-day override did not change the cutoff.' );
	remove_filter( 'pwire_quick_form_spam_retention_days', $override );

	$simulated['reasons'] = [ R\NO_REASON ];
	$invalid_override = static fn () => 0;
	add_filter( 'pwire_quick_form_spam_retention_days', $invalid_override );
	$check( R\retention_days() === null && R\run_cleanup( $now ) === 0 && get_post( $unclassified ), 'An invalid override did not pause deletion.' );
	remove_filter( 'pwire_quick_form_spam_retention_days', $invalid_override );
	$check( R\run_cleanup( $now ) === 1 && ! get_post( $unclassified ) && get_post( $unselected ), 'Selecting no recorded reason did not restrict cleanup to that group.' );

	$check( ! metadata_exists( 'post', $unselected, R\MANUAL_SPAM_AT ), 'Automatic spam was classified as manual.' );
	$editor = $fixture( 120 * DAY_IN_SECONDS, 'content_blocked', 'pwire_lead' );
	$quick = $fixture( 120 * DAY_IN_SECONDS, null, 'pwire_archived' );
	$bulk = $fixture( DAY_IN_SECONDS, null, 'pwire_lead' );
	$legacy = $fixture( 120 * DAY_IN_SECONDS, '' );
	$invalid_mark = $fixture( 120 * DAY_IN_SECONDS, 'content_blocked' );
	add_post_meta( $invalid_mark, R\MANUAL_SPAM_AT, 'invalid' );
	edit_post( [ 'post_ID' => $editor, 'post_status' => 'spam', 'save' => 'Update' ] );

	// Run the Quick Edit AJAX save and discard its rendered list row.
	$previous_post = $_POST;
	$previous_request = $_REQUEST;
	$ajax_finished = new RuntimeException( 'Quick Edit response completed.' );
	$die_handler = static fn () => static function ( $message ) use ( $ajax_finished ): void {
		if ( $message === '' ) {
			throw $ajax_finished;
		}
		throw new RuntimeException( 'Quick Edit AJAX rejected the fixture.' );
	};
	$_POST = [
		'post_ID'      => $quick,
		'post_type'    => 'pwire_qform_entry',
		'_status'      => 'spam',
		'_inline_edit' => wp_create_nonce( 'inlineeditnonce' ),
		'screen'       => 'edit-pwire_qform_entry',
		'post_view'    => 'list',
	];
	$_REQUEST = $_POST;
	add_filter( 'wp_die_handler', $die_handler );
	ob_start();
	try {
		wp_ajax_inline_save();
	} catch ( RuntimeException $error ) {
		if ( $error !== $ajax_finished ) {
			throw $error;
		}
	} finally {
		ob_end_clean();
		remove_filter( 'wp_die_handler', $die_handler );
		$_POST = $previous_post;
		$_REQUEST = $previous_request;
	}

	$bulk_result = bulk_edit_posts( [ 'post_type' => 'pwire_qform_entry', 'post' => [ $bulk, $legacy ], '_status' => 'spam' ] );
	$check( count( $bulk_result['updated'] ) === 2, 'Bulk Edit did not update both fixtures.' );
	foreach ( [ $editor, $quick, $bulk ] as $id ) {
		$marked_at = (int) get_post_meta( $id, R\MANUAL_SPAM_AT, true );
		$check( get_post_status( $id ) === 'spam' && $marked_at >= $now && $marked_at <= time(), 'A moderation path missed the manual spam timestamp.' );
	}
	$check( ! metadata_exists( 'post', $legacy, R\MANUAL_SPAM_AT ), 'Bulk Edit inferred a manual move for an existing legacy Spam entry.' );
	$check( get_post_meta( $editor, 'pwire_reason', true ) === 'content_blocked', 'Manual moderation overwrote the original automatic reason.' );
	$cutoff = $now - 90 * DAY_IN_SECONDS;
	update_post_meta( $editor, R\MANUAL_SPAM_AT, $cutoff - 1 );
	update_post_meta( $quick, R\MANUAL_SPAM_AT, $cutoff );
	update_post_meta( $bulk, R\MANUAL_SPAM_AT, $cutoff - 1 );
	edit_post( [ 'post_ID' => $editor, 'post_status' => 'spam', 'post_title' => 'Edited retention fixture' ] );
	$check( (int) get_post_meta( $editor, R\MANUAL_SPAM_AT, true ) === $cutoff - 1, 'An ordinary Spam edit reset the retention clock.' );

	$simulated['reasons'] = [ 'content_blocked', R\NO_REASON ];
	$check( R\run_cleanup( $now ) === 1 && ! get_post( $legacy ) && get_post( $editor ) && get_post( $bulk ), 'Manual entries fell back to their automatic or legacy category.' );

	// Change a candidate just before deletion so only the final fresh eligibility check can save it.
	$remark_during_cleanup = static function ( $result, WP_Post $post ) use ( $editor ) {
		if ( (int) $post->ID === $editor ) {
			wp_update_post( [ 'ID' => $editor, 'post_status' => 'pwire_archived' ] );
			wp_update_post( [ 'ID' => $editor, 'post_status' => 'spam' ] );
		}
		return $result;
	};
	$simulated['reasons'] = [ R\MANUAL_REASON, 'content_blocked', 'honeypot', R\NO_REASON ];
	add_filter( 'pre_delete_post', $remark_during_cleanup, 5, 2 );
	try {
		$check( R\run_cleanup( $now ) === 2 && ! get_post( $bulk ) && ! get_post( $unselected )
			&& get_post( $quick ) && get_post( $editor ), 'Mixed cleanup missed eligible fixtures or deleted a boundary or re-marked fixture.' );
		$check( get_post( $invalid_mark ) && ! R\is_eligible( get_post( $invalid_mark ), gmdate( 'Y-m-d H:i:s', $cutoff ), $simulated['reasons'] ), 'Invalid manual metadata fell back to the automatic reason.' );
	} finally {
		remove_filter( 'pre_delete_post', $remark_during_cleanup, 5 );
	}
	$remarked_at = (int) get_post_meta( $editor, R\MANUAL_SPAM_AT, true );
	$check( $remarked_at >= $now && $remarked_at <= time()
		&& get_post_meta( $editor, 'pwire_reason', true ) === 'content_blocked', 'Re-marking did not start a fresh window and preserve the reason.' );
	$simulated['reasons'] = [ R\MANUAL_REASON ];
	$check( R\run_cleanup( $now + 1 ) === 1 && ! get_post( $quick ) && get_post( $editor ), 'Manual spam did not become eligible one second after the boundary.' );
	$check( R\run_cleanup( $remarked_at + 90 * DAY_IN_SECONDS ) === 0 && get_post( $editor )
		&& R\run_cleanup( $remarked_at + 90 * DAY_IN_SECONDS + 1 ) === 1 && ! get_post( $editor ), 'Re-marked entry used the wrong cutoff.' );


	$unselected = $fixture( 91 * DAY_IN_SECONDS, 'honeypot' );
	$simulated['reasons'] = [ 'timing_fast', 'domain_blocked', R\MANUAL_REASON ];
	$second_type = $fixture( 91 * DAY_IN_SECONDS, 'domain_blocked' );
	for ( $i = 0; $i <= R\BATCH_SIZE; ++$i ) {
		$id = $fixture( 91 * DAY_IN_SECONDS, 'timing_fast' );
		if ( $i % 2 === 0 ) {
			add_post_meta( $id, R\MANUAL_SPAM_AT, $cutoff - 1 );
		}
	}
	$check( R\run_cleanup( $now ) === R\BATCH_SIZE + 2 && ! get_post( $second_type ) && get_post( $unselected ), 'The worker did not process the selected reasons across mixed batches.' );

	$scheduled = null;
	$capture = static function ( $pre, object $event ) use ( &$scheduled ) {
		if ( $event->hook !== R\CRON_HOOK ) {
			return $pre;
		}
		$scheduled = $event;
		return true; // Keep this test from persisting an enabled cleanup event.
	};
	// Simulate an isolated cron array so schedule tests never reschedule live Local events.
	$cron_filter = static fn () => [ 'version' => 2 ];
	add_filter( 'pre_option_cron', $cron_filter );
	add_filter( 'pre_schedule_event', $capture, 10, 2 );
	$check( R\reconcile_schedule() && $scheduled->schedule === 'daily'
		&& wp_date( 'H:i', $scheduled->timestamp ) === '04:30', 'Cleanup was not scheduled at 4:30 a.m. in the site time zone.' );
	$initial = $scheduled->timestamp;
	$check( wp_reschedule_event( $initial, 'daily', R\CRON_HOOK, [], true ) === true
		&& $scheduled->timestamp > $initial && wp_date( 'H:i', $scheduled->timestamp ) === '04:30', 'WP-Cron did not preserve the local 4:30 a.m. time.' );
	$simulated['enabled'] = false;
	$check( R\reconcile_schedule() && ! wp_next_scheduled( R\CRON_HOOK ), 'Turning cleanup off did not reconcile the isolated schedule.' );
	remove_filter( 'pre_option_cron', $cron_filter );
	$check( wp_next_scheduled( R\CRON_HOOK ) === $cleanup_before && wp_next_scheduled( B\CRON_HOOK ) === $sync_before, 'A test changed a persisted schedule.' );
	$check( ! B\owns_sync_lock(), 'Cleanup did not release its advisory lock.' );
	printf( "Quick Form spam cleanup: %d assertions passed.\n", $count );
} finally {
	remove_action( 'pre_get_posts', $scope, PHP_INT_MAX );
	remove_filter( 'pre_delete_post', $protect_existing, 1 );
	remove_filter( 'pre_option_' . R\OPTION, $policy );
	remove_filter( 'pre_wp_mail', $block_mail );
	if ( isset( $cron_filter, $capture ) ) {
		remove_filter( 'pre_option_cron', $cron_filter );
		remove_filter( 'pre_schedule_event', $capture, 10 );
	}
	if ( isset( $change_status ) ) {
		remove_filter( 'pre_delete_post', $change_status, 5 );
	}
	foreach ( $ids as $id ) {
		if ( get_post( $id ) ) {
			wp_delete_post( $id, true );
		}
	}
	$GLOBALS['current_user'] = $original_user;
}
