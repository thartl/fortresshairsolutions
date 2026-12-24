<?php
declare( strict_types=1 );

namespace PWire\NativeBlocks\QuickForm;

use PWire\NativeBlocks\QuickForm\Blocklist;
use PWire\NativeBlocks\QuickForm\SpamRetention;
use WP_Error;
use WP_REST_Request;

// Phase 0: load canonical field registry + merge helpers (side-effect-free).
require_once __DIR__ . '/fields-config.php';
require_once __DIR__ . '/email-blocks.php';
require_once __DIR__ . '/recovered-notification.php';

// Loading the modules only registers callbacks. Rule storage is read on demand.
if ( PHP_VERSION_ID >= 80200 && function_exists( 'wp_set_option_autoload' ) && ! is_multisite() ) {
	require_once __DIR__ . '/blocklist-updater.php';
	require_once __DIR__ . '/blocklist-matcher.php';
	Blocklist\register_sync_hook();
	require_once __DIR__ . '/spam-retention.php';
	SpamRetention\register_hooks();
	if ( is_admin() ) {
		require_once __DIR__ . '/blocklist-admin.php';
		Blocklist\register_admin_hooks();
	}
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once __DIR__ . '/blocklist-cli.php';
		\WP_CLI::add_command( 'pwire quick-form blocklist analyze', __NAMESPACE__ . '\Blocklist\analyze_entries' );
	}
}

const QUICK_FORM_EMAIL_MAX_BYTES = 254;
const QUICK_FORM_MESSAGE_MAX_BYTES = 16384;
const PWIRE_QUICK_FORM_DEFAULT_CONFIRMATION = 'Thank you! We’ll be in touch soon.';

add_action( 'init', __NAMESPACE__ . '\register_cpt' );
add_action( 'transition_post_status', __NAMESPACE__ . '\notify_on_spam_recovery', 10, 3 );
add_action( 'rest_api_init', __NAMESPACE__ . '\register_rest_routes' );

// Expose registry to the block editor (no behavior change yet).
add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\expose_registry_to_editor' );

add_action( 'admin_post_nopriv_pwire_quick_form_submit', __NAMESPACE__ . '\handle_admin_post' );
add_action( 'admin_post_pwire_quick_form_submit', __NAMESPACE__ . '\handle_admin_post' );

if ( is_admin() ) {
	add_action( 'admin_post_' . LEAD_NOTIFICATION_ACTION, __NAMESPACE__ . '\handle_saved_lead_notification' );
	add_action( 'admin_footer-post.php', __NAMESPACE__ . '\render_saved_lead_notification_form' );
	add_filter( 'manage_edit-pwire_qform_entry_sortable_columns', __NAMESPACE__ . '\add_sortable_entry_columns' );
	add_filter( 'posts_orderby', __NAMESPACE__ . '\sort_entry_spam_status', 10, 2 );
	add_action( 'add_meta_boxes_pwire_qform_entry', __NAMESPACE__ . '\register_entry_metaboxes' );
	add_filter( 'manage_pwire_qform_entry_posts_columns', __NAMESPACE__ . '\add_entry_columns' );
	add_action( 'manage_pwire_qform_entry_posts_custom_column', __NAMESPACE__ . '\render_entry_column', 10, 2 );
	add_action( 'admin_head', __NAMESPACE__ . '\add_entry_admin_styles' );
	add_action( 'pre_get_posts', __NAMESPACE__ . '\include_spam_in_admin_queries' );
	add_filter( 'views_edit-pwire_qform_entry', __NAMESPACE__ . '\adjust_entry_list_views' );
	add_filter( 'quick_edit_statuses', __NAMESPACE__ . '\filter_entry_quick_edit_statuses', 10, 4 );
	add_filter( 'wp_insert_post_data', __NAMESPACE__ . '\normalize_entry_post_status', 10, 2 );
}

function expose_registry_to_editor(): void {
	$registry = get_quick_form_field_registry();

	$payload = [
		'registry' => $registry,
	];

	$handle = 'pwire-quick-form-editor-script';

	$js = 'window.PWIRE_QUICK_FORM = window.PWIRE_QUICK_FORM || {};';
	$js .= 'window.PWIRE_QUICK_FORM.data = window.PWIRE_QUICK_FORM.data || {};';
	$js .= 'window.PWIRE_QUICK_FORM.data = ' . wp_json_encode( $payload ) . ';';

	wp_add_inline_script( $handle, $js, 'before' );
}

function register_cpt(): void {

	register_post_type( 'pwire_qform_entry', [
		'labels'       => [
			'name'          => 'Form Entries',
			'singular_name' => 'Form Entry',
		],
		'capabilities' => [ 'create_posts' => 'do_not_allow' ],
		'map_meta_cap' => true,
		'public'       => false,
		'show_ui'      => true,
		'show_in_menu' => true,
		'menu_icon'    => 'dashicons-feedback',
		'supports'     => [ 'title' ],
	] );

	register_post_status( 'pwire_lead', [
		'label'                     => _x( 'Lead', 'post' ),
		'public'                    => false,
		'internal'                  => false,
		'show_in_admin_all_list'    => true,
		'show_in_admin_status_list' => true,
		'label_count'               => _n_noop( 'Leads <span class="count">(%s)</span>', 'Leads <span class="count">(%s)</span>' ),
	] );

	register_post_status( 'spam', [
		'label'                     => _x( 'Spam', 'post' ),
		'public'                    => false,
		'internal'                  => false,
		'show_in_admin_all_list'    => true,
		'show_in_admin_status_list' => true,
		'label_count'               => _n_noop( 'Spam <span class="count">(%s)</span>', 'Spam <span class="count">(%s)</span>' ),
	] );

	register_post_status( 'pwire_archived', [
		'label'                     => _x( 'Archived', 'post', 'pwire' ),
		'public'                    => false,
		'internal'                  => false,
		'show_in_admin_all_list'    => true,
		'show_in_admin_status_list' => true,
		'label_count'               => _n_noop( 'Archived <span class="count">(%s)</span>', 'Archived <span class="count">(%s)</span>', 'pwire' ),
	] );
}

function register_entry_metaboxes(): void {
	add_meta_box(
		'submitdiv',
		__( 'Entry status', 'pwire' ),
		__NAMESPACE__ . '\render_entry_status_metabox',
		'pwire_qform_entry',
		'side',
		'high'
	);

	add_meta_box(
		'pwire_qform_entry_details',
		'Submission Details',
		__NAMESPACE__ . '\render_entry_metabox',
		'pwire_qform_entry',
		'normal',
		'high'
	);
}

function entry_status_options(): array {
	return [
		'pwire_lead'     => __( 'Lead', 'pwire' ),
		'spam'           => __( 'Spam', 'pwire' ),
		'pwire_archived' => __( 'Archived', 'pwire' ),
	];
}

function render_entry_status_metabox( \WP_Post $post ): void {
	?>
	<div class="submitbox" id="submitpost">
		<div id="minor-publishing">
			<div class="misc-pub-section">
				<label for="post_status"><?php esc_html_e( 'Status', 'pwire' ); ?></label>
				<select name="post_status" id="post_status">
					<?php foreach ( entry_status_options() as $status => $label ) : ?>
						<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $post->post_status, $status ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="misc-pub-section">
				<?php
				printf(
					/* translators: 1: Submission date, 2: Submission time. */
					esc_html__( 'Submitted %1$s at %2$s', 'pwire' ),
					esc_html( get_the_date( '', $post ) ),
					esc_html( get_the_time( '', $post ) )
				);
				?>
			</div>
		</div>
		<div id="major-publishing-actions">
			<?php if ( current_user_can( 'delete_post', $post->ID ) ) : ?>
				<div id="delete-action">
					<a class="submitdelete deletion" href="<?php echo esc_url( get_delete_post_link( $post->ID ) ); ?>">
						<?php echo EMPTY_TRASH_DAYS ? esc_html__( 'Move to Trash' ) : esc_html__( 'Delete permanently' ); ?>
					</a>
				</div>
			<?php endif; ?>
			<div id="publishing-action">
				<span class="spinner"></span>
				<?php
				// WordPress replaces the selected status when the submit button is named 'publish'.
				submit_button( __( 'Update' ), 'primary large', 'save', false, [ 'id' => 'publish' ] );
				?>
			</div>
			<div class="clear"></div>
		</div>
	</div>
	<?php
}

function spam_reason_labels(): array {
	return [
		'email_blocked' => 'Email address blocked',
		'domain_blocked' => 'Email domain blocked',
		'content_blocked' => 'Content blocklist match',
		'honeypot'      => 'Honeypot field filled',
		'no_delta'      => 'Missing timing delta',
		'invalid_delta' => 'Invalid timing delta',
		'timing_fast'   => 'Submitted too quickly',
		'timing_slow'   => 'Submitted after timing window',
		'throttle'      => 'Rate limited (throttle)',
	];
}

