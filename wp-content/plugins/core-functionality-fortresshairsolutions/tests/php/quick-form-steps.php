<?php
/** Read-only checks. A separate fixture may place the dormant break in the field order. */
use PWire\NativeBlocks\QuickForm as Q;

$checks = 0;
$check = static function ( bool $ok, string $message ) use ( &$checks ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};

$raw_registry = Q\get_quick_form_field_registry_raw();
$registry = Q\get_quick_form_field_registry();
$check( ( $raw_registry['fields']['step-break-1']['type'] ?? '' ) === 'step-break', 'Dormant example is missing.' );
$check( empty( $raw_registry['fields']['step-break-1']['enabled'] ), 'Example must be disabled by default.' );
$fixture_active = in_array( 'step-break-1', $registry['order'], true );
if ( ! defined( 'QUICK_FORM_STEP_FIXTURE' ) ) {
	$check( ! $fixture_active, 'Step break should not appear in the editor by default.' );
} else {
	$check( $fixture_active, 'Isolated fixture did not expose its break.' );
}

$config = Q\get_effective_quick_form_fields_config( $fixture_active
	? [ 'step-break-1' => [ 'enabled' => true, 'required' => true, 'type' => 'text' ] ]
	: [] );
if ( $fixture_active ) {
	$check( $config['fields']['step-break-1']['type'] === 'step-break', 'Break type changed.' );
	$check( ! $config['fields']['step-break-1']['required'], 'Break cannot be required.' );
} else {
	$config['order'][] = 'step-break-1';
	$config['fields']['step-break-1'] = [ 'type' => 'step-break', 'enabled' => true ];
}
$config['order'][] = 'another-break';
$config['fields']['another-break'] = [ 'type' => 'step-break', 'enabled' => true ];
[ $order, $fields ] = Q\get_submission_field_config_parts( $config );
foreach ( [ 'step-break-1', 'another-break' ] as $key ) {
	$check( ! in_array( $key, $order, true ) && ! isset( $fields[ $key ] ), 'Break entered the submission allowlist.' );
}
$check( isset( $fields['email'] ), 'Ordinary fields disappeared from the submission allowlist.' );

$submitted = [
	'step-break-1' => 'unexpected value',
	'pwire_fields_config' => base64_encode( wp_json_encode( [ 'step-break-1' => [ 'enabled' => true, 'required' => true ] ] ) ),
];
$schema = Q\parse_fields_schema( $submitted );
$check( ! isset( $schema['step-break-1'] ), 'Break entered the submitted schema.' );
$clean = Q\sanitize_fields( $submitted, $schema, $config );
foreach ( [
	$clean,
	Q\build_field_labels_for_submission( $schema, $config ),
	Q\format_fields_for_submission( $clean, $config ),
] as $values ) {
	$check( ! isset( $values['step-break-1'] ), 'Break entered sanitized, labeled or formatted values.' );
}

if ( $fixture_active ) {
	$html = do_blocks( '<!-- wp:pwire/quick-form ' . wp_json_encode( [ 'fields' => [ 'step-break-1' => [ 'enabled' => true ] ] ] ) . ' /-->' );
	$check( str_contains( $html, 'data-pwire-step-break' ), 'Enabled break was not rendered.' );
	$check( str_contains( $html, 'data-pwire-next' ) && str_contains( $html, 'data-pwire-back' ), 'Step controls are missing.' );
	$check( ! str_contains( $html, 'name="step-break-1"' ), 'Break rendered as an input.' );
}

printf( "Quick Form step support: %d assertions passed.\n", $checks );
