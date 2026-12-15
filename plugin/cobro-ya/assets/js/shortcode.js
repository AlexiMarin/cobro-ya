( function () {
	const config = window.cobroYaShortcode || { messages: {} };
	const finalStatuses = [ 'paid', 'partial', 'failed' ];
	const minDelay = 3000;
	const maxDelay = 15000;
	const graceAfterExpiry = 60000;

	/**
	 * Runs one [cobro_ya] payment box.
	 *
	 * @param {HTMLElement} box Payment box.
	 */
	function setUp( box ) {
		const actions = box.querySelector( '.cobro-ya-button__actions' );
		const panel = box.querySelector( '.cobro-ya-button__panel' );
		const image = box.querySelector( '.cobro-ya-payment__qr' );
		const scan = box.querySelector( '.cobro-ya-button__scan' );
		const countdown = box.querySelector( '.cobro-ya-payment__countdown' );
		const state = box.querySelector( '.cobro-ya-payment__state' );
		const error = box.querySelector( '.cobro-ya-payment__error' );
		const buttons = box.querySelectorAll( '.cobro-ya-button__actions button' );
		let expiresAt = 0;
		let countdownTimer = null;
		let pollTimer = null;
		let delay = minDelay;
		let startedAt = 0;

		/**
		 * Shows a payment status and stops when it is final.
		 *
		 * @param {string} status Payment status.
		 */
		function render( status ) {
			box.dataset.status = status;
			state.textContent = config.messages[ status ] || '';

			if ( status !== 'pending' ) {
				window.clearInterval( countdownTimer );
				image.hidden = true;
				scan.hidden = true;
				countdown.hidden = true;
				// After an unpaid deadline the buyer can start again.
				actions.hidden = status !== 'expired' && status !== 'failed';
			}
		}

		/**
		 * Updates the time left to pay.
		 */
		function tick() {
			const left = Math.max( 0, Math.round( expiresAt - Date.now() / 1000 ) );
			countdown.hidden = left === 0;
			countdown.textContent = ( config.expiresIn || '%s' ).replace(
				'%s',
				Math.floor( left / 60 ) + ':' + String( left % 60 ).padStart( 2, '0' )
			);

			if ( left === 0 && box.dataset.status === 'pending' ) {
				render( 'expired' );
			}
		}

		/**
		 * Asks the site for the payment status until it is final.
		 *
		 * @param {string} paymentId Payment identifier.
		 * @param {string} key       Key of this buyer.
		 */
		async function poll( paymentId, key ) {
			try {
				const url = config.statusUrl.replace( '%d', paymentId ) + '?key=' + encodeURIComponent( key );
				const response = await window.fetch( url, { cache: 'no-store' } );
				const body = await response.json();

				if ( response.ok && body.status && body.status !== 'expired' ) {
					render( body.status );
				} else if ( body.status === 'expired' ) {
					render( 'expired' );
				}
			} catch ( networkError ) {
				// Keep trying: the buyer may have switched to their bank app.
			}

			const status = box.dataset.status;
			const expired = status === 'expired' && Date.now() / 1000 > expiresAt + graceAfterExpiry / 1000;
			const tooLong = Date.now() - startedAt > 3600000;

			if ( ! finalStatuses.includes( status ) && ! expired && ! tooLong ) {
				pollTimer = window.setTimeout( () => poll( paymentId, key ), delay );
				delay = Math.min( maxDelay, Math.round( delay * 1.2 ) );
			}
		}

		/**
		 * Starts following a payment.
		 *
		 * @param {string} paymentId Payment identifier.
		 * @param {string} key       Key of this buyer.
		 */
		function follow( paymentId, key ) {
			window.clearTimeout( pollTimer );
			startedAt = Date.now();
			delay = minDelay;
			pollTimer = window.setTimeout( () => poll( paymentId, key ), minDelay );
		}

		/**
		 * Creates a payment and shows its QR code or opens the pey payment page.
		 *
		 * @param {string} method qr or link.
		 */
		async function start( method ) {
			error.hidden = true;
			buttons.forEach( ( button ) => ( button.disabled = true ) );

			try {
				const response = await window.fetch( config.createUrl, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( {
						amount: Number( box.dataset.amount ),
						concept: box.dataset.concept,
						signature: box.dataset.signature,
						method,
						pageUrl: window.location.href.split( '#' )[ 0 ],
					} ),
				} );
				const payment = await response.json();

				if ( ! response.ok ) {
					throw new Error( payment.message || 'create failed' );
				}

				if ( method === 'link' ) {
					window.location.assign( payment.paymentUrl );
					return;
				}

				expiresAt = payment.expiresAt;
				image.src = 'data:image/png;base64,' + payment.qrImage;
				image.hidden = ! payment.qrImage;
				scan.hidden = ! payment.qrImage;
				actions.hidden = true;
				panel.hidden = false;
				render( 'pending' );
				tick();
				window.clearInterval( countdownTimer );
				countdownTimer = window.setInterval( tick, 1000 );
				follow( String( payment.paymentId ), payment.key );
			} catch ( createError ) {
				error.textContent = config.error || '';
				error.hidden = false;
			} finally {
				buttons.forEach( ( button ) => ( button.disabled = false ) );
			}
		}

		box.querySelector( '.cobro-ya-button__qr' ).addEventListener( 'click', () => start( 'qr' ) );

		const link = box.querySelector( '.cobro-ya-button__link' );
		if ( link ) {
			link.addEventListener( 'click', () => start( 'link' ) );
		}

		// Back from the pey payment page: show how this payment is going.
		if ( box.dataset.paymentId ) {
			expiresAt = Date.now() / 1000 + 3600;
			render( box.dataset.status );
			if ( ! finalStatuses.includes( box.dataset.status ) ) {
				// They may have left pey without paying: keep the buttons so they can try again.
				actions.hidden = false;
				follow( box.dataset.paymentId, box.dataset.key );
			}
		}
	}

	document.querySelectorAll( '.cobro-ya-button' ).forEach( setUp );
} )();
