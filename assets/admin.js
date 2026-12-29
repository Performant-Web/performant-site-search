/* Settings → Site Search: the buttons, the header refresh and "Test a search" (SPEC §8 F6). */
( function () {
	var api = window.wp.apiFetch;
	var base = '/performant-search/v1';
	var timer = null;
	var lastSaid = '';
	var live = document.querySelector( '[data-perfsearch-live]' );

	function el( tag, text, parent ) {
		var node = document.createElement( tag );
		if ( text !== undefined ) {
			node.textContent = text;
		}
		if ( parent ) {
			parent.appendChild( node );
		}
		return node;
	}

	function say( text ) {
		if ( live && text !== lastSaid ) {
			lastSaid = text;
			live.textContent = text;
		}
	}

	function fail( error ) {
		var message = ( error && error.message ) || 'The request failed.';
		var notice = document.querySelector( '[data-perfsearch-notice] p' );
		if ( notice ) {
			notice.textContent = message;
		}
		say( message );
	}

	function setCount( key, value ) {
		var cell = document.querySelector( '[data-perfsearch-count="' + key + '"]' );
		if ( cell && value !== null && value !== undefined ) {
			cell.textContent = Number( value ).toLocaleString();
		}
	}

	function drawHeader( line ) {
		var notice = document.querySelector( '[data-perfsearch-notice]' );
		if ( ! notice || ! line ) {
			return;
		}
		var colours = { red: 'notice-error', amber: 'notice-warning', green: 'notice-success' };
		notice.className = 'notice inline ' + ( colours[ line.colour ] || 'notice-warning' );
		notice.setAttribute( 'data-perfsearch-notice', line.code );
		notice.textContent = '';
		el( 'p', line.text, notice );
		var labels = { build: 'Build index', update: 'Update now', cancel: 'Cancel' };
		document.querySelectorAll( '[data-perfsearch-buttons] [data-perfsearch-action]' ).forEach( function ( b ) {
			labels[ b.getAttribute( 'data-perfsearch-action' ) ] = b.textContent;
		} );
		if ( line.actions && line.actions.length ) {
			var p = el( 'p', undefined, notice );
			line.actions.forEach( function ( action ) {
				var b = el( 'button', labels[ action ] || action, p );
				b.type = 'button';
				b.className = 'button';
				b.setAttribute( 'data-perfsearch-action', action );
				p.appendChild( document.createTextNode( ' ' ) );
			} );
		}
		say( line.text );
	}

	function draw( data, building ) {
		drawHeader( data.header );
		setCount( 'docs', data.docs );
		setCount( 'terms', data.terms );
		if ( data.queue ) {
			setCount( 'queue', data.queue.count );
		}
		var cancel = document.querySelector( '[data-perfsearch-buttons] [data-perfsearch-action="cancel"]' );
		if ( cancel ) {
			cancel.hidden = ! building;
		}
	}

	function isBusy( data ) {
		return data.index === 'building' || data.job === 'index' || data.job === 'build';
	}

	function poll() {
		timer = null;
		api( { path: base + '/status' } ).then( function ( data ) {
			draw( data, data.index === 'building' );
			schedule( data );
		}, fail );
	}

	function schedule( data ) {
		if ( isBusy( data ) && ! timer ) {
			timer = window.setTimeout( poll, 5000 );
		}
	}

	var routes = { build: [ 'POST', '/build' ], update: [ 'POST', '/update' ], cancel: [ 'POST', '/jobs/cancel' ] };

	function copyDiagnostics() {
		var area = document.getElementById( 'perfsearch-diagnostics' );
		if ( ! area ) {
			return;
		}
		area.select();
		var done = function () {
			say( 'Diagnostics copied.' );
		};
		var refused = function () {
			say( 'Select the text and copy it.' );
		};
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( area.value ).then( done, refused );
		} else {
			refused();
		}
	}

	function clearLog( button ) {
		if ( ! window.confirm( 'Delete all search counts? This can\'t be undone.' ) ) {
			return;
		}
		button.disabled = true;
		api( { path: base + '/log/clear', method: 'POST' } ).then( function () {
			window.location.reload();
		}, function ( error ) {
			fail( error );
			button.disabled = false;
		} );
	}

	function act( button ) {
		if ( button.getAttribute( 'data-perfsearch-action' ) === 'copy-diagnostics' ) {
			copyDiagnostics();
			return;
		}
		if ( button.getAttribute( 'data-perfsearch-action' ) === 'clear-log' ) {
			clearLog( button );
			return;
		}
		var route = routes[ button.getAttribute( 'data-perfsearch-action' ) ];
		if ( ! route ) {
			return;
		}
		button.disabled = true;
		api( { path: base + route[ 1 ], method: route[ 0 ] } )
			.then( function () {
				return api( { path: base + '/status' } );
			} )
			.then( function ( data ) {
				draw( data, data.index === 'building' );
				schedule( data );
			} )
			.catch( fail )
			.then( function () {
				button.disabled = false;
			} );
	}

	var kinds = {
		whole: 'whole word',
		partial: 'partial word',
		swapped: 'swapped letters',
		typo1: 'one typo',
		typo2: 'two typos',
		synonym: 'synonym of',
	};

	function drawTest( data, out ) {
		out.textContent = '';
		el( 'p', 'Words used: ' + data.words.join( ', ' ), out );
		el( 'p', 'Required: ' + ( data.required.length ? data.required.join( ', ' ) : 'none' ), out );
		el( 'p', 'Left out: ' + ( data.excluded.length ? data.excluded.join( ', ' ) : 'none' ), out );
		el( 'p', 'Phrases: ' + ( data.phrases.length ? data.phrases.join( ', ' ) : 'none' ), out );
		if ( data.phrases_off ) {
			el( 'p', 'Phrase search is off.', out );
		} else if ( data.phrases.length ) {
			el( 'p', 'Phrases are checked by word pairs.', out );
		}
		el( 'p', 'Common words dropped: ' + ( data.dropped.length ? data.dropped.join( ', ' ) : 'none' ), out );
		Object.keys( data.matches ).forEach( function ( word ) {
			el( 'h4', word, out );
			var list = el( 'ul', undefined, out );
			list.style.listStyle = 'disc';
			list.style.marginLeft = '2em';
			data.matches[ word ].forEach( function ( m ) {
				el( 'li', m.term + ' — ' + ( m.kind === 'synonym' ? kinds.synonym + ' ' + word : kinds[ m.kind ] || m.kind ) + ' — in ' + m.doc_count + ' posts', list );
			} );
		} );
		el( 'p', 'Mode: ' + ( data.mode === 'any' ? 'any word' : 'all words' ), out );
		el( 'p', 'Total: ' + data.total, out );
		var table = el( 'table', undefined, out );
		table.className = 'widefat striped';
		var head = el( 'tr', undefined, el( 'thead', undefined, table ) );
		[ 'Title', 'Type', 'Score', 'Matched', 'Whole' ].forEach( function ( name ) {
			el( 'th', name, head );
		} );
		var body = el( 'tbody', undefined, table );
		data.rows.forEach( function ( row ) {
			var tr = el( 'tr', undefined, body );
			[ row.title, row.type, Number( row.score ).toFixed( 3 ), row.matched, row.whole ].forEach( function ( v ) {
				el( 'td', String( v ), tr );
			} );
		} );
	}

	function test( form ) {
		var out = form.querySelector( '[data-perfsearch-test-result]' );
		var q = form.querySelector( 'input[type="text"]' ).value;
		out.textContent = '';
		api( { path: base + '/test?q=' + encodeURIComponent( q ) } ).then(
			function ( data ) {
				drawTest( data, out );
			},
			function ( error ) {
				var message = ( error && error.message ) || 'The search failed.';
				el( 'p', message, out );
			}
		);
	}

	document.querySelectorAll( '[data-perfsearch-buttons], [data-perfsearch-actions], [data-perfsearch-test]' ).forEach( function ( node ) {
		node.hidden = false;
	} );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest && event.target.closest( '[data-perfsearch-action]' );
		if ( button && ! button.disabled ) {
			act( button );
		}
	} );

	var form = document.querySelector( '[data-perfsearch-test]' );
	if ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			test( form );
		} );
	}

	if ( live ) {
		lastSaid = live.textContent;
	}
	api( { path: base + '/status' } ).then( function ( data ) {
		draw( data, data.index === 'building' );
		schedule( data );
	}, fail );
}() );
