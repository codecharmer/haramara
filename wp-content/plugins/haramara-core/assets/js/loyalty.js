/**
 * Haramara — the web loyalty card.
 *
 * Draws the card inside the `[haramara_lealtad]` shell. Dependency-free.
 *
 * The page HTML is identical for every visitor (production serves it through a
 * proxy cache), so everything personal happens here: the card token lives in
 * localStorage (mirrored by a server-set cookie that survives Safari's
 * script-storage purge) and every request goes to the token-authenticated,
 * no-store REST routes.
 *
 * Three modes:
 *   1. No card yet → one line + "Crear mi tarjeta" (never auto-created, so
 *                    crawlers and passers-by do not mint cards).
 *   2. Card        → Apple Wallet (iPhone) or Google Wallet (Android)
 *                    first, then the seals, the QR, and the save link.
 *   3. Barra       → a team member opened a scanned card URL
 *                    (`#card=<token>`): stamp / redeem controls for THAT card.
 *                    Their own stored card is never touched.
 *
 * A non-staff visitor opening `#card=<token>` is asked before that card
 * replaces theirs — that is the "saved link" recovery path.
 *
 * Markup follows the theme's grammar (DESIGN.md): the card's face is a track
 * of brand seals, one lit per visit; what must be read as a figure (the bar's
 * counts, the owner's reward) is a carta row with a dotted leader; structure
 * is hairlines, nothing is boxed.
 *
 * @package Haramara\Core
 */
