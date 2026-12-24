/* Dropsheep — catálogo dos fornecedores (sem dependências). */
( function () {
	'use strict';

	var C = window.SHIP_SHEEP_CATALOG;
	var root = document.getElementById( 'dropsheep-catalog-app' );
	if ( ! C || ! root ) {
		return;
	}

	// Traduções (só as que diferem do português) e formato dos números na língua do plugin.
	var T = C.i18n || {};
	function __( s ) { return Object.prototype.hasOwnProperty.call( T, s ) ? T[ s ] : s; }
	var LOC = C.locale || 'pt-PT';

	var SEL_KEY = 'dropsheep_catalog_selection';
	var money = new Intl.NumberFormat( LOC, { style: 'currency', currency: C.currency || 'EUR' } );
	var int = new Intl.NumberFormat( LOC );

	var defaults = { s: '', supplier: [], brand: [], cat: [], stock: false, store: 'all', group: true, price_min: '', price_max: '', sort: 'new', page: 1 };
	var state = readUrl();
	var sel = readSelection();
	var lastResult = null;
	var reqId = 0;
	var els = {};
	var suppliers = {};
	C.suppliers.forEach( function ( s ) { suppliers[ s.id ] = s; } );

	/* ---------------- utilitários ---------------- */

	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}
	function eur( v ) {
		return v == null ? '—' : money.format( v );
	}
	function h( html ) {
		var t = document.createElement( 'template' );
		t.innerHTML = html.trim();
		return t.content.firstElementChild;
	}
	function api( path, opts ) {
		opts = opts || {};
		opts.headers = Object.assign( { 'X-WP-Nonce': C.nonce }, opts.headers || {} );
		if ( opts.json ) {
			opts.headers[ 'Content-Type' ] = 'application/json';
			opts.body = JSON.stringify( opts.json );
			delete opts.json;
		}
		// Com permalinks simples o URL base já tem "?rest_route=": a query passa a usar "&".
		var url = C.api + path;
		if ( C.api.indexOf( '?' ) > -1 && path.indexOf( '?' ) > -1 ) {
			url = C.api + path.replace( '?', '&' );
		}
		return fetch( url, opts ).then( function ( r ) {
			return r.json().then( function ( d ) {
				if ( ! r.ok ) {
					throw new Error( ( d && d.message ) || __( 'Error ' ) + r.status );
				}
				return d;
			} );
		} );
	}
	function ago( ts ) {
		if ( ! ts ) {
			return __( 'never' );
		}
		var m = Math.round( ( Date.now() / 1000 - ts ) / 60 );
		var ago = function ( v ) { return __( '%s ago' ).replace( '%s', v ); };
		if ( m < 1 ) return __( 'just now' );
		if ( m < 60 ) return ago( m + ' min' );
		var hh = Math.round( m / 60 );
		if ( hh < 48 ) return ago( hh + ' h' );
		return ago( Math.round( hh / 24 ) + ' ' + __( 'days' ) );
	}
	function debounce( fn, ms ) {
		var t;
		return function () {
			var a = arguments;
			clearTimeout( t );
			t = setTimeout( function () { fn.apply( null, a ); }, ms );
		};
	}
	function supTag( id, name ) {
		var s = suppliers[ id ];
		return '<span class="dropsheep-sup" style="--c:' + esc( s ? s.color : '#777' ) + '">' + esc( name || ( s ? s.name : __( 'Supplier ' ) + id ) ) + '</span>';
	}

	/* ---------------- estado no URL e seleção ---------------- */

	function readUrl() {
		var p = new URLSearchParams( location.search );
		var s = JSON.parse( JSON.stringify( defaults ) );
		if ( p.get( 's' ) ) s.s = p.get( 's' );
		if ( p.get( 'sup' ) ) s.supplier = p.get( 'sup' ).split( ',' ).map( Number ).filter( Boolean );
		if ( p.get( 'brand' ) ) s.brand = p.get( 'brand' ).split( '|' );
		if ( p.get( 'cat' ) ) s.cat = p.get( 'cat' ).split( '|' ).filter( Boolean );
		if ( p.get( 'stock' ) === '1' ) s.stock = true;
		if ( p.get( 'group' ) === '0' ) s.group = false;
		if ( [ 'new', 'existing' ].indexOf( p.get( 'store' ) ) > -1 ) s.store = p.get( 'store' );
		if ( p.get( 'pmin' ) ) s.price_min = p.get( 'pmin' );
		if ( p.get( 'pmax' ) ) s.price_max = p.get( 'pmax' );
		if ( p.get( 'sort' ) && C.sorts[ p.get( 'sort' ) ] ) s.sort = p.get( 'sort' );
		if ( +p.get( 'pg' ) > 1 ) s.page = +p.get( 'pg' );
		return s;
	}
	function writeUrl() {
		var p = new URLSearchParams( { page: C.slug } );
		if ( state.s ) p.set( 's', state.s );
		if ( state.supplier.length ) p.set( 'sup', state.supplier.join( ',' ) );
		if ( state.brand.length ) p.set( 'brand', state.brand.join( '|' ) );
		if ( state.cat.length ) p.set( 'cat', state.cat.join( '|' ) );
		if ( state.stock ) p.set( 'stock', '1' );
		if ( ! state.group ) p.set( 'group', '0' );
		if ( state.store !== 'all' ) p.set( 'store', state.store );
		if ( state.price_min ) p.set( 'pmin', state.price_min );
		if ( state.price_max ) p.set( 'pmax', state.price_max );
		if ( state.sort !== 'new' ) p.set( 'sort', state.sort );
		if ( state.page > 1 ) p.set( 'pg', state.page );
		history.replaceState( null, '', location.pathname + '?' + p.toString() );
	}
	function readSelection() {
		try {
			var v = JSON.parse( localStorage.getItem( SEL_KEY ) || '[]' );
			return Array.isArray( v ) ? v.map( String ).filter( function ( x ) { return /^\d+-.+/.test( x ); } ) : [];
		} catch ( e ) {
			return [];
		}
	}
	function saveSelection() {
		try {
			localStorage.setItem( SEL_KEY, JSON.stringify( sel ) );
		} catch ( e ) {}
		renderTray();
	}
	function isSel( uid ) {
		return sel.indexOf( uid ) > -1;
	}
	function toggleSel( uid, on ) {
		var i = sel.indexOf( uid );
		if ( on === undefined ) on = i === -1;
		if ( on && i === -1 ) sel.push( uid );
		if ( ! on && i > -1 ) sel.splice( i, 1 );
		saveSelection();
		root.querySelectorAll( '.dropsheep-pcard' ).forEach( function ( card ) {
			if ( card.dataset.uid === uid ) {
				card.classList.toggle( 'sel', on );
				card.querySelector( '.pick input' ).checked = on;
			}
		} );
	}

	/* ---------------- esqueleto ---------------- */

	function totals() {
		var t = { products: 0, combos: 0, busy: false, errors: [], time: 0, any: false };
		C.meta.forEach( function ( m ) {
			if ( ! m.enabled ) return;
			t.any = true;
			t.products += m.products || 0;
			t.combos += m.combos || 0;
			if ( m.status === 'running' || m.status === 'queued' ) t.busy = true;
			if ( m.status === 'error' ) t.errors.push( m.name + ': ' + m.message );
			if ( m.time && ( ! t.time || m.time < t.time ) ) t.time = m.time;
		} );
		return t;
	}

	function shell() {
		var t = totals();
		root.innerHTML = '';
		root.appendChild( h(
			'<div class="dropsheep-cat-head">' +
				__( '<div><h2>Catalog</h2><p class="dropsheep-cat-sub" data-meta></p></div>' ) +
				'<div class="dropsheep-cat-head-actions">' +
					__( '<button type="button" class="button" data-import>Update catalog</button>' ) +
				'</div>' +
			'</div>'
		) );
		els.meta = root.querySelector( '[data-meta]' );
		els.importBtn = root.querySelector( '[data-import]' );
		els.importBtn.addEventListener( 'click', function () { startImport( 0 ); } );
		renderMeta();

		if ( ! t.products ) {
			root.appendChild( emptyState() );
			if ( t.busy ) pollImport();
			return false;
		}

		var layout = h( '<div class="dropsheep-cat-layout"><aside class="dropsheep-cat-filters" aria-label="' + esc( __( 'Filters' ) ) + '"></aside><main class="dropsheep-cat-main"></main></div>' );
		root.appendChild( layout );
		els.filters = layout.querySelector( 'aside' );
		els.main = layout.querySelector( 'main' );
		buildFilters();
		buildMain();
		buildTray();
		buildDrawer();
		if ( t.busy ) pollImport();
		return true;
	}

	function renderMeta() {
		var t = totals();
		var parts = [];
		if ( t.busy ) {
			parts.push( __( 'Importing the catalog… you can keep browsing.' ) );
		}
		if ( t.products ) {
			parts.push( int.format( t.products ) + __( ' products and ' ) + int.format( t.combos ) + __( ' variants from ' ) + C.meta.filter( function ( m ) { return m.enabled && m.products; } ).length + __( ' supplier(s).' ) );
		}
		if ( t.errors.length ) {
			parts.push( __( 'Error in the last import — ' ) + t.errors.join( ' · ' ) );
		}
		if ( ! parts.length ) {
			parts.push( __( 'The catalog has not been imported yet.' ) );
		}
		els.meta.textContent = parts.join( ' ' );
		els.meta.title = C.meta.map( function ( m ) { return m.name + ': ' + ( m.products ? int.format( m.products ) + __( ' products, ' ) + ago( m.time ) : m.status ); } ).join( '\n' );
		els.importBtn.disabled = t.busy;
		els.importBtn.textContent = t.busy ? __( 'Importing…' ) : __( 'Update catalog' );
	}

	function emptyState() {
		var t = totals();
		if ( ! t.any ) {
			return h(
				__( '<div class="dropsheep-cat-empty"><h2>No active suppliers yet</h2>' ) +
				__( '<p>The catalog brings together the products of all connected suppliers. Set up the first one.</p>' ) +
				'<a class="button button-primary" href="' + esc( C.suppliersUrl ) + __( '">Set up suppliers</a></div>' )
			);
		}
		var box = h(
			'<div class="dropsheep-cat-empty"><h2>' + ( t.busy ? __( 'Importing the catalog' ) : __( 'Import the catalog to get started' ) ) + '</h2>' +
			'<p>' + ( t.busy
				? __( 'Large files take one to two minutes to process. This page refreshes by itself.' )
				: __( 'The plugin downloads each supplier\'s product feed and stores it in its own table. After that, the catalog updates every day.' ) ) +
			'</p>' + ( t.errors.length ? '<p class="dropsheep-warn-t">' + esc( t.errors.join( ' · ' ) ) + '</p>' : '' ) +
			( t.busy ? '' : __( '<button type="button" class="button button-primary button-hero" data-first>Import catalog</button>' ) ) + '</div>'
		);
		var b = box.querySelector( '[data-first]' );
		if ( b ) b.addEventListener( 'click', function () { startImport( 0 ); } );
		return box;
	}

	function startImport( sid ) {
		els.importBtn.disabled = true;
		api( 'catalog/import', { method: 'POST', json: { supplier: sid || 0 } } ).then( function ( m ) {
			C.meta = m;
			renderMeta();
			pollImport();
		} ).catch( function ( e ) {
			window.alert( e.message );
			els.importBtn.disabled = false;
		} );
	}

	var polling = false;
	function pollImport() {
		if ( polling ) return;
		polling = true;
		var hadData = !! totals().products;
		( function tick() {
			api( 'catalog/import' ).then( function ( m ) {
				C.meta = m;
				renderMeta();
				if ( totals().busy ) {
					setTimeout( tick, 4000 );
					return;
				}
				polling = false;
				if ( totals().products ) {
					// Facetas (marcas/categorias) mudaram: recarrega para as receber.
					location.reload();
				} else if ( ! hadData ) {
					shell();
				}
			} ).catch( function () {
				setTimeout( tick, 8000 );
			} );
		} )();
	}

	/* ---------------- filtros ---------------- */

	// Opções da escolha de fornecedor na barra de cima.
	function supOptions() {
		var active = C.suppliers.filter( function ( s ) { return s.enabled; } );
		var one = state.supplier.length === 1 ? state.supplier[ 0 ] : null;
		return __( '<option value="">All suppliers</option>' ) +
			( state.supplier.length > 1 ? '<option value="many" selected>' + state.supplier.length + __( ' suppliers</option>' ) : '' ) +
			active.map( function ( s ) {
				return '<option value="' + s.id + '"' + ( one === s.id ? ' selected' : '' ) + '>' + esc( s.name ) + '</option>';
			} ).join( '' );
	}
	function syncSupSelect() {
		if ( els.supSel ) els.supSel.innerHTML = supOptions();
	}

	function buildFilters() {
		var f = els.filters;
		f.innerHTML = '';
		syncSupSelect();

		// Fornecedores.
		var active = C.suppliers.filter( function ( s ) { return s.enabled; } );
		if ( active.length ) {
			var sup = h(
				__( '<div class="dropsheep-cat-fs"><h3>Supplier</h3><div class="dropsheep-cat-list">' ) +
				active.map( function ( s ) {
					var m = C.meta.filter( function ( x ) { return +x.id === +s.id; } )[ 0 ] || {};
					return '<label><input type="checkbox" value="' + s.id + '"' + ( state.supplier.indexOf( s.id ) > -1 ? ' checked' : '' ) + '> <span class="dropsheep-dot" style="background:' + esc( s.color ) + '"></span><span class="n">' + esc( s.name ) + '</span> <span class="c">' + int.format( m.products || 0 ) + '</span></label>';
				} ).join( '' ) +
				'</div><label class="dropsheep-group"><input type="checkbox"' + ( state.group ? ' checked' : '' ) + __( ' data-group> <span class="n">Group the same product (EAN) from several suppliers</span></label></div>' )
			);
			sup.querySelector( '.dropsheep-cat-list' ).addEventListener( 'change', function ( e ) {
				var v = +e.target.value;
				if ( e.target.checked ) state.supplier.push( v );
				else state.supplier = state.supplier.filter( function ( x ) { return x !== v; } );
				syncSupSelect();
				change();
			} );
			sup.querySelector( '[data-group]' ).addEventListener( 'change', function ( e ) {
				state.group = e.target.checked;
				change();
			} );
			f.appendChild( sup );
		}

		// Loja.
		var store = h(
			__( '<div class="dropsheep-cat-fs"><h3>In my store</h3><div class="dropsheep-cat-seg" role="group">' ) +
				__( '<button type="button" data-v="all">All</button><button type="button" data-v="new">Not yet</button><button type="button" data-v="existing">Already have</button>' ) +
			'</div></div>'
		);
		store.querySelectorAll( 'button' ).forEach( function ( b ) {
			b.setAttribute( 'aria-pressed', String( b.dataset.v === state.store ) );
			b.addEventListener( 'click', function () {
				state.store = b.dataset.v;
				store.querySelectorAll( 'button' ).forEach( function ( x ) { x.setAttribute( 'aria-pressed', String( x === b ) ); } );
				change();
			} );
		} );
		f.appendChild( store );

		// Stock.
		var stock = h( '<div class="dropsheep-cat-fs"><label><input type="checkbox"' + ( state.stock ? ' checked' : '' ) + __( '> <span class="n">Only in stock at the supplier</span></label></div>' ) );
		stock.querySelector( 'input' ).addEventListener( 'change', function ( e ) {
			state.stock = e.target.checked;
			change();
		} );
		f.appendChild( stock );

		// Marcas.
		var brands = h(
			'<div class="dropsheep-cat-fs"><h3>' + esc( __( 'Brand' ) ) + ' <button type="button" class="dropsheep-linkbtn" data-clear hidden>' + esc( __( 'clear' ) ) + '</button></h3>' +
			'<input type="search" placeholder="' + esc( __( 'Search brand' ) ) + '" aria-label="' + esc( __( 'Search brand' ) ) + '"><div class="dropsheep-cat-list"></div></div>'
		);
		var blist = brands.querySelector( '.dropsheep-cat-list' );
		var bclear = brands.querySelector( '[data-clear]' );
		function isB( n ) { return state.brand.indexOf( n ) > -1 ? 1 : 0; }
		function drawBrands( q ) {
			q = ( q || '' ).toLowerCase();
			var list = C.brands.filter( function ( b ) { return ! q || b.n.toLowerCase().indexOf( q ) > -1; } );
			list.sort( function ( a, b ) { return ( isB( b.n ) - isB( a.n ) ) || a.n.localeCompare( b.n ); } );
			blist.innerHTML = list.slice( 0, 400 ).map( function ( b ) {
				return '<label><input type="checkbox" value="' + esc( b.n ) + '"' + ( isB( b.n ) ? ' checked' : '' ) + '> <span class="n">' + esc( b.n ) + '</span> <span class="c">' + int.format( b.count ) + '</span></label>';
			} ).join( '' ) || __( '<p class="dropsheep-note">No brands found.</p>' );
			bclear.hidden = ! state.brand.length;
		}
		blist.addEventListener( 'change', function ( e ) {
			var v = e.target.value;
			if ( e.target.checked ) state.brand.push( v );
			else state.brand = state.brand.filter( function ( x ) { return x !== v; } );
			bclear.hidden = ! state.brand.length;
			change();
		} );
		bclear.addEventListener( 'click', function () {
			state.brand = [];
			drawBrands( brands.querySelector( 'input[type=search]' ).value );
			change();
		} );
		brands.querySelector( 'input[type=search]' ).addEventListener( 'input', function ( e ) { drawBrands( e.target.value ); } );
		drawBrands( '' );
		els.drawBrands = drawBrands;
		f.appendChild( brands );

		// Categorias (uma árvore por fornecedor).
		var cats = h( '<div class="dropsheep-cat-fs"><h3>' + esc( __( 'Category' ) ) + ' <button type="button" class="dropsheep-linkbtn" data-clear hidden>' + esc( __( 'clear' ) ) + '</button></h3><div class="dropsheep-tree"></div></div>' );
		var tree = cats.querySelector( '.dropsheep-tree' );
		var cclear = cats.querySelector( '[data-clear]' );
		function containsSel( n ) {
			return ( n.children || [] ).some( function ( c ) { return state.cat.indexOf( c.id ) > -1 || containsSel( c ); } );
		}
		function node( n ) {
			var has = n.children && n.children.length;
			var open = has && ( containsSel( n ) || n.root && C.cats.length === 1 );
			var label = n.root
				? '<span class="n"><span class="dropsheep-dot" style="background:' + esc( n.color ) + '"></span>' + esc( n.n ) + '</span>'
				: '<label><input type="checkbox" value="' + esc( n.id ) + '"' + ( state.cat.indexOf( n.id ) > -1 ? ' checked' : '' ) + '> <span class="n">' + esc( n.n ) + '</span> <span class="c">' + int.format( n.count ) + '</span></label>';
			return '<li class="' + ( open ? '' : 'closed' ) + ( n.root ? ' root' : '' ) + '"><div class="row">' +
				'<button type="button" class="tog" aria-label="' + esc( __( 'Expand' ) ) + '"' + ( has ? '' : ' disabled' ) + '>' + ( open ? '▾' : '▸' ) + '</button>' + label + '</div>' +
				( has ? '<ul>' + n.children.map( node ).join( '' ) + '</ul>' : '' ) + '</li>';
		}
		function drawCats() {
			tree.innerHTML = C.cats.length ? '<ul>' + C.cats.map( node ).join( '' ) + '</ul>' : __( '<p class="dropsheep-note">No categories. Set up the category feed or the “Categories” field in the supplier settings.</p>' );
			cclear.hidden = ! state.cat.length;
		}
		tree.addEventListener( 'click', function ( e ) {
			var t = e.target.closest( '.tog' );
			if ( ! t ) return;
			var li = t.closest( 'li' );
			li.classList.toggle( 'closed' );
			t.textContent = li.classList.contains( 'closed' ) ? '▸' : '▾';
		} );
		tree.addEventListener( 'change', function ( e ) {
			var v = e.target.value;
			if ( e.target.checked ) state.cat.push( v );
			else state.cat = state.cat.filter( function ( x ) { return x !== v; } );
			cclear.hidden = ! state.cat.length;
			change();
		} );
		cclear.addEventListener( 'click', function () {
			state.cat = [];
			drawCats();
			change();
		} );
		drawCats();
		els.drawCats = drawCats;
		f.appendChild( cats );

		// Preço.
		var range = h(
			__( '<div class="dropsheep-cat-fs"><h3>Store price</h3><div class="dropsheep-cat-range">' ) +
				'<input type="number" min="0" step="1" placeholder="' + esc( __( 'from' ) ) + '" aria-label="' + esc( __( 'Minimum price' ) ) + '" value="' + esc( state.price_min ) + '">' +
				'<span>–</span>' +
				'<input type="number" min="0" step="1" placeholder="' + esc( __( 'to' ) ) + '" aria-label="' + esc( __( 'Maximum price' ) ) + '" value="' + esc( state.price_max ) + '">' +
			'</div></div>'
		);
		var ri = range.querySelectorAll( 'input' );
		var onRange = debounce( function () {
			state.price_min = ri[ 0 ].value;
			state.price_max = ri[ 1 ].value;
			change();
		}, 500 );
		ri[ 0 ].addEventListener( 'input', onRange );
		ri[ 1 ].addEventListener( 'input', onRange );
		f.appendChild( range );

		f.appendChild( h(
			__( '<div class="dropsheep-cat-fs"><p class="dropsheep-note">The price shown is what the product would cost in the store with the current rules (' ) +
			esc( C.pricing.mode ) + '; ' + esc( C.pricing.rounding.toLowerCase() ) + '). <a href="' + esc( C.pricing.url ) + __( '">Change rules</a></p></div>' )
		) );
	}

	/* ---------------- grelha ---------------- */

	function buildMain() {
		var opts = Object.keys( C.sorts ).map( function ( k ) {
			return '<option value="' + k + '"' + ( k === state.sort ? ' selected' : '' ) + '>' + esc( C.sorts[ k ] ) + '</option>';
		} ).join( '' );
		els.main.appendChild( h(
			'<div class="dropsheep-cat-toolbar">' +
				'<input type="search" placeholder="' + esc( __( 'Search by name, brand, reference, EAN or ID' ) ) + '" aria-label="' + esc( __( 'Search products' ) ) + '" value="' + esc( state.s ) + '">' +
				'<select data-sup aria-label="' + esc( __( 'Supplier' ) ) + '">' + supOptions() + '</select>' +
				'<select data-sort aria-label="' + esc( __( 'Sort' ) ) + '">' + opts + '</select>' +
			'</div>'
		) );
		els.main.appendChild( h( __( '<div class="dropsheep-cat-toolbar"><span class="count" aria-live="polite"></span><button type="button" class="button" data-page-all>Select this page</button></div>' ) ) );
		els.chips = els.main.appendChild( h( '<div class="dropsheep-cat-chips"></div>' ) );
		els.grid = els.main.appendChild( h( '<div class="dropsheep-cat-grid"></div>' ) );
		els.pager = els.main.appendChild( h( '<nav class="dropsheep-cat-pager" aria-label="' + esc( __( 'Pages' ) ) + '"></nav>' ) );
		els.count = els.main.querySelector( '.count' );

		var search = els.main.querySelector( 'input[type=search]' );
		search.addEventListener( 'input', debounce( function () {
			state.s = search.value.trim();
			change();
		}, 350 ) );
		els.main.querySelector( 'select[data-sort]' ).addEventListener( 'change', function ( e ) {
			state.sort = e.target.value;
			change();
		} );
		els.supSel = els.main.querySelector( 'select[data-sup]' );
		els.supSel.addEventListener( 'change', function ( e ) {
			state.supplier = e.target.value === '' || e.target.value === 'many' ? [] : [ +e.target.value ];
			buildFilters();
			change();
		} );
		els.main.querySelector( '[data-page-all]' ).addEventListener( 'click', function () {
			if ( ! lastResult ) return;
			var ids = lastResult.items.map( function ( i ) { return i.uid; } );
			var all = ids.every( isSel );
			ids.forEach( function ( id ) { toggleSel( id, ! all ); } );
			pageAllLabel();
		} );

		els.grid.addEventListener( 'click', function ( e ) {
			var other = e.target.closest( '[data-other]' );
			if ( other ) {
				e.preventDefault();
				openProduct( other.dataset.other );
				return;
			}
			var card = e.target.closest( '.dropsheep-pcard' );
			if ( ! card ) return;
			var uid = card.dataset.uid;
			if ( e.target.closest( '.pick' ) ) {
				if ( e.target.tagName !== 'INPUT' ) {
					e.preventDefault();
					toggleSel( uid );
				} else {
					toggleSel( uid, e.target.checked );
				}
				pageAllLabel();
				return;
			}
			if ( e.target.closest( '.img, .name' ) ) {
				openProduct( uid );
			}
		} );
		els.pager.addEventListener( 'click', function ( e ) {
			var b = e.target.closest( 'button[data-p]' );
			if ( ! b ) return;
			state.page = +b.dataset.p;
			load();
			window.scrollTo( { top: 0 } );
		} );
		load();
	}

	function change() {
		state.page = 1;
		load();
	}

	function load() {
		writeUrl();
		renderChips();
		var my = ++reqId;
		var q = new URLSearchParams();
		q.set( 'page', state.page );
		q.set( 'per_page', 48 );
		q.set( 'sort', state.sort );
		q.set( 'store', state.store );
		q.set( 'group', state.group ? '1' : '0' );
		if ( state.s ) q.set( 's', state.s );
		if ( state.stock ) q.set( 'stock', '1' );
		if ( state.price_min ) q.set( 'price_min', state.price_min );
		if ( state.price_max ) q.set( 'price_max', state.price_max );
		state.supplier.forEach( function ( s ) { q.append( 'supplier[]', s ); } );
		state.brand.forEach( function ( b ) { q.append( 'brand[]', b ); } );
		state.cat.forEach( function ( c ) { q.append( 'cat[]', c ); } );
		els.grid.classList.add( 'loading' );
		api( 'catalog?' + q.toString() ).then( function ( r ) {
			if ( my !== reqId ) return;
			lastResult = r;
			renderGrid( r );
		} ).catch( function ( e ) {
			if ( my !== reqId ) return;
			els.grid.innerHTML = __( '<div class="dropsheep-cat-empty" style="grid-column:1/-1"><h2>Could not load the catalog</h2><p>' ) + esc( e.message ) + '</p></div>';
		} ).then( function () {
			if ( my === reqId ) els.grid.classList.remove( 'loading' );
		} );
	}

	function renderChips() {
		var chips = [];
		if ( state.s ) chips.push( [ 'Pesquisa: ' + state.s, function () { state.s = ''; els.main.querySelector( 'input[type=search]' ).value = ''; } ] );
		state.supplier.forEach( function ( s ) {
			chips.push( [ ( suppliers[ s ] || {} ).name || __( 'Supplier ' ) + s, function () { state.supplier = state.supplier.filter( function ( x ) { return x !== s; } ); buildFilters(); } ] );
		} );
		state.brand.forEach( function ( b ) {
			chips.push( [ b, function () { state.brand = state.brand.filter( function ( x ) { return x !== b; } ); els.drawBrands( '' ); } ] );
		} );
		var names = catNames();
		state.cat.forEach( function ( c ) {
			chips.push( [ names[ c ] || ( __( 'Category ' ) + c ), function () { state.cat = state.cat.filter( function ( x ) { return x !== c; } ); els.drawCats(); } ] );
		} );
		els.chips.innerHTML = '';
		chips.forEach( function ( c ) {
			var el = h( '<span class="dropsheep-chip">' + esc( c[ 0 ] ) + '<button type="button" aria-label="' + esc( __( 'Remove filter' ) ) + '">×</button></span>' );
			el.querySelector( 'button' ).addEventListener( 'click', function () {
				c[ 1 ]();
				change();
			} );
			els.chips.appendChild( el );
		} );
		if ( chips.length > 1 ) {
			var all = h( __( '<button type="button" class="dropsheep-linkbtn">Clear all filters</button>' ) );
			all.addEventListener( 'click', function () {
				var keepSort = state.sort;
				state = JSON.parse( JSON.stringify( defaults ) );
				state.sort = keepSort;
				buildFilters();
				els.main.querySelector( 'input[type=search]' ).value = '';
				change();
			} );
			els.chips.appendChild( all );
		}
	}

	var _catNames = null;
	function catNames() {
		if ( _catNames ) return _catNames;
		_catNames = {};
		( function walk( list ) {
			list.forEach( function ( n ) { _catNames[ n.id ] = n.n; walk( n.children || [] ); } );
		} )( C.cats );
		return _catNames;
	}

	function othersLine( p ) {
		if ( ! p.others || ! p.others.length ) return '';
		return __( '<div class="others"><span class="dropsheep-note">Also at:</span> ' ) + p.others.map( function ( o ) {
			return '<a href="#" data-other="' + esc( o.uid ) + '" title="' + esc( o.name + ': ' + ( o.stock > 0 ? int.format( o.stock ) + __( ' in stock' ) : __( 'out of stock' ) ) ) + '">' +
				supTag( o.supplier, o.name ) + ' ' + eur( o.price ) + '</a>';
		} ).join( ' ' ) + '</div>';
	}

	function card( p ) {
		var on = isSel( p.uid );
		var stock = p.stock > 0
			? '<span class="dropsheep-stock-ok">' + int.format( p.stock ) + __( ' in stock' ) + '</span>'
			: __( '<span class="dropsheep-stock-0">Out of stock</span>' );
		var tags = '';
		if ( p.in_store ) tags += '<a class="dropsheep-tag store" href="' + esc( p.edit_link ) + __( '" target="_blank" rel="noopener">In store</a>' );
		if ( p.combos ) tags += '<span class="dropsheep-tag sizes" title="' + esc( __( 'Variable products are available in the Pro version.' ) ) + '">' + p.combos + ( p.combos === 1 ? __( ' variant' ) : __( ' variants' ) ) + ' · Pro</span>';
		if ( p.others && p.others.length ) {
			var cheaper = p.others.some( function ( o ) { return o.price != null && p.price != null && o.price < p.price; } );
			tags += '<span class="dropsheep-tag multi" title="' + esc( __( 'Same EAN at other suppliers' ) ) + '">' + ( p.others.length + 1 ) + __( ' suppliers' ) + ( cheaper ? '' : __( ' · cheapest' ) ) + '</span>';
		}
		return '<article class="dropsheep-pcard' + ( on ? ' sel' : '' ) + '" data-uid="' + esc( p.uid ) + '">' +
			'<label class="pick" title="' + esc( __( 'Select' ) ) + '"><input type="checkbox"' + ( on ? ' checked' : '' ) + ' aria-label="' + esc( __( 'Select' ) ) + ' ' + esc( p.name ) + '"></label>' +
			'<div class="tags">' + tags + '</div>' +
			'<button type="button" class="img" aria-label="' + esc( __( 'View details of ' ) + p.name ) + '">' +
				( p.thumb ? '<img src="' + esc( p.thumb ) + '" alt="" loading="lazy" referrerpolicy="no-referrer">' : __( '<span class="noimg">No image</span>' ) ) +
			'</button>' +
			'<div class="body">' +
				'<span class="brand">' + esc( p.brand ) + '</span>' +
				'<button type="button" class="name">' + esc( p.name ) + '</button>' +
				'<div class="price"><b>' + eur( p.price ) + '</b>' + ( p.rrp ? '<span class="dropsheep-note">' + __( 'RRP' ) + ' ' + eur( p.rrp ) + '</span>' : '' ) + '</div>' +
				__( '<div class="meta"><span>Cost ' ) + eur( p.cost ) + ( p.margin != null ? ', ' + __( 'margin' ) + ' ' + Math.round( p.margin ) + '%' : '' ) + '</span></div>' +
				'<div class="meta">' + stock + supTag( p.supplier, p.sname ) + '</div>' +
				othersLine( p ) +
			'</div></article>';
	}

	function renderGrid( r ) {
		els.count.textContent = ( r.total === 1 ? __( '1 product' ) : int.format( r.total ) + __( ' products' ) ) + ( r.grouped ? __( ' (the same EAN counts once)' ) : '' );
		if ( ! r.items.length ) {
			els.grid.innerHTML = __( '<div class="dropsheep-cat-empty" style="grid-column:1/-1"><h2>No products match these filters</h2><p>Remove one of the filters above or search for another term.</p></div>' );
		} else {
			els.grid.innerHTML = r.items.map( card ).join( '' );
		}
		pageAllLabel();

		var p = '';
		if ( r.pages > 1 ) {
			var cur = r.page;
			p += '<button type="button" class="button" data-p="' + ( cur - 1 ) + '"' + ( cur <= 1 ? ' disabled' : '' ) + __( '>Previous</button>' );
			var pages = [ 1, cur - 2, cur - 1, cur, cur + 1, cur + 2, r.pages ].filter( function ( x, i, a ) { return x >= 1 && x <= r.pages && a.indexOf( x ) === i; } ).sort( function ( a, b ) { return a - b; } );
			var prev = 0;
			pages.forEach( function ( x ) {
				if ( x - prev > 1 ) p += '<span class="cur">…</span>';
				p += x === cur ? '<button type="button" class="button button-primary" aria-current="page" disabled>' + x + '</button>' : '<button type="button" class="button" data-p="' + x + '">' + x + '</button>';
				prev = x;
			} );
			p += '<button type="button" class="button" data-p="' + ( cur + 1 ) + '"' + ( cur >= r.pages ? ' disabled' : '' ) + __( '>Next</button>' );
		}
		els.pager.innerHTML = p;
	}

	function pageAllLabel() {
		var b = els.main && els.main.querySelector( '[data-page-all]' );
		if ( ! b ) return;
		if ( ! lastResult || ! lastResult.items.length ) {
			b.hidden = true;
			return;
		}
		b.hidden = false;
		var all = lastResult.items.every( function ( i ) { return isSel( i.uid ); } );
		b.textContent = all ? __( 'Unselect this page' ) : __( 'Select this page' );
	}

	/* ---------------- barra de seleção ---------------- */

	function buildTray() {
		els.tray = document.body.appendChild( h(
			'<div class="dropsheep-tray" role="region" aria-label="' + esc( __( 'Selected products' ) ) + '">' +
				'<span class="num"></span>' +
				__( '<button type="button" class="button" data-view>View selection</button>' ) +
				__( '<button type="button" class="button" data-clear>Clear</button>' ) +
				'<span class="sp"></span>' +
				__( '<button type="button" class="button solid" data-create>Create in store</button>' ) +
			'</div>'
		) );
		els.tray.querySelector( '[data-create]' ).addEventListener( 'click', function () {
			if ( createRun && createRun.status === 'running' ) {
				showProgress( createRun );
			} else {
				openCreate();
			}
		} );
		els.tray.querySelector( '[data-clear]' ).addEventListener( 'click', function () {
			if ( ! window.confirm( __( 'Clear the selection of ' ) + sel.length + __( ' products?' ) ) ) return;
			sel.slice().forEach( function ( id ) { toggleSel( id, false ); } );
			pageAllLabel();
		} );
		els.tray.querySelector( '[data-view]' ).addEventListener( 'click', openSelection );
		renderTray();
	}

	function renderTray() {
		if ( ! els.tray ) return;
		var running = createRun && createRun.status === 'running';
		els.tray.classList.toggle( 'on', sel.length > 0 || running );
		els.tray.querySelector( '.num' ).textContent = sel.length === 1 ? __( '1 selected' ) : int.format( sel.length ) + __( ' selected' );
		var cb = els.tray.querySelector( '[data-create]' );
		cb.textContent = running ? __( 'Creating products… ' ) + createRun.processed + '/' + createRun.total : __( 'Create in store' );
		cb.disabled = ! running && ! sel.length;
	}

	/* ---------------- painel lateral ---------------- */

	function buildDrawer() {
		els.bg = document.body.appendChild( h( '<div class="dropsheep-drawer-bg"></div>' ) );
		els.drawer = document.body.appendChild( h(
			'<section class="dropsheep-drawer" role="dialog" aria-modal="true" aria-labelledby="dropsheep-dr-title" aria-hidden="true">' +
				'<header><h2 id="dropsheep-dr-title"></h2><button type="button" class="x" aria-label="' + esc( __( 'Close' ) ) + '">×</button></header>' +
				'<div class="content"></div><footer></footer></section>'
		) );
		els.bg.addEventListener( 'click', closeDrawer );
		els.drawer.querySelector( '.content' ).addEventListener( 'click', function ( e ) {
			var o = e.target.closest( '[data-other]' );
			if ( o ) {
				e.preventDefault();
				openProduct( o.dataset.other );
				return;
			}
			var b = e.target.closest( '[data-rm]' );
			if ( ! b ) return;
			var li = b.closest( 'li' );
			toggleSel( li.dataset.uid, false );
			pageAllLabel();
			li.remove();
			els.drawer.querySelector( 'h2' ).textContent = selTitle();
			if ( ! sel.length ) closeDrawer();
		} );
		els.drawer.querySelector( '.x' ).addEventListener( 'click', closeDrawer );
		document.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' && els.drawer.classList.contains( 'on' ) ) closeDrawer();
		} );
	}

	var lastFocus = null;
	function openDrawer( title, html, footer ) {
		if ( ! els.drawer.classList.contains( 'on' ) ) lastFocus = document.activeElement;
		els.drawer.dataset.view = '';
		els.drawer.querySelector( 'h2' ).innerHTML = title;
		els.drawer.querySelector( '.content' ).innerHTML = html;
		els.drawer.querySelector( '.content' ).scrollTop = 0;
		els.drawer.querySelector( 'footer' ).innerHTML = footer || '';
		els.drawer.classList.add( 'on' );
		els.drawer.setAttribute( 'aria-hidden', 'false' );
		els.bg.classList.add( 'on' );
		els.drawer.querySelector( '.x' ).focus();
	}
	function closeDrawer() {
		els.drawer.classList.remove( 'on' );
		els.drawer.setAttribute( 'aria-hidden', 'true' );
		els.bg.classList.remove( 'on' );
		if ( lastFocus ) lastFocus.focus();
	}

	function openProduct( uid ) {
		openDrawer( __( 'Loading…' ), __( '<p class="dropsheep-note">Loading the product…</p>' ) );
		api( 'catalog/item?uid=' + encodeURIComponent( uid ) ).then( function ( p ) {
			var imgs = p.images.length ? p.images : [];
			var gal = '<div class="dropsheep-gal"><div class="main">' + ( imgs[ 0 ] ? '<img src="' + esc( imgs[ 0 ] ) + '" alt="" referrerpolicy="no-referrer">' : __( '<p class="dropsheep-note" style="padding:20px">No images.</p>' ) ) + '</div>';
			if ( imgs.length > 1 ) {
				gal += '<div class="thumbs">' + imgs.map( function ( src, i ) {
					return '<button type="button" data-src="' + esc( src ) + '" aria-label="' + esc( __( 'Image ' ) + ( i + 1 ) ) + '"' + ( i === 0 ? ' aria-current="true"' : '' ) + '><img src="' + esc( src.replace( 'large_default', 'small_default' ) ) + '" alt="" loading="lazy" referrerpolicy="no-referrer"></button>';
				} ).join( '' ) + '</div>';
			}
			gal += '<p class="dropsheep-note">' + imgs.length + ( imgs.length === 1 ? __( ' image' ) : ' imagens' ) + __( ' at the supplier.</p></div>' );

			var others = '';
			if ( p.others && p.others.length ) {
				others = __( '<tr><th>Other suppliers</th><td>' ) + p.others.map( function ( o ) {
					return '<a href="#" data-other="' + esc( o.uid ) + '">' + supTag( o.supplier, o.name ) + '</a> ' + eur( o.price ) +
						__( ' <span class="dropsheep-note">(cost ' ) + eur( o.cost ) + ', ' + ( o.stock > 0 ? int.format( o.stock ) + __( ' in stock' ) : __( 'out of stock' ) ) + ')</span>';
				} ).join( '<br>' ) + '</td></tr>';
			}

			var info = '<div>' +
				( p.categories.length ? '<div class="dropsheep-crumbs">' + p.categories.map( function ( c ) { return '<span class="dropsheep-tag">' + esc( c.n ) + '</span>'; } ).join( '' ) + '</div>' : '' ) +
				'<table class="dropsheep-kv">' +
					__( '<tr><th>Supplier</th><td>' ) + supTag( p.supplier, p.sname ) + '</td></tr>' +
					__( '<tr><th>Store price (incl. VAT)</th><td class="big">' ) + eur( p.price ) + '</td></tr>' +
					__( '<tr><th>Cost excl. VAT</th><td>' ) + eur( p.cost ) + ( p.cost_min !== p.cost ? __( ' <span class="dropsheep-note">(from ' ) + eur( p.cost_min ) + ')</span>' : '' ) + '</td></tr>' +
					__( '<tr><th>Markup on cost</th><td>' ) + ( p.margin != null ? Math.round( p.margin ) + '%' : '—' ) + '</td></tr>' +
					'<tr><th>PVP recomendado</th><td>' + eur( p.rrp ) + __( ' <span class="dropsheep-note">supplier VAT ' ) + p.tax + '%</span></td></tr>' +
					__( '<tr><th>Stock at the supplier</th><td>' ) + ( p.stock > 0 ? '<span class="dropsheep-stock-ok">' + int.format( p.stock ) + '</span>' : __( '<span class="dropsheep-stock-0">Out of stock</span>' ) ) + '</td></tr>' +
					others +
					__( '<tr><th>ID at the supplier</th><td>' ) + esc( p.pid ) + '</td></tr>' +
					( p.ref ? __( '<tr><th>Reference</th><td>' ) + esc( p.ref ) + '</td></tr>' : '' ) +
					( p.ean ? '<tr><th>EAN</th><td>' + esc( p.ean ) + '</td></tr>' : '' ) +
					( p.weight ? __( '<tr><th>Weight</th><td>' ) + String( p.weight ).replace( '.', ',' ) + ' kg</td></tr>' : '' ) +
					__( '<tr><th>In my store</th><td>' ) + ( p.in_store ? '<a href="' + esc( p.edit_link ) + __( '" target="_blank" rel="noopener">Yes, open product</a>' ) : __( 'No' ) ) + '</td></tr>' +
				'</table></div>';

			var sizes = '';
			if ( p.sizes.length ) {
				sizes = __( '<h3 class="dropsheep-cat-h">Variants at the supplier</h3><table class="dropsheep-sizes"><thead><tr><th>' ) + esc( p.sizes[ 0 ].attr || __( 'Variant' ) ) + __( '</th><th>Reference</th><th class="num">Cost</th><th class="num">Store price</th><th class="num">Stock</th></tr></thead><tbody>' ) +
					p.sizes.map( function ( s ) {
						return '<tr><td>' + esc( s.value ) + '</td><td>' + esc( s.ref || '—' ) + '</td><td class="num">' + eur( s.cost ) + '</td><td class="num">' + eur( s.price ) + '</td><td class="num ' + ( s.stock > 0 ? 'dropsheep-stock-ok' : 'dropsheep-stock-0' ) + '">' + int.format( s.stock ) + '</td></tr>';
					} ).join( '' ) + '</tbody></table>';
			}

			var desc = __( '<h3 class="dropsheep-cat-h">Supplier description</h3>' ) +
				( p.description ? '<div class="dropsheep-desc">' + p.description + '</div>' : __( '<p class="dropsheep-note">The supplier has no description for this product.</p>' ) );

			var on = isSel( p.uid );
			var footer = ( p.link ? '<a class="button" href="' + esc( p.link ) + __( '" target="_blank" rel="noopener">View on the supplier\'s site</a>' ) : '' ) + '<span class="sp"></span>' +
				'<button type="button" class="button ' + ( on ? '' : 'button-primary' ) + '" data-toggle>' + ( on ? __( 'Remove from selection' ) : __( 'Add to selection' ) ) + '</button>';

			openDrawer( '<span class="brand">' + esc( p.brand ) + '</span>' + esc( p.name ), '<div class="dropsheep-pv">' + gal + info + '</div>' + sizes + desc, footer );

			var content = els.drawer.querySelector( '.content' );
			content.querySelectorAll( '.thumbs button' ).forEach( function ( b ) {
				b.addEventListener( 'click', function () {
					content.querySelector( '.main img' ).src = b.dataset.src;
					content.querySelectorAll( '.thumbs button' ).forEach( function ( x ) { x.setAttribute( 'aria-current', String( x === b ) ); } );
				} );
			} );
			var tg = els.drawer.querySelector( '[data-toggle]' );
			tg.addEventListener( 'click', function () {
				var now = ! isSel( p.uid );
				toggleSel( p.uid, now );
				pageAllLabel();
				tg.textContent = now ? __( 'Remove from selection' ) : __( 'Add to selection' );
				tg.classList.toggle( 'button-primary', ! now );
			} );
		} ).catch( function ( e ) {
			openDrawer( __( 'Error' ), '<p>' + esc( e.message ) + '</p>' );
		} );
	}

	/* ---------------- criação na loja ---------------- */

	var createRun = C.createRun || null;
	var createPoll = null;
	var stateLabel = { created: __( 'Created' ), skipped: __( 'Skipped' ), error: __( 'Error' ) };
	var doneShown = {};

	function proBox( n, url ) {
		if ( ! n ) return '';
		return '<div class="dropsheep-cr-box dropsheep-cr-pro"><span class="dropsheep-pro-badge">Pro</span> ' +
			esc( ( n === 1 ? __( '1 product has variants (sizes or colors) and will not be created.' ) : int.format( n ) + __( ' products have variants (sizes or colors) and will not be created.' ) ) ) + ' ' +
			esc( __( 'Variable products are available in the Pro version.' ) ) +
			' <a href="' + esc( url ) + '" target="_blank" rel="noopener">' + esc( __( 'Compare Lite and Pro' ) ) + '</a></div>';
	}

	function openCreate() {
		if ( ! sel.length ) return;
		openDrawer( __( 'Create in store' ), __( '<p class="dropsheep-note">Preparing…</p>' ) );
		api( 'create/prepare', { method: 'POST', json: { uids: sel } } ).then( function ( d ) {
			if ( d.running ) {
				showProgress( d.running );
				return;
			}
			if ( ! d.new ) {
				openDrawer( __( 'Create in store' ), __( '<p>All selected products already exist in the store (by the product itself or by the same EAN at another supplier).</p>' ) );
				return;
			}
			var catOpts = d.wc_cats.map( function ( c ) {
				return '<option value="' + c.id + '">' + esc( c.path ) + '</option>';
			} ).join( '' );
			var undecided = 0;
			var multiSup = d.cats.some( function ( c ) { return c.sid !== d.cats[ 0 ].sid; } );
			var lastSid = null;
			var rows = d.cats.map( function ( c ) {
				var sug = c.sug;
				var pre = c.map !== null ? String( c.map ) : ( sug ? String( sug ) : '' );
				if ( c.map === null ) undecided++;
				var tag = c.map !== null ? '' : ( sug ? __( ' <span class="dropsheep-tag">suggestion</span>' ) :
					( c.inherit ? __( ' <span class="dropsheep-tag">uses “' ) + esc( c.inherit ) + '»</span>' : __( ' <span class="dropsheep-tag new">to decide</span>' ) ) );
				var head = '';
				if ( multiSup && c.sid !== lastSid ) {
					head = '<tr class="grp"><th colspan="3">' + supTag( c.sid, c.sname ) + '</th></tr>';
					lastSid = c.sid;
				}
				return head + '<tr data-cat="' + esc( c.id ) + '"><td style="padding-left:' + ( 8 + ( c.depth - 1 ) * 16 ) + 'px">' + esc( c.name ) +
					( c.depth > 1 ? '<span class="dropsheep-note dropsheep-path">' + esc( c.path ) + '</span>' : '' ) + '</td>' +
					'<td class="num">' + int.format( c.count ) + '</td>' +
					'<td><select data-pre="' + esc( pre ) + '" aria-label="' + esc( __( 'Store category for' ) ) + ' ' + esc( c.name ) + '">' +
						__( '<option value="">— do not use this time —</option><option value="0">Always ignore</option><option value="new">+ Create new category</option>' ) + catOpts +
					'</select>' + tag + '</td></tr>';
			} ).join( '' );

			var st = d.settings;
			var defCat = esc( st.default_cat || __( 'Uncategorized' ) );
			var html =
				'<p class="dropsheep-cr-sum"><strong>' + int.format( d.new ) + ( d.new === 1 ? __( ' new product' ) : __( ' new products' ) ) + '</strong>' +
				'.' +
				( d.existing ? ' ' + int.format( d.existing ) + __( ' already exist in the store and are skipped.' ) : '' ) +
				( d.missing.length ? ' ' + d.missing.length + __( ' are no longer in the supplier\'s catalog.' ) : '' ) + '</p>' +
				proBox( d.variable, st.pro_url ) +
				__( '<h3 class="dropsheep-cat-h">Categories</h3>' ) +
				( d.cats.length
					? ( undecided ? '' : __( '<p class="dropsheep-note">✓ All categories of these products are already mapped. <a href="' ) + esc( st.cat_url ) + __( '" target="_blank" rel="noopener">Manage mapping</a></p>' ) ) +
						'<details' + ( undecided ? ' open' : '' ) + '><summary>' + ( undecided ? undecided + ( undecided === 1 ? __( ' category without a saved decision' ) : __( ' categories without a saved decision' ) ) : __( 'View categories' ) ) + '</summary>' +
						__( '<p class="dropsheep-note">Where each supplier category goes. The choice is saved for next time (it can be managed in the <a href="' ) + esc( st.cat_url ) + __( '" target="_blank" rel="noopener">Categories tab</a>). If none of the product\'s categories is mapped, it goes to “' ) + defCat + '».</p>' +
						'<table class="dropsheep-sizes dropsheep-map"><thead><tr><th>' + esc( __( 'Supplier' ) ) + '</th><th class="num">' + esc( __( 'Products' ) ) + '</th><th>' + esc( __( 'Store' ) ) + '</th></tr></thead><tbody>' + rows + '</tbody></table></details>'
					: __( '<p class="dropsheep-note">These products have no categories in the feed: they go to “' ) + defCat + '».</p>' ) +
				__( '<h3 class="dropsheep-cat-h">Defaults</h3><ul class="dropsheep-cr-list">' ) +
					'<li>' + esc( __( 'Status:' ) ) + ' <strong>' + esc( st.status ) + '</strong></li>' +
					'<li>' + ( st.images ? __( 'Up to <strong>' ) + st.images + __( '</strong> images per product, downloaded to the media library' ) : __( 'No images' ) ) + '</li>' +
					__( '<li>Price by the current rules (' ) + esc( C.pricing.mode ) + __( '); stock from the last feed</li>' ) +
				'</ul><p class="dropsheep-note"><a href="' + esc( st.url ) + __( '" target="_blank" rel="noopener">Change defaults</a></p>' );

			var toCreate = d.new - ( d.variable || 0 );
			var footer = __( '<button type="button" class="button" data-cancel>Cancel</button><span class="sp"></span>' ) +
				( toCreate > 0 ? __( '<button type="button" class="button button-primary" data-start>Create ' ) + ( toCreate === 1 ? __( '1 product' ) : int.format( toCreate ) + __( ' products' ) ) + '</button>' : '' );
			openDrawer( __( 'Create in store' ), html, footer );

			var dr = els.drawer;
			dr.querySelectorAll( 'select[data-pre]' ).forEach( function ( s ) { s.value = s.dataset.pre; } );
			dr.querySelector( '[data-cancel]' ).addEventListener( 'click', closeDrawer );
			if ( dr.querySelector( '[data-start]' ) ) dr.querySelector( '[data-start]' ).addEventListener( 'click', function ( e ) {
				var btn = e.currentTarget;
				var map = {};
				dr.querySelectorAll( 'tr[data-cat]' ).forEach( function ( tr ) {
					var v = tr.querySelector( 'select' ).value;
					if ( v !== '' ) map[ tr.dataset.cat ] = v;
				} );
				btn.disabled = true;
				btn.textContent = __( 'Starting…' );
				api( 'create', { method: 'POST', json: { uids: sel, map: map } } ).then( function ( run ) {
					showProgress( run );
				} ).catch( function ( err ) {
					btn.disabled = false;
					btn.textContent = __( 'Try again' );
					window.alert( err.message );
				} );
			} );
		} ).catch( function ( e ) {
			openDrawer( __( 'Error' ), '<p>' + esc( e.message ) + '</p>' );
		} );
	}

	function showProgress( run ) {
		createRun = run;
		renderTray();
		var running = run.status === 'running';
		var pct = run.total ? Math.round( run.processed / run.total * 100 ) : 0;
		var html =
			'<div class="dropsheep-prog"><div class="dropsheep-bar big" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + pct + '"><span style="width:' + pct + '%"></span></div>' +
			'<p><strong>' + run.processed + __( ' of ' ) + run.total + '</strong> · ' + run.created + __( ' created · ' ) + run.skipped + __( ' skipped · ' ) + run.errors + ' erros' +
			( run.pending_tr ? ' · ' + run.pending_tr + __( ' awaiting translation' ) : '' ) + '</p>' +
			( running ? __( '<p class="dropsheep-note">Runs in the background: you can close this panel or keep browsing the catalog.</p>' ) : '' ) +
			( run.message ? '<p class="' + ( run.status === 'error' ? 'dropsheep-warn-t' : 'dropsheep-note' ) + '">' + esc( run.message ) + '</p>' : '' ) +
			'</div>' +
			'<ul class="dropsheep-sel-list">' + run.items.slice().reverse().map( function ( i ) {
				return '<li><div class="t">' + esc( i.name || i.uid ) +
					'<span>' + esc( i.uid ) + ( i.msg ? ' · ' + esc( i.msg ) : '' ) + '</span></div>' +
					'<span class="dropsheep-tag st-' + esc( i.state ) + '">' + ( stateLabel[ i.state ] || i.state ) + ( i.pending ? __( ', untranslated' ) : '' ) + '</span>' +
					( i.edit ? '<a class="button button-small" href="' + esc( i.edit ) + __( '" target="_blank" rel="noopener">Open</a>' ) : '' ) + '</li>';
			} ).join( '' ) + '</ul>';
		var title = running ? __( 'Creating products…' ) : ( run.status === 'error' ? __( 'Creation stopped' ) : __( 'Creation finished' ) );
		var footer = '<a class="button" href="' + esc( run.log ) + __( '" target="_blank" rel="noopener">View log</a><span class="sp"></span>' ) +
			( ! running && run.created ? '<a class="button" href="' + esc( C.productsUrl ) + __( '" target="_blank" rel="noopener">View products in the store</a>' ) : '' ) +
			'<button type="button" class="button button-primary" data-close>' + ( running ? __( 'Hide' ) : __( 'Close' ) ) + '</button>';

		if ( els.drawer.classList.contains( 'on' ) && els.drawer.dataset.view === 'progress' ) {
			els.drawer.querySelector( 'h2' ).textContent = title;
			els.drawer.querySelector( '.content' ).innerHTML = html;
			els.drawer.querySelector( 'footer' ).innerHTML = footer;
		} else {
			openDrawer( esc( title ), html, footer );
			els.drawer.dataset.view = 'progress';
		}
		els.drawer.querySelector( '[data-close]' ).addEventListener( 'click', closeDrawer );

		clearTimeout( createPoll );
		if ( running ) {
			createPoll = setTimeout( function () { poll( run.id ); }, 2500 );
		} else {
			createDone( run );
		}
	}

	function poll( id ) {
		api( 'create/run/' + encodeURIComponent( id ) ).then( function ( r ) {
			if ( els.drawer.classList.contains( 'on' ) && els.drawer.dataset.view === 'progress' ) {
				showProgress( r );
				return;
			}
			createRun = r;
			renderTray();
			if ( r.status === 'running' ) {
				createPoll = setTimeout( function () { poll( id ); }, 4000 );
			} else {
				createDone( r );
			}
		} ).catch( function () {
			createPoll = setTimeout( function () { poll( id ); }, 8000 );
		} );
	}

	function createDone( run ) {
		if ( doneShown[ run.id ] ) return;
		doneShown[ run.id ] = true;
		run.items.forEach( function ( i ) {
			if ( i.pid ) toggleSel( i.uid, false );
		} );
		renderTray();
		if ( lastResult ) load();
	}

	function selTitle() {
		return sel.length === 1 ? __( '1 product selected' ) : int.format( sel.length ) + __( ' products selected' );
	}

	function openSelection() {
		openDrawer( __( 'Selection' ), __( '<p class="dropsheep-note">Loading…</p>' ) );
		api( 'catalog/items', { method: 'POST', json: { uids: sel } } ).then( function ( list ) {
			var found = list.map( function ( i ) { return i.uid; } );
			var gone = sel.filter( function ( id ) { return found.indexOf( id ) === -1; } );
			gone.forEach( function ( id ) { toggleSel( id, false ); } );

			var order = {};
			sel.forEach( function ( id, i ) { order[ id ] = i; } );
			list.sort( function ( a, b ) { return order[ a.uid ] - order[ b.uid ]; } );
			var already = list.filter( function ( i ) { return i.in_store; } ).length;

			var html = ( gone.length ? '<p class="dropsheep-note">' + gone.length + __( ' product(s) no longer exist in the supplier\'s catalog and were removed.</p>' ) : '' ) +
				( already ? '<p class="dropsheep-note">' + already + __( ' of these products already exist in the store and will not be created again.</p>' ) : '' ) +
				'<ul class="dropsheep-sel-list">' + list.map( function ( i ) {
					return '<li data-uid="' + esc( i.uid ) + '">' + ( i.thumb ? '<img src="' + esc( i.thumb ) + '" alt="" loading="lazy" referrerpolicy="no-referrer">' : '' ) +
						'<div class="t">' + esc( i.name ) + '<span>' + esc( i.brand ) + ' · ' + esc( i.sname ) + ' ' + esc( i.pid ) + ( i.combos ? ', ' + i.combos + __( ' variants' ) : '' ) + ( i.in_store ? __( ', already in store' ) : '' ) + ( i.stock > 0 ? '' : __( ', out of stock' ) ) + '</span></div>' +
						__( '<button type="button" class="button button-small" data-rm>Remove</button></li>' );
				} ).join( '' ) + '</ul>';
			var newCount = list.length - already;
			openDrawer( selTitle(), html, '<span class="sp"></span>' + ( newCount ? __( '<button type="button" class="button button-primary" data-go-create>Create ' ) + ( newCount === 1 ? __( '1 product' ) : int.format( newCount ) + __( ' products' ) ) + __( ' in store</button>' ) : '' ) );
			var go = els.drawer.querySelector( '[data-go-create]' );
			if ( go ) go.addEventListener( 'click', openCreate );
		} ).catch( function ( e ) {
			openDrawer( __( 'Error' ), '<p>' + esc( e.message ) + '</p>' );
		} );
	}

	if ( shell() && createRun && createRun.status === 'running' ) {
		renderTray();
		poll( createRun.id );
	}
} )();
