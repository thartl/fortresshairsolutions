( () => {
	const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
	const POSTAL_CODE_COMPACT_RE =
		/^[ABCEGHJ-NPRSTVXY]\d[ABCEGHJ-NPRSTV-Z]\d[ABCEGHJ-NPRSTV-Z]\d$/i;

	const PAGE_LOADED_AT = Date.now();
	const stepControllers = new WeakMap();

	const getEl = ( id ) => ( id ? document.getElementById( id ) : null );

	const normalizeLabelText = ( value ) =>
		( value || '' )
			.replace( /\s*\*+\s*$/, '' )
			.replace( /\s+/g, ' ' )
			.trim();

	const getFieldLabel = ( el ) => {
		const labels = Array.from( el.labels || [] )
			.map( ( label ) => normalizeLabelText( label.textContent || '' ) )
			.filter( Boolean );

		if ( labels.length ) {
			return labels[ 0 ];
		}

		const name = ( el.getAttribute( 'name' ) || '' )
			.replace( /[_-]+/g, ' ' )
			.trim();

		return name || 'Field';
	};

	const getFieldErrorMessage = ( el, message ) =>
		`${ getFieldLabel( el ) }: ${ message }`;

	const getFieldByName = ( form, name ) =>
		Array.from( form.querySelectorAll( '.pwire-quick-form__input' ) ).find(
			( el ) => el.getAttribute( 'name' ) === name
		) || null;

	const escapeRegExp = ( value ) =>
		value.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );

	const normalizePostalCodeValue = ( value ) => {
		const compact = ( value || '' ).replace( /\s+/g, '' ).toUpperCase();

		if ( ! POSTAL_CODE_COMPACT_RE.test( compact ) ) {
			return '';
		}

		return `${ compact.slice( 0, 3 ) } ${ compact.slice( 3 ) }`;
	};

	const formatPostalCodeInput = ( el ) => {
		const value = el.value || '';
		if ( ! value.trim() ) {
			return;
		}

		const normalized = normalizePostalCodeValue( value );
		if ( normalized ) {
			el.value = normalized;
		}
	};

	const formatPostalCodeInputs = ( form ) => {
		form.querySelectorAll(
			'[data-pwire-validation="postal_code"]'
		).forEach( formatPostalCodeInput );
	};

	const getValidation = ( el ) => {
		const validation = ( el.dataset.pwireValidation || '' ).trim();
		if ( validation ) {
			return validation;
		}

		const type = ( el.getAttribute( 'type' ) || '' ).toLowerCase();
		if ( type === 'email' ) {
			return 'email';
		}
		if ( type === 'tel' ) {
			return 'tel';
		}
		if ( type === 'number' ) {
			return 'number';
		}

		return '';
	};

	const getNumberMode = ( el ) =>
		el.dataset.pwireNumberMode === 'decimal' ? 'decimal' : 'integer';

	const getDecimals = ( el ) => {
		const decimals = Number.parseInt( el.dataset.pwireDecimals || '', 10 );

		return Number.isFinite( decimals )
			? Math.max( 0, Math.min( 2, decimals ) )
			: 0;
	};

	const getNumberBoundsError = ( number, el ) => {
		const min =
			el.dataset.pwireMin !== undefined
				? Number( el.dataset.pwireMin )
				: NaN;
		const max =
			el.dataset.pwireMax !== undefined
				? Number( el.dataset.pwireMax )
				: NaN;

		if ( Number.isFinite( min ) && number < min ) {
			return `Please enter a value greater than or equal to ${ min }.`;
		}

		if ( Number.isFinite( max ) && number > max ) {
			return `Please enter a value less than or equal to ${ max }.`;
		}

		return '';
	};

	const parseNumberValue = ( value, el ) => {
		const mode = getNumberMode( el );
		const decimals = getDecimals( el );
		const raw = ( value || '' ).trim();

		if ( ! raw ) {
			return { valid: false, number: 0 };
		}

		if ( mode === 'integer' ) {
			if ( ! /^-?\d+$/.test( raw ) ) {
				return { valid: false, number: 0 };
			}

			return { valid: true, number: Number( raw ) };
		}

		if ( decimals < 1 ) {
			return { valid: false, number: 0 };
		}

		const pattern = new RegExp(
			`^-?(?:\\d+(?:\\.\\d{0,${ decimals }})?|\\.\\d{1,${ decimals }})$`
		);
		if ( ! pattern.test( raw ) ) {
			return { valid: false, number: 0 };
		}

		const number = Number( raw );
		return Number.isFinite( number )
			? { valid: true, number }
			: { valid: false, number: 0 };
	};

	const getCurrencySymbol = ( el ) => {
		const symbol = ( el.dataset.pwireCurrencySymbol || '$' ).trim();

		return symbol || '$';
	};

	const parseCurrencyValue = ( value, el ) => {
		const mode = getNumberMode( el );
		const decimals = getDecimals( el );
		const symbol = getCurrencySymbol( el );
		const symbolRe = new RegExp( escapeRegExp( symbol ), 'g' );
		const raw = ( value || '' )
			.trim()
			.replace( symbolRe, '' )
			.replace( /\$/g, '' )
			.replace( /[,\s]/g, '' );

		if ( ! raw || raw === '-' || raw === '.' || raw === '-.' ) {
			return { valid: false, number: 0 };
		}

		if ( mode === 'integer' ) {
			const match = raw.match( /^-?\d+(?:\.\d*)?$/ );
			if ( ! match ) {
				return { valid: false, number: 0 };
			}

			const number = Math.trunc( Number( match[ 0 ] ) );
			return Number.isFinite( number )
				? { valid: true, number }
				: { valid: false, number: 0 };
		}

		if ( decimals < 1 ) {
			return { valid: false, number: 0 };
		}

		const pattern = new RegExp(
			`^-?(?:\\d+(?:\\.\\d{0,${ decimals }})?|\\.\\d{1,${ decimals }})$`
		);
		if ( ! pattern.test( raw ) ) {
			return { valid: false, number: 0 };
		}

		const number = Number( raw );
		return Number.isFinite( number )
			? { valid: true, number }
			: { valid: false, number: 0 };
	};

	const formatCurrencyValue = ( number, el ) => {
		const decimals = getDecimals( el );
		const symbol = getCurrencySymbol( el );
		const negative = number < 0 ? '-' : '';
		const fixed = Math.abs( number ).toFixed( decimals );
		const parts = fixed.split( '.' );
		parts[ 0 ] = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, ',' );

		return `${ negative }${ symbol } ${ parts.join( '.' ) }`;
	};

	const prefixCurrencySymbol = ( el ) => {
		const value = el.value || '';
		if ( ! /\d/.test( value ) ) {
			return;
		}

		const symbol = getCurrencySymbol( el );
		const trimmed = value.trim();
		if ( trimmed.startsWith( `-${ symbol }` ) ) {
			el.value = `-${ symbol } ${ trimmed
				.slice( symbol.length + 1 )
				.trimStart() }`;
			return;
		}
		if ( trimmed.startsWith( symbol ) ) {
			el.value = `${ symbol } ${ trimmed
				.slice( symbol.length )
				.trimStart() }`;
			return;
		}

		const symbolRe = new RegExp( escapeRegExp( symbol ), 'g' );
		const withoutSymbol = value
			.replace( symbolRe, '' )
			.replace( /\$/g, '' )
			.trimStart();
		if ( withoutSymbol.startsWith( '-' ) ) {
			el.value = `-${ symbol } ${ withoutSymbol
				.replace( /^-+/, '' )
				.trimStart() }`;
			return;
		}

		el.value = `${ symbol } ${ withoutSymbol }`;
	};

	const formatCurrencyInput = ( el ) => {
		const value = el.value || '';
		if ( ! value.trim() ) {
			return;
		}

		const parsed = parseCurrencyValue( value, el );
		if ( parsed.valid ) {
			el.value = formatCurrencyValue( parsed.number, el );
		}
	};

	const formatCurrencyInputs = ( form ) => {
		form.querySelectorAll( '[data-pwire-validation="currency"]' ).forEach(
			formatCurrencyInput
		);
	};

	const seedLoadedAt = ( form ) => {
		const input = form.querySelector( 'input[name="pwire_loaded_at"]' );
		if ( ! input ) {
			return;
		}

		if ( ! input.value ) {
			input.value = String( PAGE_LOADED_AT );
		}
	};

	const seedLoadedAtAll = () => {
		document
			.querySelectorAll( '.pwire-quick-form__form' )
			.forEach( seedLoadedAt );
	};

	const getSubmitButton = ( form ) =>
		form.querySelector( 'button[type="submit"]' );

	const ensureSpinner = ( buttonEl ) => {
		if ( ! buttonEl ) {
			return;
		}

		if ( buttonEl.querySelector( '.pwire-quick-form__spinner' ) ) {
			return;
		}

		const spinner = document.createElement( 'span' );
		spinner.className = 'pwire-quick-form__spinner';
		spinner.setAttribute( 'aria-hidden', 'true' );

		buttonEl.insertBefore( spinner, buttonEl.firstChild );
	};

	const setSubmittingUi = ( form, isSubmitting ) => {
		form.querySelectorAll( '[data-pwire-back], [data-pwire-next]' ).forEach( ( button ) => {
			button.disabled = isSubmitting;
		} );
		const btn = getSubmitButton( form );
		if ( ! btn ) {
			return;
		}

		ensureSpinner( btn );

		if ( isSubmitting ) {
			form.dataset.pwireSubmitting = '1';
			form.setAttribute( 'aria-busy', 'true' );

			btn.classList.add( 'is-loading' );
			btn.disabled = true;
			btn.setAttribute( 'aria-disabled', 'true' );
			return;
		}

		delete form.dataset.pwireSubmitting;
		form.removeAttribute( 'aria-busy' );

		btn.classList.remove( 'is-loading' );
		btn.disabled = false;
		btn.removeAttribute( 'aria-disabled' );
	};

	const setHidden = ( el, hidden ) => {
		if ( ! el ) {
			return;
		}
		if ( hidden ) {
			el.setAttribute( 'hidden', '' );
		} else {
			el.removeAttribute( 'hidden' );
		}
	};

	const clearErrors = ( form, errorsEl ) => {
		if ( errorsEl ) {
			errorsEl.textContent = '';
			setHidden( errorsEl, true );
		}

		form.querySelectorAll( '[aria-invalid="true"]' ).forEach( ( el ) => {
			el.removeAttribute( 'aria-invalid' );
		} );
	};

	const showErrors = ( form, errorsEl, errors ) => {
		if ( ! errorsEl ) {
			return;
		}

		const normalizeMsg = ( msg ) => {
			if ( typeof msg !== 'string' ) {
				return '';
			}
			const trimmed = msg.trim();
			if ( ! trimmed ) {
				return '';
			}
			return trimmed.charAt( 0 ).toUpperCase() + trimmed.slice( 1 );
		};

		const message = document.createElement( 'p' );
		message.className = 'pwire-quick-form__errors-message';
		message.textContent =
			'There was a problem with your submission. Please review the fields below.';

		const ul = document.createElement( 'ul' );
		ul.className = 'pwire-quick-form__errors-list';

		( Array.isArray( errors ) ? errors : [] ).forEach( ( msg ) => {
			const li = document.createElement( 'li' );
			li.textContent = normalizeMsg( msg );
			ul.appendChild( li );
		} );

		errorsEl.textContent = '';
		errorsEl.appendChild( message );
		errorsEl.appendChild( ul );
		setHidden( errorsEl, false );

		if ( typeof errorsEl.scrollIntoView === 'function' ) {
			errorsEl.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		}

		const firstInvalid = form.querySelector( '[aria-invalid="true"]' );
		if ( firstInvalid && typeof firstInvalid.focus === 'function' ) {
			stepControllers.get( form )?.reveal( firstInvalid );
			setTimeout( () => {
				firstInvalid.focus();
			}, 700 );
		}
	};

	const normalizeServerErrors = ( form, errors, fallbackMessage ) => {
		const messages = [];

		if ( Array.isArray( errors ) ) {
			errors.forEach( ( error ) => {
				if ( typeof error === 'string' && error.trim() ) {
					messages.push( error.trim() );
				}
			} );
		} else if ( errors && typeof errors === 'object' ) {
			Object.keys( errors ).forEach( ( key ) => {
				const error = errors[ key ];
				if ( typeof error !== 'string' || ! error.trim() ) {
					return;
				}

				const el = key === 'form' ? null : getFieldByName( form, key );
				if ( el ) {
					el.setAttribute( 'aria-invalid', 'true' );
					messages.push( getFieldErrorMessage( el, error.trim() ) );
					return;
				}

				messages.push( error.trim() );
			} );
		}

		if ( messages.length ) {
			return messages;
		}

		return [ fallbackMessage || 'Please check the form and try again.' ];
	};

	const validate = ( form, activeFields = null ) => {
		const errors = [];

		const inputs = Array.from(
			form.querySelectorAll( '.pwire-quick-form__input' )
		);
		inputs.forEach( ( el ) => {
			if ( activeFields && ! activeFields.some( ( field ) => field.contains( el ) ) ) {
				return;
			}
			const type = ( el.getAttribute( 'type' ) || '' ).toLowerCase();
			const validation = getValidation( el );
			const required = el.hasAttribute( 'required' );
			const value =
				type === 'checkbox'
					? el.checked
						? '1'
						: ''
					: ( el.value || '' ).trim();

			if ( required && ! value ) {
				el.setAttribute( 'aria-invalid', 'true' );
				errors.push(
					getFieldErrorMessage( el, 'this field is required.' )
				);
				return;
			}

			if ( type === 'checkbox' ) {
				return;
			}

			if ( value && validation === 'email' && ! EMAIL_RE.test( value ) ) {
				el.setAttribute( 'aria-invalid', 'true' );
				errors.push(
					getFieldErrorMessage(
						el,
						'please enter a valid email address.'
					)
				);
				return;
			}

			if ( value && validation === 'tel' ) {
				const digits = value.replace( /[^\d]/g, '' );

				// If user typed something, require enough digits to consider it a phone number.
				if ( digits.length < 7 ) {
					el.setAttribute( 'aria-invalid', 'true' );
					errors.push(
						getFieldErrorMessage(
							el,
							'please enter a valid phone number.'
						)
					);
				}
				return;
			}

			if ( value && validation === 'postal_code' ) {
				if ( ! normalizePostalCodeValue( value ) ) {
					el.setAttribute( 'aria-invalid', 'true' );
					errors.push(
						getFieldErrorMessage(
							el,
							'please enter a valid Canadian postal code.'
						)
					);
				}
				return;
			}

			if ( value && validation === 'number' ) {
				const parsed = parseNumberValue( value, el );
				if ( ! parsed.valid ) {
					el.setAttribute( 'aria-invalid', 'true' );
					errors.push(
						getFieldErrorMessage(
							el,
							getNumberMode( el ) === 'integer'
								? 'Please enter a whole number.'
								: 'Please enter a valid number.'
						)
					);
					return;
				}

				const boundsError = getNumberBoundsError( parsed.number, el );
				if ( boundsError ) {
					el.setAttribute( 'aria-invalid', 'true' );
					errors.push( getFieldErrorMessage( el, boundsError ) );
				}
				return;
			}

			if ( value && validation === 'currency' ) {
				const parsed = parseCurrencyValue( value, el );
				if ( ! parsed.valid ) {
					el.setAttribute( 'aria-invalid', 'true' );
					errors.push(
						getFieldErrorMessage(
							el,
							'please enter a valid amount.'
						)
					);
					return;
				}

				const boundsError = getNumberBoundsError( parsed.number, el );
				if ( boundsError ) {
					el.setAttribute( 'aria-invalid', 'true' );
					errors.push( getFieldErrorMessage( el, boundsError ) );
				}
			}
		} );

		return errors;
	};

	const trackZarazLeadSubmit = async ( form ) => {
		try {
			const track = window.zaraz?.track;
			if ( typeof track !== 'function' ) {
				return;
			}

			const blockUidEl = form.querySelector(
				'input[name="pwire_block_uid"]'
			);
			const blockUid = blockUidEl
				? ( blockUidEl.value || '' ).trim()
				: '';

			await track.call( window.zaraz, 'quick_form_submit_success', {
				form_type: 'quick_form',
				form_id: blockUid || form.getAttribute( 'id' ) || '',
			} );
		} catch ( err ) {
			// Analytics failures must never retry an accepted form submission.
		}
	};

	const submitViaRest = async ( form, restUrl ) => {
		const fd = new FormData( form );

		const res = await fetch( restUrl, {
			method: 'POST',
			body: fd,
			credentials: 'same-origin',
			headers: {
				Accept: 'application/json',
			},
		} );

		let json = null;
		try {
			json = await res.json();
		} catch {
			// noop
		}

		// If we got a structured JSON response, handle it even on HTTP 400.
		if ( json && typeof json === 'object' ) {
			if ( json.success === true ) {
				return {
					ok: true,
					message: json.message || '',
					isSpam: json.is_spam === true,
				};
			}

			if ( json.success === false ) {
				const msg =
					( typeof json.message === 'string' &&
						json.message.trim() ) ||
					'Please check the form and try again.';
				return {
					ok: false,
					errors: normalizeServerErrors( form, json.errors, msg ),
					fallback: false,
				};
			}
		}

		// Otherwise, if the HTTP status is not ok, treat it as a transport/server failure and fallback.
		if ( ! res.ok ) {
			return {
				ok: false,
				errors: [ 'Submission failed. Please try again.' ],
				fallback: true,
			};
		}

		return {
			ok: false,
			errors: [ 'Submission failed. Please try again.' ],
			fallback: true,
		};
	};

	const isSameOriginUrl = ( maybeUrl ) => {
		if ( typeof maybeUrl !== 'string' ) {
			return false;
		}

		const trimmed = maybeUrl.trim();
		if ( ! trimmed ) {
			return false;
		}

		try {
			const url = new URL( trimmed, window.location.href );
			return url.origin === window.location.origin;
		} catch {
			return false;
		}
	};

	const setupSteps = ( form, errorsEl ) => {
		const steps = [];
		let fields = [];
		Array.from( form.children ).forEach( ( child ) => {
			if ( child.hasAttribute( 'data-pwire-step-break' ) && fields.length ) {
				steps.push( fields );
				fields = [];
			} else if ( child.classList.contains( 'pwire-quick-form__field' ) ) {
				fields.push( child );
			}
		} );
		if ( fields.length ) {
			steps.push( fields );
		}
		// Ignore leading, trailing and consecutive breaks; never create empty steps.
		if ( steps.length < 2 ) {
			return null;
		}

		const back = form.querySelector( '[data-pwire-back]' );
		const next = form.querySelector( '[data-pwire-next]' );
		const submit = getSubmitButton( form );
		if ( ! back || ! next || ! submit ) {
			return null;
		}
		const progress = document.createElement( 'p' );
		progress.className = 'pwire-quick-form__progress';
		progress.tabIndex = -1;
		progress.setAttribute( 'aria-live', 'polite' );
		form.prepend( progress );
		form.dataset.pwireMultistep = '1';
		let current = 0;
		const show = ( index, focus = false ) => {
			current = index;
			steps.forEach( ( step, stepIndex ) => step.forEach( ( field ) => {
				setHidden( field, stepIndex !== current );
			} ) );
			progress.textContent = ( form.dataset.stepLabel || 'Step %1$d of %2$d' )
				.replace( '%1$d', String( current + 1 ) ).replace( '%2$d', String( steps.length ) );
			setHidden( back, current === 0 );
			setHidden( next, current === steps.length - 1 );
			setHidden( submit, current !== steps.length - 1 );
			if ( focus ) {
				progress.focus();
				progress.scrollIntoView( { block: 'start' } );
			}
		};
		const advance = () => {
			if ( form.dataset.pwireSubmitting === '1' || current === steps.length - 1 ) {
				return;
			}
			clearErrors( form, errorsEl );
			formatPostalCodeInputs( form );
			formatCurrencyInputs( form );
			const errors = validate( form, steps[ current ] );
			if ( errors.length ) {
				showErrors( form, errorsEl, errors );
				return;
			}
			show( current + 1, true );
		};
		back.addEventListener( 'click', () => {
			if ( current > 0 && form.dataset.pwireSubmitting !== '1' ) {
				clearErrors( form, errorsEl );
				show( current - 1, true );
			}
		} );
		next.addEventListener( 'click', advance );
		form.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Enter' && ! event.isComposing && event.target.matches( 'input.pwire-quick-form__input' ) && current < steps.length - 1 ) {
				event.preventDefault();
				advance();
			}
		} );
		form.addEventListener( 'reset', () => {
			clearErrors( form, errorsEl );
			show( 0 );
		} );
		show( 0 );
		return {
			isLast: () => current === steps.length - 1,
			advance,
			reveal: ( input ) => {
				const index = steps.findIndex( ( step ) => step.some( ( field ) => field.contains( input ) ) );
				if ( index !== -1 ) {
					show( index );
				}
			},
		};
	};

	const enhanceForm = ( form ) => {
		// Prevent double-binding if this script runs more than once.
		if ( form.dataset.pwireEnhanced === '1' ) {
			return;
		}
		form.dataset.pwireEnhanced = '1';

		form.noValidate = true;
		seedLoadedAt( form );

		const restUrl = form.dataset.restUrl || '';
		const statusId = form.dataset.statusId || '';
		const errorsId = form.dataset.errorsId || '';

		const statusEl = getEl( statusId );
		const errorsEl = getEl( errorsId );
		const steps = setupSteps( form, errorsEl );
		if ( steps ) {
			stepControllers.set( form, steps );
		}

		const confirmationMessage =
			form.dataset.confirmationMessage ||
			( statusEl ? statusEl.textContent.trim() : '' ) ||
			'Thank you! We’ll be in touch soon.';

		form.querySelectorAll(
			'[data-pwire-validation="postal_code"]'
		).forEach( ( el ) => {
			el.addEventListener( 'blur', () => formatPostalCodeInput( el ) );
		} );

		form.querySelectorAll( '[data-pwire-validation="currency"]' ).forEach(
			( el ) => {
				el.addEventListener( 'input', () =>
					prefixCurrencySymbol( el )
				);
				el.addEventListener( 'blur', () => formatCurrencyInput( el ) );
			}
		);

		const handleSubmit = async ( e ) => {
			// Prevent double submissions for BOTH REST and plain POST.
			if ( form.dataset.pwireSubmitting === '1' ) {
				e.preventDefault();
				return;
			}

			clearErrors( form, errorsEl );
			if ( steps && ! steps.isLast() ) {
				e.preventDefault();
				steps.advance();
				return;
			}
			formatPostalCodeInputs( form );
			formatCurrencyInputs( form );

			const errs = validate( form );
			if ( errs.length ) {
				e.preventDefault();
				showErrors( form, errorsEl, errs );
				return;
			}

			const loadedAtEl = form.querySelector(
				'input[name="pwire_loaded_at"]'
			);
			const deltaEl = form.querySelector(
				'input[name="pwire_delta_ms"]'
			);

			const loadedAt = loadedAtEl
				? parseInt( loadedAtEl.value || '0', 10 )
				: 0;
			const now = Date.now();

			if ( deltaEl ) {
				deltaEl.value =
					loadedAt > 0 ? String( Math.max( 0, now - loadedAt ) ) : '';
			}

			// Set UI immediately so even "plain POST" is locked after first submit.
			setSubmittingUi( form, true );

			// Only do REST enhancement when restUrl is same-origin and fetch exists.
			// Otherwise, allow default form POST (admin-post.php) to proceed.
			if (
				! restUrl ||
				typeof fetch !== 'function' ||
				! isSameOriginUrl( restUrl )
			) {
				return;
			}

			e.preventDefault();

			try {
				let result;

				try {
					result = await submitViaRest( form, restUrl );
				} catch ( err ) {
					form.removeEventListener( 'submit', handleSubmit );
					form.submit();
					return;
				}

				if ( result.ok ) {
					if ( statusEl ) {
						statusEl.textContent = confirmationMessage;
						setHidden( statusEl, false );
					}

					setHidden( errorsEl, true );
					form.setAttribute( 'hidden', '' );

					if ( result.isSpam !== true ) {
						await trackZarazLeadSubmit( form );
					}

					return;
				}

				showErrors(
					form,
					errorsEl,
					result.errors || [ 'Please try again.' ]
				);

				if ( result.fallback ) {
					form.removeEventListener( 'submit', handleSubmit );
					form.submit();
				}
			} finally {
				setSubmittingUi( form, false );
			}
		};

		form.addEventListener( 'submit', handleSubmit );
	};

	seedLoadedAtAll();

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', seedLoadedAtAll, {
			once: true,
		} );
	}

	const forms = document.querySelectorAll(
		'.pwire-quick-form__form[data-rest-url]'
	);
	forms.forEach( enhanceForm );
} )();
