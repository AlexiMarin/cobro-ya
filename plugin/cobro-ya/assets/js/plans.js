( function () {
	const strings = window.cobroYaPlans || {};
	const pollDelay = 4000;
	const slowDelay = 30000;

	/**
	 * Shows an error next to a button.
	 *
	 * @param {Element} button Button that failed.
	 */
	function showError( button ) {
		const box = button.closest( '.cobro-ya-choices, .cobro-ya-plan' );
		const node = box && box.querySelector( '.cobro-ya-payment__error' );

		if ( node ) {
			node.textContent = strings.error || '';
			node.hidden = false;
		}
	}

	/**
	 * Sends the action of a button, then opens the payment page or reloads to show the new state.
	 *
	 * @param {Element} button Button with the URL of the action.
	 */
	function post( button ) {
		let url = button.dataset.cobroYaPost;

		if ( button.dataset.people ) {
			const field = document.querySelector( button.dataset.people );
			if ( ! field.reportValidity() ) {
				return;
			}
			const people = field.value;
			url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'people=' + encodeURIComponent( people );
		}

		button.disabled = true;
		window
			.fetch( url, { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } } )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}
				return response.json();
			} )
			.then( function ( data ) {
				if ( data.paymentUrl ) {
					window.location.assign( data.paymentUrl );
					return;
				}
				window.location.reload();
			} )
			.catch( function () {
				button.disabled = false;
				showError( button );
			} );
	}

	/**
	 * Copies a link and tells the user, or shows it when the browser does not allow copying.
	 *
	 * @param {Element} button Button with the link.
	 */
	function copy( button ) {
		const link = button.dataset.cobroYaCopyLink;

		if ( ! window.navigator.clipboard || ! window.isSecureContext ) {
			window.prompt( button.textContent, link );
			return;
		}

		window.navigator.clipboard.writeText( link ).then( function () {
			const label = button.textContent;
			button.textContent = strings.copied || label;
			window.setTimeout( function () {
				button.textContent = label;
			}, 2000 );
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		const button = event.target.closest( '[data-cobro-ya-post], [data-cobro-ya-copy-link]' );

		if ( button && button.dataset.cobroYaPost ) {
			post( button );
		} else if ( button ) {
			copy( button );
		}
	} );

	document.querySelectorAll( '[data-cobro-ya-expires]' ).forEach( function ( node ) {
		const expiresAt = Number( node.dataset.cobroYaExpires ) * 1000;

		function update() {
			const remaining = Math.max( 0, Math.round( ( expiresAt - Date.now() ) / 1000 ) );
			const text = Math.floor( remaining / 60 ) + ':' + String( remaining % 60 ).padStart( 2, '0' );
			node.textContent = ( strings.expiresIn || '%s' ).replace( '%s', text );
		}

		update();
		window.setInterval( update, 1000 );
	} );

	const panel = document.querySelector( '[data-cobro-ya-poll]' );

	if ( ! panel ) {
		return;
	}

	/**
	 * Reloads the page when the server reports a different state.
	 */
	function poll() {
		window
			.fetch( panel.dataset.cobroYaPoll, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } } )
			.then( function ( response ) {
				return response.ok ? response.json() : {};
			} )
			.then( function ( data ) {
				if ( data.version && data.version !== panel.dataset.version ) {
					window.location.reload();
				}
			} )
			.catch( function () {} )
			.finally( function () {
				window.setTimeout( poll, document.hidden ? slowDelay : pollDelay );
			} );
	}

	if ( ! /^(paid|closed):/.test( panel.dataset.version ) ) {
		window.setTimeout( poll, pollDelay );
	}
} )();
