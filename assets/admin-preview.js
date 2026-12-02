/* global jQuery, wp, ppcamAdmin */
( function ( $ ) {
	'use strict';

	const hex = /^#(?:[a-f0-9]{3}|[a-f0-9]{6})$/i;
	const token = '{lead_time}';
	const { __, _n, sprintf } = wp.i18n;
	const inheritedRules = new WeakMap();
	const examples = {
		instock: __( 'Available now', 'custom-availability-messages-for-woocommerce' ),
		lowstock: __( 'Only a few left in stock', 'custom-availability-messages-for-woocommerce' ),
		onbackorder: __( 'Available to order', 'custom-availability-messages-for-woocommerce' ),
		outofstock: __( 'Currently out of stock', 'custom-availability-messages-for-woocommerce' ),
	};
	const timedExamples = {
		/* translators: Keep the {lead_time} token unchanged. */
		instock: __( 'In stock (ships in {lead_time})', 'custom-availability-messages-for-woocommerce' ),
		/* translators: Keep the {lead_time} token unchanged. */
		onbackorder: __( 'Available to order (ships in {lead_time})', 'custom-availability-messages-for-woocommerce' ),
	};

	function inherited( rule ) {
		if ( ! inheritedRules.has( rule ) ) {
			inheritedRules.set( rule, JSON.parse( rule.dataset.ppcamInherited ) );
		}
		return inheritedRules.get( rule );
	}

	function inStock( rule ) {
		return rule.closest( '.ppcam-fields' ).querySelector( '[data-ppcam-state="instock"]' );
	}

	function number( value ) {
		return String( value ).replace( /\B(?=(\d{3})+(?!\d))/g, () => ppcamAdmin.separator );
	}

	function formatLead( { min, max, unit }, short ) {
		/* translators: 1: Minimum time, 2: Maximum time. */
		const range = min === max ? number( min ) : sprintf( __( '%1$s–%2$s', 'custom-availability-messages-for-woocommerce' ), number( min ), number( max ) );
		let format;
		switch ( unit ) {
			case 'hours':
				/* translators: %s: Number of hours or a range. */
				format = _n( '%s hour', '%s hours', max, 'custom-availability-messages-for-woocommerce' );
				break;
			case 'business_days':
				/* translators: %s: Number of business days or a range. */
				format = _n( '%s business day', '%s business days', max, 'custom-availability-messages-for-woocommerce' );
				break;
			default:
				if ( short ) {
					/* translators: %s: Number of calendar days or a range. */
					format = _n( '%s day', '%s days', max, 'custom-availability-messages-for-woocommerce' );
				} else {
					/* translators: %s: Number of calendar days or a range. */
					format = _n( '%s calendar day', '%s calendar days', max, 'custom-availability-messages-for-woocommerce' );
				}
		}
		return sprintf( format, range );
	}

	function effectiveLead( rule ) {
		const mode = rule.querySelector( '[data-ppcam-lead-mode]' ).value;
		if ( mode === 'none' ) {
			return { rule: { mode } };
		}
		if ( mode === 'inherit' ) {
			const stored = inherited( rule ).lead;
			if ( stored || rule.dataset.ppcamState !== 'lowstock' ) {
				return stored;
			}
			const source = inStock( rule );
			const fallback = effectiveLead( source );
			return fallback?.rule && ! fallback.label ? { ...fallback, label: source.querySelector( 'legend' ).textContent.trim() } : fallback;
		}

		const minField = rule.querySelector( '[data-ppcam-lead-min]' );
		const maxField = rule.querySelector( '[data-ppcam-lead-max]' );
		const unit = rule.querySelector( '[data-ppcam-lead-unit]' ).value;
		const rawMax = maxField.value === '' ? minField.value : maxField.value;
		const min = Number( minField.value );
		const max = Number( rawMax );
		const limit = ppcamAdmin.limits[ unit ];
		if ( minField.validity.badInput || maxField.validity.badInput || ! /^\d+$/.test( minField.value ) || ! /^\d+$/.test( rawMax ) || min > max || max > limit ) {
			return { invalid: true };
		}
		return { rule: { mode, min, max, unit } };
	}

	function messageText( value ) {
		return value.replace( /<[^>]*>/g, '' ).replace( /%[a-f\d]{2}/gi, '' ).replace( /[\t\r\n ]+/g, ' ' ).trim();
	}

	function calendarFormat( rule ) {
		const own = rule.querySelector( '[data-ppcam-calendar-format]' ).value;
		const next = inherited( rule );
		if ( own !== 'inherit' ) {
			return own;
		}
		if ( ! next.calendar_format && ! next.lead && rule.dataset.ppcamState === 'lowstock' && rule.querySelector( '[data-ppcam-lead-mode]' ).value === 'inherit' ) {
			return calendarFormat( inStock( rule ) );
		}
		return next.calendar_format;
	}

	function effectiveMessage( rule ) {
		const mode = rule.querySelector( '[data-ppcam-mode]' ).value;
		const text = messageText( rule.querySelector( '[data-ppcam-text]' ).value );
		if ( mode === 'hide' ) {
			return { mode };
		}
		if ( mode === 'custom' && text !== '' ) {
			return {
				mode,
				text,
				color: rule.querySelector( '[data-ppcam-color]' ).value,
				template: rule.querySelector( '[data-ppcam-template]' ).checked,
				fallback: messageText( rule.querySelector( '[data-ppcam-fallback]' ).value ),
			};
		}
		return inherited( rule ).message || ( rule.dataset.ppcamState === 'lowstock' ? effectiveMessage( inStock( rule ) ) : null );
	}

	function refreshLead( rule ) {
		const leadFields = rule.querySelector( '[data-ppcam-lead-fields]' );
		const display = rule.querySelector( '[data-ppcam-effective]' );
		const error = rule.querySelector( '[data-ppcam-validation]' );
		const minField = rule.querySelector( '[data-ppcam-lead-min]' );
		const mode = rule.querySelector( '[data-ppcam-lead-mode]' ).value;
		const unit = rule.querySelector( '[data-ppcam-lead-unit]' ).value;
		leadFields.hidden = mode !== 'set';
		for ( const input of leadFields.querySelectorAll( 'input, select' ) ) {
			input.disabled = leadFields.hidden;
			if ( input instanceof HTMLInputElement ) {
				input.max = ppcamAdmin.limits[ unit ];
			}
		}

		const effective = effectiveLead( rule );
		const formatFields = rule.querySelector( '[data-ppcam-calendar-format-fields]' );
		formatFields.hidden = ( mode === 'set' ? unit : effective?.rule?.unit ) !== 'calendar_days';
		formatFields.querySelector( 'select' ).disabled = formatFields.hidden;
		const invalid = mode === 'set' && effective?.invalid;
		/* translators: %d: Greatest allowed value in the selected unit. */
		const validation = invalid ? sprintf( __( 'Enter whole numbers from 0 to %d. The maximum must be at least the minimum.', 'custom-availability-messages-for-woocommerce' ), ppcamAdmin.limits[ unit ] ) : '';
		minField.setCustomValidity( validation );
		error.textContent = validation;
		error.hidden = ! invalid;
		if ( invalid ) {
			minField.setAttribute( 'aria-invalid', 'true' );
		} else {
			minField.removeAttribute( 'aria-invalid' );
		}

		let status = __( 'No lead time configured', 'custom-availability-messages-for-woocommerce' );
		if ( effective?.rule?.mode === 'set' ) {
			status = formatLead( effective.rule, effective.rule.unit === 'calendar_days' && calendarFormat( rule ) === 'short' );
		} else if ( effective?.rule?.mode === 'none' ) {
			status = __( 'Inheritance stopped', 'custom-availability-messages-for-woocommerce' );
		}
		/* translators: 1: Effective lead time or status, 2: Settings scope. */
		display.textContent = effective?.label ? sprintf( __( '%1$s from %2$s', 'custom-availability-messages-for-woocommerce' ), status, effective.label ) : ( invalid ? '' : status );
		return effective?.rule?.mode === 'set' ? status : null;
	}

	function refresh( rule ) {
		const mode = rule.querySelector( '[data-ppcam-mode]' ).value;
		const fields = rule.querySelector( '[data-ppcam-fields]' );
		const text = rule.querySelector( '[data-ppcam-text]' );
		const color = rule.querySelector( '[data-ppcam-color]' );
		const clear = rule.querySelector( '[data-ppcam-clear]' );
		const preview = rule.querySelector( '[data-ppcam-preview]' );
		const variation = rule.closest( '.ppcam-variation' );
		const templateFields = rule.querySelector( '[data-ppcam-template-fields]' );
		const fallback = rule.querySelector( '[data-ppcam-fallback]' );

		fields.hidden = mode !== 'custom';
		templateFields.hidden = ! text.value.includes( token );
		fallback.disabled = templateFields.hidden;
		clear.disabled = color.value === '';
		if ( ! fields.hidden && ( ! variation || variation.open ) && ! color.dataset.ppcamPicker ) {
			color.dataset.ppcamPicker = 'ready';
			let publishing = true;
			const notify = () => {
				if ( ! publishing ) {
					publishing = true;
					color.dispatchEvent( new Event( 'change', { bubbles: true } ) );
					publishing = false;
				}
			};
			$( color ).wpColorPicker( {
				change: notify,
				clear: notify,
			} );
			publishing = false;
		}

		const lead = refreshLead( rule );
		const state = rule.dataset.ppcamState;
		const example = ( lead && timedExamples[ state ] ) || examples[ state ];
		const showExample = ! fields.hidden && text.value === '';
		const examplePreview = rule.querySelector( '[data-ppcam-example-preview]' );
		text.placeholder = example;
		rule.querySelector( '[data-ppcam-example]' ).disabled = ! showExample;
		examplePreview.hidden = ! showExample;
		examplePreview.querySelector( 'span' ).textContent = lead ? example.replaceAll( token, lead ) : example;

		const effective = effectiveMessage( rule );
		let message = effective?.text || '';
		const replacementOff = ! lead && ! effective?.template && message.includes( token );
		if ( effective?.template && message.includes( token ) ) {
			message = lead ? message.replaceAll( token, lead ) : ( effective.fallback && ! effective.fallback.includes( token ) ? effective.fallback : '' );
		} else if ( replacementOff ) {
			message = __( 'Enable token replacement to preview this message.', 'custom-availability-messages-for-woocommerce' );
		}
		preview.textContent = effective?.mode === 'hide' ? preview.dataset.ppcamHidden : ( message || preview.dataset.ppcamDefault );
		preview.style.color = message && ! replacementOff && hex.test( effective?.color || '' ) ? effective.color : '';
	}

	function refreshAll( root ) {
		root.querySelectorAll( '.ppcam-rule' ).forEach( refresh );
	}

	function publishMessage( text ) {
		text.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		text.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		text.focus();
	}

	$( function () {
		refreshAll( document );

		$( document ).on( 'input change', '[data-ppcam-mode], [data-ppcam-color], [data-ppcam-text], [data-ppcam-template], [data-ppcam-fallback], [data-ppcam-lead-mode], [data-ppcam-lead-min], [data-ppcam-lead-max], [data-ppcam-lead-unit], [data-ppcam-calendar-format]', function () {
			const rule = this.closest( '.ppcam-rule' );
			refresh( rule );
			if ( rule.dataset.ppcamState === 'instock' ) {
				refresh( rule.closest( '.ppcam-fields' ).querySelector( '[data-ppcam-state="lowstock"]' ) );
			}
		} );
		$( document ).on( 'click', '[data-ppcam-insert]', function () {
			const rule = this.closest( '.ppcam-rule' );
			const text = rule.querySelector( '[data-ppcam-text]' );
			const before = text.value.slice( 0, text.selectionStart );
			text.setRangeText( ( before && ! /\s$/.test( before ) ? ' ' : '' ) + token, text.selectionStart, text.selectionEnd, 'end' );
			rule.querySelector( '[data-ppcam-template]' ).checked = true;
			publishMessage( text );
		} );
		$( document ).on( 'click', '[data-ppcam-example]', function () {
			const rule = this.closest( '.ppcam-rule' );
			const text = rule.querySelector( '[data-ppcam-text]' );
			if ( this.disabled || text.value !== '' ) {
				return;
			}
			text.value = text.placeholder;
			rule.querySelector( '[data-ppcam-template]' ).checked = text.value.includes( token );
			publishMessage( text );
		} );
		$( document ).on( 'click', '[data-ppcam-clear]', function () {
			const color = this.closest( '.ppcam-rule' ).querySelector( '[data-ppcam-color]' );
			color.value = '';
			color.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			const toggler = color.closest( '.wp-picker-container' )?.querySelector( '.wp-color-result' );
			( toggler || color ).focus();
		} );
		$( '#woocommerce-product-data' ).on( 'woocommerce_variations_loaded woocommerce_variations_added', function () {
			refreshAll( this );
		} );
		document.addEventListener( 'click', ( event ) => {
			if ( ! ( event.target instanceof Element ) || ! event.target.closest( '.save-variation-changes' ) ) {
				return;
			}
			const invalid = Array.from( document.querySelectorAll( '.ppcam-variation [data-ppcam-lead-min]:invalid' ) ).find( ( input ) => ! input.disabled );
			if ( invalid ) {
				event.preventDefault();
				event.stopImmediatePropagation();
				invalid.closest( '.ppcam-variation' ).open = true;
				invalid.closest( '.ppcam-lead' ).open = true;
				invalid.reportValidity();
			}
		}, true );
		document.addEventListener( 'toggle', ( event ) => {
			if ( event.target instanceof HTMLDetailsElement && event.target.matches( '.ppcam-variation[open]' ) ) {
				refreshAll( event.target );
			}
		}, true );

		const addCategory = document.querySelector( '#addtag .ppcam-fields' );
		if ( addCategory ) {
			$( document ).on( 'ajaxSuccess', ( event, xhr, request ) => {
				const data = new URLSearchParams( request.data );
				if ( data.get( 'action' ) !== 'add-tag' || data.get( 'taxonomy' ) !== 'product_cat' || ! xhr.responseXML?.querySelector( 'response term' ) ) {
					return;
				}
				addCategory.querySelectorAll( '.ppcam-rule' ).forEach( ( rule ) => {
					rule.querySelector( '[data-ppcam-mode]' ).value = 'inherit';
					rule.querySelector( '[data-ppcam-text]' ).value = '';
					rule.querySelector( '[data-ppcam-template]' ).checked = false;
					rule.querySelector( '[data-ppcam-fallback]' ).value = '';
					rule.querySelector( '[data-ppcam-lead-mode]' ).value = 'inherit';
					rule.querySelector( '[data-ppcam-lead-min]' ).value = '';
					rule.querySelector( '[data-ppcam-lead-max]' ).value = '';
					rule.querySelector( '[data-ppcam-lead-unit]' ).value = 'calendar_days';
					rule.querySelector( '[data-ppcam-calendar-format]' ).value = 'inherit';
					const color = rule.querySelector( '[data-ppcam-color]' );
					color.value = '';
					color.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				} );
				document.getElementById( 'ppcam_category_priority' ).value = '0';
			} );
		}
	} );
}( jQuery ) );
