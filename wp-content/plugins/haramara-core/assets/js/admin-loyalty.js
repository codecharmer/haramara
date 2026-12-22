/**
 * Haramara — Tarjetas y avisos (wp-admin).
 *
 * The page is whole without this file (both sections show, the notice form is
 * a plain POST). What it adds, in the order a person meets it:
 *
 *  - the two tabs, kept in the address so a reload or the redirect after a
 *    send lands on the right one;
 *  - finding a card: the camera where the browser can open one (its own QR
 *    reader when it has one, the bundled one in assets/js/qr-reader when it
 *    does not), or the pasted link;
 *  - the card as the guest sees it — its seals — with the bar's figures and
 *    stamp / redeem / undo against the staff REST routes;
 *  - the notice form's helps: the count, the lock-screen preview, who it goes
 *    to (with the last card used to try one remembered in this browser), and
 *    the question before a notice goes to every phone;
 *  - the sent list catching up while a delivery is still running;
 *  - a screen that can stay open all day (the bar's tablet): it checks in
 *    for today's keys, so nothing goes stale behind a sleeping screen; says
 *    so, with the way back in, if the session did end; and can hold the
 *    screen awake while the page is open.
 *
 * Dependency-free; data arrives in `haramaraLoyalty` (wp_localize_script).
 *
 * @package Haramara\Core
 */
