/**
 * DeVorbaWP -> Import from WPML: runs the analysis, the start and the batches through the REST
 * routes of devorba/v1/import/ (see includes/admin/class-import-page.php), and, on a migrated
 * site, the list and the deletion of the WPML data. Plain script, no build.
 *
 * The server validates everything again: this script only guides the user and drives the loop.
 * Every text comes from devorbaImport.i18n and is inserted with textContent.
 */
( function () {
	'use strict';

	var cfg = window.devorbaImport;
	var root = document.getElementById( 'devorba-import' );
	if ( ! cfg || ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var t = cfg.i18n;

	function byId( id ) {
		return document.getElementById( 'devorba-import-' + id );
	}

	var el = {
		checks: byId( 'checks' ),
		analyze: byId( 'analyze' ),
		analysis: byId( 'analysis' ),
		analysisNote: byId( 'analysis-note' ),
		progressTitle: byId( 'progress-title' ),
		backup: byId( 'backup' ),
		confirm: byId( 'confirm' ),
		maintenance: byId( 'maintenance' ),
		compare: byId( 'compare' ),
		start: byId( 'start' ),
		hint: byId( 'start-hint' ),
		progress: byId( 'progress' ),
		status: byId( 'status' ),
		error: byId( 'error' ),
		bars: byId( 'bars' ),
		log: byId( 'log' ),
		cont: byId( 'continue' ),
		retry: byId( 'retry' ),
		cancel: byId( 'cancel' ),
		done: byId( 'done' )
	};
	var stepsBox = root.querySelector( '.devorba-import-steps' );
	var reset = !! stepsBox && '1' === stepsBox.getAttribute( 'data-reset' );

	var analyzed = false;
	var blocking = true;
	var running = false;
	var stopping = false;
	var lockedRetries = 0;
	var MAX_LOCKED_RETRIES = 20;

	/* ------------------------------------------------------------ helpers */

	function show( node, visible ) {
		if ( node ) {
			node.hidden = ! visible;
		}
	}

	function clear( node ) {
		while ( node && node.firstChild ) {
			node.removeChild( node.firstChild );
		}
	}

	function make( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( undefined !== text && null !== text ) {
			node.textContent = String( text );
		}
		return node;
	}

	function format( template, values ) {
		return String( template ).replace( /%(\d)\$s/g, function ( match, n ) {
			var value = values[ parseInt( n, 10 ) - 1 ];
			return undefined === value ? match : String( value );
		} );
	}

	function num( n ) {
		var value = Number( n ) || 0;
		return value.toLocaleString ? value.toLocaleString() : String( value );
	}

	function setStatus( text ) {
		if ( el.status ) {
			el.status.textContent = text || '';
		}
	}

	function setError( text ) {
		if ( ! el.error ) {
			return;
		}
		clear( el.error );
		if ( text ) {
			el.error.appendChild( make( 'p', '', text ) );
		}
		show( el.error, !! text );
	}

	function errorMessage( err, fallback ) {
		if ( err && ( 'invalid_json' === err.code || 'fetch_error' === err.code ) ) {
			return t.noAnswer;
		}
		return err && err.message ? String( err.message ) : fallback;
	}

	/**
	 * REST call through wp.apiFetch (a dependency of this script: it adds the wp_rest nonce).
	 * Resolves with the JSON body, rejects with { code, message, data }.
	 */
	function request( route, data ) {
		var options = { path: cfg.path + route, method: undefined === data ? 'GET' : 'POST' };
		if ( undefined !== data ) {
			options.data = data;
		}
		return window.wp.apiFetch( options );
	}

	/**
	 * Move the focus to the progress heading (the controls the user was on may be hidden now).
	 */
	function focusProgress() {
		if ( el.progressTitle ) {
			el.progressTitle.focus();
		}
	}

	function leaveWarning( event ) {
		event.preventDefault();
		event.returnValue = t.leave;
		return t.leave;
	}

	function setRunning( on ) {
		running = on;
		[ el.analyze, el.start, el.cont, el.retry ].forEach( function ( button ) {
			if ( button ) {
				button.disabled = on;
			}
		} );
		if ( on ) {
			window.addEventListener( 'beforeunload', leaveWarning );
		} else {
			window.removeEventListener( 'beforeunload', leaveWarning );
		}
		if ( el.progress ) {
			el.progress.setAttribute( 'aria-busy', on ? 'true' : 'false' );
		}
		updateStart();
	}

	/* ------------------------------------------------- checks and analysis */

	function renderChecks( rows ) {
		if ( ! el.checks ) {
			return;
		}
		var marks = { ok: '✓', fail: '✗', warning: '!' };
		var labels = { ok: t.passed, fail: t.blocks, warning: t.warning };
		clear( el.checks );
		rows.forEach( function ( row ) {
			var li = make( 'li', 'devorba-import-check is-' + row.status );
			var mark = make( 'span', 'devorba-import-mark', marks[ row.status ] || '' );
			mark.setAttribute( 'aria-hidden', 'true' );
			li.appendChild( mark );
			li.appendChild( document.createTextNode( ' ' ) );
			li.appendChild( make( 'span', 'screen-reader-text', ( labels[ row.status ] || '' ) + ': ' ) );
			li.appendChild( document.createTextNode( row.message ) );
			if ( row.details && row.details.length ) {
				var list = make( 'ul', 'devorba-import-details' );
				row.details.forEach( function ( line ) {
					var item = make( 'li' );
					item.appendChild( make( 'code', '', line ) );
					list.appendChild( item );
				} );
				li.appendChild( list );
			}
			el.checks.appendChild( li );
		} );
	}

	/**
	 * The short note announced to screen readers (the table itself is not a live region).
	 */
	function setAnalysisNote( text, isError ) {
		if ( el.analysisNote ) {
			el.analysisNote.textContent = text || '';
			el.analysisNote.className = 'devorba-import-note' + ( isError ? ' is-error' : '' );
		}
	}

	function renderAnalysis( rows ) {
		if ( ! el.analysis ) {
			return;
		}
		clear( el.analysis );
		var table = make( 'table', 'widefat striped devorba-import-table' );
		var head = make( 'thead' );
		var headRow = make( 'tr' );
		[ t.section, t.item, t.value ].forEach( function ( label ) {
			var th = make( 'th', '', label );
			th.setAttribute( 'scope', 'col' );
			headRow.appendChild( th );
		} );
		head.appendChild( headRow );
		table.appendChild( head );
		var body = make( 'tbody' );
		rows.forEach( function ( row ) {
			var tr = make( 'tr' );
			tr.appendChild( make( 'td', '', row.section ) );
			var item = make( 'td', '', row.item );
			var flags = cfg.flags || {};
			if ( row.lang && flags[ row.lang ] ) {
				// Decorative: the language code is in the text next to it.
				var flag = make( 'img', 'devorba-import-flag' );
				flag.src = flags[ row.lang ];
				flag.alt = '';
				flag.width = 16;
				flag.height = 12;
				item.insertBefore( flag, item.firstChild );
			}
			tr.appendChild( item );
			tr.appendChild( make( 'td', '', row.value ) );
			body.appendChild( tr );
		} );
		table.appendChild( body );
		el.analysis.appendChild( table );
	}

	/**
	 * Enable the start button only after the analysis, with no blocking check and both
	 * confirmations; say why it is disabled.
	 */
	function updateStart() {
		if ( ! el.start ) {
			return;
		}
		var reason = t.ready;
		if ( ! analyzed ) {
			reason = t.needAnalysis;
		} else if ( blocking ) {
			reason = t.blocked;
		} else if ( ! el.backup || ! el.backup.checked ) {
			reason = t.needBackup;
		} else if ( ! el.confirm || cfg.word !== el.confirm.value ) {
			reason = t.needWord;
		}
		el.start.disabled = running || reason !== t.ready;
		if ( el.hint ) {
			el.hint.textContent = reason;
		}
	}

	function analyze() {
		setRunning( true );
		clear( el.analysis );
		setAnalysisNote( t.analyzing, false );
		request( 'analysis', { reset: reset } ).then(
			function ( result ) {
				analyzed = true;
				blocking = !! result.blocking;
				renderChecks( result.checks || [] );
				renderAnalysis( result.analysis || [] );
				setAnalysisNote( blocking ? t.blocked : t.analyzed, blocking );
				setRunning( false );
			},
			function ( err ) {
				analyzed = false;
				clear( el.analysis );
				setAnalysisNote( errorMessage( err, t.failed ), true );
				setRunning( false );
			}
		);
	}

	/* --------------------------------------------------------------- start */

	/**
	 * Text of the optional URL list, checked against the limits (the server checks them again).
	 */
	function readCompare() {
		var file = el.compare && el.compare.files && el.compare.files[ 0 ];
		if ( ! file ) {
			return Promise.resolve( '' );
		}
		if ( file.size > cfg.maxBytes ) {
			return Promise.reject( { message: t.fileTooLarge } );
		}
		return new Promise( function ( resolve, reject ) {
			var reader = new window.FileReader();
			reader.onload = function () {
				var text = String( reader.result || '' );
				if ( text.replace( /[\r\n]+$/, '' ).split( /\r\n|\r|\n/ ).length > cfg.maxLines ) {
					reject( { message: t.fileTooLarge } );
					return;
				}
				resolve( text );
			};
			reader.onerror = function () {
				reject( { message: t.fileUnread } );
			};
			reader.readAsText( file );
		} );
	}

	function start() {
		setRunning( true );
		setError( '' );
		if ( el.hint ) {
			el.hint.textContent = t.starting;
		}
		readCompare()
			.then( function ( text ) {
				return request( 'start', {
					backup: !! ( el.backup && el.backup.checked ),
					confirm: el.confirm ? el.confirm.value : '',
					maintenance: !! ( el.maintenance && el.maintenance.checked ),
					reset: reset,
					compare_urls: text
				} );
			} )
			.then(
				function ( state ) {
					if ( el.confirm ) {
						el.confirm.value = '';
					}
					if ( el.hint ) {
						el.hint.textContent = '';
					}
					// The confirmations are spent: only the progress matters now.
					show( stepsBox, false );
					show( el.progress, true );
					renderState( state );
					setStatus( t.running );
					focusProgress();
					loop();
				},
				function ( err ) {
					if ( err && err.data && err.data.checks ) {
						blocking = true;
						renderChecks( err.data.checks );
					}
					if ( err && 'devorba_import_analysis' === err.code ) {
						analyzed = false;
					}
					setRunning( false );
					if ( el.hint ) {
						el.hint.textContent = errorMessage( err, t.failed );
					}
				}
			);
	}

	/* ------------------------------------------------------------ progress */

	function renderBars( steps ) {
		if ( ! el.bars ) {
			return;
		}
		steps.forEach( function ( step ) {
			var li = el.bars.querySelector( '[data-step="' + step.id + '"]' );
			if ( ! li ) {
				return;
			}
			li.className = 'devorba-import-bar is-' + step.status;
			var meter = li.querySelector( '[role="progressbar"]' );
			var fill = meter ? meter.querySelector( 'span' ) : null;
			if ( meter ) {
				meter.setAttribute( 'aria-valuemax', String( Math.max( 1, step.total ) ) );
				if ( step.total > 0 ) {
					meter.setAttribute( 'aria-valuenow', String( step.done ) );
				} else {
					meter.removeAttribute( 'aria-valuenow' );
				}
			}
			if ( fill ) {
				fill.style.width = ( step.total > 0 ? Math.floor( ( 100 * step.done ) / step.total ) : 0 ) + '%';
			}
			var count = li.querySelector( '.devorba-import-bar-count' );
			if ( count ) {
				count.textContent = step.total > 0 ? format( t.count, [ num( step.done ), num( step.total ) ] ) : ( 'current' === step.status ? t.working : '' );
			}
			var detail = li.querySelector( '.devorba-import-bar-detail' );
			if ( detail ) {
				detail.textContent = step.detail || '';
			}
		} );
	}

	function renderLog( lines ) {
		if ( ! el.log ) {
			return;
		}
		clear( el.log );
		( lines || [] ).forEach( function ( line ) {
			el.log.appendChild( make( 'li', '', line ) );
		} );
	}

	function renderState( state ) {
		if ( ! state ) {
			return;
		}
		renderBars( state.steps || [] );
		renderLog( state.log );
		show( el.cont, state.in_progress && ! running );
		show( el.cancel, state.in_progress );
		if ( ! running ) {
			setStatus( state.message );
		}
	}

	function finish( state ) {
		setRunning( false );
		show( el.cont, false );
		show( el.retry, false );
		show( el.cancel, false );
		var report = state.report;
		setStatus( report ? ( report.ok ? t.finishedOk : t.finishedBad ) : t.finished );
		if ( el.done && report ) {
			clear( el.done );
			var link = make( 'a', 'button button-primary', t.download );
			link.href = report.download;
			var p = make( 'p' );
			p.appendChild( link );
			el.done.appendChild( p );
			el.done.appendChild( make( 'pre', 'devorba-import-report', report.text ) );
			show( el.done, true );
		}
		focusProgress();
	}

	function fail( err ) {
		setRunning( false );
		if ( err && err.data && err.data.state ) {
			renderState( err.data.state );
		}
		setStatus( t.failed );
		setError( errorMessage( err, t.failed ) );
		show( el.cont, false );
		show( el.retry, true );
		show( el.cancel, true );
		if ( el.cancel ) {
			el.cancel.disabled = false;
		}
		if ( el.retry ) {
			el.retry.focus();
		}
	}

	/**
	 * One batch after the other, with a short pause, until done, an error or a cancel request.
	 */
	function loop() {
		if ( stopping ) {
			cancelNow();
			return;
		}
		request( 'batch', {} ).then(
			function ( state ) {
				lockedRetries = 0;
				renderState( state );
				if ( state.done ) {
					finish( state );
					return;
				}
				setStatus( t.running );
				window.setTimeout( loop, cfg.delay );
			},
			function ( err ) {
				if ( err && 'devorba_import_locked' === err.code && lockedRetries < MAX_LOCKED_RETRIES && ! stopping ) {
					lockedRetries++;
					setStatus( t.locked );
					window.setTimeout( loop, 3000 );
					return;
				}
				if ( stopping ) {
					cancelNow();
					return;
				}
				fail( err );
			}
		);
	}

	function resume() {
		setError( '' );
		show( el.retry, false );
		show( el.cont, false );
		show( el.progress, true );
		setRunning( true );
		setStatus( t.running );
		lockedRetries = 0;
		loop();
	}

	function cancelNow() {
		setStatus( t.cancelling );
		request( 'cancel', {} ).then(
			function () {
				stopping = false;
				setRunning( false );
				window.location.href = cfg.pageUrl;
			},
			function ( err ) {
				stopping = false;
				fail( err );
			}
		);
	}

	function askCancel() {
		if ( ! window.confirm( t.cancelConfirm ) ) {
			return;
		}
		if ( el.cancel ) {
			el.cancel.disabled = true;
		}
		if ( running ) {
			// The batch in flight finishes first; the loop then cancels.
			stopping = true;
			setStatus( t.cancelling );
			return;
		}
		setRunning( true );
		cancelNow();
	}

	/* ------------------------------------------------------ WPML data cleanup */

	var cl = {
		box: byId( 'cleanup' ),
		preview: byId( 'cleanup-preview' ),
		note: byId( 'cleanup-note' ),
		list: byId( 'cleanup-list' ),
		backup: byId( 'cleanup-backup' ),
		confirm: byId( 'cleanup-confirm' ),
		run: byId( 'cleanup-run' ),
		hint: byId( 'cleanup-hint' )
	};
	var clListed = false;
	var clBlocked = true;
	var clBusy = false;

	/**
	 * The typed word in Unicode NFC (S + combining comma below becomes Ș), as the server compares it.
	 */
	function clWord() {
		var value = cl.confirm ? String( cl.confirm.value ) : '';
		return value.normalize ? value.normalize( 'NFC' ) : value;
	}

	function clNote( text, isError ) {
		if ( cl.note ) {
			cl.note.textContent = text || '';
			cl.note.className = 'devorba-import-note' + ( isError ? ' is-error' : '' );
		}
	}

	/**
	 * Enable the delete button only after the list, with nothing blocking, the backup box and the
	 * word (the server checks all of it again); say why it is disabled.
	 */
	function clUpdate() {
		if ( ! cl.run ) {
			return;
		}
		var words = cfg.cleanupWords || [ cfg.cleanupWord ];
		var reason = t.clReady;
		if ( ! clListed ) {
			reason = t.clNeedPreview;
		} else if ( clBlocked ) {
			reason = t.clBlocked;
		} else if ( ! cl.backup || ! cl.backup.checked ) {
			reason = t.clNeedBackup;
		} else if ( ! cl.confirm || -1 === words.indexOf( clWord() ) ) {
			reason = t.clNeedWord;
		}
		cl.run.disabled = clBusy || reason !== t.clReady;
		if ( cl.hint ) {
			cl.hint.textContent = reason;
		}
	}

	function clRenderList( rows ) {
		clear( cl.list );
		if ( ! rows.length ) {
			return;
		}
		var table = make( 'table', 'widefat striped devorba-import-table' );
		var head = make( 'thead' );
		var headRow = make( 'tr' );
		[ t.section, t.item, t.value ].forEach( function ( label ) {
			var th = make( 'th', '', label );
			th.setAttribute( 'scope', 'col' );
			headRow.appendChild( th );
		} );
		head.appendChild( headRow );
		table.appendChild( head );
		var body = make( 'tbody' );
		rows.forEach( function ( row ) {
			var tr = make( 'tr' );
			tr.appendChild( make( 'td', '', row.section ) );
			tr.appendChild( make( 'td', '', row.item ) );
			tr.appendChild( make( 'td', '', row.value ) );
			body.appendChild( tr );
		} );
		table.appendChild( body );
		cl.list.appendChild( table );
	}

	function clSetBusy( on ) {
		clBusy = on;
		if ( cl.preview ) {
			cl.preview.disabled = on;
		}
		if ( cl.box ) {
			cl.box.setAttribute( 'aria-busy', on ? 'true' : 'false' );
		}
		clUpdate();
	}

	function clShowList() {
		clListed = false;
		clSetBusy( true );
		clear( cl.list );
		clNote( t.clLoading, false );
		request( 'cleanup-preview', {} ).then(
			function ( result ) {
				var blockers = result.blockers || [];
				clListed = ! result.empty;
				clBlocked = !! blockers.length;
				clRenderList( result.rows || [] );
				if ( result.empty ) {
					clNote( t.clEmpty, false );
				} else if ( clBlocked ) {
					clNote( t.clBlocked + ' ' + blockers.map( function ( b ) {
						return b.message;
					} ).join( ' ' ), true );
				} else {
					clNote( t.clListed, false );
				}
				clSetBusy( false );
			},
			function ( err ) {
				clNote( errorMessage( err, t.clFailed ), true );
				clSetBusy( false );
			}
		);
	}

	function clDelete() {
		clUpdate();
		if ( cl.run.disabled || ! window.confirm( t.clAsk ) ) {
			return;
		}
		clSetBusy( true );
		clNote( t.clDeleting, false );
		request( 'cleanup', { backup: !! cl.backup.checked, confirm: clWord() } ).then(
			function () {
				clear( cl.box );
				var done = make( 'p', 'devorba-import-cleanup-done', t.clDone );
				done.setAttribute( 'tabindex', '-1' );
				done.setAttribute( 'role', 'status' );
				cl.box.appendChild( done );
				done.focus();
			},
			function ( err ) {
				clListed = false;
				clNote( errorMessage( err, t.clFailed ), true );
				clSetBusy( false );
			}
		);
	}

	if ( cl.preview ) {
		cl.preview.addEventListener( 'click', clShowList );
	}
	if ( cl.backup ) {
		cl.backup.addEventListener( 'change', clUpdate );
	}
	if ( cl.confirm ) {
		cl.confirm.addEventListener( 'input', clUpdate );
	}
	if ( cl.run ) {
		cl.run.addEventListener( 'click', clDelete );
	}
	clUpdate();

	/* --------------------------------------------------------------- wiring */

	if ( el.analyze ) {
		el.analyze.addEventListener( 'click', analyze );
	}
	[ el.backup, el.maintenance ].forEach( function ( input ) {
		if ( input ) {
			input.addEventListener( 'change', updateStart );
		}
	} );
	if ( el.confirm ) {
		el.confirm.addEventListener( 'input', updateStart );
	}
	if ( el.start ) {
		el.start.addEventListener( 'click', function () {
			updateStart();
			if ( ! el.start.disabled ) {
				start();
			}
		} );
	}
	if ( el.cont ) {
		el.cont.addEventListener( 'click', resume );
	}
	if ( el.retry ) {
		el.retry.addEventListener( 'click', resume );
	}
	if ( el.cancel ) {
		el.cancel.addEventListener( 'click', askCancel );
	}

	if ( cfg.state ) {
		renderState( cfg.state );
	}
	updateStart();
}() );
