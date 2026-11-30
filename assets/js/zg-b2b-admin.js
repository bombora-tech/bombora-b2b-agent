/* Bombora B2B Agent – záložky nastavení (všechna pole zůstávají v jednom formuláři). */
( function () {
	var root = document.querySelector( '.zg-adm' );
	if ( ! root ) {
		return;
	}
	var KEY = 'zgB2bAdmTab';
	var tabs = root.querySelectorAll( '.zg-adm-tabs a' );
	var panels = root.querySelectorAll( '.zg-adm-panel' );
	root.classList.add( 'has-js' );

	function show( name ) {
		var found = false;
		tabs.forEach( function ( t ) {
			var on = t.getAttribute( 'data-tab' ) === name;
			t.classList.toggle( 'is-active', on );
			t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			found = found || on;
		} );
		if ( ! found ) {
			name = 'prehled';
			return show( name );
		}
		panels.forEach( function ( p ) {
			p.classList.toggle( 'is-active', p.getAttribute( 'data-tab' ) === name );
		} );
		root.classList.toggle( 'is-tools', 'nastroje' === name );
		root.classList.toggle( 'is-overview', 'prehled' === name );
		try {
			localStorage.setItem( KEY, name );
		} catch ( e ) {}
		if ( history.replaceState ) {
			history.replaceState( null, '', '#' + name );
		}
	}

	root.addEventListener( 'click', function ( e ) {
		var a = e.target.closest( '[data-tab], [data-goto]' );
		if ( ! a || a.classList.contains( 'zg-adm-panel' ) ) {
			return;
		}
		e.preventDefault();
		show( a.getAttribute( 'data-goto' ) || a.getAttribute( 'data-tab' ) );
		window.scrollTo( { top: 0, behavior: 'smooth' } );
	} );

	// Staré odkazy (#zg-ef, #zg-ef-docs, #zg-sv) i uložená záložka.
	var hash = ( location.hash || '' ).replace( '#', '' );
	var map = { 'zg-ef': 'eurofaktura', 'zg-ef-docs': 'eurofaktura', 'zg-sv': 'sv' };
	var start = map[ hash ] || hash;
	if ( ! start ) {
		try {
			start = localStorage.getItem( KEY );
		} catch ( e ) {}
	}
	show( start || 'prehled' );

	// Neplatné pole ve skryté záložce → přepnout na ni.
	var form = root.querySelector( '.zg-adm-form' );
	if ( form ) {
		form.addEventListener( 'invalid', function ( e ) {
			var p = e.target.closest( '.zg-adm-panel' );
			if ( p && ! p.classList.contains( 'is-active' ) ) {
				show( p.getAttribute( 'data-tab' ) );
			}
		}, true );
	}
} )();

