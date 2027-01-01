/**
 * Fennec Forms — live product amounts and totals.
 *
 * Display only: prices come from the form settings and the server recomputes
 * every amount on submit (Payments\Controller). Mirrors Field\Product and
 * Controller::compute_total(); keep them in step.
 */
( function () {
	function format( value, symbol, decimals ) {
		return symbol + value.toLocaleString( undefined, { minimumFractionDigits: decimals, maximumFractionDigits: decimals } );
	}

	function amountOf( product ) {
		const wrap = product.closest( '[data-fennec-key]' );
		if ( wrap && wrap.hidden ) {
			return 0; // Hidden by conditional logic: not submitted, not charged.
		}
		let price = 0;
		const select = product.querySelector( 'select' );
		const radios = product.querySelectorAll( 'input[type="radio"]' );
		if ( select ) {
			const option = select.options[ select.selectedIndex ];
			price = option && option.dataset.price ? parseFloat( option.dataset.price ) : 0;
		} else if ( radios.length ) {
			const checked = product.querySelector( 'input[type="radio"]:checked' );
			price = checked ? parseFloat( checked.dataset.price ) || 0 : 0;
		} else {
			const fixed = product.querySelector( '[data-price]' );
			price = fixed ? parseFloat( fixed.dataset.price ) || 0 : 0;
		}
		const quantity = product.querySelector( 'input[type="number"]' );
		const addon = product.querySelector( 'input[type="checkbox"]' );
		let count = 1;
		if ( quantity ) {
			count = Math.max( 0, parseInt( quantity.value, 10 ) || 0 );
		} else if ( addon ) {
			count = addon.checked ? 1 : 0; // Optional add-on: only when ticked.
		}
		return Math.round( price * count * 100 ) / 100;
	}

	function setup( form ) {
		const products = Array.from( form.querySelectorAll( '[data-fennec-product]' ) );
		const totals = Array.from( form.querySelectorAll( 'output[data-fennec-total]' ) );
		if ( ! products.length && ! totals.length ) {
			return;
		}

		let sum = 0;

		// Synchronous, so scripts that calculate from these amounts (on the next tick) read fresh ones.
		function updateProducts() {
			sum = 0;
			products.forEach( function ( product ) {
				const amount = amountOf( product );
				const wrap = product.closest( '[data-fennec-key]' );
				if ( wrap ) {
					// The field's live amount, for other scripts.
					wrap.dataset.fennecAmount = String( amount );
				}
				sum += amount;
			} );
		}

		function updateTotals() {
			totals.forEach( function ( total ) {
				const decimals = parseInt( total.dataset.decimals, 10 );
				let value = sum;
				const source = total.dataset.calculation;
				if ( source ) {
					const calc = form.querySelector( '[data-fennec-key="' + source + '"] output' );
					if ( calc && calc.dataset.value !== undefined ) {
						value = parseFloat( calc.dataset.value ) || 0;
					}
				}
				value = Math.max( 0, value );
				total.dataset.value = String( value );
				total.textContent = format( value, total.dataset.symbol || '', Number.isNaN( decimals ) ? 2 : decimals );
			} );
		}

		// Conditional logic runs synchronously on the same event (registered first);
		// totals wait a tick so an amount they take from another field has been recomputed.
		const onChange = function () {
			updateProducts();
			setTimeout( updateTotals, 1 );
		};
		form.addEventListener( 'input', onChange );
		form.addEventListener( 'change', onChange );
		onChange();
	}

	document.querySelectorAll( 'form.fennec-form' ).forEach( setup );
} )();
