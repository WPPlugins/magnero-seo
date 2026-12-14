/**
 * Magnero SEO: the groups of the plugin's entries in the WordPress admin menu.
 *
 * The server hands this script the element id of the plugin's top level entry, the page slugs of the direct entries (plain links above the groups, never folded)
 * and, per group, its words and the page slugs of its entries, in the order they are shown (window.magneroSeoMenuGroups). The script moves the existing entries
 * into that order and puts a button above each group; the button folds and unfolds the entries of its group (aria-expanded tells which). The group of the page
 * that is open starts unfolded, every other group folded. The links themselves (their address, words and classes) are never changed or removed, and an entry
 * that the server names nowhere is kept, after the groups and always shown.
 *
 * Without the script the menu is the plain list of links. The script is printed right after the menu (the "adminmenu" action), so the groups are made before the
 * page is drawn. It touches nothing outside the one top level entry, builds no markup from text (no innerHTML), makes no request and keeps nothing in the browser.
 *
 * Every function call below fits on one line: callbacks are named functions or small closures made by a function, which is also the shape the PHP_CodeSniffer
 * rules of the repository accept for JavaScript files.
 *
 * @package MagneroSEO
 */

( function () {
	'use strict';

	const data  = window.magneroSeoMenuGroups;
	const entry = data && 'string' === typeof data.menu ? document.getElementById( data.menu ) : null;
	const list  = entry ? submenuOf( entry ) : null;

	if ( ! list || ! Array.isArray( data.groups ) || entry.classList.contains( 'magneroseo-mg' ) ) {
		return;
	}

	function submenuOf( element ) {
		for ( const child of Array.from( element.children ) ) {
			if ( 'UL' === child.tagName && child.classList.contains( 'wp-submenu' ) ) {
				return child;
			}
		}

		return null;
	}

	function linkOf( item ) {
		for ( const child of Array.from( item.children ) ) {
			if ( 'A' === child.tagName ) {
				return child;
			}
		}

		return null;
	}

	// The page slug of an entry: the page argument of the address of its link.
	function pageOf( item ) {
		const link  = linkOf( item );
		const match = link ? /[?&]page=([^&#]*)/.exec( link.getAttribute( 'href' ) || '' ) : null;

		if ( ! match ) {
			return '';
		}

		try {
			return decodeURIComponent( match[ 1 ] );
		} catch ( error ) {
			return '';
		}
	}

	function isCurrent( item ) {
		const link = linkOf( item );

		return item.classList.contains( 'current' ) || ( null !== link && 'page' === link.getAttribute( 'aria-current' ) );
	}

	function setOpen( button, items, open ) {
		button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );

		for ( const item of items ) {
			item.hidden = ! open;
		}
	}

	function toggler( button, items ) {
		return function () {
			setOpen( button, items, 'true' !== button.getAttribute( 'aria-expanded' ) );
		};
	}

	// WordPress opens the menu of a top level entry that is not the page while a link inside it has the focus; a button of a group does the same.
	function openEntry() {
		entry.classList.add( 'opensub' );
	}

	function closeEntry() {
		entry.classList.remove( 'opensub' );
	}

	const pages = new Map();

	for ( const item of Array.from( list.children ) ) {
		const page = 'LI' === item.tagName ? pageOf( item ) : '';

		if ( '' !== page && ! pages.has( page ) ) {
			pages.set( page, item );
		}
	}

	// Whether an entry already has its place: a direct entry or one of a group.
	function isPlaced( item ) {
		return item.classList.contains( 'magneroseo-mg-item' ) || item.classList.contains( 'magneroseo-mg-direct' );
	}

	// A direct entry: moved to its place above the groups and left a plain link.
	function addDirect( page ) {
		const item = pages.get( page );

		if ( item && ! isPlaced( item ) ) {
			item.classList.add( 'magneroseo-mg-direct' );
			list.appendChild( item );
		}
	}

	// The entries of a group, each at most once and never one that has its place already.
	function itemsOf( group ) {
		const items = [];

		for ( const page of Array.isArray( group.pages ) ? group.pages : [] ) {
			const item = pages.get( page );

			if ( item && ! isPlaced( item ) && ! items.includes( item ) ) {
				items.push( item );
			}
		}

		return items;
	}

	// Marks the entries of a group and gives each an id (when it has none) for aria-controls of the button.
	function marker( index, ids ) {
		return function ( item, position ) {
			item.classList.add( 'magneroseo-mg-item' );

			if ( ! item.id ) {
				item.id = 'magneroseo-mg-' + index + '-' + position;
			}

			ids.push( item.id );
		};
	}

	function addGroup( group, index ) {
		const items = itemsOf( group );

		if ( 0 === items.length || 'string' !== typeof group.label ) {
			return;
		}

		const head   = document.createElement( 'li' );
		const button = document.createElement( 'button' );
		const ids    = [];

		items.forEach( marker( index, ids ) );

		head.className     = 'magneroseo-mg-head';
		button.type        = 'button';
		button.className   = 'magneroseo-mg-toggle';
		button.textContent = group.label;

		button.setAttribute( 'aria-controls', ids.join( ' ' ) );
		button.addEventListener( 'click', toggler( button, items ) );
		button.addEventListener( 'focus', openEntry );
		button.addEventListener( 'blur', closeEntry );
		head.appendChild( button );
		list.appendChild( head );
		items.forEach( append );
		setOpen( button, items, items.some( isCurrent ) );
	}

	function append( item ) {
		list.appendChild( item );
	}

	function isLeftOver( item ) {
		return 'LI' === item.tagName && '' !== pageOf( item ) && ! isPlaced( item );
	}

	entry.classList.add( 'magneroseo-mg' );
	( Array.isArray( data.direct ) ? data.direct : [] ).forEach( addDirect );
	data.groups.forEach( addGroup );

	// The entries no group names (another plugin may add one under this entry) follow the groups, in their own order.
	Array.from( list.children ).filter( isLeftOver ).forEach( append );
}() );
