/**
 * Tools tab - repair images left in a bad state by earlier versions.
 * Checks, then repairs, the library one batch per request.
 */
( function () {
	'use strict';

	var cfg = window.SlashImageTools || {};
	var i18n = cfg.repair || {};
	var root, status, actions;

	function post( step, cursor ) {
		var body = new URLSearchParams( { action: 'slash_image_repair', nonce: cfg.nonce || '', step: step, cursor: cursor } );
		return fetch( cfg.ajax_url, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				if ( ! j || ! j.success ) {
					throw new Error( ( j && j.data && j.data.message ) || i18n.failed );
				}
				return j.data;
			} );
	}

	/** Walk the whole library and add the counts up. */
	function walk( step, totals, cursor ) {
		return post( step, cursor || 0 ).then( function ( d ) {
			totals.partial += d.partial;
			totals.credits += d.credits;
			totals.names += d.names;
			return d.done ? totals : walk( step, totals, d.cursor );
		} );
	}

	function fill( text, values ) {
		return text.replace( /%(\d)\$d/g, function ( m, n ) { return Number( values[ n - 1 ] ).toLocaleString(); } );
	}

	function button( step, label, primary ) {
		var b = document.createElement( 'button' );
		b.type = 'button';
		b.className = 'slash-image-btn' + ( primary ? ' slash-image-btn--primary' : '' );
		b.dataset.step = step;
		b.textContent = label;
		actions.appendChild( b );
	}

	function show( lines ) {
		status.textContent = '';
		lines.forEach( function ( line ) {
			var p = document.createElement( 'p' );
			p.textContent = line;
			status.appendChild( p );
		} );
	}

	function report( t ) {
		var lines = [];
		actions.textContent = '';
		if ( t.names ) {
			lines.push( fill( i18n.found_names, [ t.names ] ) );
			button( 'names', i18n.btn_names, true );
		}
		if ( t.partial ) {
			lines.push( fill( i18n.found_partial, [ t.partial, t.credits ] ) );
			root.dataset.confirm = fill( i18n.confirm_partial, [ t.partial, t.credits ] );
			button( 'partial', i18n.btn_partial, true );
		}
		show( lines.length ? lines : [ i18n.none ] );
		button( 'scan', i18n.btn_again, false );
	}

	function run( step ) {
		if ( 'partial' === step && ! window.confirm( root.dataset.confirm ) ) {
			return;
		}
		actions.querySelectorAll( 'button' ).forEach( function ( b ) { b.disabled = true; } );
		show( [ 'scan' === step ? i18n.checking : i18n.working ] );

		walk( step, { partial: 0, credits: 0, names: 0 } ).then( function ( t ) {
			if ( 'scan' === step ) {
				report( t );
				return;
			}
			actions.textContent = '';
			button( 'scan', i18n.btn_again, false );
			show( [ fill( 'names' === step ? i18n.done_names : i18n.done_partial, [ 'names' === step ? t.names : t.partial ] ) ] );
		} ).catch( function ( e ) {
			actions.textContent = '';
			button( 'scan', i18n.btn_again, false );
			show( [ e.message || i18n.failed ] );
		} );
	}

	function init() {
		root = document.getElementById( 'slash-image-repair' );
		if ( ! root ) { return; }
		status = root.querySelector( '[data-repair-status]' );
		actions = root.querySelector( '[data-repair-actions]' );
		actions.addEventListener( 'click', function ( e ) {
			var b = e.target.closest( '[data-step]' );
			if ( b ) { run( b.dataset.step ); }
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
