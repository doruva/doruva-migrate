/**
 * Doruva Migrate admin UI.
 *
 * Vanilla JavaScript, no build step. Talks to the REST API under
 * doruva-migrate/v1 and drives long running jobs step by step.
 */
( function () {
	'use strict';

	var cfg = window.doruvaMig || {};
	var i18n = window.wp && window.wp.i18n ? window.wp.i18n : null;
	var __ = i18n ? i18n.__ : function ( s ) { return s; };
	var sprintf = i18n ? i18n.sprintf : function ( s ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return s.replace( /%(\d+\$)?[sd]/g, function () { return args[ i++ ]; } );
	};

	/* ------------------------------------------------------------------ *
	 * Helpers
	 * ------------------------------------------------------------------ */

	function $( sel, root ) { return ( root || document ).querySelector( sel ); }
	function $$( sel, root ) { return Array.prototype.slice.call( ( root || document ).querySelectorAll( sel ) ); }

	function h( tag, attrs ) {
		var el = document.createElement( tag );
		attrs = attrs || {};
		Object.keys( attrs ).forEach( function ( k ) {
			var v = attrs[ k ];
			if ( v === null || v === undefined || v === false ) { return; }
			if ( k === 'class' ) { el.className = v; }
			else if ( k === 'text' ) { el.textContent = v; }
			else if ( k.indexOf( 'on' ) === 0 && typeof v === 'function' ) { el.addEventListener( k.slice( 2 ), v ); }
			else if ( v === true ) { el.setAttribute( k, '' ); }
			else { el.setAttribute( k, v ); }
		} );
		for ( var i = 2; i < arguments.length; i++ ) {
			var c = arguments[ i ];
			if ( c === null || c === undefined || c === false ) { continue; }
			if ( Array.isArray( c ) ) { c.forEach( function ( x ) { if ( x ) { el.appendChild( typeof x === 'string' ? document.createTextNode( x ) : x ); } } ); }
			else { el.appendChild( typeof c === 'string' || typeof c === 'number' ? document.createTextNode( String( c ) ) : c ); }
		}
		return el;
	}

	var numFmt;
	try { numFmt = new Intl.NumberFormat( cfg.locale || undefined ); } catch ( e ) { numFmt = { format: function ( n ) { return String( n ); } }; }
	function num( n ) { return numFmt.format( n || 0 ); }

	function bytes( n ) {
		n = Number( n ) || 0;
		var units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
		var i = 0;
		while ( n >= 1024 && i < units.length - 1 ) { n /= 1024; i++; }
		return ( i === 0 ? n : n.toFixed( n >= 100 ? 0 : 1 ) ) + ' ' + units[ i ];
	}

	function duration( s ) {
		s = Math.max( 0, Math.round( s ) );
		if ( s < 60 ) { return sprintf( __( '%ds', 'doruva-migrate' ), s ); }
		var m = Math.floor( s / 60 );
		if ( m < 60 ) { return sprintf( __( '%1$dm %2$ds', 'doruva-migrate' ), m, s % 60 ); }
		return sprintf( __( '%1$dh %2$dm', 'doruva-migrate' ), Math.floor( m / 60 ), m % 60 );
	}

	function dateStr( ts ) {
		if ( ! ts ) { return '—'; }
		try {
			return new Date( ts * 1000 ).toLocaleString( cfg.locale || undefined, { dateStyle: 'medium', timeStyle: 'short' } );
		} catch ( e ) {
			return new Date( ts * 1000 ).toLocaleString();
		}
	}

	function hostOf( url ) {
		return String( url || '' ).replace( /^[a-z]+:\/\//i, '' ).replace( /\/$/, '' );
	}

	function sleep( ms ) { return new Promise( function ( r ) { setTimeout( r, ms ); } ); }

	/**
	 * REST call.
	 *
	 * @param {string} path   Route below doruva-migrate/v1/.
	 * @param {Object} opts   method, body (object or Blob), query, key.
	 * @return {Promise<Object>}
	 */
	function api( path, opts ) {
		opts = opts || {};
		var url = cfg.rest + path + '&_locale=user';
		if ( opts.query ) {
			Object.keys( opts.query ).forEach( function ( k ) {
				url += '&' + encodeURIComponent( k ) + '=' + encodeURIComponent( opts.query[ k ] );
			} );
		}
		var headers = { Accept: 'application/json' };
		if ( opts.key ) {
			headers[ 'X-Doruva-Key' ] = opts.key;
		} else {
			headers[ 'X-WP-Nonce' ] = cfg.nonce;
		}
		var body = opts.body;
		if ( body && ! ( body instanceof Blob ) ) {
			headers[ 'Content-Type' ] = 'application/json';
			body = JSON.stringify( body );
		} else if ( body ) {
			headers[ 'Content-Type' ] = 'application/octet-stream';
		}
		return fetch( url, {
			method: opts.method || ( body ? 'POST' : 'GET' ),
			headers: headers,
			body: body,
			credentials: opts.key ? 'omit' : 'same-origin',
		} ).then( function ( res ) {
			return res.text().then( function ( text ) {
				var data = null;
				try { data = text ? JSON.parse( text ) : {}; } catch ( e ) { data = null; }
				if ( ! res.ok || ! data ) {
					var msg = data && data.message ? data.message : sprintf( __( 'Server error (HTTP %d). Check the PHP error log; the step will be retried.', 'doruva-migrate' ), res.status );
					var err = new Error( msg );
					err.status = res.status;
					err.fatal = !! ( data && data.message );
					throw err;
				}
				return data;
			} );
		} );
	}

	/**
	 * Server messages are HTML-escaped; turn entities back into text (never parsed as markup).
	 *
	 * @param {string} s Text.
	 * @return {string}
	 */
	function decode( s ) {
		s = String( s || '' );
		if ( s.indexOf( '&' ) === -1 ) { return s; }
		try {
			return new DOMParser().parseFromString( '<!doctype html><body>' + s, 'text/html' ).body.textContent;
		} catch ( e ) {
			return s;
		}
	}

	function alertBox( type, text ) {
		return h( 'div', { class: 'dmig-alert is-' + type, role: type === 'error' ? 'alert' : 'status' }, decode( text ) );
	}

	/* ------------------------------------------------------------------ *
	 * Job progress panel
	 * ------------------------------------------------------------------ */

	var STAGE_TITLES = {
		export: __( 'Exporting your site', 'doruva-migrate' ),
		import: __( 'Importing site', 'doruva-migrate' ),
		replace: __( 'Searching the database', 'doruva-migrate' ),
	};

	function Progress( kind ) {
		this.kind = kind;
		this.el = $( '[data-dmig-progress="' + kind + '"]' );
		this.title = $( '.dmig-progress-title', this.el );
		this.pct = $( '.dmig-progress-pct', this.el );
		this.bar = $( '.dmig-bar', this.el );
		this.fill = $( '.dmig-bar-fill', this.el );
		this.metrics = $( '.dmig-metrics', this.el );
		this.detail = $( '.dmig-progress-detail', this.el );
		this.cancelBtn = $( '[data-dmig-cancel]', this.el );
		this.start = Date.now();
	}
	Progress.prototype.show = function ( title ) {
		this.el.hidden = false;
		this.el.classList.remove( 'is-error', 'is-done' );
		this.title.textContent = title || STAGE_TITLES[ this.kind ];
		this.cancelBtn.hidden = false;
		this.cancelBtn.disabled = false;
		this.start = Date.now();
		this.set( { progress: 0, stage: '' } );
		this.el.scrollIntoView( { behavior: 'smooth', block: 'start' } );
	};
	Progress.prototype.stage = function ( stage ) {
		var found = false;
		var items = $$( '[data-stage]', this.el );
		var idx = -1;
		items.forEach( function ( li, i ) { if ( li.getAttribute( 'data-stage' ) === stage ) { idx = i; } } );
		items.forEach( function ( li, i ) {
			li.classList.toggle( 'is-done', idx > -1 && i < idx || stage === 'done' );
			li.classList.toggle( 'is-active', i === idx );
			if ( i === idx ) { found = true; li.setAttribute( 'aria-current', 'step' ); } else { li.removeAttribute( 'aria-current' ); }
		} );
		return found;
	};
	Progress.prototype.set = function ( job ) {
		var p = Math.max( 0, Math.min( 100, Number( job.progress ) || 0 ) );
		this.pct.textContent = Math.floor( p ) + '%';
		this.fill.style.width = p + '%';
		this.bar.setAttribute( 'aria-valuenow', String( Math.floor( p ) ) );
		if ( job.stage ) { this.stage( job.stage ); }
		var elapsed = ( Date.now() - this.start ) / 1000;
		var rows = [];
		var s = job.stats || {};
		if ( this.kind === 'export' ) {
			if ( s.files ) { rows.push( [ __( 'Files', 'doruva-migrate' ), num( s.files_done || 0 ) + ' / ' + num( s.files ) ] ); }
			if ( s.size ) { rows.push( [ __( 'Archive size', 'doruva-migrate' ), bytes( s.size ) ] ); }
			if ( s.tables ) { rows.push( [ __( 'Tables', 'doruva-migrate' ), num( s.tables ) ] ); }
		} else if ( this.kind === 'import' ) {
			if ( s.files_done ) { rows.push( [ __( 'Files restored', 'doruva-migrate' ), num( s.files_done ) + ( s.files ? ' / ' + num( s.files ) : '' ) ] ); }
			if ( s.statements ) { rows.push( [ __( 'SQL statements', 'doruva-migrate' ), num( s.statements ) ] ); }
			if ( s.replaced ) { rows.push( [ __( 'Replacements', 'doruva-migrate' ), num( s.replaced ) ] ); }
		} else if ( this.kind === 'replace' ) {
			if ( s.scanned ) { rows.push( [ __( 'Rows scanned', 'doruva-migrate' ), num( s.scanned ) ] ); }
			rows.push( [ __( 'Matches', 'doruva-migrate' ), num( s.replacements || 0 ) ] );
		}
		rows.push( [ __( 'Elapsed', 'doruva-migrate' ), duration( elapsed ) ] );
		if ( p > 3 && p < 100 ) {
			rows.push( [ __( 'Remaining', 'doruva-migrate' ), '~' + duration( elapsed / ( p / 100 ) - elapsed ) ] );
		}
		this.metrics.textContent = '';
		var self = this;
		rows.forEach( function ( r ) {
			self.metrics.appendChild( h( 'div', { class: 'dmig-metric' }, h( 'dt', {}, r[ 0 ] ), h( 'dd', {}, r[ 1 ] ) ) );
		} );
		var detail = '';
		if ( s.table ) { detail = sprintf( __( 'Table: %s', 'doruva-migrate' ), s.table ); }
		else if ( s.file ) { detail = s.file; }
		this.detail.textContent = detail;
	};
	Progress.prototype.fail = function ( msg ) {
		this.el.classList.add( 'is-error' );
		this.cancelBtn.hidden = true;
		this.detail.textContent = '';
		var old = $( '.dmig-alert', this.el );
		if ( old ) { old.remove(); }
		this.el.appendChild( alertBox( 'error', msg ) );
	};
	Progress.prototype.hide = function () {
		this.el.hidden = true;
		var old = $( '.dmig-alert', this.el );
		if ( old ) { old.remove(); }
	};

	/**
	 * Drive a job until it ends.
	 *
	 * @param {Object}   job      Job from the start route (with key).
	 * @param {Progress} progress Panel.
	 * @return {Promise<Object>} Final job.
	 */
	function runJob( job, progress ) {
		var key = job.key;
		var useKey = false;
		var cancelled = false;
		var failures = 0;

		progress.cancelBtn.onclick = function () {
			if ( ! window.confirm( __( 'Cancel this task?', 'doruva-migrate' ) ) ) { return; }
			cancelled = true;
			progress.cancelBtn.disabled = true;
			progress.detail.textContent = __( 'Cancelling…', 'doruva-migrate' );
		};

		function loop( current ) {
			if ( current.auth === 'key' ) {
				useKey = true;
				if ( current.stage === 'finalize' ) {
					progress.cancelBtn.hidden = true;
				}
			}
			progress.set( current );
			if ( current.status !== 'running' ) {
				return Promise.resolve( current );
			}
			if ( cancelled ) {
				return api( 'jobs/' + current.id + '/cancel', { method: 'POST', body: {} } ).catch( function ( e ) {
					progress.cancelBtn.disabled = false;
					cancelled = false;
					window.alert( e.message );
					return current;
				} ).then( function ( j ) {
					return j.status === 'running' ? loop( j ) : j;
				} );
			}
			return api( 'jobs/' + current.id + '/step', { method: 'POST', body: {}, key: useKey ? key : null } ).then( function ( next ) {
				failures = 0;
				return loop( next );
			}, function ( err ) {
				failures++;
				if ( err.status === 403 && ! useKey && current.type === 'import' ) {
					// The database was swapped while a request was in flight.
					useKey = true;
				}
				var afterSwap = useKey && current.type === 'import' && current.stage === 'finalize';
				if ( failures > 5 || ( err.fatal && err.status !== 403 ) || ( afterSwap && err.fatal && failures > 2 ) ) {
					if ( afterSwap ) {
						// The new database is already active; only the last clean-up could not run.
						// It is finished on the next admin page load after logging in.
						return Object.assign( {}, current, { status: 'interrupted', message: err.message } );
					}
					throw err;
				}
				progress.detail.textContent = sprintf( __( 'Connection problem, retrying (%d)…', 'doruva-migrate' ), failures );
				return sleep( 1500 * failures ).then( function () { return loop( current ); } );
			} );
		}
		return loop( job );
	}

	/* ------------------------------------------------------------------ *
	 * Pairs editor
	 * ------------------------------------------------------------------ */

	function pairRow( container, search, replace ) {
		var row = h( 'div', { class: 'dmig-pair' },
			h( 'input', { type: 'text', class: 'dmig-pair-search', placeholder: __( 'Find, e.g. http://old-site.test', 'doruva-migrate' ), 'aria-label': __( 'Find', 'doruva-migrate' ), value: search || '' } ),
			h( 'span', { class: 'dmig-pair-arrow', 'aria-hidden': 'true' }, '→' ),
			h( 'input', { type: 'text', class: 'dmig-pair-replace', placeholder: __( 'Replace with', 'doruva-migrate' ), 'aria-label': __( 'Replace with', 'doruva-migrate' ), value: replace || '' } ),
			h( 'button', { type: 'button', class: 'dmig-icon-btn', 'aria-label': __( 'Remove', 'doruva-migrate' ), onclick: function () { row.remove(); container.dispatchEvent( new Event( 'input', { bubbles: true } ) ); } }, '×' )
		);
		container.appendChild( row );
		return row;
	}
	function readPairs( container ) {
		return $$( '.dmig-pair', container ).map( function ( r ) {
			return { search: $( '.dmig-pair-search', r ).value, replace: $( '.dmig-pair-replace', r ).value };
		} ).filter( function ( p ) { return p.search !== ''; } );
	}
	function initPairs( name, initial ) {
		var c = $( '[data-dmig-pairs="' + name + '"]' );
		var add = $( '[data-dmig-add-pair="' + name + '"]' );
		if ( ! c ) { return null; }
		( initial || [] ).forEach( function ( p ) { pairRow( c, p[ 0 ], p[ 1 ] ); } );
		if ( add ) { add.addEventListener( 'click', function () { $( 'input', pairRow( c ) ).focus(); } ); }
		return c;
	}

	/* ------------------------------------------------------------------ *
	 * Export page
	 * ------------------------------------------------------------------ */

	function renderPreflight( box, data ) {
		var list = h( 'ul', { class: 'dmig-checks' } );
		data.preflight.checks.forEach( function ( c ) {
			list.appendChild( h( 'li', { class: 'is-' + c.status },
				h( 'span', { class: 'dmig-dot is-' + c.status, 'aria-hidden': 'true' } ),
				h( 'span', { class: 'dmig-check-label' }, c.label ),
				h( 'span', { class: 'dmig-check-value' }, c.value ),
				c.hint ? h( 'span', { class: 'dmig-check-hint' }, c.hint ) : null
			) );
		} );
		var sk = $( '.dmig-skeleton', box );
		if ( sk ) { sk.remove(); }
		box.appendChild( list );
		var errors = data.preflight.checks.filter( function ( c ) { return c.status === 'error'; } );
		if ( errors.length ) {
			box.appendChild( alertBox( 'warning', __( 'Some checks failed. The export may not complete; see the hints above.', 'doruva-migrate' ) ) );
		}
	}

	function exportPage() {
		var form = $( '[data-dmig-export-form]' );
		var box = $( '[data-dmig-preflight]' );
		var progress = new Progress( 'export' );
		var result = $( '[data-dmig-result="export"]' );
		var pairs = initPairs( 'export' );

		api( 'status' ).then( function ( d ) { renderPreflight( box, d ); } ).catch( function ( e ) {
			$( '.dmig-skeleton', box ).remove();
			box.appendChild( alertBox( 'error', e.message ) );
		} );

		var noDb = $( '[name="no_db"]', form );
		var dbOnly = $( '[name="db_only"]', form );
		noDb.addEventListener( 'change', function () { if ( noDb.checked ) { dbOnly.checked = false; } } );
		dbOnly.addEventListener( 'change', function () { if ( dbOnly.checked ) { noDb.checked = false; } } );
		var noPlugins = $( '[name="no_plugins"]', form );
		var noInactive = $( '[name="no_inactive_plugins"]', form );
		noPlugins.addEventListener( 'change', function () { noInactive.disabled = noPlugins.checked; } );
		var noThemes = $( '[name="no_themes"]', form );
		var noInactiveThemes = $( '[name="no_inactive_themes"]', form );
		noThemes.addEventListener( 'change', function () { noInactiveThemes.disabled = noThemes.checked; } );

		function start() {
			var opts = {};
			$$( 'input[type=checkbox]', form ).forEach( function ( c ) { opts[ c.name ] = c.checked && ! c.disabled; } );
			opts.exclude_paths = $( '[name="exclude_paths"]', form ).value;
			opts.password = $( '[name="password"]', form ).value;
			opts.label = $( '[name="label"]', form ).value;
			opts.replace = pairs ? readPairs( pairs ) : [];
			form.classList.add( 'is-busy' );
			$$( 'button', form ).forEach( function ( b ) { b.disabled = true; } );
			$( '[data-dmig-start-export]' ).disabled = true;
			result.hidden = true;
			api( 'export', { body: opts } ).then( function ( job ) {
				progress.show();
				return runJob( job, progress );
			} ).then( function ( job ) {
				if ( job.status === 'done' ) {
					progress.hide();
					return api( 'backups' ).then( function ( list ) {
						var item = ( list.items || [] ).filter( function ( i ) { return i.name === job.result.name; } )[ 0 ];
						showExportResult( result, job, item );
					} );
				}
				if ( job.status === 'cancelled' ) {
					progress.hide();
					result.hidden = false;
					result.textContent = '';
					result.appendChild( alertBox( 'info', job.message ) );
					return;
				}
				progress.fail( job.message || __( 'The export failed.', 'doruva-migrate' ) );
			} ).catch( function ( e ) {
				if ( progress.el.hidden ) {
					result.hidden = false;
					result.textContent = '';
					result.appendChild( alertBox( 'error', e.message ) );
				} else {
					progress.fail( e.message );
				}
			} ).then( function () {
				form.classList.remove( 'is-busy' );
				$$( 'button', form ).forEach( function ( b ) { b.disabled = false; } );
				$( '[data-dmig-start-export]' ).disabled = false;
				noInactive.disabled = noPlugins.checked;
				noInactiveThemes.disabled = noThemes.checked;
			} );
		}

		form.addEventListener( 'submit', function ( e ) { e.preventDefault(); start(); } );
		$( '[data-dmig-start-export]' ).addEventListener( 'click', start );
	}

	function successIcon() {
		var ns = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS( ns, 'svg' );
		svg.setAttribute( 'viewBox', '0 0 48 48' );
		svg.setAttribute( 'width', '48' );
		svg.setAttribute( 'height', '48' );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.setAttribute( 'class', 'dmig-success-icon' );
		var c = document.createElementNS( ns, 'circle' );
		c.setAttribute( 'cx', '24' ); c.setAttribute( 'cy', '24' ); c.setAttribute( 'r', '22' );
		var p = document.createElementNS( ns, 'path' );
		p.setAttribute( 'd', 'M14 24.5 21 31l13-14' );
		svg.appendChild( c );
		svg.appendChild( p );
		return svg;
	}

	function showExportResult( box, job, item ) {
		var r = job.result;
		box.textContent = '';
		box.hidden = false;
		box.classList.add( 'is-success' );
		box.appendChild( h( 'div', { class: 'dmig-result-head' },
			successIcon(),
			h( 'div', {},
				h( 'h2', {}, __( 'Export complete', 'doruva-migrate' ) ),
				h( 'p', { class: 'dmig-muted' }, sprintf( __( '%1$s · %2$s files · %3$s tables · %4$s', 'doruva-migrate' ), bytes( r.size ), num( r.files ), num( r.tables ), duration( job.elapsed ) ) )
			)
		) );
		box.appendChild( h( 'p', { class: 'dmig-filename' }, h( 'code', {}, r.name ) ) );
		box.appendChild( h( 'div', { class: 'dmig-actions' },
			item ? h( 'a', { class: 'dmig-btn is-primary is-large', href: item.download }, __( 'Download archive', 'doruva-migrate' ) ) : null,
			h( 'a', { class: 'dmig-btn', href: cfg.adminUrl + '?page=doruva-migrate-backups' }, __( 'Go to backups', 'doruva-migrate' ) )
		) );
		if ( job.warnings && job.warnings.length ) {
			box.appendChild( alertBox( 'warning', job.warnings.join( ' ' ) ) );
		}
		box.scrollIntoView( { behavior: 'smooth', block: 'start' } );
	}

	/* ------------------------------------------------------------------ *
	 * Import page
	 * ------------------------------------------------------------------ */

	function importPage() {
		var root = $( '[data-dmig-import]' );
		var source = $( '[data-dmig-import-source]' );
		var review = $( '[data-dmig-review]' );
		var drop = $( '[data-dmig-dropzone]' );
		var fileInput = $( '[data-dmig-file]' );
		var up = $( '[data-dmig-upload]' );
		var select = $( '[data-dmig-backup-select]' );
		var modal = $( '[data-dmig-modal]' );
		var progress = new Progress( 'import' );
		var result = $( '[data-dmig-result="import"]' );
		var uploadAbort = false;
		var current = null;

		function uploadUi( name ) {
			up.hidden = false;
			$( '[data-dmig-upload-name]', up ).textContent = name;
			setUpload( 0, '' );
		}
		function setUpload( pct, detail ) {
			$( '[data-dmig-upload-pct]', up ).textContent = Math.floor( pct ) + '%';
			$( '.dmig-bar-fill', up ).style.width = pct + '%';
			$( '[data-dmig-upload-detail]', up ).textContent = detail;
		}

		function upload( file ) {
			if ( ! /\.doruva$/i.test( file.name ) ) {
				showError( __( 'Please choose a .doruva archive created by Doruva Migrate.', 'doruva-migrate' ) );
				return;
			}
			uploadAbort = false;
			uploadUi( file.name );
			review.hidden = true;
			var started = Date.now();
			api( 'uploads', { body: { name: file.name, size: file.size } } ).then( function ( init ) {
				var size = init.chunk_size;
				var offset = 0;
				var retries = 0;
				function next() {
					if ( uploadAbort ) { throw new Error( __( 'Upload cancelled.', 'doruva-migrate' ) ); }
					if ( offset >= file.size ) {
						setUpload( 100, __( 'Validating archive…', 'doruva-migrate' ) );
						return api( 'uploads/' + init.id + '/complete', { method: 'POST', body: {} } );
					}
					var blob = file.slice( offset, offset + size );
					return api( 'uploads/' + init.id + '/chunk', { body: blob, query: { offset: offset } } ).then( function ( res ) {
						retries = 0;
						offset = res.received;
						var secs = ( Date.now() - started ) / 1000;
						var speed = offset / Math.max( secs, 0.1 );
						setUpload( 100 * offset / file.size, sprintf( __( '%1$s of %2$s · %3$s/s · ~%4$s left', 'doruva-migrate' ), bytes( offset ), bytes( file.size ), bytes( speed ), duration( ( file.size - offset ) / Math.max( speed, 1 ) ) ) );
						return next();
					}, function ( e ) {
						if ( ++retries > 4 || e.fatal ) { throw e; }
						return sleep( 1000 * retries ).then( next );
					} );
				}
				return next();
			} ).then( function ( res ) {
				up.hidden = true;
				select.appendChild( h( 'option', { value: res.name }, res.name ) );
				select.value = res.name;
				inspect( res.name );
			} ).catch( function ( e ) {
				up.hidden = true;
				showError( e.message );
			} );
		}

		function showError( msg ) {
			review.hidden = false;
			review.textContent = '';
			review.appendChild( alertBox( 'error', msg ) );
		}

		function inspect( name ) {
			review.hidden = false;
			review.textContent = '';
			review.appendChild( h( 'div', { class: 'dmig-skeleton', 'aria-hidden': 'true' }, h( 'span' ), h( 'span' ), h( 'span' ) ) );
			api( 'backups/' + encodeURIComponent( name ) + '/inspect' ).then( function ( info ) {
				current = info;
				renderReview( info );
			} ).catch( function ( e ) { showError( e.message ); } );
		}

		function renderReview( info ) {
			var m = info.manifest;
			var site = m.site || {};
			review.textContent = '';
			review.appendChild( h( 'h2', { class: 'dmig-card-title' }, __( 'Review before importing', 'doruva-migrate' ) ) );
			review.appendChild( h( 'div', { class: 'dmig-route' },
				h( 'div', { class: 'dmig-route-end' }, h( 'span', { class: 'dmig-route-label' }, __( 'From', 'doruva-migrate' ) ), h( 'strong', {}, hostOf( site.home ) ), h( 'span', { class: 'dmig-muted' }, site.blogname || '' ) ),
				h( 'span', { class: 'dmig-route-arrow', 'aria-hidden': 'true' }, '→' ),
				h( 'div', { class: 'dmig-route-end' }, h( 'span', { class: 'dmig-route-label' }, __( 'To this site', 'doruva-migrate' ) ), h( 'strong', {}, hostOf( info.target.home ) ), h( 'span', { class: 'dmig-muted' }, info.target.db_engine ? info.target.db_engine.toUpperCase() : '' ) )
			) );
			var c = m.contents || {};
			var chips = h( 'div', { class: 'dmig-chips' } );
			[ [ 'database', __( 'Database', 'doruva-migrate' ) ], [ 'media', __( 'Media', 'doruva-migrate' ) ], [ 'themes', __( 'Themes', 'doruva-migrate' ) ], [ 'plugins', __( 'Plugins', 'doruva-migrate' ) ] ].forEach( function ( x ) {
				chips.appendChild( h( 'span', { class: 'dmig-chip ' + ( c[ x[ 0 ] ] ? 'is-ok' : 'is-off' ) }, ( c[ x[ 0 ] ] ? '✓ ' : '— ' ) + x[ 1 ] ) );
			} );
			if ( m.encrypted ) { chips.appendChild( h( 'span', { class: 'dmig-chip is-lock' }, '🔒 ' + __( 'Encrypted', 'doruva-migrate' ) ) ); }
			review.appendChild( chips );
			var st = m.stats || {};
			var kv = h( 'dl', { class: 'dmig-facts' } );
			[
				[ __( 'Created', 'doruva-migrate' ), dateStr( m.created ) ],
				[ __( 'Archive size', 'doruva-migrate' ), bytes( info.size ) ],
				[ __( 'Files', 'doruva-migrate' ), num( st.files || 0 ) ],
				[ __( 'Tables', 'doruva-migrate' ), num( st.tables || 0 ) ],
				[ __( 'WordPress', 'doruva-migrate' ), site.wp_version || '—' ],
				[ __( 'PHP', 'doruva-migrate' ), site.php_version || '—' ],
				[ __( 'Database', 'doruva-migrate' ), site.db_server || site.db_engine || '—' ],
				[ __( 'Table prefix', 'doruva-migrate' ), ( site.table_prefix || '?' ) + ' → ' + info.target.table_prefix ],
			].forEach( function ( r ) { kv.appendChild( h( 'div', {}, h( 'dt', {}, r[ 0 ] ), h( 'dd', {}, r[ 1 ] ) ) ); } );
			review.appendChild( kv );

			if ( info.mapping && info.mapping.length ) {
				var map = h( 'ul', { class: 'dmig-mapping' } );
				info.mapping.forEach( function ( p ) { map.appendChild( h( 'li', {}, h( 'code', {}, p[ 0 ] ), h( 'span', { 'aria-hidden': 'true' }, ' → ' ), h( 'code', {}, p[ 1 ] ) ) ); } );
				review.appendChild( h( 'div', { class: 'dmig-field' }, h( 'span', { class: 'dmig-label' }, __( 'Will be replaced automatically (all variants)', 'doruva-migrate' ) ), map ) );
			}
			( info.errors || [] ).forEach( function ( e ) { review.appendChild( alertBox( 'error', e ) ); } );
			( info.warnings || [] ).forEach( function ( w ) { review.appendChild( alertBox( 'warning', w ) ); } );

			var pw = null;
			if ( info.needs_password ) {
				pw = h( 'input', { type: 'password', id: 'dmig-import-pw', autocomplete: 'off' } );
				review.appendChild( h( 'div', { class: 'dmig-field' }, h( 'label', { for: 'dmig-import-pw' }, __( 'Archive password', 'doruva-migrate' ) ), pw ) );
			}
			var ignore = h( 'input', { type: 'checkbox', id: 'dmig-ignore-errors' } );
			review.appendChild( h( 'details', { class: 'dmig-details' }, h( 'summary', {}, __( 'Advanced', 'doruva-migrate' ) ),
				h( 'label', { class: 'dmig-check', for: 'dmig-ignore-errors' }, ignore, ' ' + __( 'Continue when single rows fail to import (not recommended)', 'doruva-migrate' ) )
			) );
			var btn = h( 'button', { type: 'button', class: 'dmig-btn is-primary is-large', disabled: ( info.errors || [] ).length > 0 }, __( 'Import this archive', 'doruva-migrate' ) );
			review.appendChild( h( 'div', { class: 'dmig-actions' }, btn ) );
			btn.addEventListener( 'click', function () {
				if ( pw && ! pw.value ) { pw.focus(); return; }
				openModal( info, function () { startImport( info.name, pw ? pw.value : '', ignore.checked ); } );
			} );
			review.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		}

		function openModal( info, onConfirm ) {
			var ack = $( '[data-dmig-modal-ack]', modal );
			var ok = $( '[data-dmig-modal-confirm]', modal );
			var close = $( '[data-dmig-modal-close]', modal );
			$( '[data-dmig-modal-site]', modal ).textContent = sprintf( __( 'Target: %s', 'doruva-migrate' ), info.target.home );
			ack.checked = false;
			ok.disabled = true;
			modal.hidden = false;
			ack.focus();
			var last = document.activeElement;
			function done() { modal.hidden = true; document.removeEventListener( 'keydown', esc ); }
			function esc( e ) { if ( e.key === 'Escape' ) { done(); } }
			document.addEventListener( 'keydown', esc );
			ack.onchange = function () { ok.disabled = ! ack.checked; };
			close.onclick = function () { done(); if ( last ) { last.focus(); } };
			ok.onclick = function () { done(); onConfirm(); };
		}

		function startImport( name, password, ignore ) {
			source.hidden = true;
			review.hidden = true;
			result.hidden = true;
			api( 'import', { body: { name: name, password: password, confirm: true, ignore_errors: ignore } } ).then( function ( job ) {
				progress.show();
				return runJob( job, progress );
			} ).then( function ( job ) {
				if ( job.status === 'done' ) {
					progress.hide();
					showImportResult( job );
					return;
				}
				if ( job.status === 'interrupted' ) {
					progress.hide();
					showInterrupted( job );
					return;
				}
				if ( job.status === 'cancelled' ) {
					progress.hide();
					source.hidden = false;
					review.hidden = false;
					review.textContent = '';
					review.appendChild( alertBox( 'info', job.message ) );
					return;
				}
				progress.fail( job.message || __( 'The import failed.', 'doruva-migrate' ) );
				appendRetry();
			} ).catch( function ( e ) {
				if ( progress.el.hidden ) {
					source.hidden = false;
					showError( e.message );
				} else {
					progress.fail( e.message );
					appendRetry();
				}
			} );
		}

		function appendRetry() {
			progress.el.appendChild( h( 'div', { class: 'dmig-actions' }, h( 'a', { class: 'dmig-btn', href: window.location.href }, __( 'Start over', 'doruva-migrate' ) ) ) );
		}

		function showInterrupted( job ) {
			result.textContent = '';
			result.hidden = false;
			result.classList.add( 'is-success' );
			result.appendChild( h( 'div', { class: 'dmig-result-head' }, successIcon(), h( 'div', {},
				h( 'h2', {}, __( 'Site imported', 'doruva-migrate' ) ),
				h( 'p', { class: 'dmig-summary' }, __( 'Files and database are in place and the imported site is active. Only the last clean-up step (permalinks and caches) is left.', 'doruva-migrate' ) )
			) ) );
			result.appendChild( alertBox( 'warning', sprintf( __( 'A plugin of the imported site blocked the last request: "%s". Log in and the step finishes automatically. If links return 404, re-save Settings > Permalinks.', 'doruva-migrate' ), ( job.message || '' ).replace( /[.!]\s*$/, '' ) ) ) );
			result.appendChild( h( 'div', { class: 'dmig-login-box' },
				h( 'h3', {}, __( 'Log in again', 'doruva-migrate' ) ),
				h( 'p', {}, __( 'You were logged out because the user accounts now come from the imported site. Use a username and password of the SOURCE site.', 'doruva-migrate' ) ),
				h( 'div', { class: 'dmig-actions' },
					h( 'a', { class: 'dmig-btn is-primary is-large', href: cfg.loginUrl }, __( 'Log in', 'doruva-migrate' ) )
				)
			) );
			result.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		}

		function showImportResult( job ) {
			var r = job.result;
			result.textContent = '';
			result.hidden = false;
			result.classList.add( 'is-success' );
			var main = r.mapping && r.mapping.length ? r.mapping[ 0 ] : null;
			var summary = main
				? sprintf( __( '%1$s → %2$s, %3$s replacements in %4$s tables', 'doruva-migrate' ), hostOf( main[ 0 ] ), hostOf( main[ 1 ] ), num( r.replacements ), num( r.tables ) )
				: sprintf( __( '%1$s replacements in %2$s tables', 'doruva-migrate' ), num( r.replacements ), num( r.tables ) );
			result.appendChild( h( 'div', { class: 'dmig-result-head' }, successIcon(), h( 'div', {},
				h( 'h2', {}, __( 'Site imported successfully', 'doruva-migrate' ) ),
				h( 'p', { class: 'dmig-summary' }, summary ),
				h( 'p', { class: 'dmig-muted' }, sprintf( __( '%1$s files restored · %2$s tables imported · %3$s', 'doruva-migrate' ), num( r.files ), num( r.tables_total ), duration( job.elapsed ) ) )
			) ) );
			if ( r.database ) {
				result.appendChild( h( 'div', { class: 'dmig-login-box' },
					h( 'h3', {}, __( 'Log in again', 'doruva-migrate' ) ),
					h( 'p', {}, __( 'You were logged out because the user accounts now come from the imported site. Use a username and password of the SOURCE site.', 'doruva-migrate' ) ),
					h( 'div', { class: 'dmig-actions' },
						h( 'a', { class: 'dmig-btn is-primary is-large', href: r.login_url }, __( 'Log in', 'doruva-migrate' ) ),
						h( 'a', { class: 'dmig-btn', href: r.home, target: '_blank', rel: 'noopener' }, __( 'View site', 'doruva-migrate' ) )
					)
				) );
			} else {
				result.appendChild( h( 'div', { class: 'dmig-actions' }, h( 'a', { class: 'dmig-btn is-primary', href: r.home, target: '_blank', rel: 'noopener' }, __( 'View site', 'doruva-migrate' ) ) ) );
			}
			if ( r.mapping && r.mapping.length ) {
				var map = h( 'ul', { class: 'dmig-mapping' } );
				r.mapping.forEach( function ( p ) { map.appendChild( h( 'li', {}, h( 'code', {}, p[ 0 ] ), ' → ', h( 'code', {}, p[ 1 ] ) ) ); } );
				result.appendChild( h( 'div', { class: 'dmig-field' }, h( 'span', { class: 'dmig-label' }, __( 'What was replaced', 'doruva-migrate' ) ), map ) );
			}
			if ( r.report && Object.keys( r.report ).length ) {
				result.appendChild( reportTable( r.report ) );
			}
			if ( r.check ) { result.appendChild( checkSection( r ) ); }
			( r.notes || [] ).forEach( function ( n ) { result.appendChild( alertBox( 'info', n ) ); } );
			if ( r.skipped ) { result.appendChild( alertBox( 'warning', sprintf( __( '%d values could not be processed safely (custom serialized objects) and were left unchanged.', 'doruva-migrate' ), r.skipped ) ) ); }
			if ( r.files_failed ) { result.appendChild( alertBox( 'warning', sprintf( __( '%d files could not be written. Check folder permissions.', 'doruva-migrate' ), r.files_failed ) ) ); }
			( job.warnings || [] ).slice( 0, 10 ).forEach( function ( w ) { result.appendChild( alertBox( 'warning', w ) ); } );
			result.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		}

		// Wiring.
		drop.addEventListener( 'click', function () { fileInput.click(); } );
		drop.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Enter' || e.key === ' ' ) { e.preventDefault(); fileInput.click(); } } );
		fileInput.addEventListener( 'change', function () { if ( fileInput.files[ 0 ] ) { upload( fileInput.files[ 0 ] ); } fileInput.value = ''; } );
		[ 'dragenter', 'dragover' ].forEach( function ( ev ) { drop.addEventListener( ev, function ( e ) { e.preventDefault(); drop.classList.add( 'is-over' ); } ); } );
		[ 'dragleave', 'drop' ].forEach( function ( ev ) { drop.addEventListener( ev, function ( e ) { e.preventDefault(); drop.classList.remove( 'is-over' ); } ); } );
		drop.addEventListener( 'drop', function ( e ) { if ( e.dataTransfer.files[ 0 ] ) { upload( e.dataTransfer.files[ 0 ] ); } } );
		$( '[data-dmig-upload-cancel]', up ).addEventListener( 'click', function () { uploadAbort = true; } );
		select.addEventListener( 'change', function () { if ( select.value ) { inspect( select.value ); } } );

		var urlBtn = $( '[data-dmig-url-start]' );
		if ( urlBtn ) {
			urlBtn.addEventListener( 'click', function () {
				var url = $( '[data-dmig-url]' ).value.trim();
				if ( ! url ) { return; }
				urlBtn.disabled = true;
				uploadUi( url );
				api( 'import-url', { body: { url: url } } ).then( function ( job ) {
					function loop( j ) {
						setUpload( j.progress, j.stats && j.stats.bytes ? bytes( j.stats.bytes ) + ( j.stats.total ? ' / ' + bytes( j.stats.total ) : '' ) : '' );
						if ( j.status === 'running' ) { return api( 'jobs/' + j.id + '/step', { method: 'POST', body: {} } ).then( loop ); }
						if ( j.status !== 'done' ) { throw new Error( j.message ); }
						return j;
					}
					return loop( job );
				} ).then( function ( j ) {
					up.hidden = true;
					select.appendChild( h( 'option', { value: j.result.name }, j.result.name ) );
					select.value = j.result.name;
					inspect( j.result.name );
				} ).catch( function ( e ) { up.hidden = true; showError( e.message ); } ).then( function () { urlBtn.disabled = false; } );
			} );
		}

		if ( root.getAttribute( 'data-preselect' ) ) {
			inspect( root.getAttribute( 'data-preselect' ) );
		}
	}

	function leftoverTable( leftovers ) {
		var tbody = h( 'tbody' );
		leftovers.forEach( function ( l ) {
			var cols = Object.keys( l.counts || {} ).filter( function ( k ) { return l.counts[ k ] > 0; } ).map( function ( k ) { return k + ': ' + num( l.counts[ k ] ); } );
			tbody.appendChild( h( 'tr', {},
				h( 'td', {}, h( 'code', {}, hostOf( l.url ) ) ),
				h( 'td', { class: 'is-num' }, num( l.total ) ),
				h( 'td', {}, cols.length ? cols.join( ' · ' ) : '—' )
			) );
		} );
		return h( 'div', { class: 'dmig-table-wrap' }, h( 'table', { class: 'dmig-table' },
			h( 'thead', {}, h( 'tr', {},
				h( 'th', { scope: 'col' }, __( 'Old address', 'doruva-migrate' ) ),
				h( 'th', { scope: 'col', class: 'is-num' }, __( 'Rows left', 'doruva-migrate' ) ),
				h( 'th', { scope: 'col' }, __( 'Where', 'doruva-migrate' ) )
			) ),
			tbody
		) );
	}

	function suggestionText( s ) {
		return sprintf( __( '%1$s appears in %2$s post addresses (%3$s%%) but is not an address of the source site.', 'doruva-migrate' ), s.host, num( s.count ), s.share );
	}

	// Check after an import, on the import result screen.
	function checkSection( r ) {
		var c = r.check;
		var box = h( 'div', { class: 'dmig-field dmig-check-result' }, h( 'span', { class: 'dmig-label' }, __( 'Check after the migration', 'doruva-migrate' ) ) );
		if ( c.leftovers && c.leftovers.length ) { box.appendChild( leftoverTable( c.leftovers ) ); }
		if ( c.remaining ) {
			box.appendChild( alertBox( 'warning', sprintf( __( '%s rows still contain an old address. One more replacement fixes them.', 'doruva-migrate' ), num( c.remaining ) ) ) );
		} else {
			box.appendChild( alertBox( 'info', __( 'No old address is left in post content, GUIDs, post meta or options.', 'doruva-migrate' ) ) );
		}
		( c.suggestions || [] ).forEach( function ( s ) { box.appendChild( alertBox( 'info', suggestionText( s ) ) ); } );
		if ( c.remaining || ( c.suggestions && c.suggestions.length ) ) {
			box.appendChild( h( 'div', { class: 'dmig-actions' },
				r.database
					? h( 'a', { class: 'dmig-btn', href: r.login_url }, c.remaining ? __( 'Log in and fix the remaining addresses', 'doruva-migrate' ) : __( 'Log in and review these addresses', 'doruva-migrate' ) )
					: h( 'a', { class: 'dmig-btn', href: r.check_url }, c.remaining ? __( 'Fix the remaining addresses', 'doruva-migrate' ) : __( 'Review these addresses', 'doruva-migrate' ) )
			) );
		}
		return box;
	}

	// Card on the Find & Replace screen: replace what the last import left behind.
	function importCheckCard( card ) {
		var data;
		try { data = JSON.parse( card.getAttribute( 'data-dmig-import-check' ) ); } catch ( e ) { return; }
		var progress = new Progress( 'replace' );
		var checks = [];
		card.appendChild( h( 'h2', { class: 'dmig-card-title' }, __( 'Check after the last import', 'doruva-migrate' ) ) );
		if ( data.remaining ) {
			card.appendChild( h( 'p', {}, sprintf( __( '%s rows still contain an old address of the source site.', 'doruva-migrate' ), num( data.remaining ) ) ) );
			card.appendChild( leftoverTable( data.leftovers.filter( function ( l ) { return l.total > 0; } ) ) );
		}
		if ( data.suggestions && data.suggestions.length ) {
			var list = h( 'div', { class: 'dmig-field' }, h( 'span', { class: 'dmig-label' }, __( 'Other addresses found in the content (replaced only if you tick them)', 'doruva-migrate' ) ) );
			data.suggestions.forEach( function ( s, i ) {
				var id = 'dmig-sugg-' + i;
				var cb = h( 'input', { type: 'checkbox', id: id, value: s.url } );
				checks.push( cb );
				list.appendChild( h( 'label', { class: 'dmig-check', for: id }, cb, ' ', h( 'code', {}, s.url ), ' → ', h( 'code', {}, data.home ), h( 'span', { class: 'dmig-help' }, ' ' + suggestionText( s ) ) ) );
			} );
			card.appendChild( list );
		}
		var out = h( 'div' );
		var run = h( 'button', { type: 'button', class: 'dmig-btn is-primary' }, __( 'Replace the remaining addresses now', 'doruva-migrate' ) );
		var hide = h( 'button', { type: 'button', class: 'dmig-btn is-ghost' }, __( 'Dismiss', 'doruva-migrate' ) );
		function pairs() {
			var p = data.leftovers.filter( function ( l ) { return l.total > 0; } ).map( function ( l ) { return { search: l.url, replace: l.replace }; } );
			checks.forEach( function ( cb ) { if ( cb.checked ) { p.push( { search: cb.value, replace: data.home } ); } } );
			return p;
		}
		function sync() { run.disabled = ! pairs().length; }
		checks.forEach( function ( cb ) { cb.addEventListener( 'change', sync ); } );
		sync();
		hide.addEventListener( 'click', function () {
			api( 'import-check', { method: 'DELETE' } ).then( function () { card.remove(); } ).catch( function ( e ) { out.textContent = ''; out.appendChild( alertBox( 'error', e.message ) ); } );
		} );
		run.addEventListener( 'click', function () {
			var p = pairs();
			if ( ! p.length ) { return; }
			if ( ! window.confirm( __( 'Replace now? This changes the database immediately. Make sure you have a backup.', 'doruva-migrate' ) ) ) { return; }
			run.disabled = true;
			hide.disabled = true;
			api( 'replace', { body: { pairs: p, tables: [], smart: true, case_insensitive: false, dry_run: false } } ).then( function ( job ) {
				progress.show( __( 'Replacing', 'doruva-migrate' ) );
				return runJob( job, progress );
			} ).then( function ( job ) {
				progress.hide();
				out.textContent = '';
				if ( job.status !== 'done' ) {
					out.appendChild( alertBox( job.status === 'cancelled' ? 'info' : 'error', job.message ) );
					run.disabled = false;
					hide.disabled = false;
					return;
				}
				out.appendChild( alertBox( 'info', sprintf( __( '%1$s replacements in %2$s rows across %3$s tables.', 'doruva-migrate' ), num( job.result.replacements ), num( job.result.rows ), num( job.result.tables ) ) ) );
				return api( 'import-check', { method: 'DELETE' } ).then( function () { run.remove(); hide.remove(); } );
			} ).catch( function ( e ) {
				progress.fail( e.message );
				run.disabled = false;
				hide.disabled = false;
			} );
		} );
		card.appendChild( h( 'div', { class: 'dmig-actions' }, run, hide ) );
		card.appendChild( out );
	}

	function reportTable( report ) {
		var tbody = h( 'tbody' );
		Object.keys( report ).forEach( function ( t ) {
			Object.keys( report[ t ] ).forEach( function ( c ) {
				tbody.appendChild( h( 'tr', {}, h( 'td', {}, h( 'code', {}, t ) ), h( 'td', {}, h( 'code', {}, c ) ), h( 'td', { class: 'is-num' }, num( report[ t ][ c ] ) ) ) );
			} );
		} );
		return h( 'details', { class: 'dmig-details' },
			h( 'summary', {}, __( 'Replacements per table and column', 'doruva-migrate' ) ),
			h( 'div', { class: 'dmig-table-wrap' }, h( 'table', { class: 'dmig-table' },
				h( 'thead', {}, h( 'tr', {}, h( 'th', { scope: 'col' }, __( 'Table', 'doruva-migrate' ) ), h( 'th', { scope: 'col' }, __( 'Column', 'doruva-migrate' ) ), h( 'th', { scope: 'col', class: 'is-num' }, __( 'Replacements', 'doruva-migrate' ) ) ) ),
				tbody
			) )
		);
	}

	/* ------------------------------------------------------------------ *
	 * Backups page
	 * ------------------------------------------------------------------ */

	function backupsPage() {
		var box = $( '[data-dmig-backup-list]' );

		function load() {
			api( 'backups' ).then( render ).catch( function ( e ) {
				box.textContent = '';
				box.appendChild( alertBox( 'error', e.message ) );
			} );
		}

		function render( data ) {
			box.textContent = '';
			if ( ! data.items.length ) {
				box.appendChild( h( 'div', { class: 'dmig-empty' },
					h( 'strong', {}, __( 'No backups yet', 'doruva-migrate' ) ),
					h( 'p', {}, __( 'Create your first backup from the Export screen. It will appear here.', 'doruva-migrate' ) ),
					h( 'a', { class: 'dmig-btn is-primary', href: cfg.adminUrl + '?page=doruva-migrate' }, __( 'Export site', 'doruva-migrate' ) )
				) );
				return;
			}
			var tbody = h( 'tbody' );
			data.items.forEach( function ( item ) { tbody.appendChild( row( item ) ); } );
			box.appendChild( h( 'table', { class: 'dmig-table dmig-backups-table' },
				h( 'thead', {}, h( 'tr', {},
					h( 'th', { scope: 'col' }, __( 'Backup', 'doruva-migrate' ) ),
					h( 'th', { scope: 'col' }, __( 'Contents', 'doruva-migrate' ) ),
					h( 'th', { scope: 'col', class: 'is-num' }, __( 'Size', 'doruva-migrate' ) ),
					h( 'th', { scope: 'col' }, h( 'span', { class: 'screen-reader-text' }, __( 'Actions', 'doruva-migrate' ) ) )
				) ),
				tbody
			) );
		}

		function row( item ) {
			var c = item.contents || {};
			var parts = [];
			if ( c.database ) { parts.push( __( 'DB', 'doruva-migrate' ) ); }
			if ( c.media ) { parts.push( __( 'Media', 'doruva-migrate' ) ); }
			if ( c.themes ) { parts.push( __( 'Themes', 'doruva-migrate' ) ); }
			if ( c.plugins ) { parts.push( __( 'Plugins', 'doruva-migrate' ) ); }
			var triggers = { scheduled: __( 'Scheduled', 'doruva-migrate' ), upload: __( 'Uploaded', 'doruva-migrate' ), cli: 'WP-CLI', url: 'URL', manual: __( 'Manual', 'doruva-migrate' ) };
			var title = h( 'span', { class: 'dmig-backup-title' }, item.label || dateStr( item.created ) );
			var labelInput = null;
			var tr = h( 'tr', {},
				h( 'td', {},
					title,
					h( 'span', { class: 'dmig-backup-meta' },
						( item.label ? dateStr( item.created ) + ' · ' : '' ) + ( triggers[ item.trigger ] || item.trigger || '' ) + ( item.source ? ' · ' + hostOf( item.source ) : '' ),
						item.encrypted ? h( 'span', { class: 'dmig-chip is-lock' }, '🔒' ) : null
					),
					h( 'code', { class: 'dmig-backup-file' }, item.name ),
					item.invalid ? h( 'span', { class: 'dmig-chip is-error' }, __( 'Invalid archive', 'doruva-migrate' ) ) : null
				),
				h( 'td', {}, h( 'div', { class: 'dmig-chips' }, parts.map( function ( p ) { return h( 'span', { class: 'dmig-chip' }, p ); } ) ) ),
				h( 'td', { class: 'is-num' }, bytes( item.size ) ),
				h( 'td', { class: 'dmig-row-actions' },
					h( 'a', { class: 'dmig-btn is-small', href: item.download }, __( 'Download', 'doruva-migrate' ) ),
					item.invalid ? null : h( 'a', { class: 'dmig-btn is-small', href: cfg.adminUrl + '?page=doruva-migrate-import&backup=' + encodeURIComponent( item.name ) }, __( 'Restore', 'doruva-migrate' ) ),
					h( 'button', { type: 'button', class: 'dmig-btn is-small is-ghost', onclick: function () { rename(); } }, __( 'Rename', 'doruva-migrate' ) ),
					h( 'button', { type: 'button', class: 'dmig-btn is-small is-ghost is-danger-text', onclick: function () { del(); } }, __( 'Delete', 'doruva-migrate' ) )
				)
			);
			function rename() {
				if ( labelInput ) { labelInput.focus(); return; }
				labelInput = h( 'input', { type: 'text', value: item.label || '', 'aria-label': __( 'Label', 'doruva-migrate' ), maxlength: '120' } );
				var save = h( 'button', { type: 'button', class: 'dmig-btn is-small is-primary' }, __( 'Save', 'doruva-migrate' ) );
				var wrap = h( 'span', { class: 'dmig-inline-edit' }, labelInput, save );
				title.replaceWith( wrap );
				labelInput.focus();
				function commit() {
					save.disabled = true;
					api( 'backups/' + encodeURIComponent( item.name ), { body: { label: labelInput.value } } ).then( function () { load(); } ).catch( function ( e ) { window.alert( e.message ); save.disabled = false; } );
				}
				save.addEventListener( 'click', commit );
				labelInput.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Enter' ) { commit(); } if ( e.key === 'Escape' ) { load(); } } );
			}
			function del() {
				if ( ! window.confirm( sprintf( __( 'Delete %s permanently? This cannot be undone.', 'doruva-migrate' ), item.label || item.name ) ) ) { return; }
				api( 'backups/' + encodeURIComponent( item.name ), { method: 'DELETE' } ).then( load ).catch( function ( e ) { window.alert( e.message ); } );
			}
			return tr;
		}

		load();

		var gen = $( '[data-dmig-generate-script]' );
		var out = $( '[data-dmig-script-result]' );
		gen.addEventListener( 'click', function () {
			gen.disabled = true;
			api( 'restore-script', { method: 'POST', body: {} } ).then( function ( r ) {
				out.hidden = false;
				out.textContent = '';
				var pwField = h( 'input', { type: 'text', readonly: true, value: r.password, class: 'dmig-mono', 'aria-label': __( 'One-time password', 'doruva-migrate' ) } );
				out.appendChild( h( 'div', { class: 'dmig-field' },
					h( 'span', { class: 'dmig-label' }, __( 'One-time password (shown only once)', 'doruva-migrate' ) ),
					h( 'div', { class: 'dmig-input-group' }, pwField, h( 'button', { type: 'button', class: 'dmig-btn', onclick: function () { pwField.select(); try { navigator.clipboard.writeText( r.password ); } catch ( e ) {} } }, __( 'Copy', 'doruva-migrate' ) ) )
				) );
				out.appendChild( h( 'a', { class: 'dmig-btn is-primary', href: r.download_url }, sprintf( __( 'Download %s', 'doruva-migrate' ), r.file_name ) ) );
				out.appendChild( h( 'ol', { class: 'dmig-steps is-compact' },
					h( 'li', {}, __( 'Upload the script and a .doruva archive to the WordPress folder of the site to restore (WordPress must be installed there).', 'doruva-migrate' ) ),
					h( 'li', {}, __( 'Open the script in the browser and enter the password above.', 'doruva-migrate' ) ),
					h( 'li', {}, __( 'Choose the archive; the script reads the database settings from wp-config.php, restores everything and deletes itself.', 'doruva-migrate' ) )
				) );
			} ).catch( function ( e ) { out.hidden = false; out.textContent = ''; out.appendChild( alertBox( 'error', e.message ) ); } ).then( function () { gen.disabled = false; } );
		} );
	}

	/* ------------------------------------------------------------------ *
	 * Find & Replace page
	 * ------------------------------------------------------------------ */

	function replacePage() {
		var checkCard = $( '[data-dmig-import-check]' );
		if ( checkCard ) { importCheckCard( checkCard ); }
		var form = $( '[data-dmig-replace-form]' );
		var pairs = initPairs( 'replace', [ [ '', '' ] ] );
		var list = $( '[data-dmig-table-list]' );
		var count = $( '[data-dmig-table-count]' );
		var runBtn = $( '[data-dmig-run]' );
		var dryBtn = $( '[data-dmig-dry]' );
		var progress = new Progress( 'replace' );
		var result = $( '[data-dmig-result="replace"]' );
		var lastDry = null;

		function selectedTables() { return $$( 'input[type=checkbox]', list ).filter( function ( c ) { return c.checked; } ).map( function ( c ) { return c.value; } ); }
		function updateCount() {
			var all = $$( 'input[type=checkbox]', list ).length;
			count.textContent = sprintf( __( '(%1$d of %2$d selected)', 'doruva-migrate' ), selectedTables().length, all );
		}
		function payload( dry ) {
			return {
				pairs: readPairs( pairs ),
				tables: selectedTables(),
				smart: $( '[name="smart"]', form ).checked,
				case_insensitive: $( '[name="case_insensitive"]', form ).checked,
				dry_run: dry,
			};
		}
		function signature() { var p = payload( true ); return JSON.stringify( p ); }

		api( 'tables' ).then( function ( d ) {
			d.tables.forEach( function ( t ) {
				var id = 'dmig-t-' + t.replace( /[^a-z0-9_]/gi, '' );
				list.appendChild( h( 'label', { class: 'dmig-check', for: id }, h( 'input', { type: 'checkbox', id: id, value: t, checked: true } ), ' ', h( 'code', {}, t ) ) );
			} );
			updateCount();
			var first = $( '.dmig-pair-search', pairs );
			if ( first && ! first.value ) { first.placeholder = d.home; }
		} );
		list.addEventListener( 'change', updateCount );
		$( '[data-dmig-tables-all]' ).addEventListener( 'click', function () { $$( 'input', list ).forEach( function ( c ) { c.checked = true; } ); updateCount(); } );
		$( '[data-dmig-tables-none]' ).addEventListener( 'click', function () { $$( 'input', list ).forEach( function ( c ) { c.checked = false; } ); updateCount(); } );
		form.addEventListener( 'input', function () { runBtn.disabled = lastDry !== signature(); } );
		form.addEventListener( 'change', function () { runBtn.disabled = lastDry !== signature(); } );

		function run( dry ) {
			var p = payload( dry );
			if ( ! p.pairs.length ) {
				$( '.dmig-pair-search', pairs ).focus();
				return;
			}
			if ( ! dry && ! window.confirm( __( 'Replace now? This changes the database immediately. Make sure you have a backup.', 'doruva-migrate' ) ) ) { return; }
			var sig = signature();
			dryBtn.disabled = true;
			runBtn.disabled = true;
			result.hidden = true;
			api( 'replace', { body: p } ).then( function ( job ) {
				progress.show( dry ? __( 'Dry run: counting matches', 'doruva-migrate' ) : __( 'Replacing', 'doruva-migrate' ) );
				return runJob( job, progress );
			} ).then( function ( job ) {
				progress.hide();
				result.hidden = false;
				result.textContent = '';
				if ( job.status !== 'done' ) {
					result.appendChild( alertBox( job.status === 'cancelled' ? 'info' : 'error', job.message ) );
					return;
				}
				var r = job.result;
				result.appendChild( h( 'h2', { class: 'dmig-card-title' }, r.dry_run ? __( 'Dry run result', 'doruva-migrate' ) : __( 'Replacement finished', 'doruva-migrate' ) ) );
				result.appendChild( h( 'p', { class: 'dmig-summary' }, sprintf( r.dry_run ? __( '%1$s matches in %2$s rows across %3$s tables would be replaced.', 'doruva-migrate' ) : __( '%1$s replacements in %2$s rows across %3$s tables.', 'doruva-migrate' ), num( r.replacements ), num( r.rows ), num( r.tables ) ) ) );
				result.appendChild( h( 'p', { class: 'dmig-muted' }, sprintf( __( '%1$s rows scanned · %2$s search variants', 'doruva-migrate' ), num( r.scanned ), num( r.variants ) ) ) );
				if ( r.skipped ) { result.appendChild( alertBox( 'warning', sprintf( __( '%d values could not be processed safely and are left unchanged.', 'doruva-migrate' ), r.skipped ) ) ); }
				if ( r.report && Object.keys( r.report ).length ) {
					var rt = reportTable( r.report );
					rt.open = true;
					result.appendChild( rt );
				}
				if ( r.dry_run ) {
					lastDry = r.replacements > 0 ? sig : null;
				} else {
					lastDry = null;
				}
			} ).catch( function ( e ) {
				progress.fail( e.message );
			} ).then( function () {
				dryBtn.disabled = false;
				runBtn.disabled = lastDry !== signature();
			} );
		}
		form.addEventListener( 'submit', function ( e ) { e.preventDefault(); run( true ); } );
		runBtn.addEventListener( 'click', function () { run( false ); } );
	}

	/* ------------------------------------------------------------------ *
	 * Boot
	 * ------------------------------------------------------------------ */

	document.addEventListener( 'DOMContentLoaded', function () {
		var body = $( '[data-dmig-page]' );
		if ( ! body ) { return; }
		var page = body.getAttribute( 'data-dmig-page' );
		if ( page === 'export' && $( '[data-dmig-export-form]' ) ) { exportPage(); }
		if ( page === 'import' && $( '[data-dmig-import]' ) ) { importPage(); }
		if ( page === 'backups' && $( '[data-dmig-backups]' ) ) { backupsPage(); }
		if ( page === 'replace' && $( '[data-dmig-replace-form]' ) ) { replacePage(); }
	} );
}() );
