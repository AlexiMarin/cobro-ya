( function ( registry, settingsApi, element, htmlEntities ) {
	const settings = settingsApi.getSetting( 'cobro_ya_data', {} );
	const title = htmlEntities.decodeEntities( settings.title || 'CoDi®' );
	const createElement = element.createElement;

	/**
	 * Keeps the last 10 digits of a phone number.
	 *
	 * @param {string} value Raw input.
	 * @return {string} Digits only.
	 */
	function normalizePhone( value ) {
		return value.replace( /\D+/g, '' ).slice( -10 );
	}

	/**
	 * Payment method body: description and, for push payments, the phone field.
	 *
	 * @param {Object} props Props passed by the checkout block.
	 * @return {Object} React element.
	 */
	function Content( props ) {
		const [ phone, setPhone ] = element.useState( '' );
		const onPaymentSetup = props.eventRegistration.onPaymentSetup;
		const responseTypes = props.emitResponse.responseTypes;

		element.useEffect(
			function () {
				return onPaymentSetup( function () {
					if ( settings.method !== 'pn' ) {
						return { type: responseTypes.SUCCESS };
					}

					const digits = normalizePhone( phone );

					if ( digits.length !== 10 ) {
						return { type: responseTypes.ERROR, message: settings.phoneError };
					}

					return {
						type: responseTypes.SUCCESS,
						meta: { paymentMethodData: { cobro_ya_phone: digits } },
					};
				} );
			},
			[ onPaymentSetup, responseTypes, phone ]
		);

		const children = [];

		if ( settings.description ) {
			children.push(
				createElement( 'p', { key: 'description' }, htmlEntities.decodeEntities( settings.description ) )
			);
		}

		if ( settings.method === 'pn' ) {
			children.push(
				createElement(
					'div',
					{ key: 'phone', className: 'wc-block-components-text-input is-active' },
					createElement( 'input', {
						id: 'cobro-ya-phone',
						type: 'tel',
						inputMode: 'numeric',
						autoComplete: 'tel-national',
						maxLength: 14,
						value: phone,
						onChange: function ( event ) {
							setPhone( event.target.value );
						},
					} ),
					createElement( 'label', { htmlFor: 'cobro-ya-phone' }, settings.phoneLabel )
				)
			);
		}

		return createElement( element.Fragment, null, children );
	}

	registry.registerPaymentMethod( {
		name: 'cobro_ya',
		label: createElement( 'span', null, title ),
		ariaLabel: title,
		content: createElement( Content ),
		edit: createElement( Content ),
		canMakePayment: function () {
			return true;
		},
		supports: { features: settings.supports || [ 'products' ] },
	} );
} )( window.wc.wcBlocksRegistry, window.wc.wcSettings, window.wp.element, window.wp.htmlEntities );