function get_entry_field_labels( int $entry_id ): array {
	$labels = get_post_meta( $entry_id, 'pwire_quick_form_field_labels', true );
	$labels = is_string( $labels ) ? json_decode( $labels, true ) : $labels;
	return is_array( $labels ) ? $labels : [];
}

function render_entry_metabox( \WP_Post $post ): void {

	$fields = get_entry_field_labels( $post->ID );

	$client_meta = [
		'spam_status' => 'Spam Status',
		'reason'      => 'Spam Reason',
		'hp_value'    => 'Honeypot value',
		'delta_ms'    => 'Load to submit delta (seconds)',
		'ip_cf'       => 'CF-Connecting-IP',
		'ip_remote'   => 'REMOTE_ADDR',
		'referer'     => 'Referer',
		'origin'      => 'Origin',
		'user_agent'  => 'User Agent',
	];

	$spam_reason_labels = spam_reason_labels();

	$timing_state_labels = [
		'missing'  => 'No delta recorded',
		'invalid'  => 'Invalid delta',
		'too-fast' => 'Delta below minimum threshold',
		'too-slow' => 'Delta above maximum threshold',
		'ok'       => 'Valid timing delta',
	];

	echo '<table class="widefat striped" style="margin-block:1rem;">';
	echo '<tbody>';

	foreach ( $fields as $key => $label ) {
		if ( ! metadata_exists( 'post', $post->ID, 'pwire_' . $key ) ) {
			// Not stored => field was inactive when submitted.
			continue;
		}
		$value          = get_post_meta( $post->ID, 'pwire_' . $key, true );
		$value = is_string( $value ) ? $value : '';

		echo '<tr>';
		echo '<th scope="row" style="width:180px;">' . esc_html( $label ) . '</th>';
		echo '<td>' . wpautop( esc_html( $value ) ) . '</td>';
		echo '</tr>';
	}

	echo '</tbody>';
	echo '</table>';

	$source_post_id = get_post_meta( $post->ID, 'pwire_source_post', true );
	$source_post_id = is_numeric( $source_post_id ) ? (int) $source_post_id : 0;

	echo '<h3 style="margin-block: 2rem 0.75rem;">' . esc_html__( 'Sent from', 'pwire' ) . '</h3>';

	if ( $source_post_id > 0 ) {
		$front_url = get_permalink( $source_post_id );
		$front_url = is_string( $front_url ) ? $front_url : '';
		$title     = get_the_title( $source_post_id );
		$title     = is_string( $title ) && $title !== '' ? $title : ( 'Post #' . $source_post_id );

		if ( $front_url ) {
			echo '<p><a href="' . esc_url( $front_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $title ) . '</a></p>';
		} else {
			echo '<p>' . esc_html( $title ) . '</p>';
		}
	} else {
		echo '<p>—</p>';
	}

	$sent_to = get_post_meta( $post->ID, 'pwire_notification_sent_to', true );
	$sent_to = is_string( $sent_to ) ? $sent_to : '';
	$sent_to = preg_replace( '/\s*,\s*/', ', ', trim( $sent_to ) );

	echo '<h3 style="margin-block: 2rem 0.75rem;">' . esc_html__( 'Sent to', 'pwire' ) . '</h3>';
	echo '<p>' . esc_html( $sent_to !== '' ? $sent_to : '—' ) . '</p>';
	render_saved_lead_notification( $post );

	echo '<hr style="margin-block:4rem 1rem;" />';

	echo '<h3>' . esc_html__( 'Client Metadata', 'pwire' ) . '</h3>';
	echo '<table class="widefat striped">';
	echo '<tbody>';

	foreach ( $client_meta as $key => $label ) {

		$value = get_post_meta( $post->ID, 'pwire_' . $key, true );
		$value = is_string( $value ) ? $value : '';

		if ( $key === 'hp_value' && $value === '' ) {
			continue;
		}

		if ( $key === 'reason' ) {
			if ( $value === '' ) {
				continue;
			}

			$reason_key = strtolower( trim( $value ) );
			$value      = $spam_reason_labels[ $reason_key ] ?? $value;
		}

		if ( $key === 'delta_ms' ) {
			if ( $value === '' ) {
				$value = 'No delta recorded';
			} elseif ( ctype_digit( $value ) ) {
				$value = (float) $value / 1000;
			} else {
				$delta_key = strtolower( trim( $value ) );
				$value     = $timing_state_labels[ $delta_key ] ?? 'Invalid delta recorded';
			}
		}

		echo '<tr>';
		echo '<th scope="row" style="width:180px;">' . esc_html( $label ) . '</th>';
		echo '<td>' . esc_html( $value ) . '</td>';
		echo '</tr>';
	}

	echo '</tbody>';
	echo '</table>';

	echo '<h3>Form Block Metadata</h3>';
	echo '<table class="widefat striped">';
	echo '<tbody>';

	$source_block_uid = get_post_meta( $post->ID, 'pwire_source_block', true );
	$source_block_uid = is_string( $source_block_uid ) ? trim( $source_block_uid ) : '';

	if ( $source_block_uid !== '' ) {
		echo '<tr>';
		echo '<th scope="row" style="width:180px;">Block UID:</th>';
		echo '<td>' . esc_html( $source_block_uid ) . '</td>';
		echo '</tr>';
	}

	echo '</tbody>';
	echo '</table>';
	$match = describe_blocklist_match( $post->ID );
	if ( $match !== '' ) {
		echo '<p><strong>Community blocklist</strong><br>' . esc_html( $match ) . '</p>';
		echo '<p>Rule version <code>' . esc_html( (string) get_post_meta( $post->ID, 'pwire_blocklist_version', true ) ) . '</code></p>';
	}
}

function describe_blocklist_match( int $post_id ): string {
	if ( ! get_post_meta( $post_id, 'pwire_blocklist_matched', true ) ) {
		return '';
	}
	$mode = get_post_meta( $post_id, 'pwire_blocklist_mode', true );
	return sprintf(
		'%s (%s, %s) — %s',
		$mode === 'detect' ? 'Detected only' : 'Blocklist matched',
		get_post_meta( $post_id, 'pwire_blocklist_field', true ),
		get_post_meta( $post_id, 'pwire_blocklist_source', true ),
		get_post_meta( $post_id, 'pwire_blocklist_match', true )
	);
}

function add_entry_columns( array $columns ): array {
	$new = [];

	$admin_fields  = [];
	$show_spam_col = true;

	if ( function_exists( __NAMESPACE__ . '\get_quick_form_field_registry' ) ) {
		$reg   = get_quick_form_field_registry();
		$order = isset( $reg['order'] ) && is_array( $reg['order'] ) ? $reg['order'] : [];
		$defs  = isset( $reg['fields'] ) && is_array( $reg['fields'] ) ? $reg['fields'] : [];

		$show_spam_col = isset( $reg['adminSpamColumn'] ) ? (bool) $reg['adminSpamColumn'] : true;

		foreach ( $order as $field_key ) {
			if ( ! is_string( $field_key ) || $field_key === '' ) {
				continue;
			}

			$def = isset( $defs[ $field_key ] ) && is_array( $defs[ $field_key ] ) ? $defs[ $field_key ] : [];

			$show = isset( $def['adminColumn'] ) ? (bool) $def['adminColumn'] : false;
			if ( ! $show ) {
				continue;
			}

			$label = isset( $def['label'] ) && is_string( $def['label'] ) && $def['label'] !== ''
				? $def['label']
				: $field_key;
			$label = trim( wp_strip_all_tags( $label ) );
			$label = $label !== '' ? $label : $field_key;

			$admin_fields[ $field_key ] = $label;
		}
	}

	foreach ( $columns as $key => $label ) {
		$new[ $key ] = $label;

		if ( $key === 'title' ) {
			foreach ( $admin_fields as $field_key => $field_label ) {
				$new[ 'pwire_' . $field_key ] = __( (string) $field_label, 'pwire' );
			}

			if ( $show_spam_col ) {
				$new['pwire_spam_status'] = __( 'Spam Status', 'pwire' );
			}
		}
	}

	return $new;
}

function add_sortable_entry_columns( array $columns ): array {
	$columns['pwire_spam_status'] = 'pwire_spam_status';
	return $columns;
}

function sort_entry_spam_status( string $orderby, \WP_Query $query ): string {
	if ( ! $query->is_main_query() || $query->get( 'orderby' ) !== 'pwire_spam_status'
		|| get_current_screen()?->id !== 'edit-pwire_qform_entry' ) {
		return $orderby;
	}

	global $wpdb;
	$order = strtoupper( (string) $query->get( 'order' ) ) === 'DESC' ? 'DESC' : 'ASC';

	// Scalar lookups preserve entries with no status metadata and avoid duplicate list rows.
	$status = "COALESCE(NULLIF((SELECT meta_value FROM {$wpdb->postmeta}
		WHERE post_id = {$wpdb->posts}.ID AND meta_key = 'pwire_spam_status' ORDER BY meta_id LIMIT 1), ''), 'OK')";
	$detected = "EXISTS (SELECT 1 FROM {$wpdb->postmeta}
		WHERE post_id = {$wpdb->posts}.ID AND meta_key = 'pwire_blocklist_mode' AND meta_value = 'detect')";
	return "$status $order, $detected $order, {$wpdb->posts}.post_date DESC, {$wpdb->posts}.ID DESC";
}

