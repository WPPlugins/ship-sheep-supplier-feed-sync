/* Dropsheep: comportamentos dos ecrãs de administração (sem dependências). */
( function () {
	'use strict';

	var A = window.SHIP_SHEEP_ADMIN || {};
	var T = A.i18n || {};
	function __( s ) { return Object.prototype.hasOwnProperty.call( T, s ) ? T[ s ] : s; }

	function esc( s ) {
		return String( s == null ? '' : s ).replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' ).replace( /"/g, '&quot;' );
	}
	function $( sel, ctx ) { return ( ctx || document ).querySelector( sel ); }
	function $$( sel, ctx ) { return Array.prototype.slice.call( ( ctx || document ).querySelectorAll( sel ) ); }
	function short( v, n ) {
		if ( v == null ) return '';
		if ( typeof v === 'object' ) v = JSON.stringify( v );
		v = String( v );
		return v.length > n ? v.slice( 0, n ) + '…' : v;
	}

	/* ------------------------------------------------------------ */
	/* Comuns                                                        */
	/* ------------------------------------------------------------ */

	// Formulários com confirmação.
	document.addEventListener( 'submit', function ( e ) {
		var f = e.target;
		if ( f && f.dataset && f.dataset.confirm && ! window.confirm( f.dataset.confirm ) ) {
			e.preventDefault();
		}
	}, true );

	// Recarregar a página enquanto há trabalho a decorrer (registo).
	var reload = $( '[data-dropsheep-reload]' );
	if ( reload ) {
		setTimeout( function () { location.reload(); }, parseInt( reload.dataset.dropsheepReload, 10 ) || 8000 );
	}

	// Assistente: escolher um fornecedor pré-configurado preenche o nome (se ainda não foi escrito).
	( function () {
		var name = $( 'input[name="w[name]"]' );
		var radios = $$( 'input[name="w[preset]"]' );
		if ( ! name || ! radios.length ) return;
		var auto = name.value === '' ? '' : null;
		radios.forEach( function ( r ) {
			r.addEventListener( 'change', function () {
				if ( auto === null && name.value !== '' ) return;
				name.value = auto = r.dataset.name || '';
			} );
		} );
		name.addEventListener( 'input', function () { auto = name.value === '' ? '' : null; } );
	} )();

	// Assistente: mostrar só os campos da autenticação escolhida.
	( function () {
		var sel = $( '.dropsheep-wizard select.dropsheep-auth' );
		if ( ! sel ) return;
		function sync() {
			$$( '.dropsheep-auth-f', sel.closest( 'td' ) ).forEach( function ( d ) {
				d.hidden = ( ' ' + d.dataset.show + ' ' ).indexOf( ' ' + sel.value + ' ' ) < 0;
			} );
		}
		sync();
		sel.addEventListener( 'change', sync );
	} )();

	/* ------------------------------------------------------------ */
	/* Preços: regras por categoria                                  */
	/* ------------------------------------------------------------ */
	( function () {
		var body = document.getElementById( 'dropsheep-rules' );
		var add = document.getElementById( 'dropsheep-add-rule' );
		if ( ! body || ! add ) return;
		var tpl = body.querySelector( '.dropsheep-tpl' );
		add.addEventListener( 'click', function () {
			var r = tpl.cloneNode( true );
			r.classList.remove( 'dropsheep-tpl' );
			r.hidden = false;
			r.style.display = '';
			$$( 'select,input', r ).forEach( function ( el ) { el.disabled = false; } );
			body.insertBefore( r, tpl );
		} );
		body.addEventListener( 'click', function ( e ) {
			if ( e.target.classList.contains( 'dropsheep-del' ) ) e.target.closest( 'tr' ).remove();
		} );
	} )();

	/* ------------------------------------------------------------ */
	/* Categorias: mapeamento para a loja                            */
	/* ------------------------------------------------------------ */
	( function () {
		var dataEl = document.getElementById( 'dropsheep-cm-data' );
		var body = document.getElementById( 'dropsheep-cm-body' );
		if ( ! dataEl || ! body ) return;
		var D;
		try { D = JSON.parse( dataEl.textContent ); } catch ( err ) { return; }
		D.rows = D.rows || [];
		D.wc = D.wc || [];

		var wcPath = {};
		var opts = __( '<option value="">— Not mapped —</option><option value="0">Ignore (do not use)</option><option value="new">+ Create new category</option>' ) +
			D.wc.map( function ( c ) { wcPath[ c.id ] = c.path; return '<option value="' + esc( c.id ) + '">' + esc( c.path ) + '</option>'; } ).join( '' );
		var orig = function ( r ) { return r.map === null ? '' : String( r.map ); };

		body.innerHTML = D.rows.map( function ( r ) {
			var sug = r.sug !== null && String( r.sug ) !== orig( r ) ?
				'<a href="#" data-sug="' + esc( r.sug ) + '">' + esc( wcPath[ r.sug ] || r.sug ) + '</a><span class="dropsheep-cm-why">' + esc( r.why ) + '</span>' : '';
			return '<tr data-id="' + esc( r.id ) + '" class="' + ( r.depth === 1 ? 'is-root' : '' ) + '" data-q="' + esc( ( r.path + ' ' + r.pt ).toLowerCase() ) + '">' +
				'<td style="padding-left:' + ( 10 + ( r.depth - 1 ) * 18 ) + 'px">' + esc( r.name ) + ( r.pt ? ' <span class="pt">(' + esc( r.pt ) + ')</span>' : '' ) +
					( r.depth > 1 ? '<span class="path">' + esc( r.path ) + '</span>' : '' ) + '</td>' +
				'<td class="num">' + r.cnt + ( r.store ? ' / ' + r.store : '' ) + '</td>' +
				'<td><select name="dropsheep_map[' + esc( r.id ) + ']" aria-label="' + esc( __( 'Store category for ' ) + r.name ) + '">' + opts + '</select></td>' +
				'<td class="dropsheep-cm-sug">' + sug + '</td></tr>';
		} ).join( '' );

		var byId = {};
		D.rows.forEach( function ( r ) { byId[ r.id ] = r; } );
		var trs = $$( 'tr', body );
		trs.forEach( function ( tr ) { tr.querySelector( 'select' ).value = orig( byId[ tr.dataset.id ] ); } );

		var fSel = document.getElementById( 'dropsheep-cm-filter' );
		var q = document.getElementById( 'dropsheep-cm-q' );
		var info = $( '.dropsheep-cm-changes' );
		var applyBtn = document.getElementById( 'dropsheep-cm-apply' );
		var keep = document.getElementById( 'dropsheep-cm-f-keep' );
		var empty = $( '.dropsheep-cm-empty' );
		var saving = false;

		function refresh() {
			var f = fSel ? fSel.value : 'all', s = q ? q.value.trim().toLowerCase() : '', shown = 0, changed = 0, pending = 0;
			if ( keep ) keep.value = f;
			trs.forEach( function ( tr ) {
				var r = byId[ tr.dataset.id ], v = tr.querySelector( 'select' ).value, ch = v !== orig( r );
				tr.classList.toggle( 'is-changed', ch );
				if ( ch ) changed++;
				var unm = v === '';
				if ( unm && r.sug !== null ) pending++;
				var ok = f === 'all' || ( f === 'sug' && unm && r.sug !== null ) || ( f === 'unmapped' && unm ) || ( f === 'mapped' && ! unm ) || ( f === 'changed' && ch );
				if ( ok && s ) ok = tr.dataset.q.indexOf( s ) > -1;
				tr.hidden = ! ok;
				if ( ok ) shown++;
			} );
			if ( empty ) empty.hidden = shown > 0;
			if ( info ) info.textContent = changed ? changed + ( changed === 1 ? __( ' unsaved change' ) : __( ' unsaved changes' ) ) : '';
			if ( applyBtn ) {
				applyBtn.disabled = ! pending;
				applyBtn.textContent = __( 'Apply suggestions to unmapped categories' ) + ( pending ? ' (' + pending + ')' : '' );
			}
		}

		body.addEventListener( 'change', refresh );
		body.addEventListener( 'click', function ( e ) {
			var a = e.target.closest( 'a[data-sug]' );
			if ( ! a ) return;
			e.preventDefault();
			a.closest( 'tr' ).querySelector( 'select' ).value = a.dataset.sug;
			refresh();
		} );
		if ( applyBtn ) {
			applyBtn.addEventListener( 'click', function () {
				trs.forEach( function ( tr ) {
					var r = byId[ tr.dataset.id ], sel = tr.querySelector( 'select' );
					if ( sel.value === '' && r.sug !== null ) sel.value = String( r.sug );
				} );
				if ( fSel ) fSel.value = 'changed';
				refresh();
			} );
		}
		if ( fSel ) fSel.addEventListener( 'change', refresh );
		if ( q ) q.addEventListener( 'input', refresh );
		window.addEventListener( 'beforeunload', function ( e ) {
			if ( info && info.textContent && ! saving ) { e.preventDefault(); e.returnValue = ''; }
		} );
		var form = body.closest( 'form' );
		if ( form ) form.addEventListener( 'submit', function () { saving = true; } );
		refresh();
	} )();

	/* ------------------------------------------------------------ */
	/* Ficha do fornecedor                                           */
	/* ------------------------------------------------------------ */
	( function () {
		var form = document.getElementById( 'dropsheep-supplier-form' );
		if ( ! form ) return;

		// Separadores dos feeds.
		$$( '.dropsheep-subtabs a[data-feed]', form ).forEach( function ( a ) {
			a.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				$$( '.dropsheep-subtabs a', form ).forEach( function ( x ) { x.classList.toggle( 'active', x === a ); } );
				$$( '.dropsheep-feed', form ).forEach( function ( p ) { p.hidden = p.dataset.feed !== a.dataset.feed; } );
			} );
		} );

		// Campos que dependem do formato e da autenticação.
		function syncSource( sel ) {
			var panel = sel.closest( '.dropsheep-feed' );
			$$( 'tr.dropsheep-src', panel ).forEach( function ( tr ) { tr.hidden = tr.dataset.src !== sel.value; } );
		}
		function syncAuth( sel ) {
			var td = sel.closest( 'td' ) || sel.parentNode;
			$$( '.dropsheep-auth-f', td ).forEach( function ( d ) {
				d.hidden = ( ' ' + d.dataset.show + ' ' ).indexOf( ' ' + sel.value + ' ' ) < 0;
			} );
		}
		$$( 'select.dropsheep-source', form ).forEach( function ( s ) { syncSource( s ); s.addEventListener( 'change', function () { syncSource( s ); } ); } );
		$$( 'select.dropsheep-auth', form ).forEach( function ( s ) { syncAuth( s ); s.addEventListener( 'change', function () { syncAuth( s ); } ); } );

		// Tabela de IVA: mais uma linha.
		var taxAdd = document.getElementById( 'dropsheep-taxmap-add' );
		if ( taxAdd ) {
			taxAdd.addEventListener( 'click', function () {
				var tb = $( '#dropsheep-taxmap tbody' );
				var last = tb.lastElementChild;
				if ( ! last ) return;
				var r = last.cloneNode( true );
				$$( 'input', r ).forEach( function ( i ) { i.value = ''; } );
				tb.appendChild( r );
			} );
		}

		// Converte os campos s[a][b][] num objeto.
		function formObject() {
			var out = {};
			var fd = new FormData( form );
			fd.forEach( function ( value, name ) {
				if ( name.indexOf( 's[' ) !== 0 ) return;
				var keys = [];
				name.slice( 1 ).replace( /\[([^\]]*)\]/g, function ( m, k ) { keys.push( k ); return ''; } );
				var cur = out;
				for ( var i = 0; i < keys.length; i++ ) {
					var k = keys[ i ], last = i === keys.length - 1, nextArr = ! last && keys[ i + 1 ] === '';
					if ( k === '' ) {
						cur.push( value );
						return;
					}
					if ( last ) {
						cur[ k ] = value;
					} else {
						if ( cur[ k ] == null || typeof cur[ k ] !== 'object' ) cur[ k ] = nextArr ? [] : {};
						cur = cur[ k ];
					}
				}
			} );
			return out;
		}

		// Teste de ligação.
		$$( 'button.dropsheep-test', form ).forEach( function ( btn ) {
			var feed = btn.dataset.feed;
			var panel = btn.closest( '.dropsheep-feed' );
			var msg = $( '.dropsheep-test-msg', panel );
			var out = $( '.dropsheep-test-out', panel );
			var guessBtn = $( '.dropsheep-guess', panel );
			var list = document.getElementById( 'dropsheep-cols-' + feed );
			var last = null;

			function fillExamples() {
				if ( ! last ) return;
				var cols = last.columns || {};
				var m0 = ( last.mapped || [] ).filter( Boolean )[ 0 ] || {};
				$$( '.dropsheep-map tr[data-field]', panel ).forEach( function ( tr ) {
					var inp = $( 'input.dropsheep-map-in', tr );
					var td = $( 'td.dropsheep-ex', tr );
					var f = tr.dataset.field, v = inp ? inp.value.trim() : '';
					var ex = '';
					if ( v && Object.prototype.hasOwnProperty.call( cols, v ) ) ex = cols[ v ];
					else if ( m0[ f ] != null && m0[ f ] !== '' ) ex = m0[ f ];
					td.textContent = short( ex, 80 );
					td.title = typeof ex === 'object' ? JSON.stringify( ex ) : String( ex );
				} );
			}

			$$( 'input.dropsheep-map-in', panel ).forEach( function ( i ) { i.addEventListener( 'change', fillExamples ); } );

			if ( guessBtn ) {
				guessBtn.addEventListener( 'click', function () {
					if ( ! last || ! last.guess ) return;
					var n = 0;
					$$( '.dropsheep-map tr[data-field]', panel ).forEach( function ( tr ) {
						var inp = $( 'input.dropsheep-map-in', tr ), g = last.guess[ tr.dataset.field ];
						if ( inp && ! inp.value.trim() && g ) { inp.value = g; n++; }
					} );
					fillExamples();
					msg.textContent = n ? n + __( ' field(s) filled in. Check and save.' ) : __( 'There were no empty fields with a suggestion.' );
				} );
			}

			btn.addEventListener( 'click', function () {
				var obj = formObject();
				btn.disabled = true;
				msg.textContent = __( 'Downloading the feed…' );
				msg.className = 'dropsheep-test-msg';
				out.innerHTML = '';
				fetch( A.rest + 'suppliers/inspect', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': A.nonce },
					body: JSON.stringify( { supplier: parseInt( form.dataset.supplier, 10 ) || 0, feed: feed, config: obj.s || obj } )
				} ).then( function ( r ) {
					return r.json().then( function ( j ) { if ( ! r.ok ) throw new Error( j && j.message ? j.message : __( 'Error ' ) + r.status ); return j; } );
				} ).then( function ( d ) {
					last = d;
					var cols = d.columns || {};
					var names = Object.keys( cols );
					if ( list ) list.innerHTML = names.map( function ( c ) { return '<option value="' + esc( c ) + '">'; } ).join( '' );
					if ( d.item ) {
						var xi = form.querySelector( '[name="s[feeds][' + feed + '][xml_item]"]' );
						if ( xi && ! xi.value.trim() ) xi.value = d.item;
					}
					msg.textContent = __( 'Connection OK: ' ) + ( d.more ? __( 'more than ' ) : '' ) + d.count + __( ' record(s), ' ) + names.length + __( ' column(s)' ) + ( d.item ? __( ' (element “' ) + d.item + '»)' : '' ) + '.';
					msg.className = 'dropsheep-test-msg dropsheep-up';
					var hasGuess = d.guess && Object.keys( d.guess ).some( function ( k ) {
						var inp = panel.querySelector( 'tr[data-field="' + k + '"] input.dropsheep-map-in' );
						return inp && ! inp.value.trim();
					} );
					if ( guessBtn ) guessBtn.hidden = ! hasGuess;

					var html = __( '<details open><summary>Columns found</summary><table class="widefat striped dropsheep-mini"><thead><tr><th>Column / path</th><th>Example</th></tr></thead><tbody>' ) +
						names.map( function ( c ) { return '<tr><td><code>' + esc( c ) + '</code></td><td>' + esc( short( cols[ c ], 100 ) ) + '</td></tr>'; } ).join( '' ) +
						'</tbody></table></details>';
					var mapped = ( d.mapped || [] ).filter( Boolean );
					if ( mapped.length ) {
						var keys = [];
						mapped.forEach( function ( m ) { Object.keys( m ).forEach( function ( k ) { if ( keys.indexOf( k ) < 0 ) keys.push( k ); } ); } );
						html += __( '<details><summary>First records with the current mapping</summary><div class="dropsheep-scroll"><table class="widefat striped dropsheep-mini"><thead><tr>' ) +
							keys.map( function ( k ) { return '<th>' + esc( k ) + '</th>'; } ).join( '' ) + '</tr></thead><tbody>' +
							mapped.map( function ( m ) { return '<tr>' + keys.map( function ( k ) { return '<td>' + esc( short( m[ k ], 60 ) ) + '</td>'; } ).join( '' ) + '</tr>'; } ).join( '' ) +
							'</tbody></table></div></details>';
					} else {
						html += __( '<p class="dropsheep-note">No record was valid with the current mapping. Fill in the required fields (marked with *) and test again.</p>' );
					}
					out.innerHTML = html;
					fillExamples();
				} ).catch( function ( err ) {
					msg.textContent = err.message || __( 'Could not read the feed.' );
					msg.className = 'dropsheep-test-msg dropsheep-down';
				} ).then( function () {
					btn.disabled = false;
				} );
			} );
		} );
	} )();
} )();

/* Plugin language selector: submit on change. */
document.addEventListener( 'change', function ( e ) {
	if ( e.target && e.target.classList && e.target.classList.contains( 'dropsheep-lang-select' ) && e.target.form ) {
		e.target.form.submit();
	}
} );
