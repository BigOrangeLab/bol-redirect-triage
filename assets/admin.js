/**
 * Redirect Triage admin screen: target search, archive lookups, confirmations.
 * No build step and no dependencies.
 */
( function () {
	'use strict';

	var cfg = window.bolRedirectTriage;
	if ( ! cfg ) {
		return;
	}

	/**
	 * Build a REST URL, whether or not the site uses pretty permalinks.
	 *
	 * @param {string} route  Route without leading slash, e.g. "wp/v2/search".
	 * @param {Object} params Query parameters.
	 * @return {string} URL.
	 */
	function restUrl( route, params ) {
		var url = new URL( cfg.root );
		if ( url.searchParams.has( 'rest_route' ) ) {
			url.searchParams.set( 'rest_route', '/' + route );
		} else {
			url.pathname = url.pathname.replace( /\/?$/, '/' ) + route;
		}
		Object.keys( params || {} ).forEach( function ( key ) {
			url.searchParams.set( key, params[ key ] );
		} );
		return url.toString();
	}

	function api( route, params ) {
		return fetch( restUrl( route, params ), {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce },
		} ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( response.status );
			}
			return response.json();
		} );
	}

	function relative( url ) {
		try {
			var parsed = new URL( url );
			return parsed.pathname + parsed.search + parsed.hash;
		} catch ( e ) {
			return url;
		}
	}

	function chooseRedirect( row ) {
		var radio = row.querySelector( 'input[type=radio][value=redirect]' );
		if ( radio ) {
			radio.checked = true;
		}
	}

	/* Target search ------------------------------------------------------ */

	document.querySelectorAll( '.bol-rt-target' ).forEach( function ( box ) {
		var row = box.closest( 'tr' );
		var input = box.querySelector( '.bol-rt-search' );
		var hidden = box.querySelector( '.bol-rt-post' );
		var type = box.querySelector( '.bol-rt-type' );
		var list = box.querySelector( '.bol-rt-results' );
		var timer = null;
		var active = -1;
		var seq = 0;

		function close() {
			list.hidden = true;
			list.innerHTML = '';
			active = -1;
		}

		function message( text ) {
			list.innerHTML = '';
			var li = document.createElement( 'li' );
			li.className = 'bol-rt-msg';
			li.textContent = text;
			list.appendChild( li );
			list.hidden = false;
		}

		function pick( result ) {
			input.value = relative( result.url );
			hidden.value = result.id;
			chooseRedirect( row );
			close();
		}

		function highlight( index ) {
			var options = list.querySelectorAll( '[role=option]' );
			if ( ! options.length ) {
				return;
			}
			active = ( index + options.length ) % options.length;
			options.forEach( function ( el, i ) {
				el.setAttribute( 'aria-selected', i === active ? 'true' : 'false' );
			} );
		}

		function search() {
			var q = input.value.trim();
			if ( q.length < 2 || /^(\/|https?:)/i.test( q ) ) {
				close();
				return;
			}
			var mine = ++seq;
			message( cfg.i18n.searching );
			api( 'wp/v2/search', {
				search: q,
				type: 'post',
				subtype: type.value || 'any',
				per_page: 10,
				_fields: 'id,title,url,subtype',
			} )
				.then( function ( results ) {
					if ( mine !== seq ) {
						return;
					}
					list.innerHTML = '';
					if ( ! results.length ) {
						message( cfg.i18n.none );
						return;
					}
					results.forEach( function ( result ) {
						var li = document.createElement( 'li' );
						li.setAttribute( 'role', 'option' );
						li.setAttribute( 'aria-selected', 'false' );
						var title = document.createElement( 'span' );
						title.className = 'bol-rt-r-title';
						var tmp = document.createElement( 'textarea' );
						tmp.innerHTML = result.title || '';
						title.textContent = tmp.value || result.url;
						var meta = document.createElement( 'span' );
						meta.className = 'bol-rt-r-meta';
						meta.textContent = ( cfg.types[ result.subtype ] || result.subtype ) + ' · ' + relative( result.url );
						li.appendChild( title );
						li.appendChild( meta );
						li.addEventListener( 'mousedown', function ( event ) {
							event.preventDefault();
							pick( result );
						} );
						li._result = result;
						list.appendChild( li );
					} );
					list.hidden = false;
					active = -1;
				} )
				.catch( function () {
					if ( mine === seq ) {
						close();
					}
				} );
		}

		input.addEventListener( 'input', function () {
			hidden.value = '';
			if ( input.value.trim() ) {
				chooseRedirect( row );
			}
			clearTimeout( timer );
			timer = setTimeout( search, 250 );
		} );
		type.addEventListener( 'change', function () {
			if ( ! hidden.value ) {
				search();
			}
		} );
		input.addEventListener( 'keydown', function ( event ) {
			if ( list.hidden ) {
				return;
			}
			if ( 'ArrowDown' === event.key ) {
				event.preventDefault();
				highlight( active + 1 );
			} else if ( 'ArrowUp' === event.key ) {
				event.preventDefault();
				highlight( active - 1 );
			} else if ( 'Enter' === event.key && active >= 0 ) {
				event.preventDefault();
				pick( list.querySelectorAll( '[role=option]' )[ active ]._result );
			} else if ( 'Escape' === event.key ) {
				close();
			}
		} );
		input.addEventListener( 'blur', function () {
			setTimeout( close, 150 );
		} );
	} );

	/* Show the target box only when "Redirect to…" is chosen --------------- */

	document.querySelectorAll( '.bol-rt-batch tbody tr' ).forEach( function ( row ) {
		var box = row.querySelector( '.bol-rt-target' );
		if ( ! box ) {
			return;
		}
		function sync( focus ) {
			var redirect = row.querySelector( 'input[type=radio][value=redirect]' );
			box.hidden = ! ( redirect && redirect.checked );
			if ( focus && ! box.hidden ) {
				box.querySelector( '.bol-rt-search' ).focus();
			}
		}
		row.querySelectorAll( 'input[type=radio]' ).forEach( function ( radio ) {
			radio.addEventListener( 'change', function () {
				sync( true );
			} );
		} );
		sync( false );
	} );

	/* Confirm publishing ------------------------------------------------- */

	var batch = document.querySelector( '.bol-rt-batch' );
	if ( batch ) {
		batch.closest( 'form' ).addEventListener( 'submit', function ( event ) {
			if ( batch.querySelector( 'input[data-confirm]:checked' ) && ! window.confirm( cfg.i18n.confirmPub ) ) {
				event.preventDefault();
			}
		} );
	}

	/* Internet Archive: closest capture, one lookup at a time ------------- */

	var captures = Array.prototype.slice.call( document.querySelectorAll( '.bol-rt-capture[data-id]' ) );

	function next() {
		var el = captures.shift();
		if ( ! el ) {
			return;
		}
		el.textContent = cfg.i18n.checking;
		api( 'bol-redirect-triage/v1/archive', { id: el.dataset.id } )
			.then( function ( data ) {
				el.textContent = '';
				if ( data.error ) {
					el.textContent = cfg.i18n.archiveErr;
					el.title = data.detail || '';
					return;
				}
				if ( ! data.available ) {
					el.textContent = cfg.i18n.noCapture;
					return;
				}
				var a = document.createElement( 'a' );
				a.href = data.url;
				a.target = '_blank';
				a.rel = 'noopener noreferrer';
				var ts = data.timestamp || '';
				a.textContent = cfg.i18n.capture + ( ts.length >= 8 ? ' (' + ts.slice( 0, 4 ) + '-' + ts.slice( 4, 6 ) + '-' + ts.slice( 6, 8 ) + ')' : '' );
				el.appendChild( a );
			} )
			.catch( function () {
				el.textContent = cfg.i18n.archiveErr;
			} )
			.then( next );
	}
	next();

	/* Confirm group approvals ------------------------------------------- */

	document.querySelectorAll( 'form[data-bol-rt-confirm]' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			if ( ! window.confirm( form.dataset.bolRtConfirm ) ) {
				event.preventDefault();
			}
		} );
	} );
}() );
