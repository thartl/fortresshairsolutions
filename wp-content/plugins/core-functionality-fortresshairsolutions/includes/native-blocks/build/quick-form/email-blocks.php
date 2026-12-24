<?php
/**
 * Site-wide Quick Form email address blocks. Existing entries are never reclassified.
 */
declare( strict_types=1 );

namespace PWire\NativeBlocks\QuickForm;

use PWire\NativeBlocks\QuickForm\Blocklist;
use PWire\NativeBlocks\QuickForm\SpamRetention;

const EMAIL_BLOCKS_OPTION = 'pwire_quick_form_blocked_emails';
const DOMAIN_BLOCKS_OPTION = 'pwire_quick_form_blocked_domains';

add_action( 'admin_menu', __NAMESPACE__ . '\\register_email_blocks_page' );
add_action( 'admin_post_pwire_qform_email_block', __NAMESPACE__ . '\\handle_email_block_action' );
add_filter( 'post_row_actions', __NAMESPACE__ . '\\email_block_row_action', 10, 2 );
add_action( 'add_meta_boxes_pwire_qform_entry', __NAMESPACE__ . '\\register_email_block_metabox' );

function normalize_blocked_email( string $email ): string {
	$email = strtolower( trim( $email ) );
	return is_email( $email ) ? $email : '';
}

function get_blocked_emails(): array {
	$value = get_option( EMAIL_BLOCKS_OPTION, [] );
	return is_array( $value ) ? array_values( array_unique( array_filter( array_map(
		static fn( $email ) => is_string( $email ) ? normalize_blocked_email( $email ) : '',
		$value
	) ) ) ) : [];
}

function is_email_blocked( string $email ): bool {
	$email = normalize_blocked_email( $email );
	return $email !== '' && in_array( $email, get_blocked_emails(), true );
}

/** Exact ASCII DNS domains only; no wildcards, URLs, addresses or implicit subdomains. */
function normalize_blocked_domain( string $domain ): string {
	$domain = strtolower( trim( $domain ) );
	if ( strlen( $domain ) > 253 || ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $domain ) ) {
		return '';
	}
	return $domain;
}

function get_blocked_domains(): array {
	$value = get_option( DOMAIN_BLOCKS_OPTION, [] );
	return is_array( $value ) ? array_values( array_unique( array_filter( array_map(
		static fn( $domain ) => is_string( $domain ) ? normalize_blocked_domain( $domain ) : '',
		$value
	) ) ) ) : [];
}

function get_email_domain( string $email ): string {
	$email = normalize_blocked_email( $email );
	return $email !== '' ? normalize_blocked_domain( substr( $email, strrpos( $email, '@' ) + 1 ) ) : '';
}

function is_email_domain_blocked( string $email ): bool {
	$domain = get_email_domain( $email );
	return $domain !== '' && in_array( $domain, get_blocked_domains(), true );
}

function register_email_blocks_page(): void {
	$page = add_submenu_page( 'edit.php?post_type=pwire_qform_entry', 'Spam Protection', 'Spam Protection', 'manage_options', 'pwire-qform-email-blocks', __NAMESPACE__ . '\\render_email_blocks_page' );
	if ( $page && function_exists( __NAMESPACE__ . '\Blocklist\reconcile_upgrade' ) ) {
		add_action( 'load-' . $page, static function (): void {
			if ( current_user_can( 'manage_options' ) && ! Blocklist\reconcile_upgrade() ) {
				add_action( 'admin_notices', static function (): void {
					echo '<div class="notice notice-warning"><p>The community blocklist schedule update failed. Use Repair schedule on this page.</p></div>';
				} );
			}
		} );
	}
}

/** POST-only mutations, with explicit desired state rather than a stale toggle. */
function handle_email_block_action(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to manage email blocking.', 'pwire' ), '', [ 'response' => 403 ] );
	}
	if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
		wp_die( esc_html__( 'POST required.', 'pwire' ), '', [ 'response' => 405 ] );
	}
	check_admin_referer( 'pwire_qform_email_block' );
	$type = isset( $_POST['block_type'] ) && is_string( $_POST['block_type'] ) ? wp_unslash( $_POST['block_type'] ) : 'address';
	if ( ! in_array( $type, [ 'address', 'domain' ], true ) ) {
		wp_die( esc_html__( 'Invalid block type.', 'pwire' ), '', [ 'response' => 400 ] );
	}
	$value = isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? wp_unslash( $_POST['email'] ) : '';
	$value = $type === 'domain' ? normalize_blocked_domain( $value ) : normalize_blocked_email( $value );
	$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? wp_unslash( $_POST['operation'] ) : '';
	if ( $value === '' || ! in_array( $operation, [ 'block', 'remove' ], true ) ) {
		wp_die( esc_html__( 'Enter a valid address or domain and action.', 'pwire' ), '', [ 'response' => 400 ] );
	}
	$values = $type === 'domain' ? get_blocked_domains() : get_blocked_emails();
	if ( $operation === 'block' ) {
		$values[] = $value;
	} else {
		$values = array_diff( $values, [ $value ] );
	}
	$values = array_values( array_unique( $values ) );
	sort( $values );
	update_option( $type === 'domain' ? DOMAIN_BLOCKS_OPTION : EMAIL_BLOCKS_OPTION, $values, false );
	wp_safe_redirect( admin_url( 'edit.php?post_type=pwire_qform_entry&page=pwire-qform-email-blocks&updated=1' ) );
	exit;
}