( function () {
	'use strict';

	var boot = window.hmLoyalty;
	var root = document.querySelector( '[data-hm-loyalty]' );

	if ( ! boot || ! root ) {
		return;
	}

	var t = boot.i18n || {};
	var lang = 'en' === boot.lang ? 'en' : 'es';

	var KEY_TOKEN = 'hmCard';
	var KEY_DEVICE = 'hmDevice';
	// `memberKey:stamps` as last drawn here, so seals earned while the page
	// was closed (a Wallet pass was scanned instead) still light on return.
	var KEY_SEEN = 'hmSeen';
	var COOKIE = boot.cookie || 'hm_card';
	var TOKEN_RE = /([a-z0-9]{8,64}\.[a-f0-9]{64})/;
	// The team's way to the Google Wallet button while the server holds it
	// back from guests (demo mode, before Google's approval).
	var GW_PREVIEW = /[?&]google-wallet=1(?:&|$)/.test( window.location.search );
	var HASH_RE = /[#&]card=/;

	/** Seals on the card's face while the house has announced no goal. */
	var TRACK = 10;

	/**
	 * Poll the card while it is on screen, so a seal lights by itself while
	 * the guest is still holding the phone up at the bar: briskly for the
	 * minute and a half in which that usually happens, then at a walk. Each
	 * check is a full request to the server, so the pace is deliberate.
	 */
	var POLL_FAST_MS = 4000;
	var POLL_FAST_FOR_MS = 90 * 1000;
	var POLL_SLOW_MS = 10000;
	var POLL_FOR_MS = 5 * 60 * 1000;

	var state = {
		token: '',
		card: null,
		config: { wallet_pass: false, google_wallet: false, loyalty: { goal: 0 } },
		// A Google Wallet link is being fetched: one tap, one request.
		gwBusy: false,
		note: '',
		// Stamps the last drawn card showed, to light the new one.
		shownStamps: -1,
		// The QR figure and the card token it was built for.
		qr: null,
		qrFor: '',
		pollUntil: 0,
		pollFastUntil: 0,
		pollTimer: 0,
		// Settles (never rejects) once /app/config has been read.
		ready: Promise.resolve(),
	};

	/* ----------------------------------------------------------------------
	 * Small utilities
	 * ------------------------------------------------------------------- */

	var store = {
		get: function ( key ) {
			try {
				return window.localStorage.getItem( key ) || '';
			} catch ( e ) {
				return '';
			}
		},
		set: function ( key, value ) {
			try {
				window.localStorage.setItem( key, value );
			} catch ( e ) {
				// Private mode / storage disabled: the cookie still carries the card.
			}
		},
	};

	function cookie( name ) {
		var match = document.cookie.match( new RegExp( '(?:^|; )' + name + '=([^;]*)' ) );
		return match ? decodeURIComponent( match[ 1 ] ) : '';
	}

	function tokenFrom( raw ) {
		var match = TOKEN_RE.exec( String( raw || '' ) );
		return match ? match[ 1 ] : '';
	}

	function ownToken() {
		return tokenFrom( store.get( KEY_TOKEN ) ) || tokenFrom( cookie( COOKIE ) );
	}

	function int( value ) {
		return parseInt( value, 10 ) || 0;
	}

	function fmt( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var next = 0;
		return String( template || '' ).replace( /%(?:(\d+)\$)?s/g, function ( all, index ) {
			var i = index ? parseInt( index, 10 ) - 1 : next++;
			return undefined === args[ i ] ? '' : String( args[ i ] );
		} );
	}

	function randomHex( bytes ) {
		var buf = new Uint8Array( bytes );
		( window.crypto || window.msCrypto ).getRandomValues( buf );
		return Array.prototype.map
			.call( buf, function ( b ) {
				return ( '0' + b.toString( 16 ) ).slice( -2 );
			} )
			.join( '' );
	}

	/** Tiny DOM builder: no innerHTML anywhere near remote data. */
	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			var value = attrs[ key ];
			if ( null === value || undefined === value || false === value ) {
				return;
			}
			if ( 'text' === key ) {
				node.textContent = value;
			} else if ( 'on' === key ) {
				Object.keys( value ).forEach( function ( evt ) {
					node.addEventListener( evt, value[ evt ] );
				} );
			} else {
				node.setAttribute( key, true === value ? '' : value );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			if ( child ) {
				node.appendChild( child );
			}
		} );
		return node;
	}

	/** A theme button (ghost by default; `solid`, `link-underline`). */
	function button( label, onClick, style ) {
		return el( 'div', { class: 'wp-block-button' + ( style ? ' is-style-' + style : '' ) }, [
			el( 'button', {
				type: 'button',
				class: 'wp-block-button__link wp-element-button',
				text: label,
				on: { click: onClick },
			} ),
		] );
	}

	/** One carta row: name, dotted leader, value. */
	function row( name, value, modifier ) {
		return el( 'div', { class: 'hm-carta__row hm-tarjeta__fila' + ( modifier ? ' hm-tarjeta__fila--' + modifier : '' ) }, [
			el( 'dt', { class: 'hm-carta__name', text: name } ),
			el( 'span', { class: 'hm-carta__leader', 'aria-hidden': 'true' } ),
			el( 'dd', { class: 'hm-carta__price', text: value } ),
		] );
	}

	function api( path, options ) {
		options = options || {};
		var init = {
			method: options.method || 'GET',
			cache: 'no-store',
			credentials: 'same-origin',
			headers: { Accept: 'application/json' },
		};
		if ( options.body ) {
			init.headers[ 'Content-Type' ] = 'application/json';
			init.body = JSON.stringify( options.body );
		}
		if ( options.nonce ) {
			init.headers[ 'X-WP-Nonce' ] = options.nonce;
		}
		return window.fetch( boot.rest + path, init ).then( function ( response ) {
			return response
				.json()
				.catch( function () {
					return {};
				} )
				.then( function ( data ) {
					if ( ! response.ok ) {
						var error = new Error( ( data && data.message ) || 'request failed' );
						error.status = response.status;
						error.code = ( data && data.code ) || '';
						throw error;
					}
					return data;
				} );
		} );
	}

	function cardQuery( path, token ) {
		return path + ( path.indexOf( '?' ) === -1 ? '?' : '&' ) + 'token=' + encodeURIComponent( token );
	}

	function cardLink( token ) {
		return ( ( boot.pages && boot.pages[ lang ] ) || window.location.href.split( '#' )[ 0 ] ) + '#card=' + token;
	}

	function rewardText() {
		var rules = state.config.loyalty || {};
		return rules[ 'reward_' + lang ] || rules.reward_es || '';
	}

	function ruleText() {
		var rules = state.config.loyalty || {};
		return rules[ 'rule_' + lang ] || rules.rule_es || '';
	}

	/** Swap the shell's content; `focus` moves keyboard focus to the new view. */
	function show( node, focus ) {
		// A real view replaces the placeholder: let it size itself.
		if ( ! node.classList.contains( 'hm-tarjeta__nota' ) ) {
			root.classList.remove( 'is-esperando' );
		}
		while ( root.firstChild ) {
			root.removeChild( root.firstChild );
		}
		root.appendChild( node );
		if ( focus ) {
			node.setAttribute( 'tabindex', '-1' );
			node.focus( { preventScroll: true } );
		}
	}

	function note( text ) {
		return el( 'p', { class: 'hm-tarjeta__nota', 'aria-live': 'polite', text: text } );
	}

	function statusLine( text ) {
		return el( 'p', { class: 'hm-tarjeta__status', role: 'status', 'aria-live': 'polite', text: text || '' } );
	}

	function say( text ) {
		var line = root.querySelector( '.hm-tarjeta__status' );
		if ( line ) {
			line.textContent = text;
		}
	}

	/* ----------------------------------------------------------------------
	 * Shared pieces
	 * ------------------------------------------------------------------- */

	/**
	 * How the seals read for a card: `size` seals on the face, `on` of them
	 * lit. With a goal the face counts toward the next reward; without one it
	 * is a card of ten that starts over, and promises nothing.
	 */
	function track( card ) {
		var goal = int( card.goal );
		var size = goal > 0 ? goal : TRACK;
		var count = goal > 0 ? int( card.balance ) : int( card.stamps );
		// A card that just lit its last seal reads full, not empty.
		var on = count % size;
		if ( 0 === on && count > 0 ) {
			on = size;
		}
		return { size: size, on: on };
	}

	/**
	 * The card's face: one brand seal per visit. `lit` is how many stamps the
	 * previous drawing showed (-1 = unknown), so the ones earned since can
	 * light up, one after another.
	 */
	function seals( card, lit ) {
		var face = track( card );
		var fresh = lit >= 0 ? Math.min( face.on, Math.max( 0, int( card.stamps ) - lit ) ) : 0;
		var first = face.on - fresh;
		var marks = [];

		for ( var i = 0; i < face.size; i++ ) {
			var on = i < face.on;
			var isNew = on && i >= first;
			marks.push(
				el(
					'li',
					{
						class: 'hm-tarjeta__sello' + ( on ? ' is-on' : '' ) + ( isNew ? ' is-new' : '' ),
						style: isNew ? '--hm-turno:' + ( i - first ) : null,
					},
					[ boot.seal ? el( 'img', { src: boot.seal, alt: '', width: '120', height: '120', decoding: 'async' } ) : null ]
				)
			);
		}

		// One image to assistive tech: the count is its name.
		return el( 'ol', { class: 'hm-tarjeta__sellos', role: 'img', 'aria-label': fmt( t.sealsLabel, face.on, face.size ) }, marks );
	}

	/** The stamp count this device last drew for a card, or -1. */
	function seenStamps( card ) {
		var parts = store.get( KEY_SEEN ).split( ':' );
		return 2 === parts.length && parts[ 0 ] === String( card.memberKey ) ? int( parts[ 1 ] ) : -1;
	}

	/**
	 * The seals and what goes with them, used by the guest's card and the
	 * barra view. The guest reads the seals; the bar also gets the exact
	 * counts, because it is the one deciding whether a reward is due.
	 */
	function counters( card, forStaff, lit ) {
		var goal = int( card.goal );
		var available = int( card.available );
		var rows = [];

		if ( forStaff ) {
			var face = track( card );
			rows.push( row( t.stamps, goal > 0 ? fmt( t.stampsOf, face.on, face.size ) : String( int( card.stamps ) ) ) );
			if ( goal > 0 ) {
				rows.push( row( t.ready, String( available ), available > 0 ? 'lista' : '' ) );
			}
		}
		if ( goal > 0 && rewardText() ) {
			rows.push( row( fmt( t.rewardWith, goal ), rewardText(), 'premio' ) );
		}
		if ( forStaff ) {
			rows.push( row( t.redeemed, String( int( card.redeemed ) ) ) );
		}

		var out = [ seals( card, lit ) ];

		if ( rows.length ) {
			out.push( el( 'dl', { class: 'hm-tarjeta__filas' }, rows ) );
		}
		if ( available > 0 && ! forStaff ) {
			out.push( el( 'p', { class: 'hm-tarjeta__lista', text: 1 === available ? t.readyOne : fmt( t.readyMany, available ) } ) );
		}
		if ( ruleText() ) {
			out.push( el( 'p', { class: 'hm-carta__note hm-tarjeta__regla', text: ruleText() } ) );
		}

		return el( 'div', { class: 'hm-tarjeta__cuenta' }, out );
	}

	/* ----------------------------------------------------------------------
	 * Mode 1 — no card yet
	 * ------------------------------------------------------------------- */

	function renderIntro( message ) {
		show(
			el( 'div', { class: 'hm-tarjeta__intro' }, [
				el( 'p', { class: 'hm-tarjeta__lede', text: t.introBody } ),
				el( 'div', { class: 'wp-block-buttons hm-tarjeta__botones' }, [ button( t.create, createCard, 'solid' ) ] ),
				statusLine( message ),
			] )
		);
	}

	function createCard() {
		var device = store.get( KEY_DEVICE );
		if ( ! device ) {
			device = randomHex( 16 );
			store.set( KEY_DEVICE, device );
		}

		show( note( t.creating ) );

		api( 'app/loyalty/register', { method: 'POST', body: { device: device } } )
			.then( function ( card ) {
				keep( card );
				return state.ready;
			} )
			.then( function () {
				renderCard( true );
			} )
			.catch( function ( error ) {
				// A 429 carries the server's own explanation.
				renderIntro( error && 429 === error.status && error.message ? error.message : t.errorCreate );
			} );
	}

	/** Make a card THIS device's card. */
	function keep( card ) {
		state.token = card.token;
		state.card = card;
		store.set( KEY_TOKEN, card.token );
	}

	/* ----------------------------------------------------------------------
	 * Mode 2 — the card
	 * ------------------------------------------------------------------- */

	function isApple() {
		var ua = navigator.userAgent || '';
		var touchMac = 'MacIntel' === navigator.platform && navigator.maxTouchPoints > 1;
		var macSafari = /Macintosh/.test( ua ) && /Safari/.test( ua ) && ! /Chrome|Chromium|Edg|Firefox/.test( ua );
		return /iPhone|iPad|iPod/.test( ua ) || touchMac || macSafari;
	}

	function isAndroid() {
		var data = navigator.userAgentData;
		if ( data && data.platform ) {
			return 'Android' === data.platform;
		}
		return /Android/i.test( navigator.userAgent || '' );
	}

	/**
	 * The line under the Google Wallet button says what the button does, and
	 * while it works, what is happening: the card's own status line is below
	 * the QR now, out of sight of a button at the top.
	 */
	function sayAtWallet( text ) {
		var line = root.querySelector( '.hm-tarjeta__hint--gwallet' );
		if ( line ) {
			line.textContent = text;
		}
	}

	/**
	 * "Add to Google Wallet": ask the server for this card's save link — it
	 * creates the pass at Google on the way — then hand the phone over to
	 * Google. Only a link on Google's own save address is ever followed.
	 */
	function addToGoogleWallet() {
		if ( state.gwBusy ) {
			return;
		}
		state.gwBusy = true;
		sayAtWallet( t.working );

		api( cardQuery( 'app/loyalty/google-wallet', state.token ) )
			.then( function ( data ) {
				var url = String( ( data && data.save_url ) || '' );
				if ( 0 !== url.indexOf( 'https://pay.google.com/gp/v/save/' ) ) {
					throw new Error( 'unexpected save link' );
				}
				sayAtWallet( t.gwalletHint );
				window.location.assign( url );
			} )
			.catch( function () {
				sayAtWallet( t.gwalletError );
			} )
			.then( function () {
				state.gwBusy = false;
			} );
	}

	/**
	 * The QR figure, built once per card and re-seated on every redraw: a
	 * stamp arriving must not send the image back to the server and leave
	 * the plate blank while a guest is holding it up to be scanned.
	 */
	function qrFigure( card ) {
		if ( state.qr && state.qrFor === card.token ) {
			return state.qr;
		}
		state.qrFor = card.token;
		state.qr = el( 'figure', { class: 'hm-tarjeta__qr' }, [
			el( 'img', {
				src: boot.rest + cardQuery( 'app/loyalty/qr', card.token ),
				alt: t.qrAlt,
				width: '240',
				height: '240',
			} ),
			el( 'figcaption', { text: t.qrHint } ),
		] );
		return state.qr;
	}

	function renderCard( focus ) {
		var card = state.card;
		// What this page last drew; on a first drawing, what this device last
		// saw, so seals earned in the meantime light up on the way in.
		var live = state.shownStamps;
		var lit = live >= 0 ? live : seenStamps( card );
		// The wallet comes first: it is where the card is meant to live (it
		// updates itself and carries the notices), so its button is the
		// first thing a guest meets, above the seals and the QR.
		var wallet = [];

		if ( state.config.wallet_pass && isApple() ) {
			wallet.push(
				el( 'div', { class: 'hm-tarjeta__accion' }, [
					el( 'div', { class: 'wp-block-button is-style-solid' }, [
						el( 'a', {
							class: 'wp-block-button__link wp-element-button',
							href: boot.rest + cardQuery( 'app/loyalty/wallet-pass', card.token ),
							text: t.wallet,
						} ),
					] ),
					el( 'p', { class: 'hm-tarjeta__hint', text: t.walletHint } ),
				] )
			);
		}

		// Android only, and only once the server offers passes. The button is
		// Google's own artwork, used as supplied (its brand guidelines): no
		// theme button stands in for it when the file is missing.
		if ( ( state.config.google_wallet || GW_PREVIEW ) && boot.google && boot.google.src && isAndroid() ) {
			wallet.push(
				el( 'div', { class: 'hm-tarjeta__accion' }, [
					el( 'button', { type: 'button', class: 'hm-tarjeta__gwallet', on: { click: addToGoogleWallet } }, [
						el( 'img', {
							src: boot.google.src,
							alt: t.gwallet,
							width: String( boot.google.width ),
							height: String( boot.google.height ),
							decoding: 'async',
						} ),
					] ),
					el( 'p', { class: 'hm-tarjeta__hint hm-tarjeta__hint--gwallet', role: 'status', text: t.gwalletHint } ),
				] )
			);
		}

		// Said only when it happens in front of the guest, not hours later.
		if ( ! state.note && live >= 0 && int( card.stamps ) > live ) {
			state.note = t.stamped;
		}

		show(
			el( 'section', { class: 'hm-tarjeta__card', 'aria-label': t.cardTitle }, [
				wallet.length ? el( 'div', { class: 'hm-tarjeta__wallet' }, wallet ) : null,
				// Seals over the QR: held up to be scanned, the phone shows
				// both, so the guest sees the seal light as it is given.
				el( 'div', { class: 'hm-tarjeta__cuerpo' }, [
					counters( card, false, lit ),
					qrFigure( card ),
				] ),
				// Between the card and the save link: where a stamp landing
				// is read, and still next to the control that copied a link.
				statusLine( state.note ),
				el( 'div', { class: 'hm-tarjeta__acciones' }, [
					el( 'div', { class: 'hm-tarjeta__accion' }, [
						button( t.save, saveLink, 'link-underline' ),
						el( 'p', { class: 'hm-tarjeta__hint', text: t.saveHint } ),
					] ),
				] ),
			] ),
			focus
		);

		state.shownStamps = int( card.stamps );
		store.set( KEY_SEEN, String( card.memberKey ) + ':' + state.shownStamps );
		state.note = '';
		startPolling();
	}

	/** Load THIS device's card; `remember` has the server refresh its cookie. */
	function loadCard() {
		return api( cardQuery( 'app/loyalty/card', state.token ) + '&remember=1' ).then( function ( card ) {
			keep( card );
			return card;
		} );
	}

	/**
	 * Re-fetch quietly and redraw only when the card actually changed.
	 * Always settles, so the poll loop can chain on it.
	 */
	function refresh() {
		if ( ! state.token || 'visible' !== document.visibilityState ) {
			return Promise.resolve();
		}
		var before = JSON.stringify( state.card );
		return loadCard()
			.then( function () {
				// Never redraw under a different view (the barra, an adopt prompt).
				if ( JSON.stringify( state.card ) !== before && root.querySelector( '.hm-tarjeta__qr' ) ) {
					renderCard( false );
				}
			} )
			.catch( function () {
				// A failed background refresh is not worth interrupting the card for.
			} );
	}

	/**
	 * One check at a time: the next waits for the last to come back, so a
	 * slow connection or a busy server never has requests stacking up.
	 */
	function startPolling() {
		state.pollUntil = Date.now() + POLL_FOR_MS;
		state.pollFastUntil = Date.now() + POLL_FAST_FOR_MS;
		if ( state.pollTimer ) {
			return;
		}
		( function next() {
			state.pollTimer = window.setTimeout(
				function () {
					if ( Date.now() > state.pollUntil ) {
						state.pollTimer = 0;
						return;
					}
					refresh().then( next );
				},
				Date.now() < state.pollFastUntil ? POLL_FAST_MS : POLL_SLOW_MS
			);
		} )();
	}

	function saveLink() {
		var url = cardLink( state.token );

		if ( navigator.share ) {
			navigator.share( { title: t.shareTitle, url: url } ).catch( function () {
				// Sheet dismissed: nothing to report.
			} );
			return;
		}

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( url ).then(
				function () {
					say( t.copied );
				},
				function () {
					window.prompt( t.save, url );
				}
			);
			return;
		}

		window.prompt( t.save, url );
	}

	/* ----------------------------------------------------------------------
	 * Mode 3 — barra (a team member opened a scanned card)
	 * ------------------------------------------------------------------- */

	function staffSession() {
		return window
			.fetch( boot.ajax, {
				method: 'POST',
				cache: 'no-store',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: 'action=' + encodeURIComponent( boot.action || 'haramara_staff_session' ),
			} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				return json && json.success && json.data && json.data.staff ? json.data : null;
			} )
			.catch( function () {
				return null;
			} );
	}

	function renderStaff( session, card, message, lit ) {
		var goal = int( card.goal );
		var canRedeem = 0 === goal || int( card.available ) > 0;
		var shown = int( card.stamps );

		function act( action, done ) {
			return function () {
				if ( 'redeem' === action && ! window.confirm( t.staffConfirm ) ) {
					return;
				}
				say( t.working );
				Array.prototype.forEach.call( root.querySelectorAll( 'button' ), function ( b ) {
					b.disabled = true;
				} );

				// One key per press: a retry of THIS press cannot stamp twice.
				var body = { token: card.token, idempotency_key: randomHex( 12 ) };

				api( 'pos/loyalty/' + action, { method: 'POST', body: body, nonce: session.nonce } )
					.catch( function ( error ) {
						// A stale nonce (tab left open overnight): renew once.
						if ( 403 !== error.status || 'rest_cookie_invalid_nonce' !== error.code ) {
							throw error;
						}
						return staffSession().then( function ( fresh ) {
							if ( ! fresh ) {
								throw error;
							}
							session = fresh;
							return api( 'pos/loyalty/' + action, { method: 'POST', body: body, nonce: fresh.nonce } );
						} );
					} )
					.then( function ( updated ) {
						renderStaff( session, updated, done, shown );
					} )
					.catch( function ( error ) {
						renderStaff( session, card, ( error && error.message ) || t.staffError, -1 );
					} );
			};
		}

		var redeem = button( t.staffRedeem, act( 'redeem', t.staffRedeemed ) );
		if ( ! canRedeem ) {
			redeem.querySelector( 'button' ).disabled = true;
		}

		show(
			el( 'section', { class: 'hm-tarjeta__card hm-tarjeta__card--barra' }, [
				el( 'h2', { class: 'hm-tarjeta__titulo', text: t.staffTitle } ),
				el( 'p', { class: 'hm-tarjeta__meta', text: fmt( t.staffAs, session.name || '' ) } ),
				counters( card, true, undefined === lit ? -1 : lit ),
				el( 'div', { class: 'wp-block-buttons hm-tarjeta__botones' }, [
					button( t.staffStamp, act( 'stamp', t.staffStamped ), 'solid' ),
					redeem,
				] ),
				el( 'div', { class: 'hm-tarjeta__deshacer' }, [ button( t.staffUndo, act( 'undo', t.staffUndone ), 'link-underline' ) ] ),
				statusLine( message ),
			] )
		);
	}

	/* ----------------------------------------------------------------------
	 * Boot
	 * ------------------------------------------------------------------- */

	function clearHash() {
		if ( window.history && window.history.replaceState ) {
			window.history.replaceState( null, '', window.location.pathname + window.location.search );
		}
	}

	function openOwnCard() {
		state.token = ownToken();

		if ( ! state.token ) {
			renderIntro( state.note );
			state.note = '';
			return;
		}

		// Config and card in parallel: neither waits on the other.
		Promise.all( [ loadCard(), state.ready ] )
			.then( function () {
				renderCard( false );
			} )
			.catch( function ( error ) {
				// The server no longer knows this card (403/404): start over
				// rather than leave the visitor stuck on a dead token.
				if ( error && ( 403 === error.status || 404 === error.status ) ) {
					store.set( KEY_TOKEN, '' );
					state.token = '';
					renderIntro( '' );
					return;
				}
				show(
					el( 'div', { class: 'hm-tarjeta__intro' }, [
						el( 'p', { class: 'hm-tarjeta__lede', text: t.errorLoad } ),
						el( 'div', { class: 'wp-block-buttons hm-tarjeta__botones' }, [
							button( t.retry, function () {
								show( note( t.loading ) );
								openOwnCard();
							} ),
						] ),
					] )
				);
			} );
	}

	/** Ask before a card from a link replaces (or becomes) this device's card. */
	function renderAdopt( card, hasOwn ) {
		show(
			el( 'div', { class: 'hm-tarjeta__intro' }, [
				el( 'h2', { class: 'hm-tarjeta__titulo', text: t.adoptTitle } ),
				el( 'p', { class: 'hm-tarjeta__lede', text: fmt( t.adoptBody, int( card.stamps ) ) } ),
				hasOwn ? el( 'p', { class: 'hm-tarjeta__lede', text: t.adoptReplace } ) : null,
				el( 'div', { class: 'wp-block-buttons hm-tarjeta__botones' }, [
					button(
						t.adoptYes,
						function () {
							keep( card );
							clearHash();
							state.note = t.restored;
							state.shownStamps = -1;
							// Through the server once more, so it sets the cookie.
							loadCard()
								.catch( function () {
									// The card is already kept locally.
								} )
								.then( function () {
									renderCard( true );
								} );
						},
						'solid'
					),
					button( hasOwn ? t.adoptKeep : t.adoptNo, function () {
						clearHash();
						show( note( t.loading ) );
						openOwnCard();
					} ),
				] ),
				boot.login
					? el( 'p', { class: 'hm-tarjeta__hint hm-tarjeta__equipo' }, [
							el( 'a', {
								href: boot.login + encodeURIComponent( window.location.href ),
								text: t.staffLogin,
							} ),
					  ] )
					: null,
			] )
		);
	}

	function openScannedCard( token ) {
		// Three independent lookups, fired together: the bar should not wait
		// on them one after another.
		Promise.all( [ staffSession(), api( cardQuery( 'app/loyalty/card', token ) ), state.ready ] )
			.then( function ( results ) {
				var session = results[ 0 ];
				var card = results[ 1 ];

				if ( session ) {
					renderStaff( session, card, '', -1 );
					return;
				}

				// Not staff: someone opening a saved link — or a team member
				// whose session expired, or a guest who scanned a QR that is
				// not theirs. Never swap the card on this device without a yes.
				var own = ownToken();
				if ( own === card.token ) {
					clearHash();
					openOwnCard();
					return;
				}
				renderAdopt( card, !! own );
			} )
			.catch( function () {
				clearHash();
				state.note = t.errorInvalid;
				openOwnCard();
			} );
	}

	function start() {
		var scanned = HASH_RE.test( window.location.hash ) ? tokenFrom( window.location.hash ) : '';

		state.ready = api( 'app/config' )
			.then( function ( config ) {
				state.config = config || state.config;
			} )
			.catch( function () {
				// The card still works without the optional features.
			} );

		if ( scanned ) {
			openScannedCard( scanned );
		} else {
			// A stored card is about to load: hold its height meanwhile.
			root.classList.toggle( 'is-esperando', !! ownToken() );
			openOwnCard();
		}
	}

	document.addEventListener( 'visibilitychange', function () {
		if ( 'visible' === document.visibilityState && state.card && root.querySelector( '.hm-tarjeta__qr' ) ) {
			startPolling();
			refresh();
		}
	} );

	window.addEventListener( 'hashchange', function () {
		if ( HASH_RE.test( window.location.hash ) ) {
			show( note( t.loading ) );
			start();
		}
	} );

	start();
} )();
