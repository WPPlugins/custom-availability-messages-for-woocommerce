( function () {
	'use strict';

	const marker = '[data-ppcam-quantity]';
	const formSelector = 'form.cart, form.wp-block-woocommerce-add-to-cart-with-options';
	const blocksForm = 'wp-block-woocommerce-add-to-cart-with-options';
	const payloads = new WeakMap();

	function update( holder, id, quantity ) {
		if ( ! payloads.has( holder ) ) {
			const base = holder.querySelector( ':scope > [data-ppcam-stock]' );
			const alternate = document.createElement( holder.dataset.ppcamKind === 'block' ? 'div' : 'p' );
			alternate.className = holder.dataset.ppcamKind === 'block'
				? 'wc-block-components-product-stock-indicator wp-block-woocommerce-product-stock-indicator wc-block-components-product-stock-indicator--available-on-backorder'
				: 'stock available-on-backorder';
			alternate.hidden = true;
			holder.append( alternate );
			if ( ! holder.closest( '[aria-live], [role="alert"], [role="status"]' ) ) {
				holder.setAttribute( 'aria-live', 'polite' );
				holder.setAttribute( 'aria-atomic', 'true' );
				// The purchase form and the stock indicator share one announcement region.
				base.querySelector( '[aria-live]' )?.removeAttribute( 'aria-live' );
			}
			payloads.set( holder, { base, alternate, messages: JSON.parse( holder.dataset.ppcamMessages ) } );
		}

		const data = payloads.get( holder );
		const { base, alternate, messages } = data;
		const message = messages[ id ];
		const active = message && Number.isFinite( quantity ) && quantity > message.limit ? message : null;
		if ( data.active === active ) {
			return;
		}
		data.active = active;
		alternate.textContent = active?.text ?? '';
		alternate.style.color = active?.color ?? '';
		base.hidden = !! active;
		alternate.hidden = ! active?.text;
	}

	const forms = Array.from( document.querySelectorAll( formSelector ) ).map( form => ( {
		form,
		id: form.querySelector( '[name="product_id"], [name="add-to-cart"]' )?.value,
		block: form.classList.contains( blocksForm ),
	} ) );

	forms.forEach( ( { form, id, block } ) => {
		const outside = Array.from( document.querySelectorAll( marker ) ).filter( holder => (
			! holder.closest( formSelector ) && holder.dataset.ppcamQuantity === id
			&& ( holder.dataset.ppcamKind === 'block' ) === block
			&& forms.filter( other => other.id === id && other.block === block ).length === 1
		) );
		const variation = form.querySelector( 'input[name="variation_id"]' );
		let frame = 0;
		function refresh() {
			frame = 0;
			const input = form.querySelector( 'input.qty[name="quantity"]' );
			const amount = input?.valueAsNumber;
			const quantity = input?.validity.valid && amount > 0 ? amount : NaN;
			const selected = variation ? variation.value : id;
			outside.forEach( holder => update( holder, selected, quantity ) );
			form.querySelectorAll( marker ).forEach( holder => update( holder, selected, quantity ) );
		}
		function schedule() {
			if ( ! frame ) {
				frame = requestAnimationFrame( refresh );
			}
		}

		form.addEventListener( 'input', schedule );
		form.addEventListener( 'change', schedule );
		form.addEventListener( 'click', schedule );
		if ( variation ) {
			// Blocks bind the selected variation to the native hidden form field.
			new MutationObserver( schedule ).observe( variation, { attributes: true, attributeFilter: [ 'value' ] } );
			if ( ! block && window.jQuery ) {
				window.jQuery( form ).on( 'show_variation hide_variation reset_data', schedule );
			}
		}
		schedule();
	} );
} )();