function render_entry_column( string $column, int $post_id ): void {

	// Registry-driven rendering for dynamic pwire_{field} columns.
	if ( strpos( $column, 'pwire_' ) === 0 && $column !== 'pwire_spam_status' ) {
		$field_key = substr( $column, 6 ); // remove "pwire_"
		$field_key = is_string( $field_key ) ? $field_key : '';

		$allowed = false;

		if ( $field_key !== '' && function_exists( __NAMESPACE__ . '\get_quick_form_field_registry' ) ) {
			$reg  = get_quick_form_field_registry();
			$defs = isset( $reg['fields'] ) && is_array( $reg['fields'] ) ? $reg['fields'] : [];

			$def     = isset( $defs[ $field_key ] ) && is_array( $defs[ $field_key ] ) ? $defs[ $field_key ] : [];
			$allowed = isset( $def['adminColumn'] ) ? (bool) $def['adminColumn'] : false;
		} else {
			// Hard fallback allowlist to preserve current behavior if registry is unavailable.
			$allowed = in_array( $field_key, [ 'email', 'city', 'phone', 'message' ], true );
		}

		if ( ! $allowed ) {
			return;
		}

		$value = get_post_meta( $post_id, $column, true );
		$value = is_string( $value ) ? $value : '';

		if ( $value === '' ) {
			return;
		}

		if ( $field_key === 'message' ) {
			echo esc_html( wp_trim_words( $value, 15 ) );

			return;
		}

		echo esc_html( $value );

		return;
	}

	switch ( $column ) {
		case 'pwire_spam_status':
			$show_spam_col = true;

			if ( function_exists( __NAMESPACE__ . '\get_quick_form_field_registry' ) ) {
				$reg           = get_quick_form_field_registry();
				$show_spam_col = isset( $reg['adminSpamColumn'] ) ? (bool) $reg['adminSpamColumn'] : true;
			}

			if ( ! $show_spam_col ) {
				return;
			}

			$status = get_post_meta( $post_id, 'pwire_spam_status', true );
			if ( $status ) {
				echo esc_html( (string) $status );
			} else {
				echo 'OK';
			}
			$match = describe_blocklist_match( $post_id );
			if ( $match !== '' ) {
				echo '<br><small>' . esc_html( $match ) . '</small>';
			}
			break;
	}
}

function add_entry_admin_styles(): void {
	$screen = get_current_screen();
	if ( ! $screen || $screen->post_type !== 'pwire_qform_entry' ) {
		return;
	}

	$css = "
	table.wp-list-table .status-spam .row-title {
		color: #c05a00;
	}
	";

	printf( '<style>%s</style>', $css );
}

function include_spam_in_admin_queries( \WP_Query $query ): void {
	if ( ! is_admin() || ! $query->is_main_query() ) {
		return;
	}

	$screen = get_current_screen();
	if ( ! $screen || $screen->post_type !== 'pwire_qform_entry' ) {
		return;
	}

	// Entries are system records, not author-owned content.
	$query->set( 'author', '' );
	if ( isset( $query->query_vars['author'] ) ) {
		unset( $query->query_vars['author'] );
	}
	unset( $_GET['author'], $_REQUEST['author'] );

	$status = $query->get( 'post_status' );
	$all_posts = isset( $_REQUEST['all_posts'] ) && (string) $_REQUEST['all_posts'] !== '';

	if ( $all_posts || $status === 'any' ) {
		$statuses = array_values( get_post_stati( [ 'show_in_admin_all_list' => true ], 'names' ) );
		if ( ! in_array( 'spam', $statuses, true ) ) {
			$statuses[] = 'spam';
		}
		if ( ! in_array( 'pwire_lead', $statuses, true ) ) {
			$statuses[] = 'pwire_lead';
		}
		$query->set( 'post_status', $statuses );
		return;
	}

	if ( ! $status ) {
		$query->set( 'post_status', 'pwire_lead' );
		$_GET['post_status']     = 'pwire_lead';
		$_REQUEST['post_status'] = 'pwire_lead';
		return;
	}
}

function adjust_entry_list_views( array $views ): array {
	unset( $views['mine'] );

	if ( ! isset( $views['all'] ) || ! is_string( $views['all'] ) || $views['all'] === '' ) {
		return $views;
	}

	$views['all'] = preg_replace_callback(
		'/href=(["\'])([^"\']+)\1/',
		static function ( array $m ): string {
			$url = add_query_arg( 'all_posts', '1', html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' ) );
			return 'href="' . esc_url( $url ) . '"';
		},
		$views['all'],
		1
	);

	return $views;
}

function filter_entry_quick_edit_statuses( array $statuses, string $post_type, bool $bulk, bool $can_publish ): array {
	unset( $can_publish );

	if ( $post_type !== 'pwire_qform_entry' ) {
		return $statuses;
	}

	$filtered = [];
	if ( $bulk ) {
		$filtered['-1'] = __( '&mdash; No Change &mdash;' );
	}

	return $filtered + entry_status_options();
}

function normalize_entry_post_status( array $data, array $postarr ): array {
	unset( $postarr );

	$post_type = isset( $data['post_type'] ) && is_string( $data['post_type'] ) ? $data['post_type'] : '';
	if ( $post_type !== 'pwire_qform_entry' ) {
		return $data;
	}

	$status = isset( $data['post_status'] ) && is_string( $data['post_status'] ) ? $data['post_status'] : '';
	if ( $status === '' ) {
		return $data;
	}

	if ( in_array( $status, [ 'publish', 'future', 'private', 'pending', 'draft' ], true ) ) {
		$data['post_status'] = 'pwire_lead';
	}

	return $data;
}

function register_rest_routes(): void {

	register_rest_route( 'pwire/v1', '/quick-form/submit', [
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => __NAMESPACE__ . '\handle_rest_submit',
	] );
}

function handle_rest_submit( WP_REST_Request $request ) {

	$raw = $request->get_params();
	$raw = is_array( $raw ) ? $raw : [];

	$result = process_submission( $raw );

	$status = $result['success'] ? 200 : 400;

	$response = rest_ensure_response( [
		'success' => $result['success'],
		'message' => $result['message'],
		'errors'  => $result['errors'],
		'is_spam' => $result['is_spam'],
	] );

	$response->set_status( $status );

	return $response;
}

function handle_admin_post(): void {

	$raw = wp_unslash( $_POST );
	$raw = is_array( $raw ) ? $raw : [];

	$result = process_submission( $raw );

	$return_success = isset( $raw['pwire_return_success'] ) && is_string( $raw['pwire_return_success'] )
		? esc_url_raw( $raw['pwire_return_success'] )
		: '';

	$return_error = isset( $raw['pwire_return_error'] ) && is_string( $raw['pwire_return_error'] )
		? esc_url_raw( $raw['pwire_return_error'] )
		: '';

	$return_fallback = isset( $raw['pwire_return'] ) && is_string( $raw['pwire_return'] )
		? esc_url_raw( $raw['pwire_return'] )
		: '';

	if ( ! $return_fallback ) {
		$return_fallback = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
	}

	if ( ! $return_fallback ) {
		$return_fallback = home_url( '/' );
	}

	if ( $result['success'] ) {
		$target = $return_success ?: $return_fallback;
		wp_safe_redirect( $target );
		exit;
	}

	$target = $return_error ?: $return_fallback;
	wp_safe_redirect( $target );
	exit;
}

function get_confirmation_message( array $raw ): string {

	$message = isset( $raw['pwire_confirmation_message'] ) && is_string( $raw['pwire_confirmation_message'] )
		? trim( $raw['pwire_confirmation_message'] )
		: '';

	if ( $message === '' ) {
		return PWIRE_QUICK_FORM_DEFAULT_CONFIRMATION;
	}

	return $message;
}

function sanitize_notification_emails( string $raw ): string {
	$emails = array_filter( array_map( 'trim', explode( ',', $raw ) ) );
	$valid  = [];

	foreach ( $emails as $email ) {
		$sanitized = sanitize_email( $email );
		if ( $sanitized && is_email( $sanitized ) ) {
			$valid[] = $sanitized;
		}
	}

	return implode( ',', $valid );
}

function base64url_encode( string $raw ): string {
	return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
}

function base64url_decode( string $raw ) {
	$normalized = strtr( $raw, '-_', '+/' );
	$padding    = strlen( $normalized ) % 4;

	if ( $padding > 0 ) {
		$normalized .= str_repeat( '=', 4 - $padding );
	}

	return base64_decode( $normalized, true );
}

function get_notification_blob_key(): string {
	static $key = null;

	if ( is_string( $key ) && $key !== '' ) {
		return $key;
	}

	$material = (string) wp_salt( 'auth' ) . '|' . (string) wp_salt( 'secure_auth' ) . '|pwire-quick-form-notify-v1';
	$key      = hash( 'sha256', $material, true );

	return is_string( $key ) ? $key : '';
}

function seal_notification_context_blob( string $notify_to, string $uid, int $post_id ): string {
	$notify_to = sanitize_notification_emails( $notify_to );
	$uid       = trim( sanitize_text_field( $uid ) );

	if ( $notify_to === '' || $uid === '' ) {
		return '';
	}

	if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'openssl_decrypt' ) ) {
		return '';
	}

	$key = get_notification_blob_key();
	if ( $key === '' ) {
		return '';
	}

	try {
		$iv = random_bytes( 12 );
	} catch ( \Throwable $e ) {
		return '';
	}

	$payload = [
		'v'        => 1,
		'notifyTo' => $notify_to,
		'uid'      => $uid,
		'postId'   => $post_id,
	];

	$json = wp_json_encode( $payload );
	if ( ! is_string( $json ) || $json === '' ) {
		return '';
	}

	$tag        = '';
	$ciphertext = openssl_encrypt(
		$json,
		'aes-256-gcm',
		$key,
		OPENSSL_RAW_DATA,
		$iv,
		$tag,
		'pwire.quick-form.notify.v1',
		16
	);

	if ( ! is_string( $ciphertext ) || $ciphertext === '' || ! is_string( $tag ) || strlen( $tag ) !== 16 ) {
		return '';
	}

	return 'v1.' . base64url_encode( $iv ) . '.' . base64url_encode( $tag ) . '.' . base64url_encode( $ciphertext );
}