/* Doprava zdarma – pásma cen podle hodnoty objednávky + srozumitelný náhled. */
( function () {
	var wrap = document.querySelector( '.zg-fs-zones' );
	if ( ! wrap ) {
		return;
	}
	function num( v ) {
		v = String( v || '' ).replace( /[\s ]/g, '' ).replace( ',', '.' );
		return v === '' || isNaN( v ) ? null : parseFloat( v );
	}
	function fmt( n, cur ) {
		return n.toLocaleString( 'cs-CZ', { maximumFractionDigits: 2 } ) + ' ' + cur;
	}
	function both( czk, eur ) {
		return fmt( czk, 'Kč' ) + ( eur !== null ? ' / ' + fmt( eur, '€' ) : '' );
	}
	function renumber( zone ) {
		zone.querySelectorAll( '.zg-fs-tier' ).forEach( function ( tr, i ) {
			tr.querySelectorAll( 'input[name]' ).forEach( function ( inp ) {
				inp.name = inp.name.replace( /\[tiers\]\[\d+\]/, '[tiers][' + i + ']' );
			} );
		} );
	}
	function preview( zone ) {
		var out = [];
		var free = num( zone.querySelector( '.zg-fs-czk' ).value );
		var freeEur = num( zone.querySelector( '.zg-fs-eur' ).value );
		var mode = zone.querySelector( 'input[type=radio]:checked' );
		var tiers = [];
		if ( mode && 'weight' === mode.value ) {
			zone.querySelectorAll( '.zg-fs-tier' ).forEach( function ( tr, i ) {
				var g = function ( k ) { var el = tr.querySelector( '[data-k=' + k + ']' ); return el ? num( el.value ) : null; };
				var t = { from: i === 0 ? 0 : g( 'from_kg' ), cost: g( 'cost_czk' ), costEur: g( 'cost_eur' ) };
				if ( t.from !== null && t.cost !== null ) {
					tiers.push( t );
				}
			} );
			tiers.sort( function ( a, b ) { return a.from - b.from; } );
			tiers.forEach( function ( t, i ) {
				var next = i + 1 < tiers.length ? tiers[ i + 1 ].from : null;
				var range = next !== null ? ( t.from === 0 ? 'do ' + fmt( next, 'kg' ) : fmt( t.from, 'kg' ) + ' – ' + fmt( next, 'kg' ) ) : ( t.from === 0 ? 'jakákoli hmotnost' : 'nad ' + fmt( t.from, 'kg' ) );
				out.push( '<li>Zboží ' + range + ' → doprava <strong>' + both( t.cost, t.costEur ) + '</strong></li>' );
			} );
			if ( free !== null ) {
				out.push( '<li>Objednávka od ' + both( free, freeEur ) + ' → doprava <strong>zdarma</strong> (bez ohledu na hmotnost)</li>' );
			}
			zone.querySelector( '.zg-fs-preview' ).innerHTML = out.length ? '<span>Jak to uvidí zákazník (bez DPH):</span><ul>' + out.join( '' ) + '</ul>' : '';
			return;
		}
		if ( mode && 'tiers' === mode.value ) {
			zone.querySelectorAll( '.zg-fs-tier' ).forEach( function ( tr, i ) {
				var g = function ( k ) { var el = tr.querySelector( '[data-k=' + k + ']' ); return el ? num( el.value ) : null; };
				var t = { from: i === 0 ? 0 : g( 'from_czk' ), fromEur: i === 0 ? 0 : g( 'from_eur' ), cost: g( 'cost_czk' ), costEur: g( 'cost_eur' ) };
				if ( t.from !== null && t.cost !== null ) {
					tiers.push( t );
				}
			} );
			tiers.sort( function ( a, b ) { return a.from - b.from; } );
			tiers = tiers.filter( function ( t ) { return free === null || t.from < free; } );
			tiers.forEach( function ( t, i ) {
				var next = i + 1 < tiers.length ? tiers[ i + 1 ].from : free;
				var range = next !== null ? 'Objednávka ' + fmt( t.from, 'Kč' ) + ' – ' + fmt( next - 1, 'Kč' ) : 'Objednávka od ' + fmt( t.from, 'Kč' );
				out.push( '<li>' + range + ' → doprava <strong>' + both( t.cost, t.costEur ) + '</strong></li>' );
			} );
		} else if ( free !== null ) {
			out.push( '<li>Objednávka pod ' + fmt( free, 'Kč' ) + ' → doprava podle nastavení ve WooCommerce</li>' );
		}
		if ( free !== null ) {
			out.push( '<li>Objednávka od ' + both( free, freeEur ) + ' → doprava <strong>zdarma</strong></li>' );
		}
		zone.querySelector( '.zg-fs-preview' ).innerHTML = out.length ? '<span>Jak to uvidí zákazník (bez DPH):</span><ul>' + out.join( '' ) + '</ul>' : '';
	}
	wrap.querySelectorAll( '.zg-fs-zone' ).forEach( preview );

	wrap.addEventListener( 'input', function ( e ) {
		var zone = e.target.closest( '.zg-fs-zone' );
		if ( zone ) {
			preview( zone );
		}
	} );
	wrap.addEventListener( 'change', function ( e ) {
		var zone = e.target.closest( '.zg-fs-zone' );
		if ( zone && 'radio' === e.target.type ) {
			var box = zone.querySelector( '.zg-fs-tiers' );
			box.hidden = 'method' === e.target.value;
			box.setAttribute( 'data-basis', 'weight' === e.target.value ? 'weight' : 'value' );
		}
		if ( zone ) {
			preview( zone );
		}
	} );
	wrap.addEventListener( 'click', function ( e ) {
		var zone = e.target.closest( '.zg-fs-zone' );
		if ( ! zone ) {
			return;
		}
		if ( e.target.closest( '.zg-fs-add' ) ) {
			e.preventDefault();
			var body = zone.querySelector( '.zg-fs-tiers tbody' );
			var first = body.querySelector( '.zg-fs-tier' );
			var row = first.cloneNode( true );
			row.querySelectorAll( 'input' ).forEach( function ( i ) { i.value = ''; } );
			var base = first.querySelector( 'input[name]' ).name.replace( /\[tiers\].*$/, '[tiers][0]' );
			row.cells[ 0 ].innerHTML = '<div class="zg-fs-money zg-fs-b-value"><input type="text" inputmode="decimal" data-k="from_czk" name="' + base + '[from_czk]"><span>Kč</span><input type="text" inputmode="decimal" data-k="from_eur" name="' + base + '[from_eur]"><span>€</span></div>'
				+ '<div class="zg-fs-money zg-fs-b-weight"><span>nad</span><input type="text" inputmode="decimal" data-k="from_kg" name="' + base + '[from_kg]"><span>kg</span></div>';
			row.cells[ 2 ].innerHTML = '<button type="button" class="button-link zg-fs-del" aria-label="Odebrat">✕</button>';
			body.appendChild( row );
			renumber( zone );
			var vis = row.querySelector( zone.querySelector( '.zg-fs-tiers' ).getAttribute( 'data-basis' ) === 'weight' ? '[data-k=from_kg]' : '[data-k=from_czk]' );
			if ( vis ) {
				vis.focus();
			}
			preview( zone );
		}
		if ( e.target.closest( '.zg-fs-del' ) ) {
			e.preventDefault();
			e.target.closest( '.zg-fs-tier' ).remove();
			renumber( zone );
			preview( zone );
		}
	} );
} )();
