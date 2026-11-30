( function () {
	/**
	 * Copies text to the clipboard, falling back to a temporary textarea where the Clipboard API is not available (admin served over plain HTTP).
	 *
	 * @param {string} text Text to copy.
	 * @return {Promise} Resolves when the text was copied.
	 */
	function copyText( text ) {
		if ( window.navigator.clipboard && window.isSecureContext ) {
			return window.navigator.clipboard.writeText( text );
		}

		const field = document.createElement( 'textarea' );
		field.value = text;
		field.setAttribute( 'readonly', '' );
		field.style.position = 'fixed';
		field.style.opacity = '0';
		document.body.appendChild( field );
		field.select();
		const copied = document.execCommand( 'copy' );
		document.body.removeChild( field );

		return copied ? Promise.resolve() : Promise.reject( new Error( 'copy failed' ) );
	}

	document.addEventListener( 'click', function ( event ) {
		const button = event.target.closest( '[data-cobro-ya-copy]' );

		if ( ! button ) {
			return;
		}

		copyText( button.dataset.cobroYaCopy ).then( function () {
			const label = button.textContent;
			button.textContent = button.dataset.copiedLabel;
			window.setTimeout( function () {
				button.textContent = label;
			}, 2000 );
		} );
	} );

	document.addEventListener( 'submit', function ( event ) {
		const message = event.target.dataset.cobroYaConfirm;

		if ( message && ! window.confirm( message ) ) {
			event.preventDefault();
		}
	} );
} )();