function unseal_notification_context_blob( string $blob, string $uid, int $post_id ): string {
	$blob = trim( $blob );
	$uid  = trim( sanitize_text_field( $uid ) );

	if ( $blob === '' || $uid === '' ) {
		return '';
	}

	if ( ! function_exists( 'openssl_decrypt' ) ) {
		return '';
	}

	$parts = explode( '.', $blob );
	if ( count( $parts ) !== 4 || $parts[0] !== 'v1' ) {
		return '';
	}

	$iv         = base64url_decode( (string) $parts[1] );
	$tag        = base64url_decode( (string) $parts[2] );
	$ciphertext = base64url_decode( (string) $parts[3] );

	if ( ! is_string( $iv ) || ! is_string( $tag ) || ! is_string( $ciphertext ) ) {
		return '';
	}

	if ( strlen( $iv ) !== 12 || strlen( $tag ) !== 16 || $ciphertext === '' ) {
		return '';
	}

	$key = get_notification_blob_key();
	if ( $key === '' ) {
		return '';
	}

	$json = openssl_decrypt(
		$ciphertext,
		'aes-256-gcm',
		$key,
		OPENSSL_RAW_DATA,
		$iv,
		$tag,
		'pwire.quick-form.notify.v1'
	);

	if ( ! is_string( $json ) || $json === '' ) {
		return '';
	}

	$decoded = json_decode( $json, true );
	if ( ! is_array( $decoded ) ) {
		return '';
	}

	$payload_uid = isset( $decoded['uid'] ) && is_string( $decoded['uid'] )
		? trim( sanitize_text_field( $decoded['uid'] ) )
		: '';

	$payload_post_id = isset( $decoded['postId'] ) ? absint( $decoded['postId'] ) : 0;

	if ( $payload_uid === '' || ! hash_equals( $payload_uid, $uid ) || $payload_post_id !== $post_id ) {
		return '';
	}

	$notify_to = isset( $decoded['notifyTo'] ) && is_string( $decoded['notifyTo'] )
		? $decoded['notifyTo']
		: '';

	return sanitize_notification_emails( $notify_to );
}

function find_quick_form_attrs_by_uid( array $blocks, string $uid ): ?array {
	foreach ( $blocks as $block ) {
		$block_name = isset( $block['blockName'] ) && is_string( $block['blockName'] ) ? $block['blockName'] : '';
		$attrs      = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : [];

		if ( $block_name === 'pwire/quick-form' ) {
			$block_uid = isset( $attrs['uid'] ) && is_string( $attrs['uid'] ) ? trim( $attrs['uid'] ) : '';
			if ( $block_uid !== '' && $block_uid === $uid ) {
				return $attrs;
			}
		}

		$inner = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ? $block['innerBlocks'] : [];
		if ( $inner ) {
			$found = find_quick_form_attrs_by_uid( $inner, $uid );
			if ( $found ) {
				return $found;
			}
		}
	}

	return null;
}

function get_quick_form_attrs_from_post( int $post_id, string $uid ): ?array {
	if ( $post_id <= 0 || $uid === '' ) {
		return null;
	}

	$content = get_post_field( 'post_content', $post_id );
	$content = is_string( $content ) ? $content : '';
	if ( $content === '' ) {
		return null;
	}

	$blocks = parse_blocks( $content );

	return find_quick_form_attrs_by_uid( is_array( $blocks ) ? $blocks : [], $uid );
}

function get_notification_emails_from_block( int $post_id, string $uid ): string {
	$attrs = get_quick_form_attrs_from_post( $post_id, $uid );
	if ( ! $attrs ) {
		return '';
	}

	$raw = isset( $attrs['notificationEmails'] ) && is_string( $attrs['notificationEmails'] )
		? $attrs['notificationEmails']
		: '';

	return $raw;
}

function get_submission_fields_config( array $block_attrs ): array {
	$field_overrides = isset( $block_attrs['fields'] ) && is_array( $block_attrs['fields'] )
		? $block_attrs['fields']
		: [];

	return get_effective_quick_form_fields_config( $field_overrides );
}

