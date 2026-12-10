( function ( registry, settingsApi, element, htmlEntities ) {
	const settings = settingsApi.getSetting( 'cobro_ya_data', {} );
	const title = htmlEntities.decodeEntities( settings.title || 'CoDi®' );
	const methods = Array.isArray( settings.methods ) && settings.methods.length ? settings.methods : [ 'qr' ];
	const methodLabels = settings.methodLabels || {};
	const createElement = element.createElement;

	/**
	 * Keeps the last 10 digits of a phone number.
	 *
	 * @param {string} value Raw input.
	 * @return {string} Digits only.
	 */
	function normalizePhone( value ) {
		return String( value || '' ).replace( /\D+/g, '' ).slice( -10 );
	}

	/**
	 * Radio buttons to choose how to pay, shown only when the store offers more than one method.
	 *
	 * @param {Object}   props          Props.
	 * @param {string}   props.selected Selected method.
	 * @param {Function} props.onChange Called with the new method.
	 * @return {Object|null} React element.
	 */
	function MethodChoice( props ) {
		if ( methods.length < 2 ) {
			return null;
		}

		return createElement(
			'fieldset',
			{ className: 'cobro-ya-methods', style: { border: 0, padding: 0, margin: '0 0 1em' } },
			createElement( 'legend', { className: 'screen-reader-text' }, settings.methodsLabel ),
			methods.map( function ( method ) {
				return createElement(
					'label',
					{ key: method, style: { display: 'flex', gap: '0.5em', alignItems: 'center', margin: '0.5em 0' } },
					createElement( 'input', {
						type: 'radio',
						name: 'cobro-ya-method',
						value: method,
						checked: props.selected === method,
						onChange: function () {
							props.onChange( method );
						},
					} ),
					htmlEntities.decodeEntities( methodLabels[ method ] || method )
				);
			} )
		);
	}

	/**
	 * Payment method body: description, choice of method and, for push payments, the phone field.
	 *
	 * @param {Object} props Props passed by the checkout block.
	 * @return {Object} React element.
	 */
	function Content( props ) {
		const billingPhone = props.billing && props.billing.billingAddress ? props.billing.billingAddress.phone : '';
		const [ method, setMethod ] = element.useState( methods[ 0 ] );
		const [ phone, setPhone ] = element.useState( normalizePhone( billingPhone ) );
		const onPaymentSetup = props.eventRegistration.onPaymentSetup;
		const responseTypes = props.emitResponse.responseTypes;

		element.useEffect(
			function () {
				return onPaymentSetup( function () {
					if ( method !== 'pn' ) {
						return {
							type: responseTypes.SUCCESS,
							meta: { paymentMethodData: { cobro_ya_method: method } },
						};
					}

					const digits = normalizePhone( phone );

					if ( digits.length !== 10 ) {
						return { type: responseTypes.ERROR, message: settings.phoneError };
					}

					return {
						type: responseTypes.SUCCESS,
						meta: { paymentMethodData: { cobro_ya_method: method, cobro_ya_phone: digits } },
					};
				} );
			},
			[ onPaymentSetup, responseTypes, method, phone ]
		);

		const children = [];

		if ( settings.description ) {
			children.push(
				createElement( 'p', { key: 'description' }, htmlEntities.decodeEntities( settings.description ) )
			);
		}

		children.push( createElement( MethodChoice, { key: 'methods', selected: method, onChange: setMethod } ) );

		if ( method === 'pn' ) {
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
