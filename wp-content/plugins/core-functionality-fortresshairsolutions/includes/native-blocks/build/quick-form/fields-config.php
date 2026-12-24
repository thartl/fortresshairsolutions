<?php

declare( strict_types=1 );

namespace PWire\NativeBlocks\QuickForm;

/**
 * Quick Form field registry + resilient merge helpers.
 *
 * Goal: store only overrides in block content, while PHP remains canonical.
 * This file is intentionally side-effect-free (no hooks). Consumers call it.
 */

/**
 * Bump when the registry meaningfully changes (field keys added/removed/renamed,
 * defaults changed, constraints changed). Used for editor acknowledgment gating.
 */
const PWIRE_QUICK_FORM_CONFIG_VERSION = '2026-04-17';

/**
 * Normalize the field-level validation key used by render and submission code.
 */
function get_quick_form_field_validation( array $field ): string {
	$type       = isset( $field['type'] ) && is_string( $field['type'] ) ? $field['type'] : 'text';
	$validation = isset( $field['validation'] ) && is_string( $field['validation'] )
		? trim( $field['validation'] )
		: '';

	if ( $validation !== '' ) {
		return $validation;
	}

	if ( $type === 'email' ) {
		return 'email';
	}

	if ( $type === 'tel' ) {
		return 'tel';
	}

	if ( $type === 'number' ) {
		$format = isset( $field['format'] ) && is_string( $field['format'] )
			? trim( $field['format'] )
			: '';

		return $format === 'currency' ? 'currency' : 'number';
	}

	return '';
}

/**
 * Normalize the shared numeric mode for number-like fields.
 */
function get_quick_form_number_mode( array $field ): string {
	$mode = isset( $field['numberMode'] ) && is_string( $field['numberMode'] )
		? trim( $field['numberMode'] )
		: '';

	return $mode === 'decimal' ? 'decimal' : 'integer';
}

/**
 * Normalize decimal display/validation precision for number-like fields.
 */
function get_quick_form_number_decimals( array $field ): int {
	$mode = get_quick_form_number_mode( $field );

	if ( array_key_exists( 'decimals', $field ) && is_numeric( $field['decimals'] ) ) {
		$decimals = max( 0, min( 2, (int) $field['decimals'] ) );

		return $mode === 'integer' ? 0 : $decimals;
	}

	return $mode === 'decimal' ? 2 : 0;
}

/**
 * Normalize allowlisted field style tokens.
 *
 * @return string[]
 */
function get_quick_form_field_style_tokens( array $field ): array {
	$raw_style = isset( $field['style'] ) && is_array( $field['style'] )
		? $field['style']
		: [];

	$style = [];
	foreach ( $raw_style as $token ) {
		if ( ! is_string( $token ) ) {
			continue;
		}

		$token = trim( $token );
		if ( $token === 'half-width' && ! in_array( $token, $style, true ) ) {
			$style[] = $token;
		}
	}

	return $style;
}

/**
 * Allowed inline markup for checkbox labels.
 *
 * @return array<string,array<string,bool>>
 */
function get_quick_form_checkbox_label_allowed_html(): array {
	return [
		'a'      => [
			'href'       => true,
			'title'      => true,
			'rel'        => true,
			'aria-label' => true,
		],
		'strong' => [],
		'em'     => [],
	];
}

/**
 * Sanitize a label override based on canonical field type.
 */
function sanitize_quick_form_label( string $type, string $raw ): string {
	$raw = trim( $raw );

	if ( $raw === '' ) {
		return '';
	}

	// Checkbox labels may contain limited inline markup.
	if ( $type === 'checkbox' ) {
		$sanitized = wp_kses( $raw, get_quick_form_checkbox_label_allowed_html() );
		$sanitized = preg_replace( '/\s+/', ' ', (string) $sanitized );
		$sanitized = trim( (string) $sanitized );

		return $sanitized;
	}

	return trim( wp_strip_all_tags( $raw ) );
}