function render_email_block_form( string $email, bool $blocked, string $type = 'address' ): void {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'pwire_qform_email_block' );
	echo '<input type="hidden" name="block_type" value="' . esc_attr( $type ) . '">';
	echo '<input type="hidden" name="action" value="pwire_qform_email_block">';
	echo '<input type="hidden" name="operation" value="' . esc_attr( $blocked ? 'remove' : 'block' ) . '">';
	if ( $email === '' ) {
		echo '<label>' . esc_html( $type === 'domain' ? 'Domain' : 'Email address' ) . ' <input type="' . esc_attr( $type === 'domain' ? 'text' : 'email' ) . '" name="email" required></label> ';
	} else {
		echo '<input type="hidden" name="email" value="' . esc_attr( $email ) . '">';
	}
	submit_button( $blocked ? 'Remove ' . $type . ' block' : 'Block ' . $type, 'secondary', 'submit', false );
	echo '</form>';
}

function render_email_blocks_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	echo '<div class="wrap"><h1>Spam Protection</h1><p>Blocks apply to future submissions across all Quick Forms on this site. Existing entries are unchanged. An address is allowed only when neither its address nor its exact domain is blocked. Domain blocks do not include subdomains.</p>';
	if ( isset( $_GET['updated'] ) ) {
		echo '<div class="notice notice-success"><p>Blocking list updated.</p></div>';
	}
	// Entry links lead here for a POST confirmation, avoiding nested forms in WordPress admin.
	$entry_id = isset( $_GET['entry_id'] ) ? absint( $_GET['entry_id'] ) : 0;
	if ( $entry_id && get_post_type( $entry_id ) === 'pwire_qform_entry' ) {
		$email = normalize_blocked_email( (string) get_post_meta( $entry_id, 'pwire_email', true ) );
		if ( $email !== '' ) {
			echo '<h2>Selected entry address</h2><p>' . esc_html( $email ) . '</p>';
			if ( ( $_GET['block_type'] ?? '' ) === 'domain' ) {
				$domain = get_email_domain( $email );
				echo '<p>Block all future submissions using an email address at <strong>' . esc_html( $domain ) . '</strong>, or remove its existing domain block.</p>';
				render_email_block_form( $domain, is_email_domain_blocked( $email ), 'domain' );
			} else {
				render_email_block_form( $email, is_email_blocked( $email ) );
			}

		}
	}
	echo '<h2>Add an address</h2>';
	render_email_block_form( '', false );
	echo '<h2>Blocked addresses</h2><table class="widefat striped"><thead><tr><th>Email address</th><th>Action</th></tr></thead><tbody>';
	$emails = get_blocked_emails();
	foreach ( $emails as $email ) {
		echo '<tr><td>' . esc_html( $email ) . '</td><td>';
		render_email_block_form( $email, true );
		echo '</td></tr>';
	}
	if ( ! $emails ) {
		echo '<tr><td colspan="2">No blocked addresses.</td></tr>';
	}
	echo '</tbody></table><h2>Add a domain</h2><p>Enter an exact domain, such as example.org. Do not include @, a URL or a wildcard.</p>';
	render_email_block_form( '', false, 'domain' );
	echo '<h2>Blocked domains</h2><table class="widefat striped"><thead><tr><th>Domain</th><th>Action</th></tr></thead><tbody>';
	$domains = get_blocked_domains();
	foreach ( $domains as $domain ) {
		echo '<tr><td>' . esc_html( $domain ) . '</td><td>';
		render_email_block_form( $domain, true, 'domain' );
		echo '</td></tr>';
	}
	if ( ! $domains ) {
		echo '<tr><td colspan="2">No blocked domains.</td></tr>';
	}
	echo '</tbody></table>';
	if ( function_exists( __NAMESPACE__ . '\Blocklist\render_settings' ) ) {
		Blocklist\render_settings();
		SpamRetention\render_settings();
	} else {
		echo '<h2>Community blocklist</h2><p>Requires a single-site WordPress 6.6+ installation with PHP 8.2 or later.</p>';
	}
	echo '</div>';
}

function email_block_entry_link( \WP_Post $post, bool $button = false, string $type = 'address' ): string {
	if ( $post->post_type !== 'pwire_qform_entry' || ! current_user_can( 'manage_options' ) ) {
		return '';
	}
	$email = normalize_blocked_email( (string) get_post_meta( $post->ID, 'pwire_email', true ) );
	if ( $email === '' ) {
		return '';
	}
	$url = add_query_arg( [ 'post_type' => 'pwire_qform_entry', 'page' => 'pwire-qform-email-blocks', 'entry_id' => $post->ID, 'block_type' => $type ], admin_url( 'edit.php' ) );
	$class = $button ? ' class="button"' : '';
	return '<a' . $class . ' href="' . esc_url( $url ) . '">' . esc_html( ( $type === 'domain' ? is_email_domain_blocked( $email ) : is_email_blocked( $email ) ) ? 'Remove ' . $type . ' block' : 'Block ' . $type ) . '</a>';
}

function email_block_row_action( array $actions, \WP_Post $post ): array {
	$link = email_block_entry_link( $post );
	if ( $link !== '' ) {
		$actions['pwire_email_block'] = $link;
		$actions['pwire_domain_block'] = email_block_entry_link( $post, false, 'domain' );
	}
	return $actions;
}

function register_email_block_metabox(): void {
	if ( current_user_can( 'manage_options' ) ) {
		add_meta_box( 'pwire_email_block', 'Email blocking', __NAMESPACE__ . '\\render_email_block_metabox', 'pwire_qform_entry', 'side' );
	}
}

function render_email_block_metabox( \WP_Post $post ): void {
	echo '<div style="display:flex;flex-wrap:wrap;gap:8px;">';
	echo email_block_entry_link( $post, true ); // Escaped in email_block_entry_link().
	echo email_block_entry_link( $post, true, 'domain' ); // Escaped in email_block_entry_link().
	echo '</div>';
	echo '<p>Manage future submissions from this address or domain across all Quick Forms. Existing entries stay unchanged.</p>';
}
