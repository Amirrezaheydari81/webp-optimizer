/**
 * WebP Optimizer dashboard.
 *
 * Drives the batch job through admin-ajax in small, time-budgeted steps. All server
 * data is rendered with textContent (never innerHTML for untrusted data).
 */
( function () {
	'use strict';

	var cfg = window.webpoAdmin;
	var root = document.querySelector( '.webpo-wrap' );
	if ( ! cfg || ! root ) {
		return;
	}

	var i18n = cfg.i18n;
	var state = {
		payload: cfg.initial,
		looping: false,
		errors: 0,
		poller: null,
		list: {
			status: 'pending',
			page: 1,
			pages: 1,
			total: 0,
			loading: false
		}
	};

	/* ---------- helpers ---------- */

	function fmt( str ) {
		var args = arguments;
		var seq = 0;
		return String( str ).replace( /%(?:(\d+)\$)?s/g, function ( match, position ) {
			seq++;
			var index = position ? parseInt( position, 10 ) : seq;
			return args[ index ] !== undefined ? args[ index ] : '';
		} );
	}

	function num( value ) {
		return Number( value || 0 ).toLocaleString();
	}

	function bytes( value ) {
		var units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
		var size = Math.max( 0, Number( value ) || 0 );
		var unit = 0;
		while ( size >= 1024 && unit < units.length - 1 ) {
			size /= 1024;
			unit++;
		}
		return ( unit === 0 ? size : size.toFixed( 1 ) ) + ' ' + units[ unit ];
	}

	function all( selector ) {
		return Array.prototype.slice.call( root.querySelectorAll( selector ) );
	}

	function setText( selector, text ) {
		all( selector ).forEach( function ( el ) {
			el.textContent = text;
		} );
	}

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text !== undefined && text !== null ) {
			node.textContent = String( text );
		}
		return node;
	}

	function notice( message, type ) {
		var box = root.querySelector( '.webpo-notice' );
		if ( ! box ) {
			return;
		}
		box.hidden = ! message;
		box.className = 'webpo-notice notice inline notice-' + ( type || 'info' );
		box.textContent = message || '';
	}

	function request( action, fields ) {
		var body = new FormData();
		body.append( 'action', 'webpo_' + action );
		body.append( 'nonce', cfg.nonce );
		if ( fields ) {
			Object.keys( fields ).forEach( function ( key ) {
				body.append( key, fields[ key ] );
			} );
		}

		return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
			return response.text().then( function ( text ) {
				var json = null;
				try {
					json = JSON.parse( text );
				} catch ( e ) {
					throw new Error( 'HTTP ' + response.status );
				}
				if ( ! json || ! json.success ) {
					throw new Error( json && json.data && json.data.message ? json.data.message : 'HTTP ' + response.status );
				}
				return json.data;
			} );
		} );
	}

	/* ---------- rendering ---------- */

	function render( payload ) {
		state.payload = payload;

		var stats = payload.stats;
		var job = payload.job;

		[ 'total', 'converted', 'pending', 'failed', 'skipped', 'excluded' ].forEach( function ( key ) {
			setText( '[data-stat="' + key + '"]', num( stats[ key ] ) );
		} );

		setText( '[data-stat="saved"]', bytes( Math.max( 0, stats.saved_bytes ) ) );
		setText( '[data-stat="original_size"]', bytes( Math.max( 0, stats.original_bytes ) ) );
		setText( '[data-stat="webp_size"]', bytes( Math.max( 0, stats.webp_bytes ) ) );
		setText(
			'[data-stat="saved_percent_label"]',
			stats.original_bytes ? '−' + stats.saved_percent + '%' : ''
		);
		setText(
			'[data-stat="saved_detail"]',
			stats.original_bytes
				? fmt( i18n.sizeCompareDetail, bytes( stats.original_bytes ), bytes( stats.webp_bytes ), bytes( Math.max( 0, stats.saved_bytes ) ), String( stats.saved_percent ) )
				: i18n.sizeCompareEmpty
		);
		all( '[data-size-bar]' ).forEach( function ( bar ) {
			var ratio = stats.original_bytes > 0 ? Math.min( 100, ( stats.webp_bytes / stats.original_bytes ) * 100 ) : 0;
			bar.style.width = ratio + '%';
		} );
		setText( '[data-stat="progress"]', stats.progress );

		all( '[data-progress-bar]' ).forEach( function ( bar ) {
			bar.style.width = Math.min( 100, stats.progress ) + '%';
		} );
		all( '[data-progress]' ).forEach( function ( bar ) {
			bar.setAttribute( 'aria-valuenow', String( stats.progress ) );
			bar.classList.toggle( 'is-active', !! job.active );
		} );

		all( '[data-job-state]' ).forEach( function ( badge ) {
			badge.textContent = i18n[ job.state ] || job.state;
			badge.className = 'webpo-badge is-' + job.state;
		} );

		var detail = num( stats.converted ) + ' / ' + num( stats.total );
		if ( job.state === 'scanning' && job.scan ) {
			detail = job.scan.phase === 'attachments'
				? fmt( i18n.scanPhaseAtt, num( job.scan.attachmentsDone ), num( job.scan.attachmentsTotal ) )
				: fmt( i18n.scanPhaseDirs, num( job.scan.dirIndex ), num( job.scan.dirsTotal ) );
			detail += ' · ' + fmt( i18n.filesFound, num( job.scan.filesFound ) );
		} else if ( job.state === 'verifying' && job.verify ) {
			detail = fmt( i18n.verifySummary, num( job.verify.checked ), num( job.verify.missing ) );
		} else if ( job.state === 'deleting' && job.purge ) {
			detail = fmt( i18n.deleteSummary, num( job.purge.checked ), num( job.purge.total ), num( job.purge.deleted ) );
		}
		setText( '[data-job-detail]', detail );

		var run = job.run || {};
		setText(
			'[data-job-run]',
			run.processed ? fmt( i18n.runSummary, num( run.processed ), num( run.converted ), num( run.failed ), num( run.skipped ) ) : ''
		);

		all( '[data-queue]' ).forEach( function ( node ) {
			node.hidden = ! payload.queue;
			node.textContent = payload.queue ? fmt( i18n.queue, num( payload.queue ) ) : '';
		} );

		setText( '[data-last-scan]', fmt( i18n.lastScan, job.scannedAt ? new Date( job.scannedAt * 1000 ).toLocaleString() : i18n.never ) );

		var paused = job.state === 'paused';
		toggle( 'start', ! job.active && ! paused );
		toggle( 'pause', job.active );
		toggle( 'resume', paused );
		toggle( 'stop', job.active || paused );
		toggle( 'scan', ! job.active && ! paused );
		toggle( 'retry', ! job.active && stats.failed > 0 );
		toggle( 'regenerate', ! job.active && ! paused && stats.converted > 0 );
		toggle( 'delete_all', ! job.active && ! paused );

		schedulePoll();
	}

	function toggle( action, enabled ) {
		all( '[data-action="' + action + '"]' ).forEach( function ( button ) {
			button.disabled = ! enabled;
		} );
	}

	function renderDiagnostics( result ) {
		var box = root.querySelector( '[data-diagnostics]' );
		if ( ! box ) {
			return;
		}
		box.textContent = '';

		if ( result.time ) {
			box.appendChild( el( 'p', 'webpo-muted', new Date( result.time * 1000 ).toLocaleString() ) );
		}

		var table = el( 'table', 'widefat striped webpo-table' );
		var tbody = el( 'tbody' );
		var group = null;

		( result.checks || [] ).forEach( function ( check ) {
			if ( check.group !== group ) {
				group = check.group;
				var head = el( 'tr', 'webpo-group-row' );
				var th = el( 'th', '', group );
				th.colSpan = 3;
				head.appendChild( th );
				tbody.appendChild( head );
			}
			var row = el( 'tr' );
			var status = el( 'td', 'webpo-col-status' );
			status.appendChild( el( 'span', 'webpo-status is-' + check.status, i18n.statusLabels[ check.status ] || check.status ) );
			row.appendChild( status );
			row.appendChild( el( 'td', 'webpo-col-label', check.label ) );
			var value = el( 'td' );
			value.appendChild( el( 'div', '', check.value ) );
			if ( check.help ) {
				value.appendChild( el( 'pre', 'webpo-help', check.help ) );
			}
			row.appendChild( value );
			tbody.appendChild( row );
		} );

		table.appendChild( tbody );
		box.appendChild( table );
	}

	function renderTable( container, columns, rows, emptyText ) {
		var box = root.querySelector( container );
		if ( ! box ) {
			return;
		}
		box.textContent = '';
		if ( ! rows.length ) {
			box.appendChild( el( 'p', 'webpo-muted', emptyText ) );
			return;
		}
		var table = el( 'table', 'widefat striped webpo-table' );
		var thead = el( 'thead' );
		var headRow = el( 'tr' );
		columns.forEach( function ( column ) {
			headRow.appendChild( el( 'th', '', column.label ) );
		} );
		thead.appendChild( headRow );
		table.appendChild( thead );

		var tbody = el( 'tbody' );
		rows.forEach( function ( row ) {
			var tr = el( 'tr' );
			columns.forEach( function ( column ) {
				tr.appendChild( el( 'td', column.className || '', row[ column.key ] ) );
			} );
			tbody.appendChild( tr );
		} );
		table.appendChild( tbody );
		box.appendChild( table );
	}

	function loadFailures() {
		return request( 'failures' ).then( function ( data ) {
			renderTable( '[data-failures]', [
				{ key: 'file', label: i18n.columns.file, className: 'webpo-file' },
				{ key: 'attachment', label: i18n.columns.id },
				{ key: 'message', label: i18n.columns.reason },
				{ key: 'attempts', label: i18n.columns.attempts },
				{ key: 'updated', label: i18n.columns.updated }
			], data.failures, i18n.noFailures );
		} );
	}

	function loadLog( action ) {
		return request( action || 'log' ).then( function ( data ) {
			renderTable( '[data-log]', [
				{ key: 'time', label: i18n.columns.time },
				{ key: 'level', label: i18n.columns.level },
				{ key: 'message', label: i18n.columns.message },
				{ key: 'context', label: i18n.columns.details, className: 'webpo-file' }
			], data.entries, i18n.noLog );
		} );
	}

	/* ---------- file list browser ---------- */

	function statusLabel( status ) {
		return ( i18n.listStatuses && i18n.listStatuses[ status ] ) || status;
	}

	function setListTab( status ) {
		state.list.status = status;
		all( '[data-list-tab]' ).forEach( function ( tab ) {
			var active = tab.getAttribute( 'data-list-tab' ) === status;
			tab.classList.toggle( 'is-active', active );
			tab.setAttribute( 'aria-selected', active ? 'true' : 'false' );
		} );
		all( '[data-list-status]' ).forEach( function ( card ) {
			card.classList.toggle( 'is-active', card.getAttribute( 'data-list-status' ) === status );
		} );
	}

	function updateListMeta() {
		var summary = root.querySelector( '[data-list-summary]' );
		var pager = root.querySelector( '[data-list-pager]' );
		var pageLabel = root.querySelector( '[data-list-page-label]' );
		var prev = root.querySelector( '[data-list-page="prev"]' );
		var next = root.querySelector( '[data-list-page="next"]' );

		if ( summary ) {
			summary.textContent = state.list.loading
				? i18n.listLoading
				: fmt( i18n.listSummary, statusLabel( state.list.status ), num( state.list.total ) );
		}
		if ( pager ) {
			pager.hidden = state.list.pages <= 1 && ! state.list.loading;
		}
		if ( pageLabel ) {
			pageLabel.textContent = fmt( i18n.listPage, num( state.list.page ), num( state.list.pages ) );
		}
		if ( prev ) {
			prev.disabled = state.list.loading || state.list.page <= 1;
		}
		if ( next ) {
			next.disabled = state.list.loading || state.list.page >= state.list.pages;
		}
	}

	function renderFileList( data ) {
		var box = root.querySelector( '[data-list-body]' );
		if ( ! box ) {
			return;
		}

		state.list.status = data.status;
		state.list.page = data.page;
		state.list.pages = data.pages;
		state.list.total = data.total;
		setListTab( data.status );
		updateListMeta();

		box.textContent = '';
		if ( ! data.rows.length ) {
			box.appendChild( el( 'p', 'webpo-list-empty', i18n.listEmpty ) );
			return;
		}

		var showReason = data.status === 'failed' || data.status === 'skipped' || data.status === 'excluded';
		var showSizes = data.status === 'converted';

		var table = el( 'table', 'widefat striped webpo-table' );
		var thead = el( 'thead' );
		var headRow = el( 'tr' );
		headRow.appendChild( el( 'th', '', i18n.columns.file ) );
		headRow.appendChild( el( 'th', '', i18n.columns.size ) );
		headRow.appendChild( el( 'th', '', i18n.columns.id ) );
		if ( showSizes ) {
			headRow.appendChild( el( 'th', '', i18n.columns.original ) );
			headRow.appendChild( el( 'th', '', i18n.columns.webp ) );
		}
		if ( showReason ) {
			headRow.appendChild( el( 'th', '', i18n.columns.reason ) );
		}
		if ( data.status === 'failed' ) {
			headRow.appendChild( el( 'th', '', i18n.columns.attempts ) );
		}
		headRow.appendChild( el( 'th', '', i18n.columns.updated ) );
		thead.appendChild( headRow );
		table.appendChild( thead );

		var tbody = el( 'tbody' );
		data.rows.forEach( function ( row ) {
			var tr = el( 'tr' );
			tr.appendChild( el( 'td', 'webpo-file', row.file ) );
			tr.appendChild( el( 'td', '', row.size || '—' ) );

			var idCell = el( 'td' );
			if ( row.attachment && row.editUrl ) {
				var link = el( 'a', 'webpo-edit-link', String( row.attachment ) );
				link.href = row.editUrl;
				link.target = '_blank';
				link.rel = 'noopener noreferrer';
				idCell.appendChild( link );
			} else {
				idCell.textContent = row.attachment ? String( row.attachment ) : '—';
			}
			tr.appendChild( idCell );

			if ( showSizes ) {
				tr.appendChild( el( 'td', '', bytes( row.original ) ) );
				tr.appendChild( el( 'td', '', bytes( row.webp ) ) );
			}
			if ( showReason ) {
				tr.appendChild( el( 'td', '', row.message || '—' ) );
			}
			if ( data.status === 'failed' ) {
				tr.appendChild( el( 'td', '', String( row.attempts || 0 ) ) );
			}
			tr.appendChild( el( 'td', '', row.updated || '' ) );
			tbody.appendChild( tr );
		} );
		table.appendChild( tbody );
		box.appendChild( table );
	}

	function loadFileList( status, page ) {
		var browser = root.querySelector( '[data-file-browser]' );
		if ( ! browser ) {
			return Promise.resolve();
		}

		status = status || state.list.status;
		page = page || 1;
		state.list.loading = true;
		setListTab( status );
		updateListMeta();

		var box = root.querySelector( '[data-list-body]' );
		if ( box ) {
			box.textContent = '';
			box.appendChild( el( 'p', 'webpo-muted', i18n.listLoading ) );
		}

		return request( 'list_files', { status: status, page: String( page ), per_page: '50' } ).then( function ( data ) {
			state.list.loading = false;
			renderFileList( data );
		} ).catch( function ( error ) {
			state.list.loading = false;
			updateListMeta();
			if ( box ) {
				box.textContent = '';
				box.appendChild( el( 'p', 'webpo-list-empty', error.message ) );
			}
			throw error;
		} );
	}

	function scrollToBrowser() {
		var browser = root.querySelector( '[data-file-browser]' );
		if ( browser && browser.scrollIntoView ) {
			browser.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		}
	}

	/* ---------- job loop ---------- */

	function loop() {
		if ( state.looping ) {
			return;
		}
		state.looping = true;
		state.errors = 0;
		tick();
	}

	function tick() {
		if ( ! state.payload.job.active ) {
			state.looping = false;
			if ( root.querySelector( '[data-failures]' ) ) {
				loadFailures();
				loadLog();
			}
			if ( root.querySelector( '[data-file-browser]' ) ) {
				loadFileList( state.list.status, state.list.page ).catch( function () {} );
			}
			return;
		}

		request( 'run' ).then( function ( payload ) {
			state.errors = 0;
			render( payload );
			if ( payload.busy ) {
				notice( i18n.busy, 'info' );
				window.setTimeout( tick, 3000 );
			} else {
				notice( '' );
				window.setTimeout( tick, 250 );
			}
		} ).catch( function ( error ) {
			state.errors++;
			if ( state.errors >= 5 ) {
				state.looping = false;
				notice( i18n.stoppedOnErrors + ' (' + error.message + ')', 'error' );
				request( 'pause' ).then( render ).catch( function () {} );
				return;
			}
			notice( i18n.networkError + ' (' + error.message + ')', 'warning' );
			window.setTimeout( tick, 2000 * state.errors );
		} );
	}

	/* Refresh statistics while uploads are being converted in the background. */
	function schedulePoll() {
		window.clearTimeout( state.poller );
		if ( state.payload.queue && ! state.payload.job.active ) {
			state.poller = window.setTimeout( function () {
				request( 'status' ).then( render ).catch( function () {} );
			}, 15000 );
		}
	}

	/* ---------- actions ---------- */

	root.addEventListener( 'click', function ( event ) {
		var listStatus = event.target.closest( '[data-list-status]' );
		if ( listStatus ) {
			event.preventDefault();
			scrollToBrowser();
			loadFileList( listStatus.getAttribute( 'data-list-status' ), 1 ).catch( function ( error ) {
				notice( error.message, 'error' );
			} );
			return;
		}

		var listTab = event.target.closest( '[data-list-tab]' );
		if ( listTab ) {
			event.preventDefault();
			loadFileList( listTab.getAttribute( 'data-list-tab' ), 1 ).catch( function ( error ) {
				notice( error.message, 'error' );
			} );
			return;
		}

		if ( event.target.closest( '[data-list-refresh]' ) ) {
			event.preventDefault();
			loadFileList( state.list.status, state.list.page ).catch( function ( error ) {
				notice( error.message, 'error' );
			} );
			return;
		}

		var pageBtn = event.target.closest( '[data-list-page]' );
		if ( pageBtn && ! pageBtn.disabled ) {
			event.preventDefault();
			var dir = pageBtn.getAttribute( 'data-list-page' );
			var nextPage = dir === 'prev' ? state.list.page - 1 : state.list.page + 1;
			loadFileList( state.list.status, nextPage ).catch( function ( error ) {
				notice( error.message, 'error' );
			} );
			return;
		}

		var button = event.target.closest( '[data-action]' );
		if ( ! button || button.disabled ) {
			return;
		}
		event.preventDefault();

		var action = button.getAttribute( 'data-action' );
		if ( action === 'stop' && ! window.confirm( i18n.confirmStop ) ) {
			return;
		}
		if ( action === 'delete_all' && ! window.confirm( i18n.confirmDelete ) ) {
			return;
		}

		button.disabled = true;
		var done = function () {
			button.disabled = false;
			render( state.payload );
		};

		if ( action === 'diagnostics' ) {
			var box = root.querySelector( '[data-diagnostics]' );
			box.textContent = '';
			box.appendChild( el( 'p', 'webpo-muted', i18n.running ) );
			request( 'diagnostics' ).then( renderDiagnostics ).catch( function ( error ) {
				notice( error.message, 'error' );
			} ).then( done );
			return;
		}
		if ( action === 'failures' ) {
			loadFailures().catch( function ( error ) {
				notice( error.message, 'error' );
			} ).then( done );
			return;
		}
		if ( action === 'log' || action === 'clear_log' ) {
			loadLog( action ).catch( function ( error ) {
				notice( error.message, 'error' );
			} ).then( done );
			return;
		}

		request( action ).then( function ( payload ) {
			render( payload );
			notice( payload.notice || '', 'success' );
			if ( payload.job.active ) {
				loop();
			}
		} ).catch( function ( error ) {
			notice( error.message, 'error' );
		} ).then( done );
	} );

	/* ---------- init ---------- */

	render( state.payload );

	var initialDiagnostics = root.querySelector( '[data-diagnostics-initial]' );
	if ( initialDiagnostics ) {
		try {
			renderDiagnostics( JSON.parse( initialDiagnostics.textContent ) );
		} catch ( e ) {}
	}

	if ( root.querySelector( '[data-failures]' ) ) {
		loadFailures().catch( function () {} );
		loadLog().catch( function () {} );
	}

	if ( root.querySelector( '[data-file-browser]' ) ) {
		loadFileList( 'pending', 1 ).catch( function () {} );
	}

	/* Resume a running job after a reload or interruption. */
	if ( state.payload.job.active ) {
		loop();
	}
}() );