function process_submission( array $raw ): array {

	$schema = parse_fields_schema( $raw );

	$client = get_client_meta();

	$confirmation_message = get_confirmation_message( $raw );
	$form_instance        = isset( $raw['pwire_form_instance'] ) && is_string( $raw['pwire_form_instance'] )
		? trim( $raw['pwire_form_instance'] )
		: '';

	$post_id = isset( $raw['pwire_post_id'] ) ? absint( $raw['pwire_post_id'] ) : 0;
	$uid     = isset( $raw['pwire_block_uid'] ) && is_string( $raw['pwire_block_uid'] )
		? trim( sanitize_text_field( $raw['pwire_block_uid'] ) )
		: '';

	$block_attrs = [];
	if ( $post_id > 0 && $uid !== '' ) {
		$block_attrs = get_quick_form_attrs_from_post( $post_id, $uid ) ?: [];
	}

	$fields_config = get_submission_fields_config( $block_attrs );

	// A resolved block's email and message settings take precedence over the posted schema.
	if ( $block_attrs ) {
		foreach ( [ 'email', 'message' ] as $field ) {
			if ( isset( $fields_config['fields'][ $field ] ) ) {
				$schema[ $field ] = [
					'enabled'  => $fields_config['fields'][ $field ]['enabled'],
					'required' => $fields_config['fields'][ $field ]['required'],
				];
			}
		}
	}

	$notification_to = '';
	if ( $block_attrs ) {
		$notification_raw = isset( $block_attrs['notificationEmails'] ) && is_string( $block_attrs['notificationEmails'] )
			? $block_attrs['notificationEmails']
			: '';
		$notification_to  = sanitize_notification_emails( $notification_raw );
	}

	if ( $notification_to === '' && isset( $raw['pwire_notification_blob'] ) && is_string( $raw['pwire_notification_blob'] ) ) {
		$notification_to = unseal_notification_context_blob( $raw['pwire_notification_blob'], $uid, $post_id );
	}

	if ( $notification_to === '' && isset( $raw['pwire_notification_to'] ) && is_string( $raw['pwire_notification_to'] ) ) {
		if ( is_user_logged_in() && current_user_can( 'manage_options' ) ) {
			$notification_to = sanitize_notification_emails( $raw['pwire_notification_to'] );
		}
	}

	$clean          = sanitize_fields( $raw, $schema, $fields_config );
	$storage_fields = format_fields_for_submission( $clean, $fields_config );
	$field_labels   = build_field_labels_for_submission( $schema, $fields_config );

	$loaded_at = isset( $raw['pwire_loaded_at'] ) && is_string( $raw['pwire_loaded_at'] )
		? trim( $raw['pwire_loaded_at'] )
		: '';

	$delta_ms = isset( $raw['pwire_delta_ms'] ) && is_string( $raw['pwire_delta_ms'] )
		? trim( $raw['pwire_delta_ms'] )
		: '';

	$email_blocked = is_email_blocked( (string) ( $clean['email'] ?? '' ) );
	$domain_blocked = is_email_domain_blocked( (string) ( $clean['email'] ?? '' ) );
	if ( $email_blocked || $domain_blocked ) {
		maybe_store_entry( [
			'fields'      => $storage_fields,
			'client_meta' => $client,
			'meta'        => [
				'pwire_is_spam'       => 1,
				'pwire_reason'        => $email_blocked ? 'email_blocked' : 'domain_blocked',
				'pwire_spam_status'   => $email_blocked ? 'Email address blocked' : 'Email domain blocked',
				'pwire_delta_ms'      => $delta_ms,
				'pwire_notify_to'     => $notification_to,
				'pwire_source_post'   => $post_id,
				'pwire_source_block'  => $uid,
				'pwire_form_instance' => $form_instance,
				'pwire_quick_form_field_labels'  => $field_labels,
			],
			'post_status' => 'spam',
		] );

		return [
			'success' => true,
			'message' => $confirmation_message,
			'errors'  => [],
			'is_spam' => true,
		];
	}


	$hp = isset( $raw['pwire_hp'] ) && is_string( $raw['pwire_hp'] ) ? trim( $raw['pwire_hp'] ) : '';
	if ( $hp !== '' ) {
		maybe_store_entry( [
			'fields'      => $storage_fields,
			'client_meta' => $client,
			'meta'        => [
				'pwire_is_spam'       => 1,
				'pwire_reason'        => 'honeypot',
				'pwire_spam_status'   => 'Honeypot',
				'pwire_hp_value'      => $hp,
				'pwire_delta_ms'      => $delta_ms,
				'pwire_notify_to'     => $notification_to,
				'pwire_source_post'   => $post_id,
				'pwire_source_block'  => $uid,
				'pwire_form_instance' => $form_instance,
				'pwire_quick_form_field_labels'  => $field_labels,
			],
			'post_status' => 'spam',
		] );

		return [
			'success' => true,
			'message' => $confirmation_message,
			'errors'  => [],
			'is_spam' => true,
		];
	}

	$timing_state = get_timing_state( $delta_ms );

	if ( $timing_state !== 'ok' ) {
		$timing_reason = '';
		$timing_status = '';

		switch ( $timing_state ) {
			case 'missing':
				$timing_reason = 'no_delta';
				$timing_status = 'No delta';
				break;

			case 'invalid':
				$timing_reason = 'invalid_delta';
				$timing_status = 'Invalid delta';
				break;

			case 'too-fast':
				$timing_reason = 'timing_fast';
				$timing_status = 'Fast submission';
				break;

			case 'too-slow':
				$timing_reason = 'timing_slow';
				$timing_status = 'Slow submission';
				break;

			default:
				$timing_reason = 'invalid_delta';
				$timing_status = 'Invalid delta';
				break;
		}

		maybe_store_entry( [
			'fields'      => $storage_fields,
			'client_meta' => $client,
			'meta'        => [
				'pwire_is_spam'       => 1,
				'pwire_reason'        => $timing_reason,
				'pwire_spam_status'   => $timing_status,
				'pwire_delta_ms'      => $delta_ms,
				'pwire_loaded_at'     => $loaded_at,
				'pwire_notify_to'     => $notification_to,
				'pwire_source_post'   => $post_id,
				'pwire_source_block'  => $uid,
				'pwire_form_instance' => $form_instance,
				'pwire_quick_form_field_labels'  => $field_labels,
			],
			'post_status' => 'spam',
		] );

		return [
			'success' => true,
			'message' => $confirmation_message,
			'errors'  => [],
			'is_spam' => true,
		];
	}

	if ( throttle_key( $client ) ) {
		maybe_store_entry( [
			'fields'      => $storage_fields,
			'client_meta' => $client,
			'meta'        => [
				'pwire_is_spam'       => 1,
				'pwire_reason'        => 'throttle',
				'pwire_spam_status'   => 'Throttle',
				'pwire_delta_ms'      => $delta_ms,
				'pwire_notify_to'     => $notification_to,
				'pwire_source_post'   => $post_id,
				'pwire_source_block'  => $uid,
				'pwire_form_instance' => $form_instance,
				'pwire_quick_form_field_labels'  => $field_labels,
			],
			'post_status' => 'spam',
		] );

		return [
			'success' => true,
			'message' => $confirmation_message,
			'errors'  => [],
			'is_spam' => true,
		];
	}

	$errors = validate_fields( $clean, $schema, $fields_config );

	$scan_fields = [];
	foreach ( [ 'email' => QUICK_FORM_EMAIL_MAX_BYTES, 'message' => QUICK_FORM_MESSAGE_MAX_BYTES ] as $field => $limit ) {
		if ( empty( $fields_config['fields'][ $field ]['enabled'] ) || ! isset( $clean[ $field ] ) ) {
			continue;
		}
		$scan_fields[ $field ] = $clean[ $field ];
		if ( ( is_string( $raw[ $field ] ?? null ) && strlen( $raw[ $field ] ) > $limit ) || strlen( $clean[ $field ] ) > $limit ) {
			$errors[ $field ] = $field === 'email' ? 'Please enter a shorter email address.' : 'Please shorten your message and try again.';
		}
	}
	if ( $errors ) {
		return [
			'success' => false,
			'message' => 'Please check the form and try again.',
			'errors'  => $errors,
			'is_spam' => false,
		];
	}

	$blocklist_meta = [];
	$content_blocked = false;
	if ( array_filter( $scan_fields, static fn ( $value ) => $value !== '' )
		&& function_exists( __NAMESPACE__ . '\Blocklist\mode' ) && ( $mode = Blocklist\mode() ) !== 'disabled' ) {
		$hit = $snapshot = null;
		try {
			$snapshot = Blocklist\load_matcher();
			$hit = $snapshot['matcher']->match( $scan_fields );
		} catch ( \Throwable $error ) {
			Blocklist\record_health_failure( 'matcher_error' );
		}
		if ( ! empty( $snapshot['upstream_inconsistent'] ) ) {
			Blocklist\record_health_failure( 'upstream_inconsistent' );
		}
		if ( $hit !== null ) {
			$content_blocked = $mode === 'enforce';
			$blocklist_meta = [
				'pwire_blocklist_matched' => 1,
				'pwire_blocklist_match'   => wp_slash( $hit['term'] ),
				'pwire_blocklist_field'   => $hit['field'],
				'pwire_blocklist_source'  => $hit['source'],
				'pwire_blocklist_mode'    => $mode,
				'pwire_blocklist_version' => $snapshot['version'],
			];
			if ( $content_blocked ) {
				$blocklist_meta['pwire_reason'] = 'content_blocked';
			}
		}
	}
	$entry_id = maybe_store_entry( [
		'fields'      => $storage_fields,
		'client_meta' => $client,
		'meta'        => [
			'pwire_is_spam'                 => (int) $content_blocked,
			'pwire_spam_status'             => $content_blocked ? 'Content blocklist match' : 'OK',
			'pwire_delta_ms'                => $delta_ms,
			'pwire_notify_to'               => $notification_to,
			'pwire_source_post'             => $post_id,
			'pwire_source_block'            => $uid,
			'pwire_form_instance'           => $form_instance,
			'pwire_quick_form_field_labels' => $field_labels,
		] + $blocklist_meta,
		'post_status' => $content_blocked ? 'spam' : 'pwire_lead',
	] );

	if ( $content_blocked ) {
		return [
			'success' => true,
			'message' => $confirmation_message,
			'errors'  => [],
			'is_spam' => true,
		];
	}

	$email_ok = send_notification_email( $storage_fields, $client, $entry_id, $post_id );

	if ( ! $email_ok ) {
		return [
			'success' => false,
			'message' => 'Submission saved, but email could not be sent. Please try again later.',
			'errors'  => [ 'form' => 'Submission saved, but email could not be sent. Please try again later.' ],
			'is_spam' => false,
		];
	}

	return [
		'success' => true,
		'message' => $confirmation_message,
		'errors'  => [],
		'is_spam' => false,
	];
}

/**
 * @return array{0: string[], 1: array<string,array>}
 */
function get_submission_field_config_parts( array $fields_config = [] ): array {
	$order = isset( $fields_config['order'] ) && is_array( $fields_config['order'] ) ? $fields_config['order'] : [];
	$defs  = isset( $fields_config['fields'] ) && is_array( $fields_config['fields'] ) ? $fields_config['fields'] : [];

	if ( ( ! $order || ! $defs ) && function_exists( __NAMESPACE__ . '\get_quick_form_field_registry' ) ) {
		$reg   = get_quick_form_field_registry();
		$order = isset( $reg['order'] ) && is_array( $reg['order'] ) ? $reg['order'] : [];
		$defs  = isset( $reg['fields'] ) && is_array( $reg['fields'] ) ? $reg['fields'] : [];
	}

	// Layout controls are not part of the submission allowlist.
	$defs  = array_filter( $defs, static fn( $def ) => ( $def['type'] ?? '' ) !== 'step-break' );
	$order = array_values( array_filter( $order, static fn( $key ) => isset( $defs[ $key ] ) ) );
	return [ $order, $defs ];
}

