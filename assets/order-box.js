/* The ShipFlow box on the order page. Data is written as text, never as HTML. */
( () => {
	const root = document.getElementById( 'shipflow-box-root' );
	if ( ! root || ! window.shipflowBox ) {
		return;
	}
	const { data, texts: t } = window.shipflowBox;
	const form = { ...data.form };
	let view = data.view;
	let options = null;
	let check = '';
	let busy = false;
	let polls = 0;
	let searches = 0;

	const el = ( tag, props = {}, ...children ) => {
		const node = document.createElement( tag );
		for ( const [ key, value ] of Object.entries( props ) ) {
			if ( key in node ) {
				node[ key ] = value;
			} else {
				node.setAttribute( key, value );
			}
		}
		node.append( ...children.filter( ( c ) => c !== null && c !== undefined && c !== '' ) );
		return node;
	};

	const message = el( 'div', { 'aria-live': 'polite' } );
	const body = el( 'div', { style: 'display:grid;gap:12px', tabIndex: -1 } );
	// Says what happened to screen readers; the box shows it to everyone else.
	const outcome = el( 'div', { className: 'screen-reader-text', role: 'status' } );
	root.append( ...( data.test ? [ el( 'p', { className: 'shipflow-test' }, t.test ) ] : [] ), body, message, outcome );

	// Edits on the order page that are not saved yet: ShipFlow would get the old ones.
	const selects = [ ...document.querySelectorAll( '#_billing_country, #_shipping_country, #_payment_method' ) ].map( ( s ) => [ s.id, s.value ] );
	const unsaved = () => [ ...document.querySelectorAll( 'input[name^="_billing_"], input[name^="_shipping_"]' ) ].some( ( i ) => i.type !== 'hidden' && i.value !== i.defaultValue ) ||
		selects.some( ( [ id, value ] ) => document.getElementById( id )?.value !== value );

	const say = ( text, error = false, settingsUrl = '' ) => {
		message.replaceChildren();
		if ( text ) {
			message.append( el( 'p', { className: error ? 'shipflow-error' : '' }, text, settingsUrl ? ' ' : '', settingsUrl ? el( 'a', { href: settingsUrl }, t.settings ) : '' ) );
		}
	};

	const request = async ( action, fields = {} ) => {
		let answer, json;
		try {
			answer = await fetch( data.ajax_url, {
				method: 'POST',
				credentials: 'same-origin',
				body: new URLSearchParams( { action: 'shipflow_' + action, order_id: data.order_id, nonce: data.nonce, ...fields } ),
			} );
			json = await answer.json();
		} catch ( e ) {
			throw { message: t.offline };
		}
		if ( ! answer.ok ) {
			throw json && json.message ? json : { message: t.offline };
		}
		return json;
	};

	// One action at a time: the box is disabled while it runs, so that what was checked stays what is shown.
	const run = async ( work ) => {
		if ( busy ) {
			return;
		}
		busy = true;
		const focused = root.contains( document.activeElement ) ? document.activeElement.id : null;
		say( t.working );
		outcome.textContent = '';
		root.querySelectorAll( 'button, input' ).forEach( ( b ) => ( b.disabled = true ) );
		let done = '';
		try {
			done = await work();
			say( '' );
		} catch ( e ) {
			say( e.message, true, e.settings_url );
		}
		busy = false;
		draw( focused );
		outcome.textContent = done || '';
	};

	const saved = () => {
		if ( unsaved() ) {
			throw { message: t.save_first };
		}
	};

	const summary = () => view.foreign ? t.foreign : [ view.status === 'cancelled' ? t.was_cancelled : view.status_label, view.problem, view.issue, view.state === 'unknown' ? t.unknown : '' ].filter( Boolean ).join( '. ' );

	const show = ( answer ) => {
		if ( answer.view.state !== view.state ) {
			options = null;
		}
		view = answer.view;
		poll();
		return summary();
	};

	const moving = () => ! view.foreign && ( [ 'sending', 'unknown' ].includes( view.state ) || ( view.state === 'cancelling' && ! view.awaiting ) || ( view.state === 'sent' && ! view.has_label && ! view.problem && [ 'created', 'label_generated' ].includes( view.status ) ) );

	let timer = 0;
	const poll = () => {
		clearTimeout( timer );
		if ( ! moving() ) {
			polls = 0;
			return;
		}
		if ( polls >= 40 ) {
			say( t.later );
			return;
		}
		timer = setTimeout( async () => {
			polls++;
			if ( busy ) {
				return poll();
			}
			try {
				const next = ( await request( 'view' ) ).view;
				// Redraw only a change: it would take the keyboard off a button.
				if ( ! busy && JSON.stringify( next ) !== JSON.stringify( view ) ) {
					view = next;
					draw( root.contains( document.activeElement ) ? document.activeElement.id : null );
					outcome.textContent = summary();
				}
			} catch ( e ) {
				// The next try may work.
			}
			poll();
		}, 3000 );
	};

	// Enter would save the whole order page and lose what was typed here.
	root.addEventListener( 'keydown', ( e ) => e.key === 'Enter' && e.target.tagName === 'INPUT' && e.preventDefault() );

	const field = ( name, label, type, help = '' ) => {
		const id = 'shipflow-' + name;
		const input = el( 'input', { id, type, value: form[ name ] } );
		if ( type === 'number' ) {
			// No limits here: the browser would then refuse to save the whole order page.
			input.step = 'any';
		}
		if ( name === 'phone' || name === 'short_address' ) {
			input.dir = 'ltr';
		}
		input.addEventListener( 'input', () => {
			form[ name ] = input.value;
			changed();
		} );
		return el( 'div', {}, el( 'label', { htmlFor: id }, label ), input, help ? el( 'span', { className: 'shipflow-note' }, help ) : '' );
	};

	// A changed form makes the carrier list stale: it must be checked again.
	const changed = () => {
		options = null;
		body.querySelector( '.shipflow-carriers' )?.remove();
	};

	const cityField = () => {
		const chosen = el( 'span', { className: 'shipflow-note', 'aria-live': 'polite' } );
		const found = el( 'div', { className: 'shipflow-cities' } );
		const input = el( 'input', { id: 'shipflow-city', type: 'search', value: form.city_name, placeholder: t.search_city, autocomplete: 'off' } );
		const cityText = () => t.city_chosen + ': ' + form.city_name + ( form.city_area ? ' (' + form.city_area + ')' : '' );
		const choose = ( city ) => {
			form.city_id = city.id;
			form.city_name = city.name;
			form.city_area = city.area || '';
			input.value = city.name;
			chosen.textContent = cityText();
			found.replaceChildren();
			changed();
		};
		const search = async () => {
			if ( busy || ! input.isConnected ) {
				return;
			}
			const mine = ++searches;
			const q = input.value.trim();
			found.replaceChildren();
			if ( q.length < 2 ) {
				return;
			}
			let cities;
			try {
				cities = ( await request( 'cities', { q } ) ).cities;
			} catch ( e ) {
				if ( mine === searches ) {
					say( e.message, true, e.settings_url );
				}
				return;
			}
			if ( mine !== searches || busy || form.city_id ) {
				return;
			}
			const exact = cities.find( ( c ) => c.exact );
			if ( exact ) {
				choose( exact );
				return;
			}
			found.append( cities.length ? ( cities[ 0 ].close ? t.did_you_mean : t.choose_city ) : t.no_city );
			cities.slice( 0, 8 ).forEach( ( c ) => found.append( el( 'button', { type: 'button', className: 'button button-small', onclick: () => choose( c ) }, c.name + ( c.area ? ' · ' + c.area : '' ) ) ) );
		};
		let wait = 0;
		input.addEventListener( 'input', () => {
			form.city_id = '';
			form.city_area = '';
			form.city_name = input.value;
			chosen.textContent = '';
			changed();
			clearTimeout( wait );
			wait = setTimeout( search, 300 );
		} );
		if ( form.city_id ) {
			chosen.textContent = cityText();
		} else {
			setTimeout( search );
		}
		return el( 'div', {}, el( 'label', { htmlFor: 'shipflow-city' }, t.city ), input, chosen, found );
	};

	const carriers = () => {
		if ( ! options.length ) {
			return el( 'p', { className: 'shipflow-carriers' }, t.no_account );
		}
		const usable = options.filter( ( o ) => o.ok );
		let choice = usable.length === 1 ? usable[ 0 ] : null;
		const send = el( 'button', { type: 'button', id: 'shipflow-send', className: 'button button-primary', disabled: ! choice }, t.send );
		send.addEventListener( 'click', () => run( async () => {
			saved();
			return show( await request( 'submit', { ...choice.carrier, check } ) );
		} ) );
		return el( 'div', { className: 'shipflow-carriers', style: 'display:grid;gap:12px' },
			el( 'fieldset', {}, el( 'legend', {}, t.carriers ),
				...options.map( ( o, n ) => el( 'label', {},
					el( 'input', { type: 'radio', id: 'shipflow-carrier-' + n, name: 'shipflow-carrier', disabled: ! o.ok, checked: o === choice, onchange: () => {
						choice = o;
						send.disabled = false;
					} } ),
					el( 'span', {}, o.name, o.note ? el( 'span', { className: 'shipflow-note' }, o.note ) : '' ) ) ) ),
			usable.length ? el( 'div', { className: 'shipflow-actions' }, send ) : '' );
	};

	const cancelButton = () => el( 'button', { type: 'button', id: 'shipflow-cancel', className: 'button-link button-link-delete', onclick: () => {
		if ( window.confirm( t.cancel_sure ) ) {
			run( async () => show( await request( 'cancel' ) ) );
		}
	} }, t.cancel );

	// The problem ShipFlow lists for the order, and a button that marks it handled.
	const issue = () => view.issue ? [ el( 'div', { className: 'shipflow-actions shipflow-warning' }, el( 'span', {}, view.issue ),
		el( 'button', { type: 'button', id: 'shipflow-handled', className: 'button button-small', onclick: () => run( async () => {
			const answer = await request( 'handled' );
			show( answer );
			return answer.message;
		} ) }, t.handled ) ) ] : [];

	const drawForm = () => {
		body.append(
			...( view.status === 'cancelled' ? [ el( 'p', {}, t.was_cancelled ) ] : [] ),
			...( view.problem ? [ el( 'p', { className: 'shipflow-error' }, view.problem ) ] : [] ),
			...issue(),
			cityField(),
			field( 'weight', t.weight, 'number' ),
			field( 'phone', t.phone, 'tel' ),
			...( form.asks_short_address ? [ field( 'short_address', t.short_address, 'text', t.short_help ) ] : [] ),
			...( form.cod ? [ el( 'p', {}, t.cod + ': ', el( 'strong', {}, form.cod ) ) ] : [] ),
			el( 'div', { className: 'shipflow-actions' }, el( 'button', { type: 'button', id: 'shipflow-check', className: 'button', onclick: () => run( async () => {
				options = null;
				saved();
				( { options, check } = await request( 'options', { stamp: data.stamp, city_id: form.city_id, city_name: form.city_name, city_area: form.city_area, weight: form.weight, phone: form.phone, short_address: form.short_address } ) );
				return options.length ? t.listed : t.no_account;
			} ) }, t.check ) ),
			...( options ? [ carriers() ] : [] )
		);
	};

	// The status in WooCommerce's colours, as in the orders list.
	const badge = () => el( 'p', { className: 'shipflow-status' }, view.carrier ? view.carrier + ' ' : '',
		el( 'mark', { className: 'order-status ' + view.colour }, el( 'span', {}, view.status_label ) ) );

	// The number, with a button that copies it where the browser allows (https or localhost).
	const tracking = () => el( 'div', { className: 'shipflow-tracking' }, el( 'span', {}, t.tracking ),
		el( 'strong', { className: 'shipflow-number' }, view.tracking_number ),
		navigator.clipboard ? el( 'button', { type: 'button', id: 'shipflow-copy', className: 'button button-small', onclick: async ( e ) => {
			try {
				await navigator.clipboard.writeText( view.tracking_number );
				e.target.textContent = t.copied;
			} catch ( err ) {
				// The number stays selectable.
			}
		} }, t.copy ) : '' );

	const drawShipment = () => {
		const label = data.label_url + '?' + new URLSearchParams( { action: 'shipflow_label', order_id: data.order_id, nonce: data.nonce } );
		body.append(
			badge(),
			...( view.problem ? [ el( 'p', { className: 'shipflow-error' }, view.problem ) ] : [] ),
			...issue(),
			...( view.state === 'sending' ? [ el( 'p', {}, t.sending ) ] : [] ),
			...( view.state === 'unknown' ? [ el( 'p', { className: 'shipflow-error' }, t.unknown ) ] : [] ),
			...( view.tracking_number ? [ tracking() ] : [] ),
			...( view.awaiting ? [ el( 'p', {}, t.cancel_self ), el( 'p', {}, el( 'a', { href: data.dashboard, target: '_blank', rel: 'noopener' }, t.open_shipflow ) ) ] : [] )
		);
		if ( view.state === 'sent' ) {
			const early = [ 'created', 'label_generated', 'pickup_scheduled' ].includes( view.status );
			body.append( el( 'div', { className: 'shipflow-actions' },
				view.has_label ? el( 'a', { id: 'shipflow-print', className: 'button button-primary', href: label, target: '_blank', rel: 'noopener' }, t.print ) : '',
				view.tracking_url ? el( 'a', { id: 'shipflow-track', className: 'button', href: view.tracking_url, target: '_blank', rel: 'noopener' }, t.tracking_page ) : '' ) );
			if ( early && ! view.has_label && ! view.problem ) {
				body.append( el( 'p', { className: 'shipflow-note' }, t.no_label ) );
			}
			if ( early ) {
				body.append( el( 'div', {}, cancelButton() ) );
			}
		}
	};

	// focused: the ID of what had the keyboard, or null when it was outside the box.
	const draw = ( focused = null ) => {
		body.replaceChildren();
		if ( view.foreign ) {
			body.append(
				badge(),
				...( view.tracking_number ? [ tracking() ] : [] ),
				el( 'p', { className: 'shipflow-error' }, t.foreign )
			);
		} else if ( [ 'none', 'draft', 'failed' ].includes( view.state ) ) {
			drawForm();
		} else {
			drawShipment();
		}
		if ( focused !== null ) {
			( ( focused && document.getElementById( focused ) ) || body ).focus();
		}
	};

	draw();
	if ( view.state !== 'none' ) {
		run( async () => show( await request( 'view' ) ) );
	}
} )();
