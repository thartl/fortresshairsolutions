<?php

/**
 * Setup functions
 *
 * @package     Osim\CoreFunctionality
 * @since       1.0.0
 * @author      thartl
 * @license     GNU General Public License 2.0+
 */

namespace Osim\CoreFunctionality;


if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


add_filter( 'th_password_strength_override', __NAMESPACE__ . '\set_password_strength_override' );
/**
 * Set required user account password strength. Hooks into Password Security plugin.
 *
 * @return int
 */
function set_password_strength_override() {
	return 2;
}


add_filter( 'the_seo_framework_sitemap_endpoint_list', __NAMESPACE__ . '\configure_tsf_sitemap_endpoints' );
/**
 * Configure The SEO Framework's legacy sitemap alias and CSS stylesheet URL.
 *
 * @param array[] $endpoints Sitemap endpoints keyed by ID.
 * @return array[] Filtered sitemap endpoints.
 */
function configure_tsf_sitemap_endpoints( $endpoints ) {
	if ( isset( $endpoints['base'], $endpoints['index'] ) ) {
		$endpoints['index']['callback'] = __NAMESPACE__ . '\redirect_tsf_sitemap_index';
	}

	if ( isset( $endpoints['css'] ) ) {
		// SpinupWP's nginx serves .css URLs from disk, so the dynamic /sitemap.css returns 404.
		// This changes the stylesheet URL in the sitemap XML and lets the request reach WordPress.
		// The existing regex matches the sitemap.css prefix, and the 'css' ID keeps the text/css response.
		$endpoints['css']['endpoint'] = 'sitemap.css-alt';
	}

	return $endpoints;
}


/**
 * Send legacy sitemap requests to the sitemap advertised in robots.txt.
 */
function redirect_tsf_sitemap_index() {
	$sitemap_url = \The_SEO_Framework\Sitemap\Registry::get_expected_sitemap_endpoint_url();

	wp_safe_redirect( $sitemap_url, 301 );
	exit;
}


add_action( 'the_seo_framework_sitemap_header', __NAMESPACE__ . '\disable_tsf_xsl_logo' );
/**
 * Omit the logo from the XSL view while its sanitized img tag breaks XML parsing.
 *
 * @param string $sitemap_id The requested sitemap endpoint ID.
 */
function disable_tsf_xsl_logo( $sitemap_id ) {
	if ( 'xsl-stylesheet' === $sitemap_id ) {
		add_filter( 'the_seo_framework_sitemap_logo', '__return_empty_array' );
	}
}