/**
 * Build a map of active field slugs to labels for the current submission.
 *
 * @param array $schema Enabled/required schema decoded from the submitted form.
 *
 * @return array<string,string>
 */
function build_field_labels_for_submission( array $schema, array $fields_config = [] ): array {
	$labels = [];

	[ $order, $defs ] = get_submission_field_config_parts( $fields_config );

	foreach ( $order as $key ) {
		if ( ! is_string( $key ) || $key === '' ) {
			continue;
		}

		$schema_enabled = ! isset( $schema[ $key ]['enabled'] ) || (bool) $schema[ $key ]['enabled'];
		if ( ! $schema_enabled ) {
			continue;
		}

		$def   = isset( $defs[ $key ] ) && is_array( $defs[ $key ] ) ? $defs[ $key ] : [];
		$label = isset( $def['label'] ) && is_string( $def['label'] ) && $def['label'] !== '' ? $def['label'] : $key;
		$label = trim( wp_strip_all_tags( $label ) );
		$label = $label !== '' ? $label : $key;

		$labels[ $key ] = $label;
	}

	// Fallback: use schema keys if registry is unavailable.
	if ( ! $labels && $schema ) {
		foreach ( $schema as $key => $cfg ) {
			if ( isset( $cfg['enabled'] ) && ! $cfg['enabled'] ) {
				continue;
			}
			$labels[ $key ] = $key;
		}
	}

	return $labels;
}

function parse_fields_schema( array $raw ): array {

	// Registry-driven defaults (canonical allowlist of field keys).
	$defaults = [];

	if ( function_exists( __NAMESPACE__ . '\get_quick_form_field_registry' ) ) {
		$reg   = get_quick_form_field_registry();
		$order = isset( $reg['order'] ) && is_array( $reg['order'] ) ? $reg['order'] : [];
		$defs  = isset( $reg['fields'] ) && is_array( $reg['fields'] ) ? $reg['fields'] : [];

		foreach ( $order as $key ) {
			if ( ! is_string( $key ) || $key === '' ) {
				continue;
			}
			$def = isset( $defs[ $key ] ) && is_array( $defs[ $key ] ) ? $defs[ $key ] : [];
			if ( ( $def['type'] ?? '' ) === 'step-break' ) {
				continue;
			}

			$defaults[ $key ] = [
				'enabled'  => array_key_exists( 'enabled', $def ) ? (bool) $def['enabled'] : true,
				'required' => array_key_exists( 'required', $def ) ? (bool) $def['required'] : false,
			];
		}
	}

	$b64 = isset( $raw['pwire_fields_config'] ) && is_string( $raw['pwire_fields_config'] )
		? trim( $raw['pwire_fields_config'] )
		: '';

	if ( ! $b64 ) {
		return $defaults;
	}

	$json = base64_decode( $b64, true );
	if ( ! is_string( $json ) || $json === '' ) {
		return $defaults;
	}

	$decoded = json_decode( $json, true );
	if ( ! is_array( $decoded ) ) {
		return $defaults;
	}

	$schema = [];

	// Only accept allowlisted keys from defaults (drop unknowns).
	foreach ( $defaults as $key => $cfg ) {
		$in = isset( $decoded[ $key ] ) && is_array( $decoded[ $key ] ) ? $decoded[ $key ] : [];

		$schema[ $key ] = [
			'enabled'  => array_key_exists( 'enabled', $in ) ? (bool) $in['enabled'] : (bool) $cfg['enabled'],
			'required' => array_key_exists( 'required', $in ) ? (bool) $in['required'] : (bool) $cfg['required'],
		];
	}

	return $schema;
}

function is_checked_quick_form_checkbox_value( $value ): bool {
	if ( is_bool( $value ) ) {
		return $value;
	}

	if ( is_numeric( $value ) ) {
		return (string) $value === '1';
	}

	if ( ! is_string( $value ) ) {
		return false;
	}

	$normalized = strtolower( trim( $value ) );

	return in_array( $normalized, [ '1', 'true', 'on', 'yes', 'checked' ], true );
}

function normalize_quick_form_postal_code_value( string $value ): string {
	$compact = preg_replace( '/\s+/', '', trim( $value ) );
	$compact = is_string( $compact ) ? strtoupper( $compact ) : '';

	if ( ! preg_match( '/^[ABCEGHJ-NPRSTVXY][0-9][ABCEGHJ-NPRSTV-Z][0-9][ABCEGHJ-NPRSTV-Z][0-9]$/', $compact ) ) {
		return '';
	}

	return substr( $compact, 0, 3 ) . ' ' . substr( $compact, 3 );
}

function get_quick_form_currency_symbol( array $def ): string {
	$symbol = isset( $def['currencySymbol'] ) && is_string( $def['currencySymbol'] )
		? trim( wp_strip_all_tags( $def['currencySymbol'] ) )
		: '$';

	return $symbol !== '' ? $symbol : '$';
}

function parse_quick_form_number_value( string $value, array $def ): array {
	$mode     = get_quick_form_number_mode( $def );
	$decimals = get_quick_form_number_decimals( $def );
	$value    = trim( $value );

	if ( $value === '' ) {
		return [ 'valid' => false, 'number' => 0.0, 'normalized' => '' ];
	}

	if ( $mode === 'integer' ) {
		if ( ! preg_match( '/^-?\d+$/', $value ) ) {
			return [ 'valid' => false, 'number' => 0.0, 'normalized' => '' ];
		}

		$number = (int) $value;

		return [
			'valid'      => true,
			'number'     => (float) $number,
			'normalized' => (string) $number,
		];
	}

	$pattern = '/^-?(?:\d+(?:\.\d{0,' . (string) $decimals . '})?|\.\d{1,' . (string) $decimals . '})$/';
	if ( $decimals < 1 || ! preg_match( $pattern, $value ) ) {
		return [ 'valid' => false, 'number' => 0.0, 'normalized' => '' ];
	}

	$number = (float) $value;

	return [
		'valid'      => true,
		'number'     => $number,
		'normalized' => number_format( $number, $decimals, '.', '' ),
	];
}

function parse_quick_form_currency_value( string $value, array $def ): array {
	$mode     = get_quick_form_number_mode( $def );
	$decimals = get_quick_form_number_decimals( $def );
	$symbol   = get_quick_form_currency_symbol( $def );
	$value    = trim( html_entity_decode( $value, ENT_QUOTES, get_bloginfo( 'charset' ) ) );

	if ( $value === '' ) {
		return [ 'valid' => false, 'number' => 0.0, 'normalized' => '' ];
	}

	$value = str_replace( [ $symbol, '$', ',' ], '', $value );
	$value = preg_replace( '/\s+/', '', $value );
	$value = is_string( $value ) ? $value : '';

	if ( $mode === 'integer' ) {
		if ( ! preg_match( '/^-?\d+(?:\.\d*)?$/D', $value, $matches ) ) {
			return [ 'valid' => false, 'number' => 0.0, 'normalized' => '' ];
		}

		$number = (int) (float) $matches[0];

		return [
			'valid'      => true,
			'number'     => (float) $number,
			'normalized' => (string) $number,
		];
	}

	$pattern = '/^-?(?:\d+(?:\.\d{0,' . (string) $decimals . '})?|\.\d{1,' . (string) $decimals . '})$/';
	if ( $decimals < 1 || ! preg_match( $pattern, $value ) ) {
		return [ 'valid' => false, 'number' => 0.0, 'normalized' => '' ];
	}

	$number = (float) $value;

	return [
		'valid'      => true,
		'number'     => $number,
		'normalized' => number_format( $number, $decimals, '.', '' ),
	];
}

function get_quick_form_number_bounds_error( float $number, array $def ): string {
	if ( array_key_exists( 'min', $def ) && is_numeric( $def['min'] ) && $number < (float) $def['min'] ) {
		return 'Please enter a value greater than or equal to ' . rtrim( rtrim( sprintf( '%.2F', (float) $def['min'] ), '0' ), '.' ) . '.';
	}

	if ( array_key_exists( 'max', $def ) && is_numeric( $def['max'] ) && $number > (float) $def['max'] ) {
		return 'Please enter a value less than or equal to ' . rtrim( rtrim( sprintf( '%.2F', (float) $def['max'] ), '0' ), '.' ) . '.';
	}

	return '';
}

function format_quick_form_currency_value( float $number, array $def ): string {
	$decimals = get_quick_form_number_decimals( $def );
	$symbol   = get_quick_form_currency_symbol( $def );
	$negative = $number < 0 ? '-' : '';
	$amount   = number_format( abs( $number ), $decimals, '.', ',' );

	return $negative . $symbol . $amount;
}