/**
 * Returns the raw field registry (un-normalized).
 *
 * - "type" is canonical and NOT overridable by block attributes.
 * - "allowAutocompleteOverride" controls whether "autocomplete" overrides are accepted.
 * - Other overrides (label/enabled/required) are allowed for all fields.
 * - Editor messaging and save-locking are driven by PWIRE_QUICK_FORM_CONFIG_VERSION
 *   and the matching entry in "adminNotices":
 *     - If the version changes and there is NO notice for that version, the editor
 *       silently updates block ackVersion (no notices, no locking).
 *     - If a notice exists and requireAck is false, each Quick Form block shows
 *       the notice until acknowledged; no editor-level notice and saving stays
 *       unlocked.
 *     - If a notice exists and requireAck is true, blocks show the notice AND the
 *       editor displays a global notice while post saving is locked until every
 *       Quick Form block is acknowledged for that version.
 *
 * @return array{
 *   configVersion: string,
 *   order: string[],
 *   fields: array<string, array{
 *     type: 'text'|'email'|'tel'|'textarea'|'checkbox'|'select'|'number'|'step-break',
 *     label: string,
 *     enabled: bool,
 *     required: bool,
 *     validation?: string,
 *     numberMode?: 'integer'|'decimal',
 *     format?: string,
 *     decimals?: int,
 *     min?: int|float,
 *     max?: int|float,
 *     style?: string[],
 *     placeholder?: string,
 *     options?: array<int, array{value: string, label: string}>,
 *     autocomplete?: string,
 *     allowAutocompleteOverride?: bool
 *   }>,
 *   migrate: array<string,string>
 * }
 */
function get_quick_form_field_registry_raw(): array {
	return [
		'configVersion'   => PWIRE_QUICK_FORM_CONFIG_VERSION,
		'adminSpamColumn' => true,
		'adminNotices'    => [
//			'2026-02-09' => [
//				'message'    => 'The "Town" field\'s default label was changed to "City".',
//				'requireAck' => true,
//			],
		],
		'order'           => [ 'name', 'company', 'email', 'phone', 'postal_code', 'age', 'amount', 'select', 'message', 'consent' ],
		'fields'          => [
			// Add this key to "order" to make the optional step break available in the editor.
			'step-break-1' => [
				'type'    => 'step-break',
				'label'   => 'Step break 1',
				'enabled' => false,
			],
			'name'    => [
				'type'                      => 'text',
				'label'                     => 'Name',
				'enabled'                   => true,
				'required'                  => true,
				'autocomplete'              => 'name',
				'allowAutocompleteOverride' => true,
				'adminColumn'               => false,
			],
			'company'    => [
				'type'                      => 'text',
				'label'                     => 'Company',
				'enabled'                   => true,
				'required'                  => false,
				'autocomplete'              => 'address-level2',
				'allowAutocompleteOverride' => true,
				'adminColumn'               => true,
			],
			'select'     => [
				'type'                      => 'select',
				'label'                     => 'Select',
				'enabled'                   => false,
				'required'                  => false,
				'placeholder'               => 'Select an option',
				'options'                   => [
					[
						'value' => 'option-one',
						'label' => 'Option One',
					],
					[
						'value' => 'option-two',
						'label' => 'Option Two',
					],
				],
				'allowAutocompleteOverride' => false,
				'adminColumn'               => false,
			],
			'email'   => [
				'type'                      => 'email',
				'label'                     => 'Email',
				'enabled'                   => true,
				'required'                  => true,
				'autocomplete'              => 'email',
				'allowAutocompleteOverride' => true,
				'adminColumn'               => true,
			],
			'phone'   => [
				'type'                      => 'tel',
				'label'                     => 'Phone',
				'enabled'                   => true,
				'required'                  => false,
				'autocomplete'              => 'tel',
				'allowAutocompleteOverride' => true,
				'adminColumn'               => true,
			],
			'postal_code'   => [
				'type'                      => 'text',
				'label'                     => 'Postal Code',
				'enabled'                   => false,
				'required'                  => false,
				'validation'                => 'postal_code',
				'autocomplete'              => 'postal-code',
				'allowAutocompleteOverride' => true,
				'adminColumn'               => false,
			],
			'age'    => [
				'type'                      => 'number',
				'label'                     => 'Age',
				'enabled'                   => false,
				'required'                  => false,
				'numberMode'                => 'integer',
				'min'                       => 0,
				'allowAutocompleteOverride' => false,
				'adminColumn'               => false,
				'style'                     => [ 'half-width' ],
			],
			'amount' => [
				'type'                      => 'number',
				'label'                     => 'Amount',
				'enabled'                   => false,
				'required'                  => false,
				'numberMode'                => 'integer',
				'format'                    => 'currency',
				'min'                       => 0,
				'currencySymbol'            => '$',
				'allowAutocompleteOverride' => false,
				'adminColumn'               => false,
				'style'                     => [ 'half-width' ],
			],
			'city'    => [
				'type'                      => 'text',
				'label'                     => 'City',
				'enabled'                   => true,
				'required'                  => false,
				'autocomplete'              => 'address-level2',
				'allowAutocompleteOverride' => true,
				'adminColumn'               => true,
			],
			'message' => [
				'type'                      => 'textarea',
				'label'                     => 'Message',
				'enabled'                   => true,
				'required'                  => true,
				'allowAutocompleteOverride' => true,
				'adminColumn'               => true,
			],
			'consent' => [
				'type'                      => 'checkbox',
				'label'                     => 'I agree with the privacy policy.',
				'enabled'                   => false,
				'required'                  => true,
				'allowAutocompleteOverride' => false,
				'adminColumn'               => false,
			],
		],

		/**
		 * Key migration map: oldKey => newKey
		 * Keep this empty for now; we’ll use it once you rename/remove fields later.
		 */
		'migrate'         => [],
	];
}

