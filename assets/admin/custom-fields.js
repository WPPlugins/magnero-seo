/**
 * Magnero SEO: the rows of the mapping of ACF fields to template variables (the card "ACF fields as variables" of the Titles screen).
 *
 * The script is a convenience and nothing else. The card is complete without it: a mapping is added in the empty row that is always printed, changed in its own
 * fields, and removed by clearing its name and its field. With it:
 *  1. "Add another field" copies the inert row template of the card (a <template> element) into the table, with the next index in the names and the ids of its
 *     fields, until the table holds the most rows a mapping list takes;
 *  2. "Remove" empties the row (the name, the field and the content types) and hides it. The row is still posted, empty, and the server drops an empty row;
 *  3. choosing a registered field sets the type select of the row to the type ACF says the field has.
 *
 * It reads everything from the markup (the maximum, the template, the data-type of each option), holds no data of its own and no value of any field, builds no
 * markup from text (no innerHTML, no eval: it clones the nodes of the template and sets attributes), makes no request and keeps nothing in the browser.
 *
 * Every function call below fits on one line: callbacks are named functions or small closures made by a function, which is also the shape the PHP_CodeSniffer
 * rules of the repository accept for JavaScript files.
 *
 * @package MagneroSEO
 */

( function () {
	'use strict';

	const roots       = Array.from( document.querySelectorAll( '[data-magneroseo-acf]' ) );
	const placeholder = '__INDEX__';
	const renamed     = [ 'name', 'id', 'for' ];

	if ( 0 === roots.length ) {
		return;
	}

	function rowsOf( root ) {
		return Array.from( root.querySelectorAll( '[data-magneroseo-acf-rows] > tr' ) );
	}

	function isVisible( row ) {
		return ! row.hidden;
	}

	function isHidden( row ) {
		return row.hidden;
	}

	function visibleRowsOf( root ) {
		return rowsOf( root ).filter( isVisible );
	}

	function maximum( root ) {
		const parsed = parseInt( root.getAttribute( 'data-magneroseo-acf-max' ) || '', 10 );

		return Number.isInteger( parsed ) && parsed > 0 ? parsed : 32;
	}

	function showButtons( root ) {
		Array.from( root.querySelectorAll( '[data-magneroseo-acf-add], [data-magneroseo-acf-clear]' ) ).forEach( unhide );
	}

	function unhide( button ) {
		button.hidden = false;
	}

	function refreshAdd( root ) {
		const add = root.querySelector( '[data-magneroseo-acf-add]' );

		if ( add ) {
			add.disabled = visibleRowsOf( root ).length >= maximum( root );
		}
	}

	function renameAttributes( element, index ) {
		for ( const attribute of renamed ) {
			const value = element.getAttribute( attribute );

			if ( null !== value && value.indexOf( placeholder ) !== -1 ) {
				element.setAttribute( attribute, value.split( placeholder ).join( index ) );
			}
		}
	}

	function renameRow( row, index ) {
		renameAttributes( row, index );

		for ( const element of row.querySelectorAll( '*' ) ) {
			renameAttributes( element, index );
		}
	}

	function addRow( root ) {
		const template = root.querySelector( '[data-magneroseo-acf-template]' );
		const body     = root.querySelector( '[data-magneroseo-acf-rows]' );
		const rows     = rowsOf( root );

		if ( ! body || visibleRowsOf( root ).length >= maximum( root ) ) {
			return;
		}

		const reusable = rows.find( isHidden );
		let row        = null;

		if ( reusable ) {
			reusable.hidden = false;
			body.appendChild( reusable );
			row = reusable;
		} else {
			if ( ! template || ! template.content ) {
				return;
			}

			const source = template.content.firstElementChild;

			if ( ! source ) {
				return;
			}

			row = source.cloneNode( true );

			renameRow( row, String( rows.length ) );
			body.appendChild( row );
		}

		showButtons( row );
		refreshAdd( root );

		const first = row.querySelector( 'input[type="text"]' );

		if ( first ) {
			first.focus();
		}
	}

	function clearRow( root, row ) {
		Array.from( row.querySelectorAll( 'input[type="text"]' ) ).forEach( emptyText );
		Array.from( row.querySelectorAll( 'input[type="checkbox"]' ) ).forEach( uncheck );
		Array.from( row.querySelectorAll( 'select' ) ).forEach( firstOption );
		row.hidden = true;
		refreshAdd( root );
	}

	function emptyText( input ) {
		input.value = '';
	}

	function uncheck( input ) {
		input.checked = false;
	}

	function firstOption( select ) {
		select.selectedIndex = 0;
	}

	function onClick( event ) {
		const target = event.target instanceof Element ? event.target : null;
		const root   = target ? target.closest( '[data-magneroseo-acf]' ) : null;

		if ( ! target || ! root ) {
			return;
		}

		const add   = target.closest( '[data-magneroseo-acf-add]' );
		const clear = target.closest( '[data-magneroseo-acf-clear]' );

		if ( add ) {
			event.preventDefault();
			addRow( root );

			return;
		}

		const row = clear ? clear.closest( 'tr' ) : null;

		if ( clear && row ) {
			event.preventDefault();
			clearRow( root, row );
		}
	}

	function onChange( event ) {
		const target = event.target instanceof Element ? event.target : null;
		const key    = target ? target.closest( '[data-magneroseo-acf-key]' ) : null;
		const row    = key ? key.closest( 'tr' ) : null;
		const type   = row ? row.querySelector( '[data-magneroseo-acf-type]' ) : null;

		if ( ! key || ! type || key.selectedIndex < 0 ) {
			return;
		}

		const wanted = key.options[ key.selectedIndex ].getAttribute( 'data-type' );

		if ( wanted && hasOption( type, wanted ) ) {
			type.value = wanted;
		}
	}

	function hasOption( select, value ) {
		for ( const option of select.options ) {
			if ( option.value === value ) {
				return true;
			}
		}

		return false;
	}

	function start( root ) {
		showButtons( root );
		refreshAdd( root );
	}

	roots.forEach( start );
	document.addEventListener( 'click', onClick );
	document.addEventListener( 'change', onChange );
}() );