function sanitize_fields( array $raw, array $schema, array $fields_config = [] ): array {

	$clean = [];

	// Registry-driven sanitize (canonical allowlist + canonical types).
	[ $order, $defs ] = get_submission_field_config_parts( $fields_config );

	foreach ( $order as $key ) {
		if ( ! is_string( $key ) || $key === '' ) {
			continue;
		}

		$cfg = isset( $schema[ $key ] ) && is_array( $schema[ $key ] ) ? $schema[ $key ] : [];
		if ( isset( $cfg['enabled'] ) && ! $cfg['enabled'] ) {
			continue;
		}

		$def  = isset( $defs[ $key ] ) && is_array( $defs[ $key ] ) ? $defs[ $key ] : [];
		$type = isset( $def['type'] ) && is_string( $def['type'] ) ? $def['type'] : 'text';

		$raw_value = $raw[ $key ] ?? '';
		$val       = is_scalar( $raw_value ) ? (string) $raw_value : '';

		switch ( $type ) {
			case 'checkbox':
				$clean[ $key ] = is_checked_quick_form_checkbox_value( $raw_value ) ? 'Checked' : 'Unchecked';
				break;

			case 'email':
				$clean[ $key ] = sanitize_email( $val );
				break;

			case 'textarea':
				$clean[ $key ] = sanitize_textarea_field( $val );
				break;

			case 'select':
			case 'tel':
			case 'text':
			default:
				$clean[ $key ] = sanitize_text_field( $val );
				break;
		}
	}

	return $clean;
}

function format_fields_for_submission( array $clean, array $fields_config = [] ): array {
	$formatted = $clean;

	[ $order, $defs ] = get_submission_field_config_parts( $fields_config );

	foreach ( $order as $key ) {
		if ( ! is_string( $key ) || $key === '' || ! array_key_exists( $key, $formatted ) ) {
			continue;
		}

		$def  = isset( $defs[ $key ] ) && is_array( $defs[ $key ] ) ? $defs[ $key ] : [];
		$type = isset( $def['type'] ) && is_string( $def['type'] ) ? $def['type'] : 'text';
		$validation = get_quick_form_field_validation( $def );

		$value = trim( (string) $formatted[ $key ] );
		if ( $value === '' ) {
			continue;
		}

		if ( $type === 'select' ) {
			$options = isset( $def['options'] ) && is_array( $def['options'] ) ? $def['options'] : [];
			foreach ( $options as $option ) {
				if ( ! is_array( $option ) ) {
					continue;
				}

				$option_value = isset( $option['value'] ) && is_string( $option['value'] ) ? $option['value'] : '';
				if ( $option_value === '' || $option_value !== $value ) {
					continue;
				}

				$option_label = isset( $option['label'] ) && is_string( $option['label'] ) ? $option['label'] : $option_value;
				$option_label = trim( wp_strip_all_tags( $option_label ) );

				$formatted[ $key ] = $option_label !== '' ? $option_label : $option_value;
				break;
			}

			continue;
		}

		if ( $validation === 'postal_code' ) {
			$postal_code = normalize_quick_form_postal_code_value( $value );
			if ( $postal_code !== '' ) {
				$formatted[ $key ] = $postal_code;
			}

			continue;
		}

		if ( $validation === 'number' ) {
			$parsed = parse_quick_form_number_value( $value, $def );
			if ( ! empty( $parsed['valid'] ) ) {
				$formatted[ $key ] = (string) $parsed['normalized'];
			}

			continue;
		}

		if ( $validation === 'currency' ) {
			$parsed = parse_quick_form_currency_value( $value, $def );
			if ( ! empty( $parsed['valid'] ) ) {
				$formatted[ $key ] = format_quick_form_currency_value( (float) $parsed['number'], $def );
			}
		}
	}

	return $formatted;
}

function validate_fields( array $clean, array $schema, array $fields_config = [] ): array {

	$errors = [];
	$field_types           = [];
	$field_defs            = [];
	$field_validations     = [];
	$select_allowed_values = [];

	[ $order, $defs ] = get_submission_field_config_parts( $fields_config );

	foreach ( $order as $field_key ) {
		if ( ! is_string( $field_key ) || $field_key === '' ) {
			continue;
		}

		$def  = isset( $defs[ $field_key ] ) && is_array( $defs[ $field_key ] ) ? $defs[ $field_key ] : [];
		$type = isset( $def['type'] ) && is_string( $def['type'] ) ? $def['type'] : 'text';

		$field_types[ $field_key ] = $type;
		$field_defs[ $field_key ] = $def;
		$field_validations[ $field_key ] = get_quick_form_field_validation( $def );

		if ( $type === 'select' ) {
			$select_allowed_values[ $field_key ] = [];
			$options                             = isset( $def['options'] ) && is_array( $def['options'] ) ? $def['options'] : [];

			foreach ( $options as $option ) {
				if ( ! is_array( $option ) ) {
					continue;
				}

				$option_value = isset( $option['value'] ) && is_string( $option['value'] ) ? $option['value'] : '';
				if ( $option_value !== '' ) {
					$select_allowed_values[ $field_key ][] = $option_value;
				}
			}
		}
	}

	foreach ( $schema as $key => $cfg ) {
		$enabled  = isset( $cfg['enabled'] ) ? (bool) $cfg['enabled'] : true;
		$required = isset( $cfg['required'] ) ? (bool) $cfg['required'] : false;
		$type     = isset( $field_types[ $key ] ) ? (string) $field_types[ $key ] : 'text';
		$def      = isset( $field_defs[ $key ] ) && is_array( $field_defs[ $key ] ) ? $field_defs[ $key ] : [];
		$validation = isset( $field_validations[ $key ] ) ? (string) $field_validations[ $key ] : '';

		if ( ! $enabled ) {
			continue;
		}

		$value = isset( $clean[ $key ] ) ? trim( (string) $clean[ $key ] ) : '';

		if ( $type === 'checkbox' ) {
			$is_checked = $value === 'Checked';
			if ( $required && ! $is_checked ) {
				$errors[ $key ] = 'This field is required.';
			}
			continue;
		}

		if ( $required && $value === '' ) {
			$errors[ $key ] = 'This field is required.';
			continue;
		}

		if ( $validation === 'email' && $value !== '' && ! is_email( $value ) ) {
			$errors[ $key ] = 'Please enter a valid email address.';
			continue;
		}

		if ( $type === 'select' && $value !== '' ) {
			$allowed_values = isset( $select_allowed_values[ $key ] ) ? $select_allowed_values[ $key ] : [];
			if ( ! in_array( $value, $allowed_values, true ) ) {
				$errors[ $key ] = 'Please select a valid option.';
			}
			continue;
		}

		if ( $validation === 'tel' && $value !== '' ) {
			$digits = preg_replace( '/\D+/', '', $value );
			if ( is_string( $digits ) && strlen( $digits ) < 7 ) {
				$errors[ $key ] = 'Please enter a valid phone number.';
			}
			continue;
		}

		if ( $validation === 'postal_code' && $value !== '' ) {
			if ( normalize_quick_form_postal_code_value( $value ) === '' ) {
				$errors[ $key ] = 'Please enter a valid Canadian postal code.';
			}
			continue;
		}

		if ( $validation === 'number' && $value !== '' ) {
			$parsed = parse_quick_form_number_value( $value, $def );
			if ( empty( $parsed['valid'] ) ) {
				$errors[ $key ] = get_quick_form_number_mode( $def ) === 'integer'
					? 'Please enter a whole number.'
					: 'Please enter a valid number.';
				continue;
			}

			$bounds_error = get_quick_form_number_bounds_error( (float) $parsed['number'], $def );
			if ( $bounds_error !== '' ) {
				$errors[ $key ] = $bounds_error;
			}
			continue;
		}

		if ( $validation === 'currency' && $value !== '' ) {
			$parsed = parse_quick_form_currency_value( $value, $def );
			if ( empty( $parsed['valid'] ) ) {
				$errors[ $key ] = 'Please enter a valid amount.';
				continue;
			}

			$bounds_error = get_quick_form_number_bounds_error( (float) $parsed['number'], $def );
			if ( $bounds_error !== '' ) {
				$errors[ $key ] = $bounds_error;
			}
		}
	}

	return $errors;
}

function get_timing_state( string $delta_ms ): string {

	if ( $delta_ms === '' ) {
		return 'missing';
	}

	if ( ! ctype_digit( $delta_ms ) ) {
		return 'invalid';
	}

	$delta = (int) $delta_ms;

	$min_ms = 4000;
	$max_ms = 30 * DAY_IN_SECONDS * 1000;

	if ( $delta < $min_ms ) {
		return 'too-fast';
	}

	if ( $delta > $max_ms ) {
		return 'too-slow';
	}

	return 'ok';
}