( function () {
	'use strict';

	var cfg = window.haramaraLoyalty;
	var desk = document.querySelector( '[data-hm-desk]' );
	if ( ! cfg || ! desk ) {
		return;
	}

	var s = cfg.strings || {};
	var TOKEN_RE = /([a-z0-9]{8,64}\.[a-f0-9]{64})/;
	/** Seals on a card's face while the house has announced no goal. */
	var TRACK = 10;
	/** Where this browser keeps the last card a notice was tried on. */
	var TEST_CARD = 'haramara:desk:test-card';
	/** Milliseconds between two looks at the camera, and at a running delivery. */
	var SCAN_EVERY = 220;
	var POLL_EVERY = 4000;
	/** Milliseconds the page trusts its keys before checking in again. */
	var FRESH_FOR = 30 * 60 * 1000;
	/** Where this browser keeps whether it holds the screen awake. */
	var AWAKE = 'haramara:desk:awake';

	/* ----------------------------------------------------------------------
	 * Small utilities
	 * ------------------------------------------------------------------- */

	function int( value ) {
		return parseInt( value, 10 ) || 0;
	}

	function each( list, fn ) {
		Array.prototype.forEach.call( list || [], fn );
	}

	function fmt( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var next = 0;
		return String( template || '' ).replace( /%(?:(\d+)\$)?[sd]/g, function ( all, index ) {
			var i = index ? parseInt( index, 10 ) - 1 : next++;
			return undefined === args[ i ] ? '' : String( args[ i ] );
		} );
	}

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			if ( 'text' === key ) {
				node.textContent = attrs[ key ];
			} else if ( 'click' === key ) {
				node.addEventListener( 'click', attrs[ key ] );
			} else if ( false !== attrs[ key ] && null !== attrs[ key ] && undefined !== attrs[ key ] ) {
				node.setAttribute( key, true === attrs[ key ] ? '' : attrs[ key ] );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			if ( child ) {
				node.appendChild( 'string' === typeof child ? document.createTextNode( child ) : child );
			}
		} );
		return node;
	}

	function clear( node ) {
		while ( node.firstChild ) {
			node.removeChild( node.firstChild );
		}
	}

	function randomHex( bytes ) {
		var buf = new Uint8Array( bytes );
		window.crypto.getRandomValues( buf );
		return Array.prototype.map
			.call( buf, function ( b ) {
				return ( '0' + b.toString( 16 ) ).slice( -2 );
			} )
			.join( '' );
	}

	/** A card's short handle, as every staff surface shows it. */
	function handle( token ) {
		return String( token || '' )
			.slice( 0, 8 )
			.toUpperCase();
	}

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
				if ( value ) {
					window.localStorage.setItem( key, value );
				} else {
					window.localStorage.removeItem( key );
				}
			} catch ( e ) {
				// Private mode: the card is simply not remembered.
			}
		},
	};

	/* ----------------------------------------------------------------------
	 * A page that stays open
	 *
	 * WordPress gives a page keys (nonces) that stop working twelve to
	 * twenty-four hours later. A tablet left on this screen outlives them, so
	 * the page asks for today's: every half hour while it shows, whenever the
	 * screen comes back, and the moment a request is refused for a stale key.
	 * ------------------------------------------------------------------- */

	var session = cfg.session || null;
	var sessionEnded = desk.querySelector( '[data-hm-session]' );
	var formKey = desk.querySelector( '[data-hm-notice-form] input[name="_wpnonce"]' );
	var freshAt = Date.now();
	var checkingIn = null;

	function signedOut() {
		var gone = new Error( s.signedOut );
		gone.code = 'haramara_signed_out';
		return gone;
	}

	/** Today's keys, or a `haramara_signed_out` error when the session ended. */
	function checkIn() {
		if ( checkingIn ) {
			return checkingIn;
		}
		checkingIn = window
			.fetch( session.url, {
				method: 'POST',
				cache: 'no-store',
				credentials: 'same-origin',
				headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
				body: 'action=' + encodeURIComponent( session.action ),
			} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( answer ) {
				var data = ( answer && answer.data ) || {};
				// Anything but a plain answer (a deploy, a proxy page) is "try later".
				if ( ! answer || ! answer.success ) {
					throw new Error( s.error );
				}
				if ( ! data.signedIn || ! data.nonce ) {
					if ( sessionEnded ) {
						sessionEnded.hidden = false;
					}
					letSleep();
					throw signedOut();
				}
				cfg.nonce = data.nonce;
				if ( formKey && data.form ) {
					formKey.value = data.form;
				}
				freshAt = Date.now();
				if ( sessionEnded ) {
					sessionEnded.hidden = true;
				}
				return data;
			} );
		var settle = function () {
			checkingIn = null;
		};
		checkingIn.then( settle, settle );
		return checkingIn;
	}

	function stale() {
		return Date.now() - freshAt > FRESH_FOR;
	}

	function keepFresh() {
		if ( 'visible' === document.visibilityState && stale() ) {
			checkIn().catch( function () {
				// Offline, or signed out (the page says so): the next action will tell.
			} );
		}
	}

	if ( session ) {
		// Timers sleep with the screen; the clock does not, so waking up counts.
		window.setInterval( keepFresh, 5 * 60 * 1000 );
		document.addEventListener( 'visibilitychange', keepFresh );
		window.addEventListener( 'pageshow', keepFresh );
		window.addEventListener( 'online', keepFresh );
	}

	/** One request; api() is this plus a second try after a stale key. */
	function request( path, body ) {
		var init = {
			method: body ? 'POST' : 'GET',
			cache: 'no-store',
			credentials: 'same-origin',
			headers: { Accept: 'application/json', 'X-WP-Nonce': cfg.nonce },
		};
		if ( body ) {
			init.headers[ 'Content-Type' ] = 'application/json';
			init.body = JSON.stringify( body );
		}
		return window.fetch( cfg.rest + path, init ).then( function ( response ) {
			return response
				.json()
				.catch( function () {
					return {};
				} )
				.then( function ( data ) {
					if ( ! response.ok ) {
						var error = new Error( ( data && data.message ) || s.error );
						error.status = response.status;
						error.code = ( data && data.code ) || '';
						throw error;
					}
					return data;
				} );
		} );
	}

	function api( path, body ) {
		return request( path, body ).catch( function ( error ) {
			if ( 'rest_cookie_invalid_nonce' !== error.code || ! session ) {
				throw error;
			}
			// Refused at the door, before anything was done: asking again with
			// today's key cannot do it twice.
			return checkIn().then(
				function () {
					return request( path, body );
				},
				function ( why ) {
					throw 'haramara_signed_out' === why.code ? why : error;
				}
			);
		} );
	}

	/* ----------------------------------------------------------------------
	 * The screen kept awake
	 *
	 * Offered where the browser can do it. On by default on the bar's tablet,
	 * off elsewhere; the choice is remembered in this browser. The system
	 * lets go of the screen whenever the page is hidden, so it is asked for
	 * again each time the page shows.
	 * ------------------------------------------------------------------- */

	var awakeRow = desk.querySelector( '[data-hm-awake-row]' );
	var awakeBox = desk.querySelector( '[data-hm-awake]' );
	var awakeNote = desk.querySelector( '[data-hm-awake-note]' );
	var deviceStrip = desk.querySelector( '[data-hm-device]' );
	var wake = null;
	var waking = false;

	function letSleep() {
		var held = wake;
		wake = null;
		if ( held ) {
			held.release().catch( function () {
				// Already let go.
			} );
		}
	}

	function stayAwake() {
		if ( ! awakeBox || ! awakeBox.checked || wake || waking || 'visible' !== document.visibilityState ) {
			return;
		}
		waking = true;
		window.navigator.wakeLock.request( 'screen' ).then(
			function ( held ) {
				waking = false;
				wake = held;
				awakeNote.textContent = '';
				held.addEventListener( 'release', function () {
					if ( wake === held ) {
						wake = null;
					}
				} );
				if ( ! awakeBox.checked ) {
					letSleep();
				}
			},
			function () {
				waking = false;
				awakeNote.textContent = s.awakeRefused;
			}
		);
	}

	if ( awakeRow && awakeBox && awakeNote && window.navigator.wakeLock && window.navigator.wakeLock.request ) {
		var savedAwake = store.get( AWAKE );
		awakeBox.checked = savedAwake ? 'on' === savedAwake : !! cfg.awake;
		awakeRow.hidden = false;
		if ( deviceStrip ) {
			deviceStrip.hidden = false;
		}
		awakeBox.addEventListener( 'change', function () {
			store.set( AWAKE, awakeBox.checked ? 'on' : 'off' );
			awakeNote.textContent = '';
			if ( awakeBox.checked ) {
				stayAwake();
			} else {
				letSleep();
			}
		} );
		document.addEventListener( 'visibilitychange', stayAwake );
		stayAwake();
	}

	/* ----------------------------------------------------------------------
	 * Tabs
	 * ------------------------------------------------------------------- */

	var tabs = desk.querySelectorAll( '[data-hm-tab]' );
	var panes = desk.querySelectorAll( '[data-hm-pane]' );
	var tabList = desk.querySelector( '[data-hm-tabs]' );

	function showTab( name, moveFocus ) {
		each( tabs, function ( tab ) {
			var on = tab.getAttribute( 'data-hm-tab' ) === name;
			tab.classList.toggle( 'nav-tab-active', on );
			tab.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			tab.setAttribute( 'tabindex', on ? '0' : '-1' );
			if ( on && moveFocus ) {
				tab.focus();
			}
		} );
		each( panes, function ( pane ) {
			pane.hidden = pane.getAttribute( 'data-hm-pane' ) !== name;
		} );
		if ( 'tarjetas' !== name ) {
			stopScan();
			// Back in Avisos without a card: the next card found is for stamping.
			if ( pickingForNotice ) {
				pickingForNotice = false;
				say( '', false );
			}
		}
		if ( window.history && window.history.replaceState ) {
			window.history.replaceState( null, '', '#' + name );
		}
	}

	function currentTab() {
		var active = desk.querySelector( '[data-hm-tab].nav-tab-active' );
		return active ? active.getAttribute( 'data-hm-tab' ) : '';
	}

	if ( tabList && tabs.length ) {
		tabList.setAttribute( 'role', 'tablist' );
		each( tabs, function ( tab, index ) {
			var name = tab.getAttribute( 'data-hm-tab' );
			tab.setAttribute( 'role', 'tab' );
			tab.setAttribute( 'aria-controls', name );
			tab.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				showTab( name, false );
			} );
			tab.addEventListener( 'keydown', function ( event ) {
				var step = 'ArrowRight' === event.key ? 1 : 'ArrowLeft' === event.key ? -1 : 0;
				if ( ! step ) {
					return;
				}
				event.preventDefault();
				var next = tabs[ ( index + step + tabs.length ) % tabs.length ];
				showTab( next.getAttribute( 'data-hm-tab' ), true );
			} );
		} );
		each( panes, function ( pane ) {
			pane.setAttribute( 'role', 'tabpanel' );
			pane.setAttribute( 'aria-labelledby', 'hm-tab-' + pane.getAttribute( 'data-hm-pane' ) );
		} );
		desk.classList.add( 'is-tabbed' );
	}

	/* ----------------------------------------------------------------------
	 * The card
	 * ------------------------------------------------------------------- */

	var stage = desk.querySelector( '[data-hm-stage]' );
	var idlePlate = stage && stage.firstElementChild ? stage.firstElementChild.cloneNode( true ) : null;
	var noticeForm = desk.querySelector( '[data-hm-notice-form]' );
	/** The card on the stage, and how many phones hold each card seen (by token). */
	var current = null;
	var phones = {};

	/**
	 * How the seals read for a card: `size` seals on the face, `on` of them
	 * lit. With a goal the face counts toward the next reward; without one it
	 * is a card of ten that starts over. (Same rule as the guest's card.)
	 */
	function track( card ) {
		var goal = int( card.goal );
		var size = goal > 0 ? goal : TRACK;
		var count = goal > 0 ? int( card.balance ) : int( card.stamps );
		var on = count % size;
		if ( 0 === on && count > 0 ) {
			on = size;
		}
		return { size: size, on: on };
	}

	/** `before` is how many seals were lit a moment ago (-1: do not animate). */
	function seals( card, before ) {
		var face = track( card );
		// A new round: the card went from full to its first seal.
		var from = before > face.on ? 0 : before;
		var marks = [];
		for ( var i = 0; i < face.size; i++ ) {
			var on = i < face.on;
			var fresh = on && from >= 0 && i >= from;
			marks.push(
				el(
					'li',
					{ class: ( on ? 'is-on' : '' ) + ( fresh ? ' is-new' : '' ) || false },
					cfg.seal ? [ el( 'img', { src: cfg.seal, alt: '', width: '96', height: '96' } ) ] : []
				)
			);
		}
		return el( 'ol', { class: 'haramara-desk__seals', role: 'img', 'aria-label': fmt( s.sealsLabel, face.on, face.size ) }, marks );
	}

	function walletText( count ) {
		if ( undefined === count ) {
			return s.walletChecking;
		}
		if ( count < 1 ) {
			return s.walletNo;
		}
		return 1 === count ? s.walletOne : fmt( s.walletMany, count );
	}

	function fact( label, value, name ) {
		return el( 'div', {}, [ el( 'dt', { text: label } ), el( 'dd', { text: value, 'data-hm-fact': name || false } ) ] );
	}

	function resetStage() {
		current = null;
		if ( stage ) {
			clear( stage );
			if ( idlePlate ) {
				stage.appendChild( idlePlate.cloneNode( true ) );
			}
		}
	}

	/**
	 * Draw a card on the stage.
	 *
	 * opts: note (status line), error (the note is a problem), before (seals
	 * lit before the action, to light the new one), confirm (ask before
	 * redeeming), reload (offer to reload the page), focus ('card' or the
	 * action whose button keeps the focus).
	 */
	function renderCard( card, opts ) {
		opts = opts || {};
		current = card;

		var goal = int( card.goal );
		var face = track( card );
		var canRedeem = 0 === goal || int( card.available ) > 0;
		var before = undefined === opts.before ? -1 : opts.before;
		var count = phones[ card.token ];

		var facts = [ fact( s.factStamps, String( int( card.stamps ) ) ) ];
		if ( goal > 0 ) {
			facts.push( fact( s.factReady, String( int( card.available ) ) ) );
		}
		facts.push( fact( s.factRedeemed, String( int( card.redeemed ) ) ) );
		facts.push( fact( s.factWallet, walletText( count ), 'wallet' ) );

		var controls;
		if ( opts.login && session ) {
			controls = el( 'div', { class: 'haramara-desk__actions' }, [
				el( 'a', { class: 'button button-primary button-hero', href: session.login, text: s.signIn } ),
			] );
		} else if ( opts.reload ) {
			controls = el( 'div', { class: 'haramara-desk__actions' }, [
				el( 'button', {
					type: 'button',
					class: 'button button-primary button-hero',
					text: s.reload,
					click: function () {
						window.location.reload();
					},
				} ),
			] );
		} else if ( opts.confirm ) {
			controls = el( 'div', { class: 'haramara-desk__ask' }, [
				el( 'p', { class: 'haramara-desk__ask-text', text: s.confirmRedeem } ),
				el( 'div', { class: 'haramara-desk__actions' }, [
					el( 'button', { type: 'button', class: 'button button-primary button-hero', text: s.confirmYes, 'data-hm-act': 'confirm', click: act( card, 'redeem', s.redeemedDone ) } ),
					el( 'button', {
						type: 'button',
						class: 'button button-hero',
						text: s.confirmNo,
						click: function () {
							renderCard( card, { focus: 'redeem' } );
						},
					} ),
				] ),
			] );
		} else {
			controls = el( 'div', {}, [
				el( 'div', { class: 'haramara-desk__actions' }, [
					el( 'button', { type: 'button', class: 'button button-primary button-hero', text: s.stamp, 'data-hm-act': 'stamp', click: act( card, 'stamp', s.stamped ) } ),
					el( 'button', {
						type: 'button',
						class: 'button button-hero',
						text: s.redeem,
						'data-hm-act': 'redeem',
						disabled: canRedeem ? false : true,
						click: function () {
							renderCard( card, { confirm: true, focus: 'confirm' } );
						},
					} ),
				] ),
				el( 'p', { class: 'haramara-desk__more' }, [
					el( 'button', { type: 'button', class: 'button-link', text: s.undo, 'data-hm-act': 'undo', click: act( card, 'undo', s.undone ) } ),
					noticeForm
						? el( 'button', {
								type: 'button',
								class: 'button-link',
								text: s.noticeTo,
								'data-hm-notice-link': true,
								hidden: count > 0 ? false : true,
								click: function () {
									aimNotice( card.token, true );
								},
						  } )
						: null,
					el( 'button', { type: 'button', class: 'button-link', text: s.another, click: startOver } ),
				] ),
			] );
		}

		var article = el( 'article', { class: 'haramara-desk__card', tabindex: '-1', 'aria-label': fmt( s.cardName, handle( card.token ) ) }, [
			el( 'div', { class: 'haramara-desk__plate' }, [
				seals( card, before ),
				el( 'div', { class: 'haramara-desk__plate-text' }, [
					el( 'p', { class: 'haramara-desk__plate-id', text: fmt( s.cardName, handle( card.token ) ) } ),
					el( 'p', { class: 'haramara-desk__plate-count' }, [ el( 'strong', { text: String( face.on ) } ), ' ' + fmt( s.ofSeals, face.size ) ] ),
					goal > 0 && cfg.reward ? el( 'p', { class: 'haramara-desk__plate-reward', text: fmt( s.rewardWith, goal ) + ' ' + cfg.reward } ) : null,
				] ),
			] ),
			el( 'div', { class: 'haramara-desk__card-body' }, [
				el( 'dl', { class: 'haramara-desk__facts' }, facts ),
				el( 'p', { class: 'haramara-desk__status' + ( opts.error ? ' is-error' : '' ), role: 'status', 'aria-live': 'polite', text: opts.note || '' } ),
				controls,
			] ),
		] );

		clear( stage );
		stage.appendChild( article );

		var target = 'card' === opts.focus ? article : opts.focus ? article.querySelector( '[data-hm-act="' + opts.focus + '"]' ) : null;
		if ( target && ! target.disabled ) {
			target.focus( { preventScroll: 'card' !== opts.focus } );
		}
	}

	function act( card, action, done ) {
		return function () {
			var before = track( card ).on;
			var status = stage.querySelector( '.haramara-desk__status' );
			if ( status ) {
				status.classList.remove( 'is-error' );
				status.textContent = s.working;
			}
			each( stage.querySelectorAll( 'button' ), function ( b ) {
				b.disabled = true;
			} );
			// One key per press: retrying THIS press cannot stamp twice.
			api( 'pos/loyalty/' + action, { token: card.token, idempotency_key: randomHex( 12 ) } )
				.then( function ( updated ) {
					renderCard( updated, { note: done, before: 'stamp' === action ? before : -1, focus: 'redeem' === action ? 'stamp' : action } );
				} )
				.catch( function ( error ) {
					if ( 'haramara_signed_out' === error.code ) {
						renderCard( card, { note: s.signedOut, error: true, login: true } );
						return;
					}
					if ( 'rest_cookie_invalid_nonce' === error.code ) {
						renderCard( card, { note: s.expired, error: true, reload: true } );
						return;
					}
					// A problem the server named (no stamp to take back, …) reads
					// better in its own words than "try again".
					renderCard( card, { note: error.status && error.status < 500 ? error.message : s.error, error: true, focus: 'redeem' === action ? 'stamp' : action } );
				} );
		};
	}

	/** How many phones hold this card: fills its «En Wallet» line when known. */
	function countPhones( token ) {
		if ( undefined !== phones[ token ] ) {
			return Promise.resolve( phones[ token ] );
		}
		return api( 'pos/loyalty/notices?token=' + encodeURIComponent( token ) ).then( function ( data ) {
			phones[ token ] = int( data.reach );
			if ( current && current.token === token && stage ) {
				var line = stage.querySelector( '[data-hm-fact="wallet"]' );
				var link = stage.querySelector( '[data-hm-notice-link]' );
				if ( line ) {
					line.textContent = walletText( phones[ token ] );
				}
				if ( link ) {
					link.hidden = phones[ token ] < 1;
				}
			}
			return phones[ token ];
		} );
	}

	/* ----------------------------------------------------------------------
	 * Finding a card
	 * ------------------------------------------------------------------- */

	var lookupForm = desk.querySelector( '[data-hm-lookup]' );
	var input = document.getElementById( 'hm-card-code' );
	var pasteLabel = desk.querySelector( '[data-hm-paste-label]' );
	var findMessage = desk.querySelector( '[data-hm-find-message]' );
	var scanButton = desk.querySelector( '[data-hm-scan]' );
	var stopButton = desk.querySelector( '[data-hm-scan-stop]' );
	var camera = desk.querySelector( '[data-hm-camera]' );
	var video = desk.querySelector( '[data-hm-video]' );
	/** True while the next card found is the one a notice goes to. */
	var pickingForNotice = false;

	function say( text, isError ) {
		if ( findMessage ) {
			findMessage.textContent = text || '';
			findMessage.classList.toggle( 'is-error', !! isError );
		}
	}

	function startOver() {
		resetStage();
		say( '', false );
		var target = scanButton && ! scanButton.hidden ? scanButton : input;
		if ( target ) {
			target.focus();
			target.scrollIntoView( { block: 'center' } );
		}
	}

	function lookup( raw ) {
		var match = TOKEN_RE.exec( String( raw || '' ) );
		if ( ! match ) {
			say( s.notACard, true );
			return;
		}
		say( s.reading, false );
		api( 'app/loyalty/card?token=' + encodeURIComponent( match[ 1 ] ) )
			.then( function ( card ) {
				say( '', false );
				if ( input ) {
					input.value = '';
				}
				if ( pickingForNotice ) {
					pickingForNotice = false;
					aimNotice( card.token, true );
					return;
				}
				renderCard( card, { focus: 'card' } );
				countPhones( card.token ).catch( function () {
					// The card still works; its Wallet line just stays unknown.
				} );
			} )
			.catch( function ( error ) {
				if ( 'haramara_signed_out' === error.code ) {
					say( s.signedOut, true );
					return;
				}
				say( error.status && error.status < 500 ? s.notFound : s.offline, true );
			} );
	}

	if ( lookupForm && input && stage ) {
		lookupForm.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			stopScan();
			lookup( input.value );
		} );
	}

	/* ----------------------------------------------------------------------
	 * The camera
	 * ------------------------------------------------------------------- */

	var stream = null;
	var scanTimer = 0;
	var readerReady = null;

	function loadScript( src ) {
		return new Promise( function ( resolve, reject ) {
			var tag = document.createElement( 'script' );
			tag.src = src;
			tag.async = true;
			tag.onload = resolve;
			tag.onerror = function () {
				tag.parentNode.removeChild( tag );
				reject( new Error( 'script' ) );
			};
			document.head.appendChild( tag );
		} );
	}

	/** The browser's own QR reader, where it has one. */
	function nativeReader() {
		if ( ! ( 'BarcodeDetector' in window ) || ! window.BarcodeDetector.getSupportedFormats ) {
			return Promise.reject( new Error( 'none' ) );
		}
		return window.BarcodeDetector.getSupportedFormats().then( function ( formats ) {
			if ( formats.indexOf( 'qr_code' ) < 0 ) {
				throw new Error( 'no qr' );
			}
			return new window.BarcodeDetector( { formats: [ 'qr_code' ] } );
		} );
	}

	/**
	 * The bundled reader (Safari, Firefox, Chrome on Windows). Its .wasm is
	 * fetched here and handed over, so nothing comes from a CDN and a failed
	 * download is known before the camera is left looking at nothing.
	 */
	function bundledReader() {
		if ( ! cfg.reader || 'undefined' === typeof WebAssembly ) {
			return Promise.reject( new Error( 'unsupported' ) );
		}
		var script = window.BarcodeDetectionAPI ? Promise.resolve() : loadScript( cfg.reader.detector );
		var binary = window.fetch( cfg.reader.wasm, { credentials: 'same-origin' } ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'wasm' );
			}
			return response.arrayBuffer();
		} );
		return Promise.all( [ script, binary ] )
			.then( function ( loaded ) {
				return window.BarcodeDetectionAPI.prepareZXingModule( { overrides: { wasmBinary: loaded[ 1 ] }, fireImmediately: true } );
			} )
			.then( function () {
				return new window.BarcodeDetectionAPI.BarcodeDetector( { formats: [ 'qr_code' ] } );
			} );
	}

	function reader() {
		if ( ! readerReady ) {
			readerReady = nativeReader().catch( bundledReader );
			readerReady.catch( function () {
				// Let the next press try again.
				readerReady = null;
			} );
		}
		return readerReady;
	}

	function stopScan() {
		if ( scanTimer ) {
			window.clearTimeout( scanTimer );
			scanTimer = 0;
		}
		if ( stream ) {
			stream.getTracks().forEach( function ( t ) {
				t.stop();
			} );
			stream = null;
		}
		if ( video ) {
			video.srcObject = null;
		}
		if ( camera ) {
			camera.hidden = true;
		}
		if ( scanButton && canUseCamera() ) {
			scanButton.hidden = false;
			scanButton.disabled = false;
		}
	}

	function watch( detector ) {
		var live = stream;
		scanTimer = window.setTimeout( function () {
			if ( live !== stream || ! stream ) {
				return;
			}
			detector
				.detect( video )
				.then( function ( codes ) {
					if ( live !== stream ) {
						return;
					}
					if ( ! codes.length ) {
						watch( detector );
						return;
					}
					var value = String( codes[ 0 ].rawValue || '' );
					if ( ! TOKEN_RE.test( value ) ) {
						// Some other QR: say so and keep looking.
						say( s.notACard, true );
						watch( detector );
						return;
					}
					stopScan();
					lookup( value );
				} )
				.catch( function () {
					// A frame that cannot be read is not an error worth surfacing.
					if ( live === stream ) {
						watch( detector );
					}
				} );
		}, SCAN_EVERY );
	}

	function startScan() {
		say( s.cameraOpening, false );
		scanButton.disabled = true;

		navigator.mediaDevices
			.getUserMedia( { video: { facingMode: { ideal: 'environment' } }, audio: false } )
			.then(
				function ( media ) {
					stream = media;
					video.srcObject = media;
					camera.hidden = false;
					scanButton.hidden = true;
					say( pickingForNotice ? s.pickHint : '', false );
					// The button that had the focus is gone: hand it to the way out.
					if ( stopButton ) {
						stopButton.focus( { preventScroll: true } );
					}
					return video.play();
				},
				function ( error ) {
					error.camera = true;
					throw error;
				}
			)
			.then( reader )
			.then( function ( detector ) {
				if ( stream ) {
					watch( detector );
				}
			} )
			.catch( function ( error ) {
				stopScan();
				if ( ! error || ! error.camera ) {
					say( s.cameraFailed, true );
				} else if ( 'NotFoundError' === error.name || 'OverconstrainedError' === error.name ) {
					say( s.cameraMissing, true );
				} else {
					say( s.cameraDenied, true );
				}
				if ( input ) {
					input.focus();
				}
			} );
	}

	function canUseCamera() {
		return !! ( video && camera && navigator.mediaDevices && navigator.mediaDevices.getUserMedia );
	}

	if ( scanButton && canUseCamera() ) {
		scanButton.hidden = false;
		scanButton.addEventListener( 'click', startScan );
		if ( stopButton ) {
			stopButton.addEventListener( 'click', function () {
				stopScan();
				say( pickingForNotice ? s.pickHint : '', false );
				scanButton.focus();
			} );
		}
		if ( pasteLabel && pasteLabel.getAttribute( 'data-with-camera' ) ) {
			pasteLabel.textContent = pasteLabel.getAttribute( 'data-with-camera' );
		}
		// A camera left on behind another tab or app is a light nobody wants.
		document.addEventListener( 'visibilitychange', function () {
			if ( 'hidden' === document.visibilityState ) {
				stopScan();
			}
		} );
	}

	/* ----------------------------------------------------------------------
	 * The notice form
	 * ------------------------------------------------------------------- */

	var text = document.getElementById( 'hm-notice-es' );
	var preview = desk.querySelector( '[data-hm-preview]' );
	var oneBox = desk.querySelector( '[data-hm-notice-card]' );
	var oneInput = document.getElementById( 'hm-notice-card' );
	var oneChip = desk.querySelector( '[data-hm-one-chip]' );
	var oneName = desk.querySelector( '[data-hm-one-name]' );
	var onePick = desk.querySelector( '[data-hm-one-pick]' );
	var oneFind = desk.querySelector( '[data-hm-one-find]' );
	var sendRow = desk.querySelector( '[data-hm-send]' );
	var sendButton = desk.querySelector( '[data-hm-send-button]' );
	var sendNote = desk.querySelector( '[data-hm-send-note]' );
	var confirmBox = desk.querySelector( '[data-hm-confirm]' );
	var confirmText = desk.querySelector( '[data-hm-confirm-text]' );
	var confirmYes = desk.querySelector( '[data-hm-confirm-yes]' );
	var confirmed = false;
	/** True once the last card tried was offered: the chip then says so. */
	var remembered = false;

	function noticeTarget() {
		var checked = noticeForm.querySelector( 'input[name="notice_to"]:checked' );
		return checked ? checked.value : 'all';
	}

	function oneToken() {
		var match = oneInput ? TOKEN_RE.exec( oneInput.value ) : null;
		return match ? match[ 1 ] : '';
	}

	/** Who the notice goes to decides what the button says and whether it can. */
	function syncSend() {
		var toAll = 'all' === noticeTarget();
		var reach = int( cfg.reach );
		var token = oneToken();
		var label = s.send;
		var note = '';
		var blocked = false;

		if ( toAll ) {
			label = reach > 1 ? fmt( s.sendToAll, reach ) : reach === 1 ? s.sendToOne : s.send;
			if ( reach < 1 ) {
				blocked = true;
				note = s.nobody;
			}
		} else {
			label = s.sendToCard;
			if ( ! token ) {
				// Typed by hand, the server is the judge; nothing chosen, nothing to send.
				blocked = ! ( oneInput && oneInput.value );
				note = blocked ? s.pickCard : '';
			} else if ( 0 === phones[ token ] ) {
				blocked = true;
				note = s.cardNoWallet;
			}
		}

		if ( sendButton ) {
			sendButton.textContent = label;
			sendButton.disabled = blocked;
		}
		if ( sendNote ) {
			sendNote.textContent = note;
		}
	}

	function syncOne() {
		var one = 'card' === noticeTarget();
		var token = oneToken();
		if ( oneBox ) {
			oneBox.hidden = ! one;
		}
		if ( oneInput ) {
			oneInput.required = one;
		}
		if ( oneChip && onePick ) {
			oneChip.hidden = ! token;
			onePick.hidden = !! token;
		}
		if ( token && oneName ) {
			var count = phones[ token ];
			var where = undefined === count ? '' : count < 1 ? '' : 1 === count ? s.cardOnePhone : fmt( s.cardPhones, count );
			oneName.textContent = [ fmt( s.cardName, handle( token ) ), where, remembered ? s.cardLast : '' ]
				.filter( function ( part ) {
					return part;
				} )
				.join( ' · ' );
		}
		closeConfirm();
		syncSend();
	}

	/** Aim the notice at one card; `go` also opens Avisos, ready to write. */
	function aimNotice( token, go ) {
		var radio = noticeForm.querySelector( 'input[name="notice_to"][value="card"]' );
		if ( go && radio ) {
			radio.checked = true;
			remembered = false;
		}
		if ( oneInput ) {
			oneInput.value = token;
		}
		syncOne();
		countPhones( token )
			.then( syncOne )
			.catch( function ( error ) {
				if ( error.status && error.status < 500 && oneToken() === token ) {
					// A card that no longer exists (or another site's): forget it.
					oneInput.value = '';
					if ( store.get( TEST_CARD ) === token ) {
						store.set( TEST_CARD, '' );
					}
					syncOne();
					if ( go && sendNote ) {
						sendNote.textContent = s.cardGone;
					}
				}
			} );
		if ( go ) {
			showTab( 'avisos', false );
			if ( text ) {
				text.focus();
			}
		}
	}

	function closeConfirm() {
		confirmed = false;
		if ( confirmBox && ! confirmBox.hidden ) {
			confirmBox.hidden = true;
			sendRow.hidden = false;
		}
	}

	function syncPreview() {
		if ( ! preview || ! text ) {
			return;
		}
		var value = text.value.replace( /\s+/g, ' ' ).trim();
		preview.textContent = value || s.previewEmpty;
		preview.classList.toggle( 'is-empty', ! value );
	}

	if ( noticeForm ) {
		each( noticeForm.querySelectorAll( '[data-hm-count]' ), function ( area ) {
			var counter = noticeForm.querySelector( '[data-hm-count-for="' + area.id + '"]' );
			if ( ! counter ) {
				return;
			}
			var limit = int( area.getAttribute( 'maxlength' ) );
			var update = function () {
				counter.textContent = String( area.value.length );
				counter.parentNode.classList.toggle( 'is-near', limit > 0 && area.value.length >= limit - 20 );
			};
			area.addEventListener( 'input', update );
			update();
		} );

		if ( text ) {
			text.addEventListener( 'input', function () {
				syncPreview();
				closeConfirm();
			} );
			syncPreview();
		}

		each( noticeForm.querySelectorAll( 'input[name="notice_to"]' ), function ( radio ) {
			radio.addEventListener( 'change', function () {
				// Offer the card the last notice was tried on, once.
				if ( 'card' === noticeTarget() && oneInput && ! oneInput.value && TOKEN_RE.test( store.get( TEST_CARD ) ) ) {
					remembered = true;
					aimNotice( store.get( TEST_CARD ), false );
					return;
				}
				syncOne();
			} );
		} );

		if ( oneInput ) {
			oneInput.addEventListener( 'input', syncSend );
			oneInput.addEventListener( 'change', function () {
				remembered = false;
				if ( oneToken() ) {
					aimNotice( oneToken(), false );
				} else {
					syncOne();
				}
			} );
		}

		var change = desk.querySelector( '[data-hm-one-change]' );
		if ( change ) {
			change.addEventListener( 'click', function () {
				remembered = false;
				oneInput.value = '';
				syncOne();
				oneInput.focus();
			} );
		}

		if ( oneFind && canUseCamera() && scanButton ) {
			oneFind.hidden = false;
			oneFind.addEventListener( 'click', function () {
				pickingForNotice = true;
				resetStage();
				showTab( 'tarjetas', false );
				say( s.pickHint, false );
				startScan();
			} );
		}

		if ( confirmBox ) {
			desk.querySelector( '[data-hm-confirm-no]' ).addEventListener( 'click', function () {
				closeConfirm();
				if ( text ) {
					text.focus();
				}
			} );
			confirmYes.addEventListener( 'click', function () {
				confirmed = true;
			} );
		}

		noticeForm.addEventListener( 'submit', function ( event ) {
			var toAll = 'all' === noticeTarget();
			// One card is a try-out; everyone is every guest's lock screen.
			if ( toAll && confirmBox && ! confirmed ) {
				event.preventDefault();
				var reach = int( cfg.reach );
				confirmText.textContent = 1 === reach ? s.confirmOne : fmt( s.confirmAll, reach );
				confirmYes.textContent = 1 === reach ? s.confirmSendOne : fmt( s.confirmSendAll, reach );
				sendRow.hidden = true;
				confirmBox.hidden = false;
				confirmYes.focus();
				return;
			}
			if ( ! toAll && oneToken() ) {
				store.set( TEST_CARD, oneToken() );
			}
			var pressed = confirmed ? confirmYes : sendButton;
			var label = pressed.textContent;
			var busy = function () {
				each( noticeForm.querySelectorAll( 'button' ), function ( b ) {
					b.disabled = true;
				} );
				pressed.textContent = s.sending;
			};
			// A form that has waited behind a sleeping screen may hold a key
			// WordPress no longer takes, and its refusal would lose the text.
			// Get today's first, then send. (submit() does not come back here.)
			if ( session && stale() ) {
				event.preventDefault();
				busy();
				checkIn().then(
					function () {
						noticeForm.submit();
					},
					function ( why ) {
						each( noticeForm.querySelectorAll( 'button' ), function ( b ) {
							b.disabled = false;
						} );
						pressed.textContent = label;
						// Back to the row that carries the reason; asking again
						// before the next try costs one tap and hides nothing.
						if ( confirmBox ) {
							closeConfirm();
						}
						syncSend();
						if ( sendNote ) {
							sendNote.textContent = 'haramara_signed_out' === why.code ? s.signedOut : s.noticeOffline;
						}
					}
				);
				return;
			}
			// A second press would be refused as a duplicate, with an error
			// that hides the first one's success. (Disabled after this tick:
			// a disabled submitter cancels the submission in some browsers.)
			window.setTimeout( busy, 0 );
		} );

		// A card the browser put back after a reload still needs its count.
		if ( oneToken() ) {
			aimNotice( oneToken(), false );
		} else {
			syncOne();
		}
	}

	/* ----------------------------------------------------------------------
	 * What was sent: catch up while a delivery is still running
	 * ------------------------------------------------------------------- */

	var MARKS = { sending: 'dashicons-update', error: 'dashicons-warning', partial: 'dashicons-warning', ok: 'dashicons-yes-alt' };

	/** Same reading as LoyaltyDesk::outcome() in PHP. */
	function outcome( row ) {
		var sent = int( row.sent );
		var total = int( row.total );
		if ( ! row.done ) {
			return { state: 'sending', text: fmt( s.outcomeSending, sent, total ) };
		}
		if ( 0 === sent ) {
			return { state: 'error', text: s.outcomeFailed };
		}
		if ( sent >= total ) {
			return { state: 'ok', text: 1 === total ? s.outcomeOne : fmt( s.outcomeAll, total ) };
		}
		return { state: 'partial', text: fmt( s.outcomePartial, sent, total ) };
	}

	function pollSent() {
		if ( ! desk.querySelector( '[data-hm-pending]' ) ) {
			return;
		}
		window.setTimeout( function () {
			api( 'pos/loyalty/notices' )
				.then( function ( data ) {
					each( data.notices, function ( row ) {
						var item = desk.querySelector( '[data-hm-notice="' + int( row.id ) + '"][data-hm-pending]' );
						if ( ! item ) {
							return;
						}
						var now = outcome( row );
						var mark = item.querySelector( '[data-hm-mark]' );
						item.className = 'haramara-desk__sent-item is-' + now.state;
						item.querySelector( '[data-hm-outcome]' ).textContent = now.text;
						if ( mark ) {
							mark.className = 'haramara-desk__sent-mark dashicons ' + MARKS[ now.state ];
						}
						if ( row.done ) {
							item.removeAttribute( 'data-hm-pending' );
						}
					} );
				} )
				.catch( function () {
					// Offline for a moment: the next look will tell.
				} )
				.then( pollSent );
		}, POLL_EVERY );
	}

	/* ----------------------------------------------------------------------
	 * Start
	 * ------------------------------------------------------------------- */

	if ( tabs.length ) {
		// A result waiting in Avisos wins over whatever the address says.
		var landing = desk.querySelector( '[data-hm-pane][data-hm-flash]' );
		var named = window.location.hash.replace( '#', '' );
		var wanted = landing ? landing.getAttribute( 'data-hm-pane' ) : desk.querySelector( '[data-hm-pane="' + named.replace( /[^a-z]/g, '' ) + '"]' ) ? named : 'tarjetas';
		showTab( wanted, false );
		if ( ! currentTab() ) {
			showTab( 'tarjetas', false );
		}
	}

	pollSent();
} )();