/**
 * Returns the normalized field registry, keeping only fields present in BOTH
 * "order" and "fields". This lets you leave a field defined but effectively
 * disable it by removing its key from "order".
 *
 * @return array{
 *   configVersion: string,
 *   order: string[],
 *   fields: array<string, array{
 *     type: 'text'|'email'|'tel'|'textarea'|'checkbox'|'select'|'number'|'step-break',
 *     label: string,
 *     enabled: bool,
 *     required: bool,
 *     validation?: string,
 *     numberMode?: 'integer'|'decimal',
 *     format?: string,
 *     decimals?: int,
 *     min?: int|float,
 *     max?: int|float,
 *     style?: string[],
 *     placeholder?: string,
 *     options?: array<int, array{value: string, label: string}>,
 *     autocomplete?: string,
 *     allowAutocompleteOverride?: bool
 *   }>,
 *   migrate: array<string,string>
 * }
 */
function get_quick_form_field_registry(): array {
	$raw    = get_quick_form_field_registry_raw();
	$fields = isset( $raw['fields'] ) && is_array( $raw['fields'] ) ? $raw['fields'] : [];
	$order  = isset( $raw['order'] ) && is_array( $raw['order'] ) ? $raw['order'] : [];

	$filtered_order = [];
	foreach ( $order as $key ) {
		if ( ! is_string( $key ) || $key === '' ) {
			continue;
		}
		if ( array_key_exists( $key, $fields ) ) {
			$filtered_order[] = $key;
		}
	}

	$normalized_fields = array_intersect_key( $fields, array_flip( $filtered_order ) );

	return array_merge(
		$raw,
		[
			'order'  => $filtered_order,
			'fields' => $normalized_fields,
		]
	);
}

/**
 * Normalize canonical select options for consumers of the effective config.
 *
 * @param array<int,mixed> $raw_options
 *
 * @return array<int,array{value: string, label: string}>
 */
function normalize_quick_form_select_options( array $raw_options ): array {
	$options = [];
	$seen    = [];

	foreach ( $raw_options as $raw_option ) {
		if ( ! is_array( $raw_option ) ) {
			continue;
		}

		$value = isset( $raw_option['value'] ) && is_string( $raw_option['value'] )
			? trim( wp_strip_all_tags( $raw_option['value'] ) )
			: '';

		if ( $value === '' || isset( $seen[ $value ] ) ) {
			continue;
		}

		$label = isset( $raw_option['label'] ) && is_string( $raw_option['label'] )
			? trim( wp_strip_all_tags( $raw_option['label'] ) )
			: '';

		$options[] = [
			'value' => $value,
			'label' => $label !== '' ? $label : $value,
		];

		$seen[ $value ] = true;
	}

	return $options;
}

/**
 * Apply label-only overrides to canonical select options.
 *
 * @param array<int,array{value: string, label: string}> $options
 * @param array<string,mixed>                           $raw_option_labels
 *
 * @return array<int,array{value: string, label: string}>
 */
function apply_quick_form_select_option_label_overrides( array $options, array $raw_option_labels ): array {
	foreach ( $options as $index => $option ) {
		if ( ! isset( $option['value'] ) || ! is_string( $option['value'] ) || $option['value'] === '' ) {
			continue;
		}

		$value = $option['value'];
		if ( ! array_key_exists( $value, $raw_option_labels ) || ! is_string( $raw_option_labels[ $value ] ) ) {
			continue;
		}

		$label = sanitize_quick_form_label( 'text', $raw_option_labels[ $value ] );
		if ( $label === '' ) {
			continue;
		}

		$options[ $index ]['label'] = $label;
	}

	return $options;
}