function throttle_key( array $client ): bool {

	$ip = $client['ip_cf'] ?: $client['ip_remote'];
	$ua = $client['ua'];

	if ( ! $ip ) {
		return false;
	}

	$key = 'pwire_sf_' . md5( $ip . '|' . $ua );

	$window = 20;
	$window = (int) apply_filters( 'pwire_quick_form_throttle_window', $window );

	if ( get_transient( $key ) ) {
		return true;
	}

	set_transient( $key, 1, $window );

	return false;
}

function get_client_meta(): array {

	$ip_remote = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	$ip_cf     = isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) : '';
	$ua        = isset( $_SERVER['HTTP_USER_AGENT'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	$referer   = isset( $_SERVER['HTTP_REFERER'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
	$origin    = isset( $_SERVER['HTTP_ORIGIN'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';

	return [
		'ip_remote' => $ip_remote,
		'ip_cf'     => $ip_cf,
		'ua'        => $ua,
		'referer'   => $referer,
		'origin'    => $origin,
	];
}

function maybe_store_entry( array $payload ): int {

	if ( ! post_type_exists( 'pwire_qform_entry' ) ) {
		return 0;
	}

	$fields = isset( $payload['fields'] ) && is_array( $payload['fields'] ) ? $payload['fields'] : [];
	$client = isset( $payload['client_meta'] ) && is_array( $payload['client_meta'] ) ? $payload['client_meta'] : [];
	$meta   = isset( $payload['meta'] ) && is_array( $payload['meta'] ) ? $payload['meta'] : [];
	$status = isset( $payload['post_status'] ) && is_string( $payload['post_status'] ) ? $payload['post_status'] : 'pwire_lead';
	$status = $status ?: 'publish';

	$name  = isset( $fields['name'] ) ? sanitize_text_field( (string) $fields['name'] ) : '';
	$title = $name !== '' ? $name : 'Quick Form Entry — ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC';

	$post_id = wp_insert_post( [
		'post_type'   => 'pwire_qform_entry',
		'post_status' => $status,
		'post_author' => 0,
		'post_title'  => $title,
	], true );

	if ( $post_id instanceof WP_Error ) {
		return 0;
	}

	foreach ( $fields as $k => $v ) {
		update_post_meta( (int) $post_id, 'pwire_' . $k, (string) $v );
	}

	update_post_meta( (int) $post_id, 'pwire_ip_remote', (string) ( $client['ip_remote'] ?? '' ) );
	update_post_meta( (int) $post_id, 'pwire_ip_cf', (string) ( $client['ip_cf'] ?? '' ) );
	update_post_meta( (int) $post_id, 'pwire_user_agent', (string) ( $client['ua'] ?? '' ) );
	update_post_meta( (int) $post_id, 'pwire_referer', (string) ( $client['referer'] ?? '' ) );
	update_post_meta( (int) $post_id, 'pwire_origin', (string) ( $client['origin'] ?? '' ) );

	foreach ( $meta as $k => $v ) {
		update_post_meta( (int) $post_id, (string) $k, $v );
	}

	return (int) $post_id;
}

function send_notification_email( array $fields, array $client, int $entry_id, int $source_post_id = 0, bool $reviewed_lead = false ): bool {

	$notify_raw = get_post_meta( $entry_id, 'pwire_notify_to', true );
	$notify_raw = is_string( $notify_raw ) ? $notify_raw : '';
	$notify_raw = sanitize_notification_emails( $notify_raw );

	$to = $notify_raw;

	if ( $to === '' ) {
		$admin_email = (string) get_option( 'admin_email' );
		$admin_email = sanitize_email( $admin_email );
		$to          = ( $admin_email && is_email( $admin_email ) ) ? $admin_email : '';
	}

	if ( $to === '' ) {
		return false;
	}

	$to = (string) apply_filters( 'pwire_quick_form_notification_to', $to, $fields, $client, $entry_id );

	// Re-sanitize after filters in case something unsafe/invalid gets injected.
	$to = sanitize_notification_emails( (string) $to );

	if ( $to === '' ) {
		return false;
	}

	$spam_status = get_post_meta( $entry_id, 'pwire_spam_status', true );
	$is_spam     = ! $reviewed_lead && $spam_status && $spam_status !== 'OK';

	$subject = 'New Quick Form submission';
	if ( $is_spam ) {
		$subject .= ' - likely spam';
	}
	$subject = (string) apply_filters( 'pwire_quick_form_notification_subject', $subject, $fields, $client, $entry_id );

	$reply_to = isset( $fields['email'] ) && is_email( (string) $fields['email'] ) ? (string) $fields['email'] : '';

	$headers = [];
	if ( $reply_to ) {
		$headers[] = 'Reply-To: ' . $reply_to;
	}
	$headers[] = 'Content-Type: text/html; charset=UTF-8';

	$rows = [];

	$stored_labels = get_entry_field_labels( $entry_id );

	if ( $stored_labels ) {
		foreach ( $stored_labels as $key => $label ) {
			if ( ! is_string( $key ) || ! array_key_exists( $key, $fields ) ) {
				continue;
			}

			$label = is_string( $label ) ? trim( wp_strip_all_tags( $label ) ) : '';
			$label = $label !== '' ? $label : $key;

			$rows[ $label ] = (string) $fields[ $key ];
		}
	}

	if ( ! $rows && function_exists( __NAMESPACE__ . '\get_quick_form_field_registry' ) ) {
		$reg   = get_quick_form_field_registry();
		$order = isset( $reg['order'] ) && is_array( $reg['order'] ) ? $reg['order'] : [];
		$defs  = isset( $reg['fields'] ) && is_array( $reg['fields'] ) ? $reg['fields'] : [];

		foreach ( $order as $key ) {
			if ( ! array_key_exists( $key, $fields ) ) {
				continue;
			}
			$val   = (string) $fields[ $key ];
			$def   = isset( $defs[ $key ] ) && is_array( $defs[ $key ] ) ? $defs[ $key ] : [];
			$label = isset( $def['label'] ) && is_string( $def['label'] ) && $def['label'] !== '' ? $def['label'] : $key;
			$label = trim( wp_strip_all_tags( $label ) );
			$label = $label !== '' ? $label : $key;

			$rows[ $label ] = $val;
		}
	}

	// Fallback: include any remaining fields (even empty) not already added.
	if ( ! $rows ) {
		foreach ( $fields as $k => $v ) {
			$rows[ $k ] = (string) $v;
		}
	}

	$body = '<div>';
	$body .= '<h2>New submission</h2>';
	if ( $is_spam ) {
		$body .= '<h3 style="color:#c02b0a;margin:0 0 12px 0;">Likely spam</h3>';
	}
	$body .= '<table cellpadding="6" cellspacing="0" border="0">';

	foreach ( $rows as $label => $value ) {
		$body .= '<tr>';
		$body .= '<td style="vertical-align:top;"><strong>' . esc_html( $label ) . '</strong></td>';
		$body .= '<td style="vertical-align:top;">' . nl2br( esc_html( $value ) ) . '</td>';
		$body .= '</tr>';
	}

	$body .= '</table>';

	$body .= '<hr style="border:none;border-top:1px solid #c5c5c5;height:1px;margin:24px 0 0 0;" />';
	$body .= '<div style="height:42px;line-height:42px;font-size:42px;">&nbsp;</div>';

	$body .= '<h3 style="margin:0 0 8px 0;">Sent from</h3>';
	if ( $source_post_id > 0 ) {
		$front_url = get_permalink( $source_post_id );
		$front_url = is_string( $front_url ) ? $front_url : '';
		$title     = get_the_title( $source_post_id );
		$title     = is_string( $title ) && $title !== '' ? $title : ( 'Post #' . $source_post_id );

		if ( $front_url ) {
			$body .= '<p style="margin:0 0 16px 0;"><a href="' . esc_url( $front_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $title ) . '</a></p>';
		} else {
			$body .= '<p style="margin:0 0 16px 0;">' . esc_html( $title ) . '</p>';
		}
	} else {
		$body .= '<p>—</p>';
	}

//	$sent_to = preg_replace( '/\s*,\s*/', ', ', trim( $to ) );
//
//	$body .= '<h3 style="margin:32px 0 8px 0;">Sent to</h3>';
//	$body .= '<p style="margin:0 0 16px 0;">' . esc_html( $sent_to ) . '</p>';

	$body .= '</div>';

	$sent = (bool) wp_mail( $to, $subject, $body, $headers );
	if ( $entry_id > 0 && $sent ) {
		// Store who we intended to notify on the Entry post.
		update_post_meta( $entry_id, 'pwire_notification_sent_to', $to );
		update_post_meta( $entry_id, LEAD_NOTIFICATION_SENT_AT, time() );
	}
	return $sent;
}
