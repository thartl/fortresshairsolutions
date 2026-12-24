<?php
/** Read-only historical analysis for Quick Form. */
declare( strict_types=1 );

namespace PWire\NativeBlocks\QuickForm\Blocklist;

/**
 * Analyze historically stored email and message fields using the current rule snapshot.
 *
 * ## OPTIONS
 *
 * [--status=<status>]
 * : lead (default), spam, archived, or all.
 *
 * [--limit=<limit>]
 * : Maximum entries to examine. Default 1000, maximum 10000.
 *
 * [--after-id=<id>]
 * : Start after this entry ID. Default 0.
 *
 * [--format=<format>]
 * : table (default) or csv. CSV writes summaries to stderr.
 *
 * ## EXAMPLES
 *
 *     # Analyze leads, spam and archived entries
 *     wp pwire quick-form blocklist analyze --status=all --limit=10000
 *
 *     # Analyze leads only
 *     wp pwire quick-form blocklist analyze --status=lead --limit=10000
 *
 *     # Analyze spam only
 *     wp pwire quick-form blocklist analyze --status=spam --limit=10000
 *
 *     # Analyze archived entries only
 *     wp pwire quick-form blocklist analyze --status=archived --limit=10000
 *
 *     # Show the summary and most frequent matching rules
 *     wp pwire quick-form blocklist analyze --status=all --limit=10000 --format=csv > /dev/null
 *
 *     # Continue from the last entry ID (replace 12345 with the reported ID)
 *     wp pwire quick-form blocklist analyze --status=all --limit=10000 --after-id=12345
 */
function analyze_entries( array $args, array $flags ): void {
	global $wpdb;
	$scope = $flags['status'] ?? 'lead';
	$statuses = [
		'lead'     => [ 'pwire_lead' ],
		'spam'     => [ 'spam' ],
		'archived' => [ 'pwire_archived' ],
		'all'      => [ 'pwire_lead', 'spam', 'pwire_archived' ],
	];
	$limit = filter_var( $flags['limit'] ?? 1000, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1, 'max_range' => 10000 ] ] );
	$cursor = filter_var( $flags['after-id'] ?? 0, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] );
	$format = $flags['format'] ?? 'table';
	if ( ! isset( $statuses[ $scope ] ) || $limit === false || $cursor === false || ! in_array( $format, [ 'table', 'csv' ], true ) ) {
		\WP_CLI::error( 'Use --status=lead|spam|archived|all, --limit=1..10000, a non-negative --after-id and --format=table|csv.' );
	}

	$started = hrtime( true );
	try {
		$snapshot = load_matcher();
	} catch ( \RuntimeException $error ) {
		\WP_CLI::error( 'The blocklist could not be prepared.' );
	}
	$columns = [ 'id', 'status', 'field', 'rule', 'source', 'version', 'upstream_sha256' ];
	$rows = $frequency = [];
	$examined = $matched = 0;
	$ceiling = $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
	if ( $wpdb->last_error ) {
		\WP_CLI::error( 'Could not determine the entry ID range.' );
	}
	if ( $format === 'csv' ) {
		fputcsv( STDOUT, $columns, ',', '"', '' );
	}

	$status_placeholders = implode( ', ', array_fill( 0, count( $statuses[ $scope ] ), '%s' ) );
	while ( $examined < $limit && $cursor < (int) $ceiling ) {
		$entries = $wpdb->get_results( $wpdb->prepare(
			"SELECT ID, post_status FROM {$wpdb->posts}
			WHERE post_type = 'pwire_qform_entry' AND post_status IN ($status_placeholders)
			AND ID > %d AND ID <= %d ORDER BY ID LIMIT %d",
			...array_merge( $statuses[ $scope ], [ $cursor, (int) $ceiling, min( 100, $limit - $examined ) ] )
		), ARRAY_A );
		if ( $wpdb->last_error ) {
			\WP_CLI::error( 'Could not read the next batch of entry IDs.' );
		}
		if ( ! $entries ) {
			break;
		}
		$ids = array_map( 'intval', array_column( $entries, 'ID' ) );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$metadata = $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
			WHERE post_id IN ($placeholders) AND meta_key IN ('pwire_email', 'pwire_message') ORDER BY meta_id",
			...$ids
		), ARRAY_A );
		if ( $wpdb->last_error ) {
			\WP_CLI::error( 'Could not read the stored email and message fields for the current batch.' );
		}
		$fields = [];
		foreach ( $metadata as $meta ) {
			$fields[ $meta['post_id'] ][ substr( $meta['meta_key'], 6 ) ] ??= $meta['meta_value'];
		}
		foreach ( $entries as $entry ) {
			$cursor = (int) $entry['ID'];
			++$examined;
			$entry_matched = false;
			foreach ( [ 'email', 'message' ] as $field ) {
				try {
					$hit = $snapshot['matcher']->match( [ $field => $fields[ $cursor ][ $field ] ?? '' ] );
				} catch ( \RuntimeException $error ) {
					\WP_CLI::error( 'Matching failed. Any rows already emitted are incomplete.' );
				}
				if ( ! $hit ) {
					continue;
				}
				$entry_matched = true;
				$key = $hit['source'] . ' ' . $hit['term'];
				$frequency[ $key ] = ( $frequency[ $key ] ?? 0 ) + 1;
				$row = array_combine( $columns, [ $cursor, $entry['post_status'], $field, $hit['term'], $hit['source'], $snapshot['version'], $snapshot['upstream_sha256'] ?? '' ] );
				if ( $format === 'csv' ) {
					// Guard against formula interpretation even after leading spaces.
					if ( preg_match( '/^\s*[=+\-@]|^[\x09\x0D\x0A]/u', $row['rule'] ) ) {
						$row['rule'] = "'" . $row['rule'];
					}
					fputcsv( STDOUT, $row, ',', '"', '' );
				} else {
					$rows[] = $row;
				}
			}
			$matched += (int) $entry_matched;
		}
	}

	if ( $format === 'table' && $rows ) {
		\WP_CLI\Utils\format_items( 'table', $rows, $columns );
	}
	arsort( $frequency );
	$coverage = $snapshot['upstream_available'] ? 'Community and local rules' : 'Upstream unavailable. Local rules only.';
	fwrite( STDERR, sprintf(
		"%s\nVersion %s | upstream SHA-256 %s\nExamined %d | matched %d | non-matched %d | match rate %.2f%% | last ID %d | %.2fs | peak %.2f MiB\n",
		$coverage, $snapshot['version'], $snapshot['upstream_sha256'] ?? 'unavailable', $examined, $matched, $examined - $matched,
		$examined ? 100 * $matched / $examined : 0, $cursor, ( hrtime( true ) - $started ) / 1e9, memory_get_peak_usage( false ) / 1048576
	) );
	foreach ( array_slice( $frequency, 0, 10, true ) as $rule => $count ) {
		fwrite( STDERR, sprintf( "%d field matches | %s\n", $count, wp_json_encode( $rule, JSON_UNESCAPED_UNICODE ) ) );
	}
	fwrite( STDERR, "Historical fields may differ from the original submission input. Existing status requires manual review before using it to interpret match accuracy.\n" );
}
