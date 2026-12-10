( function () {
	const panel = document.querySelector( '.cobro-ya-payment' );

	if ( ! panel || panel.dataset.status === 'paid' ) {
		return;
	}

	const strings = window.cobroYaPayment || { messages: {} };
	const statusUrl = panel.dataset.statusUrl;
	const expiresAt = Number( panel.dataset.expiresAt || 0 ) * 1000;
	const stateNode = panel.querySelector( '.cobro-ya-payment__state' );
	const pendingNode = panel.querySelector( '.cobro-ya-payment__pending' );
	const countdownNode = panel.querySelector( '.cobro-ya-payment__countdown' );
	const finalStatuses = [ 'paid', 'partial', 'cancelled' ];
	const minDelay = 3000;
	const maxDelay = 30000;
	const graceAfterExpiry = 120000;
	let delay = minDelay;
	let countdownTimer = null;

	/**
	 * Shows a status in the panel.
	 *
	 * @param {string} status Public order status.
	 */
	function render( status ) {
		panel.dataset.status = status;
		stateNode.textContent = strings.messages[ status ] || strings.messages.pending || '';

		if ( pendingNode && status !== 'pending' ) {
			pendingNode.hidden = true;
		}
	}

	/**
	 * Updates the remaining time to pay.
	 */
	function updateCountdown() {
		if ( ! countdownNode || ! expiresAt ) {
			return;
		}

		const remaining = Math.max( 0, Math.round( ( expiresAt - Date.now() ) / 1000 ) );
		const minutes = Math.floor( remaining / 60 );
		const seconds = String( remaining % 60 ).padStart( 2, '0' );

		countdownNode.hidden = remaining === 0;
		countdownNode.textContent = ( strings.expiresIn || '%s' ).replace( '%s', minutes + ':' + seconds );

		if ( remaining === 0 ) {
			window.clearInterval( countdownTimer );
		}
	}

	/**
	 * Tells whether the page should keep asking for the status.
	 *
	 * @return {boolean} True while payment can still arrive.
	 */
	function shouldKeepPolling() {
		return finalStatuses.indexOf( panel.dataset.status ) === -1 && ( ! expiresAt || Date.now() < expiresAt + graceAfterExpiry );
	}

	/**
	 * Asks the store for the order status, backing off when the network fails.
	 */
	function poll() {
		window
			.fetch( statusUrl, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } } )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}
				return response.json();
			} )
			.then( function ( data ) {
				delay = minDelay;
				render( data.status );
			} )
			.catch( function () {
				delay = Math.min( delay * 2, maxDelay );
			} )
			.finally( function () {
				if ( shouldKeepPolling() ) {
					window.setTimeout( poll, document.hidden ? maxDelay : delay );
				}
			} );
	}

	/**
	 * Asks the store for a QR code when the phone request did not arrive, then reloads the page to show it.
	 *
	 * @param {Event} event Click on the switch button.
	 */
	function switchToQr( event ) {
		const button = event.currentTarget;
		const errorNode = panel.querySelector( '.cobro-ya-payment__error' );

		button.disabled = true;
		if ( errorNode ) {
			errorNode.hidden = true;
		}

		window
			.fetch( panel.dataset.qrUrl, {
				method: 'POST',
				credentials: 'same-origin',
				cache: 'no-store',
				headers: { Accept: 'application/json' },
			} )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}
				window.location.reload();
			} )
			.catch( function () {
				button.disabled = false;
				if ( errorNode ) {
					errorNode.textContent = strings.qrError || '';
					errorNode.hidden = false;
				}
			} );
	}

	const switchButton = panel.querySelector( '.cobro-ya-payment__switch' );

	if ( switchButton && panel.dataset.qrUrl ) {
		switchButton.addEventListener( 'click', switchToQr );
	}

	updateCountdown();
	countdownTimer = window.setInterval( updateCountdown, 1000 );
	window.setTimeout( poll, minDelay );
} )();