/**
 * Merge canonical defaults with untrusted overrides.
 *
 * @param array $raw_overrides Typically block attributes "fields".
 *
 * @return array{
 *   configVersion: string,
 *   order: string[],
 *   fields: array<string, array{
 *     type: string,
 *     label: string,
 *     enabled: bool,
 *     required: bool,
 *     validation?: string,
 *     numberMode?: 'integer'|'decimal',
 *     format?: string,
 *     decimals?: int,
 *     min?: int|float,
 *     max?: int|float,
 *     style?: string[],
 *     placeholder?: string,
 *     options?: array<int, array{value: string, label: string}>,
 *     autocomplete: string
 *   }>,
 *   report: array{
 *     migrated: array<int, array{from: string, to: string}>,
 *     droppedFields: string[],
 *     droppedProps: array<int, array{field: string, prop: string}>,
 *     normalized: array<int, array{field: string, prop: string}>
 *   }
 * }
 */
function get_effective_quick_form_fields_config( array $raw_overrides ): array {
	$registry = get_quick_form_field_registry();

	$order   = isset( $registry['order'] ) && is_array( $registry['order'] ) ? $registry['order'] : [];
	$defs    = isset( $registry['fields'] ) && is_array( $registry['fields'] ) ? $registry['fields'] : [];
	$migrate = isset( $registry['migrate'] ) && is_array( $registry['migrate'] ) ? $registry['migrate'] : [];

	$report = [
		'migrated'      => [],
		'droppedFields' => [],
		'droppedProps'  => [],
		'normalized'    => [],
	];

	// Normalize overrides container.
	$overrides = is_array( $raw_overrides ) ? $raw_overrides : [];

	// 1) Apply key migrations (silent, but reported).
	if ( $migrate ) {
		foreach ( $migrate as $from => $to ) {
			if ( ! is_string( $from ) || ! is_string( $to ) || $from === '' || $to === '' ) {
				continue;
			}
			if ( array_key_exists( $from, $overrides ) && ! array_key_exists( $to, $overrides ) ) {
				$overrides[ $to ] = $overrides[ $from ];
				unset( $overrides[ $from ] );
				$report['migrated'][] = [ 'from' => $from, 'to' => $to ];
			}
		}
	}

	// 2) Drop unknown field keys early (but report them).
	foreach ( array_keys( $overrides ) as $key ) {
		if ( ! is_string( $key ) || $key === '' ) {
			continue;
		}
		if ( ! array_key_exists( $key, $defs ) ) {
			unset( $overrides[ $key ] );
			$report['droppedFields'][] = $key;
		}
	}

	// 3) Build effective config in canonical order.
	$effective = [];

	foreach ( $order as $key ) {
		if ( ! is_string( $key ) || $key === '' ) {
			continue;
		}
		if ( ! isset( $defs[ $key ] ) || ! is_array( $defs[ $key ] ) ) {
			continue;
		}

		$def = $defs[ $key ];

		$type     = isset( $def['type'] ) && is_string( $def['type'] ) ? $def['type'] : 'text';
		$label    = isset( $def['label'] ) && is_string( $def['label'] ) ? $def['label'] : $key;
		$label    = sanitize_quick_form_label( $type, $label );
		$label    = $label !== '' ? $label : $key;
		$enabled  = array_key_exists( 'enabled', $def ) ? (bool) $def['enabled'] : true;
		$required = array_key_exists( 'required', $def ) ? (bool) $def['required'] : false;
		$validation = get_quick_form_field_validation( $def );

		$number_mode = get_quick_form_number_mode( $def );
		$decimals    = get_quick_form_number_decimals( $def );

		$format = isset( $def['format'] ) && is_string( $def['format'] )
			? trim( $def['format'] )
			: '';
		$format = $format === 'currency' ? 'currency' : '';

		$currency_symbol = '$';
		if ( isset( $def['currencySymbol'] ) && is_string( $def['currencySymbol'] ) ) {
			$currency_symbol = trim( wp_strip_all_tags( $def['currencySymbol'] ) );
			$currency_symbol = $currency_symbol !== '' ? $currency_symbol : '$';
		}

		$min = array_key_exists( 'min', $def ) && is_numeric( $def['min'] ) ? (float) $def['min'] : null;
		$max = array_key_exists( 'max', $def ) && is_numeric( $def['max'] ) ? (float) $def['max'] : null;
		$style = get_quick_form_field_style_tokens( $def );

		$autocomplete = '';
		if ( isset( $def['autocomplete'] ) && is_string( $def['autocomplete'] ) ) {
			$autocomplete = trim( $def['autocomplete'] );
		}

		$options = [];
		if ( $type === 'select' && isset( $def['options'] ) && is_array( $def['options'] ) ) {
			$options = normalize_quick_form_select_options( $def['options'] );
		}

		$placeholder = '';
		if ( $type === 'select' && isset( $def['placeholder'] ) && is_string( $def['placeholder'] ) ) {
			$placeholder = sanitize_quick_form_label( 'text', $def['placeholder'] );
		}

		$allow_ac_override = array_key_exists( 'allowAutocompleteOverride', $def ) ? (bool) $def['allowAutocompleteOverride'] : false;

		$ov = isset( $overrides[ $key ] ) && is_array( $overrides[ $key ] ) ? $overrides[ $key ] : [];

		// Allowlisted override props only.
		foreach ( array_keys( $ov ) as $prop ) {
			if ( ! is_string( $prop ) ) {
				continue;
			}
			if ( ! in_array( $prop, [ 'label', 'enabled', 'required', 'autocomplete', 'optionLabels' ], true ) ) {
				unset( $ov[ $prop ] );
				$report['droppedProps'][] = [ 'field' => $key, 'prop' => $prop ];
			}
		}

		if ( $type !== 'select' && array_key_exists( 'optionLabels', $ov ) ) {
			unset( $ov['optionLabels'] );
			$report['droppedProps'][] = [ 'field' => $key, 'prop' => 'optionLabels' ];
		}

		// label override
		if ( array_key_exists( 'label', $ov ) ) {
			$raw  = is_string( $ov['label'] ) ? $ov['label'] : '';
			$next = sanitize_quick_form_label( $type, $raw );
			if ( $next !== $raw ) {
				$report['normalized'][] = [ 'field' => $key, 'prop' => 'label' ];
			}
			if ( $next !== '' ) {
				$label = $next;
			}
		}

		// enabled override
		if ( array_key_exists( 'enabled', $ov ) ) {
			$enabled = (bool) $ov['enabled'];
		}

		// Breaks are layout controls; input constraints and submitted values never apply.
		if ( $type === 'step-break' ) {
			$effective[ $key ] = [
				'type'     => $type,
				'label'    => $label,
				'enabled'  => $enabled,
				'required' => false,
			];
			continue;
		}

		// required override
		if ( array_key_exists( 'required', $ov ) ) {
			$required = (bool) $ov['required'];
		}

		// autocomplete override (optional per-field)
		if ( $allow_ac_override && array_key_exists( 'autocomplete', $ov ) ) {
			$raw = is_string( $ov['autocomplete'] ) ? trim( $ov['autocomplete'] ) : '';
			if ( $raw !== '' ) {
				$autocomplete = $raw;
			} else {
				$autocomplete = '';
			}
		} elseif ( array_key_exists( 'autocomplete', $ov ) ) {
			// Override present but not allowed => drop + report.
			$report['droppedProps'][] = [ 'field' => $key, 'prop' => 'autocomplete' ];
		}

		if ( $type === 'select' && isset( $ov['optionLabels'] ) && is_array( $ov['optionLabels'] ) ) {
			$options = apply_quick_form_select_option_label_overrides( $options, $ov['optionLabels'] );
		}

		$field_config = [
			'type'         => $type,
			'label'        => $label,
			'enabled'      => $enabled,
			'required'     => $required,
			'autocomplete' => $autocomplete,
		];

		if ( $validation !== '' ) {
			$field_config['validation'] = $validation;
		}

		if ( $type === 'number' || in_array( $validation, [ 'number', 'currency' ], true ) ) {
			$field_config['numberMode'] = $number_mode;
			$field_config['decimals']   = $decimals;

			if ( $min !== null ) {
				$field_config['min'] = $min;
			}

			if ( $max !== null ) {
				$field_config['max'] = $max;
			}
		}

		if ( $format === 'currency' || $validation === 'currency' ) {
			$field_config['format']         = 'currency';
			$field_config['currencySymbol'] = $currency_symbol;
		}

		if ( $style ) {
			$field_config['style'] = $style;
		}

		if ( $type === 'select' ) {
			$field_config['placeholder'] = $placeholder;
			$field_config['options'] = $options;
		}

		$effective[ $key ] = $field_config;
	}

	return [
		'configVersion' => (string) ( $registry['configVersion'] ?? PWIRE_QUICK_FORM_CONFIG_VERSION ),
		'order'         => $order,
		'fields'        => $effective,
		'report'        => $report,
	];
}
