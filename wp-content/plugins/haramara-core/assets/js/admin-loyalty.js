/**
 * Haramara — Lealtad admin screen.
 *
 * Card lookup + stamp / redeem / undo against the staff REST routes, an
 * optional camera scanner (only where the browser ships BarcodeDetector —
 * everywhere else the lookup field, the phone-camera path and the POS cover
 * it), and the notice form's small helps: the character count, the one-card
 * field that appears when it is chosen, and the question before a notice goes
 * to every pass. The form itself is a plain POST and works without any of it.
 *
 * Dependency-free; data arrives in `haramaraLoyalty` (wp_localize_script).
 *
 * @package Haramara\Core
 */
( function () {
	'use strict';

	var cfg = window.haramaraLoyalty;
	if ( ! cfg ) {
		return;
	}

	var s = cfg.strings || {};
	var TOKEN_RE = /([a-z0-9]{8,64}\.[a-f0-9]{64})/;

	var form = document.querySelector( '[data-hm-lookup]' );
	var input = document.getElementById( 'hm-card-code' );
	var result = document.querySelector( '[data-hm-result]' );
	var scanButton = document.querySelector( '[data-hm-scan]' );
	var video = document.querySelector( '[data-hm-video]' );
	var noticeForm = document.querySelector( '[data-hm-notice-form]' );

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
			} else if ( false !== attrs[ key ] && null !== attrs[ key ] ) {
				node.setAttribute( key, true === attrs[ key ] ? '' : attrs[ key ] );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			if ( child ) {
				node.appendChild( child );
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

	function api( path, body ) {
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
						throw new Error( ( data && data.message ) || s.error );
					}
					return data;
				} );
		} );
	}

	/* ----------------------------------------------------------------------
	 * Lookup + actions
	 * ------------------------------------------------------------------- */

	function message( text, isError ) {
		clear( result );
		result.appendChild( el( 'p', { class: isError ? 'haramara-loyalty__error' : 'haramara-empty', text: text } ) );
	}

	function renderCard( card, note ) {
		var goal = parseInt( card.goal, 10 ) || 0;
		var balance = parseInt( card.balance, 10 ) || 0;
		var available = parseInt( card.available, 10 ) || 0;
		var canRedeem = 0 === goal || available > 0;
		// A card that just completed the goal reads full, not empty.
		var toward = goal > 0 ? balance % goal : 0;
		if ( goal > 0 && 0 === toward && balance > 0 ) {
			toward = goal;
		}

		function act( action, done ) {
			return function () {
				if ( 'redeem' === action && ! window.confirm( s.confirmRedeem ) ) {
					return;
				}
				Array.prototype.forEach.call( result.querySelectorAll( 'button' ), function ( b ) {
					b.disabled = true;
				} );
				// One key per press: retrying THIS press cannot stamp twice.
				api( 'pos/loyalty/' + action, { token: card.token, idempotency_key: randomHex( 12 ) } )
					.then( function ( updated ) {
						renderCard( updated, done );
					} )
					.catch( function ( error ) {
						renderCard( card, error.message );
					} );
			};
		}

		var figures = [
			el( 'div', { class: 'haramara-loyalty__figure' }, [
				el( 'strong', { text: goal > 0 ? fmt( s.stampsOf, toward, goal ) : String( parseInt( card.stamps, 10 ) || 0 ) } ),
				el( 'span', { text: s.stamps } ),
			] ),
		];
		if ( goal > 0 ) {
			figures.push(
				el( 'div', { class: 'haramara-loyalty__figure' }, [
					el( 'strong', { text: String( available ) } ),
					el( 'span', { text: s.ready } ),
				] )
			);
		}
		figures.push(
			el( 'div', { class: 'haramara-loyalty__figure' }, [
				el( 'strong', { text: String( parseInt( card.redeemed, 10 ) || 0 ) } ),
				el( 'span', { text: s.redeemed } ),
			] )
		);

		clear( result );
		result.appendChild(
			el( 'div', { class: 'haramara-loyalty__card' }, [
				el( 'div', { class: 'haramara-loyalty__figures' }, figures ),
				el( 'p', { class: 'haramara-loyalty__actions' }, [
					el( 'button', { type: 'button', class: 'button button-primary button-hero', text: s.stamp, click: act( 'stamp', s.stamped ) } ),
					el( 'button', {
						type: 'button',
						class: 'button button-hero',
						text: s.redeem,
						disabled: canRedeem ? false : true,
						click: act( 'redeem', s.redeemedDone ),
					} ),
					el( 'button', { type: 'button', class: 'button-link', text: s.undo, click: act( 'undo', s.undone ) } ),
					noticeForm
						? el( 'button', {
								type: 'button',
								class: 'button-link',
								text: s.noticeTo,
								click: function () {
									noticeToCard( card.token );
								},
						  } )
						: null,
				] ),
				note ? el( 'p', { class: 'haramara-loyalty__note', role: 'status', text: note } ) : null,
			] )
		);
	}

	function lookup( raw ) {
		var match = TOKEN_RE.exec( String( raw || '' ) );
		if ( ! match ) {
			message( s.notFound, true );
			return;
		}
		message( s.working, false );
		api( 'app/loyalty/card?token=' + encodeURIComponent( match[ 1 ] ) )
			.then( function ( card ) {
				renderCard( card, '' );
			} )
			.catch( function () {
				message( s.notFound, true );
			} );
	}

	if ( form && input && result ) {
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			lookup( input.value );
		} );
	}

	/* ----------------------------------------------------------------------
	 * Notice form
	 * ------------------------------------------------------------------- */

	var noticeCard = document.querySelector( '[data-hm-notice-card]' );
	var noticeCardInput = document.getElementById( 'hm-notice-card' );

	function noticeTarget() {
		var checked = noticeForm.querySelector( 'input[name="notice_to"]:checked' );
		return checked ? checked.value : 'all';
	}

	// The one-card field only shows while "Solo una tarjeta" is chosen.
	function syncNoticeTarget() {
		var one = 'card' === noticeTarget();
		if ( noticeCard ) {
			noticeCard.hidden = ! one;
		}
		if ( noticeCardInput ) {
			noticeCardInput.required = one;
		}
	}

	// From a card found in «Barra»: aim the notice at it and go write it.
	function noticeToCard( token ) {
		var radio = noticeForm.querySelector( 'input[name="notice_to"][value="card"]' );
		var text = document.getElementById( 'hm-notice-es' );
		if ( radio ) {
			radio.checked = true;
		}
		if ( noticeCardInput ) {
			noticeCardInput.value = token;
		}
		syncNoticeTarget();
		noticeForm.scrollIntoView( { block: 'center' } );
		if ( text ) {
			text.focus( { preventScroll: true } );
		}
	}

	if ( noticeForm ) {
		Array.prototype.forEach.call( noticeForm.querySelectorAll( '[data-hm-count]' ), function ( area ) {
			var counter = noticeForm.querySelector( '[data-hm-count-for="' + area.id + '"]' );
			if ( ! counter ) {
				return;
			}
			var update = function () {
				counter.textContent = String( area.value.length );
			};
			area.addEventListener( 'input', update );
			update();
		} );

		Array.prototype.forEach.call( noticeForm.querySelectorAll( 'input[name="notice_to"]' ), function ( radio ) {
			radio.addEventListener( 'change', syncNoticeTarget );
		} );
		syncNoticeTarget();

		noticeForm.addEventListener( 'submit', function ( event ) {
			// One card is a try-out; every pass is every guest's lock screen.
			if ( 'all' === noticeTarget() && ! window.confirm( s.noticeConfirm ) ) {
				event.preventDefault();
				return;
			}
			var send = noticeForm.querySelector( 'button[type="submit"]' );
			if ( send ) {
				// A second press would be refused as a duplicate, with an error
				// that hides the first one's success.
				send.disabled = true;
				send.textContent = s.working;
			}
		} );
	}

	/* ----------------------------------------------------------------------
	 * Camera scanner (progressive: only with BarcodeDetector)
	 * ------------------------------------------------------------------- */

	var stream = null;
	var scanTimer = 0;

	function stopScan() {
		if ( scanTimer ) {
			window.clearInterval( scanTimer );
			scanTimer = 0;
		}
		if ( stream ) {
			stream.getTracks().forEach( function ( track ) {
				track.stop();
			} );
			stream = null;
		}
		if ( video ) {
			video.hidden = true;
			video.srcObject = null;
		}
		if ( scanButton ) {
			scanButton.textContent = s.scanStart;
		}
	}

	function startScan() {
		var detector = new window.BarcodeDetector( { formats: [ 'qr_code' ] } );

		navigator.mediaDevices
			.getUserMedia( { video: { facingMode: 'environment' }, audio: false } )
			.then( function ( media ) {
				stream = media;
				video.srcObject = media;
				video.hidden = false;
				scanButton.textContent = s.scanStop;
				return video.play();
			} )
			.then( function () {
				scanTimer = window.setInterval( function () {
					detector
						.detect( video )
						.then( function ( codes ) {
							if ( codes.length && TOKEN_RE.test( codes[ 0 ].rawValue ) ) {
								var value = codes[ 0 ].rawValue;
								stopScan();
								input.value = TOKEN_RE.exec( value )[ 1 ];
								lookup( value );
							}
						} )
						.catch( function () {
							// A frame that cannot be read is not an error worth surfacing.
						} );
				}, 300 );
			} )
			.catch( function () {
				stopScan();
				message( s.scanDenied, true );
			} );
	}

	if ( scanButton && video && 'BarcodeDetector' in window && navigator.mediaDevices && navigator.mediaDevices.getUserMedia ) {
		scanButton.hidden = false;
		scanButton.addEventListener( 'click', function () {
			if ( stream ) {
				stopScan();
			} else {
				startScan();
			}
		} );
	}
} )();
