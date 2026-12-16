( function () {
	const strings = window.cobroYaRefund || { labels: {} };
	const box = document.querySelector( '.cobro-ya-refund' );

	if ( ! box ) {
		return;
	}

	const guide = box.querySelector( '.cobro-ya-refund__guide' );
	const list = box.querySelector( '.cobro-ya-refund__payments' );
	const errorNode = box.querySelector( '.cobro-ya-refund__error' );

	/**
	 * Sends an admin request and returns its data.
	 *
	 * @param {Element} button Button disabled while the request runs.
	 * @param {Object}  fields Fields of the request.
	 * @return {Promise} Resolves with the data of the answer.
	 */
	function send( button, fields ) {
		const body = new window.URLSearchParams( { order: box.dataset.order, nonce: box.dataset.nonce, ...fields } );

		button.disabled = true;
		errorNode.hidden = true;
		return window
			.fetch( strings.url, { method: 'POST', credentials: 'same-origin', body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( answer ) {
				if ( ! answer || ! answer.success ) {
					throw new Error( ( answer && answer.data && answer.data.message ) || strings.error );
				}
				return answer.data;
			} )
			.catch( function ( error ) {
				errorNode.textContent = error instanceof SyntaxError || error instanceof TypeError ? strings.error : error.message;
				errorNode.hidden = false;
				throw error;
			} )
			.finally( function () {
				button.disabled = false;
			} );
	}

	/**
	 * Adds one line of a payment, with a button to copy its value.
	 *
	 * @param {Element} parent Element of the payment.
	 * @param {string}  label  Name of the value.
	 * @param {string}  value  Value.
	 */
	function addRow( parent, label, value ) {
		const row = document.createElement( 'p' );
		const code = document.createElement( 'code' );
		const button = document.createElement( 'button' );

		code.textContent = value;
		button.type = 'button';
		button.className = 'button-link';
		button.dataset.cobroYaCopy = value;
		button.dataset.copiedLabel = strings.copied;
		button.textContent = strings.copy;
		row.append( label + ': ', code, ' ', button );
		parent.append( row );
	}

	box.querySelector( '.cobro-ya-refund__start' ).addEventListener( 'click', function ( event ) {
		send( event.currentTarget, { action: 'cobro_ya_refund_info' } )
			.then( function ( data ) {
				list.textContent = '';
				data.payments.forEach( function ( payment ) {
					const item = document.createElement( 'div' );
					item.className = 'cobro-ya-refund__payment';

					[ 'amount', 'bank', 'clabe', 'trackingKey' ].forEach( function ( field ) {
						if ( payment[ field ] ) {
							addRow( item, strings.labels[ field ], payment[ field ] );
						}
					} );
					if ( ! payment.clabe ) {
						const note = document.createElement( 'p' );
						note.textContent = strings.noClabe;
						item.append( note );
					}
					list.append( item );
				} );
				guide.hidden = false;
			} )
			.catch( function () {} );
	} );

	box.querySelector( '.cobro-ya-refund__record' ).addEventListener( 'click', function ( event ) {
		if ( ! window.confirm( strings.confirm ) ) {
			return;
		}
		send( event.currentTarget, {
			action: 'cobro_ya_refund_record',
			amount: box.querySelector( '.cobro-ya-refund__amount' ).value,
			tracking: box.querySelector( '.cobro-ya-refund__tracking' ).value.trim(),
		} )
			.then( function () {
				window.location.reload();
			} )
			.catch( function () {} );
	} );
} )();
