/**
 * Magnero SEO admin: progressive enhancement of the settings page.
 *
 * The page is complete without this file: every screen and every setting is on it and the form saves. When this script
 * runs it shows one screen at a time, turns the sections of a screen into tabs, keeps the screen in step with the admin
 * menu without a reload (except the screens that read their data when they are the page and every link that names a subview of a screen, such as ?view= or ?edit=, which the
 * browser follows to the server with its query, its fragment and its history), asks before a button that deletes does, tells when the form has unsaved changes and offers to discard them, and lets the five module
 * switches of the module cards switch their module on or off at once. Those switches are the only thing here that makes a
 * request. The five modules whose flag is a field of the settings form are switched by that field and saved by the form, so the page
 * prints no REST switch for them and the first kind below binds only where the page prints one: a PATCH of one boolean field of the settings route of this site and, after a save, a GET of its diagnostics
 * route, both to addresses of this origin from the page, with the login cookie and the REST nonce of the page. The five
 * further cards whose module keeps its own saved flag (technical, link checker, news, video, podcast) have a switch and an
 * adapter of their own below: a PATCH of one family to the module-switches route of this site and a GET of that route or
 * of the diagnostics to read what is saved, under the same rules. The script
 * keeps nothing in the browser and builds every node with textContent: no innerHTML, no eval, no inline handler. Its words
 * come from the page (window.magneroSeoAdmin, translated by PHP).
 *
 * The page has the plugin navigation of the original design: its current entry and the breadcrumb follow the screen that is open, the button of the top bar (printed hidden) opens and
 * closes the navigation as a drawer on a narrow window, and the sections of the settings screens (data-magneroseo-layout="settings") are shown as its vertical navigation with the
 * arrows up and down. None of this makes a request; without the script the navigation is simply a list of links above the content.
 *
 * Every function call below fits on one line: callbacks are named functions or small closures made by a function, which
 * is also the shape the PHP_CodeSniffer rules of the repository accept for JavaScript files.
 *
 * @package MagneroSEO
 */

( function () {
	'use strict';

	const data = window.magneroSeoAdmin;
	const root = document.querySelector( '.magneroseo-admin' );

	// The page marks its wrapper (magneroseo-early) so that only the screen it was asked for is painted before this script runs. Whatever happens next, the mark is taken off here: this script
	// either shows the screens one at a time itself or leaves the plain page with every screen on it.
	if ( root ) {
		root.classList.remove( 'magneroseo-early' );
	}

	if ( ! data || ! data.screens || ! data.text || ! root ) {
		return;
	}

	const text        = data.text;
	const blocked     = true === data.blocked;
	const form        = root.querySelector( '[data-magneroseo-form]' );
	const status      = root.querySelector( '#magneroseo-save-status' );
	const live        = root.querySelector( '#magneroseo-live' );
	const alertRegion = root.querySelector( '#magneroseo-alert' );
	const slugPrefix  = 'magnero-seo-';
	const screens     = {};
	const tabsets     = {};
	const state       = {
		current: root.getAttribute( 'data-magneroseo-screen' ) || 'dashboard',
		submitting: false,
		invalidAnnounced: false
	};
	const nav         = {
		links: Array.from( root.querySelectorAll( '[data-magneroseo-nav]' ) ),
		crumb: root.querySelector( '[data-magneroseo-crumb]' ),
		toggle: root.querySelector( '#magneroseo-menu-toggle' ),
		sidebar: root.querySelector( '#magneroseo-sidebar' )
	};
	const search      = {
		wrap: root.querySelector( '[data-magneroseo-search]' ),
		input: root.querySelector( '#magneroseo-screen-search' ),
		results: root.querySelector( '#magneroseo-search-results' )
	};

	// The width at which app.css lays the vertical settings navigation out as a row (a phone). The script asks the browser, so what the keys do follows what is on screen now, not what was on screen at load.
	const narrow = 'function' === typeof window.matchMedia ? window.matchMedia( '(max-width: 600px)' ) : null;

	// ---------------------------------------------------------------- small helpers

	function format( pattern, value ) {
		return String( pattern ).replace( '%s', value );
	}

	function setText( region, message ) {
		return function () {
			region.textContent = message;
		};
	}

	// A live region only speaks when its text changes, so it is emptied first and filled a moment later.
	function announce( region, message ) {
		if ( ! region ) {
			return;
		}

		region.textContent = '';
		window.setTimeout( setText( region, message ), 60 );
	}

	function collectScreen( element ) {
		screens[ element.getAttribute( 'data-screen' ) ] = element;
	}

	root.querySelectorAll( '.magneroseo-screen[data-screen]' ).forEach( collectScreen );

	if ( ! screens[ state.current ] ) {
		state.current = 'dashboard';
	}

	// The screen this page was printed for and the query it was printed for (a view, a rule to edit, a page of a list): a screen that reads its data when it is the page is only right to show
	// while it is this one, and only for this query. The query is read before the script pushes anything to the history.
	const printedFor    = state.current;
	const printedSearch = window.location.search;

	// ---------------------------------------------------------------- sections as tabs

	function selectTab( set, index, focus ) {
		const count = set.tabs.length;

		for ( let position = 0; position < count; position++ ) {
			const on = position === index;

			set.tabs[ position ].setAttribute( 'aria-selected', on ? 'true' : 'false' );
			set.tabs[ position ].tabIndex   = on ? 0 : -1;
			set.sections[ position ].hidden = ! on;
		}

		if ( focus ) {
			set.tabs[ index ].focus();
		}
	}

	// The section that the person picks is written into the address (without a new history entry), so that a save, which comes back to the address it was sent from
	// (syncReferer), and a reload open the same section; the state of the history entry (the screen) is kept.
	function rememberTab( set, index ) {
		const section = set.sections[ index ];

		if ( section.id && window.history && 'function' === typeof window.history.replaceState ) {
			window.history.replaceState( window.history.state, '', window.location.pathname + window.location.search + '#' + section.id );
		}
	}

	function makeTabClick( set, index ) {
		return function () {
			selectTab( set, index, false );
			rememberTab( set, index );
		};
	}

	// A settings navigation is a column (arrows up and down) except where the stylesheet makes it a row; then it is a row for the keyboard and for assistive technology too (arrows left and right, mirrored in a right to left page).
	function isVertical( set ) {
		return set.vertical && ! ( narrow && narrow.matches );
	}

	function syncOrientation() {
		for ( const id of Object.keys( tabsets ) ) {
			if ( tabsets[ id ].vertical ) {
				tabsets[ id ].list.setAttribute( 'aria-orientation', isVertical( tabsets[ id ] ) ? 'vertical' : 'horizontal' );
			}
		}
	}

	function makeTabKeydown( set, index ) {
		return function ( event ) {
			const rtl      = 'rtl' === window.getComputedStyle( root ).direction;
			const column   = isVertical( set );
			const forward  = column ? 'ArrowDown' : ( rtl ? 'ArrowLeft' : 'ArrowRight' );
			const backward = column ? 'ArrowUp' : ( rtl ? 'ArrowRight' : 'ArrowLeft' );
			const last     = set.tabs.length - 1;
			let target     = -1;

			if ( event.key === forward ) {
				target = index === last ? 0 : index + 1;
			} else if ( event.key === backward ) {
				target = 0 === index ? last : index - 1;
			} else if ( 'Home' === event.key ) {
				target = 0;
			} else if ( 'End' === event.key ) {
				target = last;
			}

			if ( target >= 0 ) {
				event.preventDefault();
				selectTab( set, target, true );
				rememberTab( set, target );
			}
		};
	}

	function buildTabs( id, screen ) {
		const sections = Array.from( screen.children ).filter( isSection );

		if ( sections.length < 2 ) {
			return;
		}

		// The sections of a settings screen are the entries of the vertical navigation of the original design (arrows up and down); those of every other screen are a row of tabs.
		const vertical = 'settings' === screen.getAttribute( 'data-magneroseo-layout' );
		const list     = document.createElement( 'div' );
		const set      = {
			tabs: [],
			sections: sections,
			vertical: vertical,
			list: list
		};

		list.className = vertical ? 'magneroseo-tabs is-vertical' : 'magneroseo-tabs';
		list.setAttribute( 'role', 'tablist' );
		list.setAttribute( 'aria-label', format( text.sections, data.screens[ id ].label ) );

		if ( vertical ) {
			list.setAttribute( 'aria-orientation', isVertical( set ) ? 'vertical' : 'horizontal' );
		}

		const total = sections.length;

		for ( let index = 0; index < total; index++ ) {
			const section = sections[ index ];
			const tab     = document.createElement( 'button' );

			tab.type      = 'button';
			tab.className = 'magneroseo-tab';
			tab.id        = section.id + '-tab';
			tab.setAttribute( 'role', 'tab' );
			tab.setAttribute( 'aria-controls', section.id );
			tab.textContent = section.getAttribute( 'data-label' ) || '';
			section.setAttribute( 'role', 'tabpanel' );
			section.setAttribute( 'aria-labelledby', tab.id );
			tab.addEventListener( 'click', makeTabClick( set, index ) );
			tab.addEventListener( 'keydown', makeTabKeydown( set, index ) );
			set.tabs.push( tab );
			list.appendChild( tab );
		}

		if ( vertical ) {
			placeSettingsLayout( screen, list, sections );
		} else {
			screen.insertBefore( list, sections[ 0 ] );
		}

		screen.classList.add( 'magneroseo-has-tabs' );
		selectTab( set, 0, false );
		tabsets[ id ] = set;
	}

	// The navigation and the sections side by side: the layout takes the place of the first section, the navigation goes in its first column and the sections, in their order, in its second.
	function placeSettingsLayout( screen, list, sections ) {
		const layout = document.createElement( 'div' );
		const body   = document.createElement( 'div' );

		layout.className = 'magneroseo-settings-layout';
		body.className   = 'magneroseo-settings-body';
		screen.insertBefore( layout, sections[ 0 ] );
		layout.appendChild( list );
		layout.appendChild( body );

		for ( const section of sections ) {
			body.appendChild( section );
		}
	}

	function isSection( child ) {
		return child.classList.contains( 'magneroseo-section' );
	}

	// ---------------------------------------------------------------- screens and the admin menu

	function slugOf( anchor ) {
		try {
			const url = new URL( anchor.href, window.location.href );

			if ( ! /\/admin\.php$/.test( url.pathname ) ) {
				return '';
			}

			return url.searchParams.get( 'page' ) || '';
		} catch ( error ) {
			return '';
		}
	}

	function screenOfSlug( slug ) {
		for ( const id of Object.keys( data.screens ) ) {
			if ( data.screens[ id ].slug === slug ) {
				return id;
			}
		}

		return '';
	}

	function markEntry( anchor, on ) {
		const item = anchor.parentElement;

		if ( item && 'LI' === item.tagName ) {
			item.classList.toggle( 'current', on );
		}

		anchor.classList.toggle( 'current', on );

		if ( on ) {
			anchor.setAttribute( 'aria-current', 'page' );
		} else {
			anchor.removeAttribute( 'aria-current' );
		}
	}

	function updateMenu( id ) {
		const menu = document.getElementById( 'adminmenu' );

		if ( ! menu ) {
			return;
		}

		for ( const anchor of menu.querySelectorAll( 'a[href]' ) ) {
			const slug = slugOf( anchor );

			if ( 0 === slug.indexOf( slugPrefix ) ) {
				markEntry( anchor, slug === data.screens[ id ].slug );
			}
		}
	}

	function updateTitle( id ) {
		const title = document.title;
		const at    = title.indexOf( ' ‹ ' );

		if ( at > 0 ) {
			document.title = data.screens[ id ].label + title.slice( at );
		}
	}

	// ---------------------------------------------------------------- the plugin navigation: its current entry, the breadcrumb and the drawer of a narrow window

	function markNav( link, id ) {
		const on = id === link.getAttribute( 'data-magneroseo-nav' );

		link.classList.toggle( 'is-current', on );

		if ( on ) {
			link.setAttribute( 'aria-current', 'page' );
		} else {
			link.removeAttribute( 'aria-current' );
		}
	}

	// The navigation and the breadcrumb of the page say which screen is open, whichever way it was opened (a link, the history, a field that had to be shown).
	function updateNav( id ) {
		for ( const link of nav.links ) {
			markNav( link, id );
		}

		if ( nav.crumb && data.screens[ id ] ) {
			nav.crumb.textContent = data.screens[ id ].label;
		}
	}

	function setDrawer( open ) {
		root.classList.toggle( 'is-nav-open', open );

		if ( nav.toggle ) {
			nav.toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		}
	}

	function focusDrawer() {
		const target = nav.sidebar ? nav.sidebar.querySelector( '[aria-current="page"]' ) || nav.sidebar.querySelector( 'a[href]' ) : null;

		if ( target ) {
			target.focus();
		}
	}

	function onMenuToggle() {
		const open = ! root.classList.contains( 'is-nav-open' );

		setDrawer( open );

		if ( open ) {
			focusDrawer();
		}
	}

	// Escape closes the open drawer and gives the focus back to the button that opened it.
	function onNavKeydown( event ) {
		if ( 'Escape' !== event.key || ! root.classList.contains( 'is-nav-open' ) ) {
			return;
		}

		setDrawer( false );

		if ( nav.toggle ) {
			nav.toggle.focus();
		}
	}

	// The drawer and the button that opens it are one thing: what happens in either does not close it.
	function insideDrawer( target ) {
		return ( nav.sidebar && nav.sidebar.contains( target ) ) || ( nav.toggle && nav.toggle.contains( target ) );
	}

	// A click anywhere but in the drawer or on its button closes it, and so does focus that leaves it (Tab or Shift+Tab to the page behind it), so that an overlay is never left open over the place the keyboard is in.
	function onNavOutside( event ) {
		if ( ! root.classList.contains( 'is-nav-open' ) || ! ( event.target instanceof Node ) || insideDrawer( event.target ) ) {
			return;
		}

		setDrawer( false );
	}

	// ---------------------------------------------------------------- the screen search of the top bar

	// The search looks only at the entries of the navigation that is on the page: the screens this person may open, with their real addresses. It reads the words of those links, builds a list of links to
	// the same addresses and asks no server, so it can neither offer a screen that was not printed for this person nor open one by any other way than the link itself, which the rules of
	// onDocumentClick() handle as for any link to a screen (the dirty-form guard included).
	function entryLabel( link ) {
		const label = link.querySelector( '.magneroseo-nav-text' );

		return label ? label.textContent.trim() : '';
	}

	function makeResult( link ) {
		const item = document.createElement( 'a' );
		const icon = document.createElement( 'span' );
		const word = document.createElement( 'span' );

		// The classes and the id of the entry give the result the icon of its screen by the same rule as the navigation; the list is not part of the navigation (nav.links was read at load).
		item.className = 'magneroseo-search-link magneroseo-nav-link';
		item.href      = link.href;
		item.setAttribute( 'data-magneroseo-nav', link.getAttribute( 'data-magneroseo-nav' ) || '' );
		icon.className = 'magneroseo-nav-icon';
		icon.setAttribute( 'aria-hidden', 'true' );
		word.className   = 'magneroseo-nav-text';
		word.textContent = entryLabel( link );
		item.appendChild( icon );
		item.appendChild( word );

		return item;
	}

	function matchesSearch( needle ) {
		return function ( link ) {
			return entryLabel( link ).toLocaleLowerCase().indexOf( needle ) >= 0;
		};
	}

	function hideResults() {
		search.results.hidden = true;
	}

	function resultLinks() {
		return Array.from( search.results.querySelectorAll( 'a[href]' ) );
	}

	// What was typed decides the list: nothing typed shows no list; no match says so in words (the list and the live region); a match is a link for each screen whose name has the words.
	function onSearchInput() {
		const needle = search.input.value.trim().toLocaleLowerCase();

		search.results.textContent = '';

		if ( '' === needle ) {
			hideResults();

			return;
		}

		const hits = nav.links.filter( matchesSearch( needle ) );

		if ( 0 === hits.length ) {
			const none = document.createElement( 'p' );

			none.className   = 'magneroseo-search-none';
			none.textContent = text.searchNone;
			search.results.appendChild( none );
		}

		for ( const hit of hits ) {
			search.results.appendChild( makeResult( hit ) );
		}

		search.results.hidden = false;
		announce( live, 0 === hits.length ? text.searchNone : format( text.searchFound, String( hits.length ) ) );
	}

	// Clearing the search empties the field and the list; the focus goes back to the field when the person is working in it.
	function clearSearch( focusField ) {
		search.input.value         = '';
		search.results.textContent = '';
		hideResults();

		if ( focusField ) {
			search.input.focus();
		}
	}

	// Keys inside the search only: Escape clears it, the arrows move between the field and the links, Enter in the field follows the first link. Nothing is claimed anywhere else on the page.
	function onSearchKeydown( event ) {
		const links = resultLinks();
		const at    = links.indexOf( document.activeElement );

		if ( 'Escape' === event.key && ( '' !== search.input.value || ! search.results.hidden ) ) {
			event.preventDefault();
			clearSearch( true );
		} else if ( 'ArrowDown' === event.key && links.length > 0 ) {
			event.preventDefault();
			links[ Math.min( at + 1, links.length - 1 ) ].focus();
		} else if ( 'ArrowUp' === event.key && at >= 0 ) {
			event.preventDefault();

			if ( 0 === at ) {
				search.input.focus();
			} else {
				links[ at - 1 ].focus();
			}
		} else if ( 'Enter' === event.key && event.target === search.input && links.length > 0 ) {
			event.preventDefault();
			links[ 0 ].click();
		}
	}

	function finishSearch() {
		clearSearch( false );
	}

	// A followed result ends the search once the click has been handled (the same click opens the screen by the rules of onDocumentClick()).
	function onResultClick( event ) {
		if ( event.target instanceof Element && null !== event.target.closest( 'a[href]' ) ) {
			window.setTimeout( finishSearch, 0 );
		}
	}

	// A click or the focus anywhere but in the search puts the list away (the field keeps what was typed and shows the list again when it gets focus).
	function onSearchOutside( event ) {
		if ( search.results.hidden || ! ( event.target instanceof Node ) || search.wrap.contains( event.target ) ) {
			return;
		}

		hideResults();
	}

	// The search is printed hidden and works on the navigation of the page: without the script (or without a navigation, or without its two sentences) there is no field that does nothing.
	function bindSearch() {
		if ( ! search.wrap || ! search.input || ! search.results || nav.links.length < 1 || ! isWord( 'searchNone' ) || ! isWord( 'searchFound' ) ) {
			return;
		}

		search.wrap.hidden = false;
		search.input.addEventListener( 'input', onSearchInput );
		search.input.addEventListener( 'focus', onSearchInput );
		search.wrap.addEventListener( 'keydown', onSearchKeydown );
		search.results.addEventListener( 'click', onResultClick );
		document.addEventListener( 'click', onSearchOutside );
		document.addEventListener( 'focusin', onSearchOutside );
	}

	// The button is printed hidden: without the script the navigation simply stays above the content. With it the button opens and closes the drawer of the narrow window.
	function bindDrawer() {
		if ( ! nav.toggle || ! nav.sidebar ) {
			return;
		}

		nav.toggle.hidden = false;
		nav.toggle.addEventListener( 'click', onMenuToggle );
		document.addEventListener( 'keydown', onNavKeydown );
		document.addEventListener( 'click', onNavOutside );
		document.addEventListener( 'focusin', onNavOutside );
	}

	// options.php sends the browser back to the address the form was printed for; after a switch without a reload that must
	// be the address of the screen that is open now, not the one the page was loaded from, with the fragment of the section
	// that is open (a browser never sends the fragment itself, so without it a save always came back to the first section).
	function syncReferer() {
		const referer = form ? form.querySelector( 'input[name="_wp_http_referer"]' ) : null;

		if ( referer ) {
			referer.value = window.location.pathname + window.location.search + window.location.hash;
		}
	}

	// How far the top of the window is covered by the admin bar: the bar is fixed on a wide window and scrolls away on a narrow one.
	function coveredAtTop() {
		const bar = document.getElementById( 'wpadminbar' );

		if ( ! bar || 'fixed' !== window.getComputedStyle( bar ).position ) {
			return 0;
		}

		return bar.getBoundingClientRect().height;
	}

	// The screens are sections of one page that are shown one at a time, so opening another one is not a page load: the page becomes
	// as tall as the new screen and the browser alone decides where the window stays, which can be the middle of the new screen, or its
	// end when it is shorter than the place the person had scrolled to. When the head of the screen that opened is above the window (or
	// under the admin bar), the window is therefore set once, at once, so that the head sits just under the bar, like the top of a page
	// that was loaded. A head that is in view, which is the usual click from the top of a page, does not move the window at all.
	function keepHeadInView( screen ) {
		const covered = coveredAtTop();
		const offset  = screen.getBoundingClientRect().top - covered;
		const gap     = 16;

		if ( offset >= 0 ) {
			return;
		}

		window.scrollBy( { top: offset - gap, left: 0, behavior: 'instant' } );
	}

	// With focus the screen is a visit the person asked for: it is announced, it takes focus (so that the next Tab and a screen reader
	// start in it) and, when it replaced another screen, its head is kept in view. Without focus (the first print, back and forward, a
	// field or a section that has to be shown) the screen is only shown, and where the window goes is left to the browser.
	function showScreen( id, focus ) {
		if ( ! screens[ id ] ) {
			return false;
		}

		const changed = id !== state.current;

		state.current = id;

		for ( const key of Object.keys( screens ) ) {
			screens[ key ].hidden = key !== id;
		}

		root.setAttribute( 'data-magneroseo-screen', id );
		root.classList.toggle( 'magneroseo-form-screen-off', ! data.screens[ id ].form );
		updateMenu( id );
		updateNav( id );
		updateTitle( id );
		syncReferer();

		// A screen that was opened closes the drawer of a narrow window: the navigation is not in the way of what was asked for.
		setDrawer( false );

		if ( focus ) {
			announce( live, format( text.opened, data.screens[ id ].label ) );

			// Taking focus must not scroll: the screen is the whole area of the page, and a browser that scrolls it into view puts its
			// top at the edge of the window, under the admin bar, however far the person had scrolled.
			screens[ id ].focus( { preventScroll: true } );

			if ( changed ) {
				keepHeadInView( screens[ id ] );
			}
		}

		return true;
	}

	// The section that holds an element, so that an invalid field or a link to a section can be shown.
	function reveal( element ) {
		const screen = element.closest( '.magneroseo-screen[data-screen]' );

		if ( ! screen ) {
			return;
		}

		const id = screen.getAttribute( 'data-screen' );

		if ( id !== state.current ) {
			showScreen( id, false );
		}

		const set     = tabsets[ id ];
		const section = element.closest( '.magneroseo-section' );

		if ( set && section ) {
			selectTab( set, set.sections.indexOf( section ), false );
		}
	}

	// The address a link asks for, or null when it cannot be read.
	function addressOf( anchor ) {
		try {
			return new URL( anchor.href, window.location.href );
		} catch ( error ) {
			return null;
		}
	}

	// Whether a link asks for the very page that is open now (same path and query, no fragment): the one request that the script may
	// answer without the server on a screen that reads its data when it is the page, because it changes nothing. Anything else is the browser's.
	function isOpenAddress( anchor ) {
		const url = addressOf( anchor );

		return null !== url && url.pathname === window.location.pathname && url.search === window.location.search && '' === url.hash;
	}

	// Whether an address names a subview of its screen: any query field besides the page itself (the view, the operation, the rule to edit,
	// the page of a list, a filter). The server printed that subview for that request, so only the server can answer it.
	function namesSubview( url ) {
		for ( const key of url.searchParams.keys() ) {
			if ( 'page' !== key ) {
				return true;
			}
		}

		return false;
	}

	// The address as the history holds it, without the scheme and the host.
	function placeOf( url ) {
		return url.pathname + url.search + url.hash;
	}

	// Whether this page holds what a history entry of a screen asks for. A screen that reads its data when it is the page is held only by the page that was printed for it AND for the same query
	// (the same screen with another view or another rule is another page); any other screen is held when its address names no subview, or names exactly the one this page was printed for.
	function holdsEntry( id, url ) {
		if ( data.screens[ id ].reload ) {
			return id === printedFor && url.search === printedSearch;
		}

		return ! namesSubview( url ) || url.search === printedSearch;
	}

	// A link to a Magnero SEO screen, in the admin menu or in the page, switches the screen without a reload, so that the edits in the form
	// stay where they are, but only where the page already holds what the screen shows. Everything that asks the server for something it
	// has not printed is left to the browser, so that the query, the fragment and the history are the browser's own: a link to a screen that
	// reads its data when it is the page, a link that names a subview (?view=, ?edit=, the next page of a list) and a link to another screen
	// of a page that was printed for one that reads its own data. A link to a screen of the form (a fragment of it included) is shown by
	// the script, with the address pushed to the history and the section of the fragment opened.
	function onDocumentClick( event ) {
		if ( event.defaultPrevented || 0 !== event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
			return;
		}

		const anchor = event.target instanceof Element ? event.target.closest( 'a[href]' ) : null;

		if ( ! anchor || ( anchor.target && '_self' !== anchor.target ) || anchor.hasAttribute( 'download' ) ) {
			return;
		}

		// A link inside the page (#...) or an empty one is not a visit to a screen, whatever page it sits on.
		const written = anchor.getAttribute( 'href' ) || '';

		if ( '' === written || '#' === written.charAt( 0 ) ) {
			return;
		}

		const url = addressOf( anchor );
		const id  = null !== url ? screenOfSlug( slugOf( anchor ) ) : '';

		if ( ! id || ! screens[ id ] ) {
			return;
		}

		const open = isOpenAddress( anchor );

		// A screen that reads its data when it is the page (the rules, the 404 log, the schema panel, the tools and their views) is opened by the
		// browser: a page that was loaded for another screen has not read what it shows. On such a screen a link that asks for something else than
		// the page that is open (edit this rule, the next rules, another view, the plain list while a rule is edited, a fragment) is a request
		// for the server too, not for the script.
		if ( data.screens[ id ].reload && ( id !== state.current || ! open ) ) {
			return;
		}

		// The same holds for a link that names a subview of any screen: the page holds the one it was printed for.
		if ( ! open && namesSubview( url ) ) {
			return;
		}

		event.preventDefault();

		// The history gets the address the link asked for (its query and its fragment included) whenever it is another one than the open one.
		if ( placeOf( url ) !== window.location.pathname + window.location.search + window.location.hash ) {
			window.history.pushState( { magneroseoScreen: id }, '', anchor.href );
		}

		showScreen( id, true );
		openHash();
	}

	// Back and forward between the entries that this page made (or that the browser made for a fragment). The address of the entry is already the address bar; when the page does not hold what that
	// address asks for (another screen that reads its data when it is the page, the same screen for another view or query, a subview this page was not printed for), the address is the right one and
	// the page is not, so the page is loaded again from it. An entry of the very page that was printed (the same query) is only shown. A reload keeps the address, so it cannot repeat itself.
	function onPopState( event ) {
		const kept = event.state;
		const url  = new URL( window.location.href );
		let id     = kept && kept.magneroseoScreen ? kept.magneroseoScreen : '';

		if ( ! id ) {
			id = screenOfSlug( url.searchParams.get( 'page' ) || '' );
		}

		if ( ! id ) {
			return;
		}

		if ( data.screens[ id ] && ! holdsEntry( id, url ) ) {
			window.location.reload();

			return;
		}

		showScreen( id, false );
		openHash();
	}

	// The fragment of the address as an id, or an empty text when it cannot be one: a malformed percent escape, a text that is too long, or a character that no id of this page has. It is only ever
	// used to look an element up in this page; nothing is built from it and nothing is requested.
	function fragmentId() {
		const raw = window.location.hash.replace( /^#/, '' );

		if ( '' === raw || raw.length > 600 ) {
			return '';
		}

		try {
			const id = decodeURIComponent( raw );

			return id.length <= 200 && /^[A-Za-z0-9_:.-]+$/.test( id ) ? id : '';
		} catch ( error ) {
			return '';
		}
	}

	// Whether a layer (a dialog, a drawer, the question before a deleting button) is open now: the shared script of the interface has prepared it (aria-modal) and shows it.
	function isOpenLayer( layer ) {
		return ! layer.hidden && 'true' === layer.getAttribute( 'aria-modal' );
	}

	function anyLayerOpen() {
		return Array.from( root.querySelectorAll( '[data-magneroseo-layer]' ) ).some( isOpenLayer );
	}

	// The section of the open screen that holds an element, the one of the tabs of the screen: the nearest section that is one of them (a section that stands in a section is not).
	function outerSectionOf( element, set ) {
		let section = element.closest( '.magneroseo-section' );

		while ( section && -1 === set.sections.indexOf( section ) ) {
			section = section.parentElement ? section.parentElement.closest( '.magneroseo-section' ) : null;
		}

		return section;
	}

	// A fragment that names an element inside the screen that is open: the tab of the screen that holds it is made current, by the same function a click of the tab uses (nothing is clicked, nothing
	// takes focus, the window is not moved). Nothing happens for an element of another screen (it is not shown by a fragment: only a link to a section may do that, below), for an element of a layer (the
	// shared script of the interface owns the layers) and while a layer is open (a window that may hold input is never covered by a change of the address). The tabs and the panels that stand inside
	// the section are the business of the shared script of the interface, which reads the same fragment right after this one.
	function openFragmentPlace( target ) {
		const screen = target.closest( '.magneroseo-screen[data-screen]' );
		const id     = screen ? screen.getAttribute( 'data-screen' ) : '';
		const set    = id ? tabsets[ id ] : undefined;

		if ( ! screen || screen.hidden || id !== state.current || ! set || null !== target.closest( '[data-magneroseo-layer]' ) || anyLayerOpen() ) {
			return;
		}

		const section = outerSectionOf( target, set );

		if ( section ) {
			selectTab( set, set.sections.indexOf( section ), false );
		}
	}

	// A link to a section (#magneroseo-section-<screen>-<section>) opens that screen and that tab, as it always did (only an authorized, printed section can be named, and it is the one case in which a
	// fragment opens another screen). Any other fragment that names an element of the screen that is open opens the tab that holds it, and nothing else.
	function openHash() {
		const id = fragmentId();

		if ( '' === id ) {
			return;
		}

		const target = document.getElementById( id );

		// Neither kind of fragment is acted on for an element of a layer (the shared script of the interface owns those) or while a layer is open: the screen behind a dialog or a question that may hold
		// input is not changed or hidden by a change of the address.
		if ( ! target || ! root.contains( target ) || null !== target.closest( '[data-magneroseo-layer]' ) || anyLayerOpen() ) {
			return;
		}

		if ( 0 === id.indexOf( 'magneroseo-section-' ) ) {
			reveal( target );

			return;
		}

		openFragmentPlace( target );
	}

	for ( const id of Object.keys( screens ) ) {
		buildTabs( id, screens[ id ] );
	}

	if ( narrow && 'function' === typeof narrow.addEventListener ) {
		narrow.addEventListener( 'change', syncOrientation );
	}

	root.classList.add( 'magneroseo-js' );
	bindDrawer();
	bindSearch();
	showScreen( state.current, false );
	// A button that deletes asks first (data-magneroseo-confirm). With data-magneroseo-confirm-if="<select id>:<value>" it asks only while that
	// select shows that value. Without the script the button simply works.
	function confirmNeeded( rule ) {
		const parts  = rule.split( ':' );
		const select = document.getElementById( parts[ 0 ] );

		return null !== select && select.value === parts[ 1 ];
	}

	function onConfirmClick( event ) {
		const button = event.target instanceof Element ? event.target.closest( 'button[data-magneroseo-confirm]' ) : null;

		if ( ! button || ! root.contains( button ) ) {
			return;
		}

		const rule = button.getAttribute( 'data-magneroseo-confirm-if' ) || '';

		if ( '' !== rule && ! confirmNeeded( rule ) ) {
			return;
		}

		if ( ! window.confirm( button.getAttribute( 'data-magneroseo-confirm' ) || '' ) ) {
			event.preventDefault();
		}
	}

	document.addEventListener( 'click', onDocumentClick );
	document.addEventListener( 'click', onConfirmClick );
	window.addEventListener( 'popstate', onPopState );
	window.addEventListener( 'hashchange', openHash );
	window.history.replaceState( { magneroseoScreen: state.current }, '', window.location.href );
	openHash();

	// ---------------------------------------------------------------- module switches on the overview

	// A switch on a card saves its module at once: a PATCH of one boolean field of the settings route, then, in a request of its
	// own, a GET of the diagnostics route. The answer of the PATCH describes the request that saved (the modules as they booted
	// before the change), so only the diagnostics say what a module is doing now. The switch (On or Off, in the header of the card)
	// says what is saved; the badge (hidden on the card, shown on the Redirects screen) says what the module does, and it is changed
	// only by a diagnostics answer that fits the saved choice. A card prints a note only while something is happening or wrong: a
	// module that is in the state its saved choice asks for (running when on, off when off) is announced in the live region and
	// not printed. One request is in flight at a time for all five switches, and the settings form cannot be submitted meanwhile.

	const switches = {
		list: [],
		config: null,
		busy: false,
		limit: 20000
	};

	const stateClasses = [ 'is-success', 'is-neutral', 'is-warning', 'is-danger' ];
	const noteKinds    = { 'is-warning': 'warning', 'is-danger': 'error' };
	const fieldPattern = /^[a-z][a-z0-9_]*_enabled$/;
	const idPattern    = /^[a-z][a-z0-9-]*$/;
	const switchWords  = [ 'switchOn', 'switchOff', 'switchSaving', 'switchSavedChecking', 'switchSaved', 'switchSavedUnknown', 'switchBusy', 'switchBlocked', 'submitWait', 'errorAuth', 'errorBlocked', 'errorRefused', 'errorFailed', 'errorUnconfirmed', 'stateRunning', 'stateOff', 'stateFailed', 'stateNotRunning', 'stateChecking', 'stateUnknown', 'runtimeRunning', 'runtimeOff', 'runtimeFailed', 'runtimeNotRunning', 'runtimeUnknown' ];

	function isObject( value ) {
		return null !== value && 'object' === typeof value && ! Array.isArray( value );
	}

	function isWord( key ) {
		return 'string' === typeof text[ key ] && '' !== text[ key ];
	}

	// An address of the REST API that the page handed over is used only when it is an address of this origin, has no user name,
	// no password and no fragment, and is the route that was meant (a pretty address ends with it, a plain one has it in rest_route).
	function restAddress( value, route ) {
		if ( 'string' !== typeof value || '' === value ) {
			return '';
		}

		try {
			const url    = new URL( value, window.location.href );
			const target = url.searchParams.get( 'rest_route' );

			if ( url.origin !== window.location.origin || ! /^https?:$/.test( url.protocol ) || '' !== url.username || '' !== url.password || '' !== url.hash ) {
				return '';
			}

			if ( null !== target ) {
				return target === route ? url.href : '';
			}

			return url.pathname.slice( -route.length ) === route ? url.href : '';
		} catch ( error ) {
			return '';
		}
	}

	function readSwitchConfig() {
		const config = data.toggles;

		if ( ! isObject( config ) || 'string' !== typeof config.nonce || '' === config.nonce || ! isObject( config.modules ) ) {
			return null;
		}

		const settings    = restAddress( config.settingsUrl, '/magnero-seo/v1/settings' );
		const diagnostics = restAddress( config.diagnosticsUrl, '/magnero-seo/v1/diagnostics' );

		if ( '' === settings || '' === diagnostics ) {
			return null;
		}

		return {
			settings: settings,
			diagnostics: diagnostics,
			nonce: config.nonce,
			modules: config.modules
		};
	}

	function findCheckbox( name ) {
		for ( const element of Array.from( form.elements ) ) {
			if ( name === element.name && 'checkbox' === ( element.type || '' ).toLowerCase() ) {
				return element;
			}
		}

		return null;
	}

	// What the script needs of one card, or null when the card cannot be saved safely: its module must be known to the page,
	// and its checkbox in the settings form must be there, because that checkbox is what a later save of the form would post.
	function makeSwitch( button ) {
		const modules = switches.config.modules;
		const id      = button.getAttribute( 'data-magneroseo-switch' ) || '';
		const card    = button.closest( '[data-magneroseo-module]' );

		if ( ! card || ! Object.prototype.hasOwnProperty.call( modules, id ) || ! isObject( modules[ id ] ) ) {
			return null;
		}

		const spec     = modules[ id ];
		const checkbox = form && 'string' === typeof spec.control ? findCheckbox( spec.control ) : null;
		const badge    = card.querySelector( '[data-magneroseo-badge]' );
		const item     = {
			id: id,
			field: spec.field,
			label: 'string' === typeof spec.label && '' !== spec.label ? spec.label : id,
			button: button,
			card: card,
			saved: card.querySelector( '[data-magneroseo-saved-state]' ),
			wrap: button.closest( '[data-magneroseo-toggle]' ),
			word: card.querySelector( '[data-magneroseo-switch-state]' ),
			badge: badge,
			note: card.querySelector( '[data-magneroseo-note]' ),
			checkbox: checkbox,
			badges: [],
			runtime: []
		};

		if ( 'string' !== typeof item.field || ! fieldPattern.test( item.field ) || ! idPattern.test( id ) || ! item.wrap || ! item.word || ! badge || ! item.note || ( form && ! checkbox ) ) {
			return null;
		}

		// What other screens of the page say about the module, printed from the registry of the request that loaded the page: the
		// badge of the Redirects screen and the status sentence under the checkbox of the Modules screen. They follow the card.
		item.badges  = [ badge ].concat( Array.from( root.querySelectorAll( '[data-magneroseo-module-badge="' + id + '"]' ) ) );
		item.runtime = Array.from( root.querySelectorAll( '[data-magneroseo-runtime="' + id + '"]' ) );

		return item;
	}

	// The switch, its word (kept for assistive technology and for the script), the word of the saved choice in the foot of the card and the state of the card, which are one choice and are painted together.
	function paintSwitch( item, on ) {
		item.button.setAttribute( 'aria-checked', on ? 'true' : 'false' );
		item.word.textContent = on ? text.switchOn : text.switchOff;

		if ( item.saved ) {
			item.saved.textContent = on ? text.switchOn : text.switchOff;
			item.saved.classList.toggle( 'is-off', ! on );
		}

		if ( item.card ) {
			item.card.setAttribute( 'data-magneroseo-state', on ? 'on' : 'off' );
		}
	}

	function paintBadge( item, kind, word ) {
		for ( const badge of item.badges ) {
			for ( const name of stateClasses ) {
				badge.classList.remove( name );
			}

			badge.classList.add( kind );
			badge.textContent = word;
		}
	}

	// The sentence of the Modules screen under the checkbox of the module. Until the diagnostics are read it claims no state.
	function paintRuntime( item, sentence ) {
		for ( const element of item.runtime ) {
			element.textContent = sentence;
		}
	}

	// The note under a card: what is happening or what went wrong, in words, so that colour is never the only sign.
	function paintNote( item, message, kind ) {
		item.note.textContent = message;
		item.note.hidden      = '' === message;

		if ( kind ) {
			item.note.setAttribute( 'data-state', kind );
		} else {
			item.note.removeAttribute( 'data-state' );
		}
	}

	// The badge of a diagnostics answer and the longer sentence for the Modules screen: the same words and colours as the ones that
	// PHP prints from the registry.
	function stateOf( reason ) {
		if ( 'registered' === reason ) {
			return [ 'is-success', text.stateRunning, text.runtimeRunning ];
		}

		if ( 'disabled' === reason ) {
			return [ 'is-neutral', text.stateOff, text.runtimeOff ];
		}

		if ( 'registration_failed' === reason ) {
			return [ 'is-danger', text.stateFailed, text.runtimeFailed ];
		}

		return [ 'is-warning', text.stateNotRunning, text.runtimeNotRunning ];
	}

	// While a request is in flight every switch ignores clicks, but none is disabled, so that the focus stays where it is.
	function lockSwitches( on ) {
		switches.busy = on;

		for ( const item of switches.list ) {
			if ( on ) {
				item.button.setAttribute( 'aria-disabled', 'true' );
			} else {
				item.button.removeAttribute( 'aria-disabled' );
				item.button.removeAttribute( 'aria-busy' );
			}
		}

		if ( form ) {
			if ( on ) {
				form.setAttribute( 'aria-busy', 'true' );
			} else {
				form.removeAttribute( 'aria-busy' );
			}
		}
	}

	function failSwitch( item, message ) {
		paintNote( item, message, 'error' );
		announce( alertRegion, item.label + ': ' + message );
		lockSwitches( false );
	}

	function unknownStatus( item ) {
		paintBadge( item, 'is-warning', text.stateUnknown );
		paintRuntime( item, text.runtimeUnknown );
		paintNote( item, text.switchSavedUnknown, 'warning' );
		announce( live, item.label + ': ' + text.switchSavedUnknown );
		lockSwitches( false );
	}

	function makeAbort( controller ) {
		return function () {
			controller.abort();
		};
	}

	// A request that never answers must not keep the switches locked for ever: after the limit it is cancelled, and a cancelled
	// request is an answer that did not come, like a lost connection. The timer is cleared as soon as the request is over.
	function makeFetch( method, address, body, guard ) {
		return function () {
			const headers = { 'Accept': 'application/json', 'X-WP-Nonce': switches.config.nonce };
			const options = {
				method: method,
				credentials: 'same-origin',
				cache: 'no-store',
				redirect: 'error',
				headers: headers
			};

			if ( null !== body ) {
				headers[ 'Content-Type' ] = 'application/json';
				options.body              = JSON.stringify( body );
			}

			if ( 'function' === typeof window.AbortController ) {
				const controller = new window.AbortController();

				options.signal = controller.signal;
				guard.timer    = window.setTimeout( makeAbort( controller ), switches.limit );
			}

			return window.fetch( address, options );
		};
	}

	function makeCleared( guard ) {
		return function ( result ) {
			window.clearTimeout( guard.timer );

			return result;
		};
	}

	function makeClearedFailure( guard ) {
		return function ( error ) {
			window.clearTimeout( guard.timer );

			throw error;
		};
	}

	function makeParsed( response ) {
		return function ( raw ) {
			let body = null;

			try {
				body = JSON.parse( raw );
			} catch ( error ) {
				body = null;
			}

			return { status: response.status, body: body };
		};
	}

	function readResponse( response ) {
		return response.text().then( makeParsed( response ) );
	}

	// One request: it resolves with the status and the parsed JSON body (null when there is none) of any answer, and rejects when
	// there is no answer or the answer is a redirect, which is never followed.
	function send( method, address, body ) {
		const guard = { timer: 0 };

		return Promise.resolve().then( makeFetch( method, address, body, guard ) ).then( readResponse ).then( makeCleared( guard ), makeClearedFailure( guard ) );
	}

	// What an answer to the PATCH that is not the saved document says. Only an answer that says so is a refusal; anything else
	// leaves it open whether the write happened.
	function refusalText( status ) {
		if ( 401 === status || 403 === status ) {
			return text.errorAuth;
		}

		if ( 409 === status ) {
			return text.errorBlocked;
		}

		if ( 400 === status ) {
			return text.errorRefused;
		}

		return 500 === status ? text.errorFailed : text.errorUnconfirmed;
	}

	// The form must not undo what is saved now: its checkbox takes the saved value as the current and as the default one, so that a
	// later save or a discard keeps it. Nothing else of the form is touched, unsaved edits of other fields stay unsaved edits.
	function commitSwitch( item, on ) {
		paintSwitch( item, on );

		if ( item.checkbox ) {
			item.checkbox.defaultChecked = on;
			item.checkbox.checked        = on;
		}

		if ( form ) {
			refresh();
		}
	}

	// The diagnostics answer is believed only when it describes this module and fits what was saved: the module has the saved
	// choice, "disabled" is the reason exactly when it is off, and "registered" is the reason exactly when it is active.
	function statusFits( entry, want ) {
		return isObject( entry ) && 'string' === typeof entry.reason && 'boolean' === typeof entry.enabled && 'boolean' === typeof entry.active && want === entry.enabled && ( 'disabled' === entry.reason ) !== entry.enabled && ( 'registered' === entry.reason ) === entry.active;
	}

	function makeStatus( item, want ) {
		return function ( result ) {
			const entry = 200 === result.status && isObject( result.body ) && isObject( result.body.modules ) ? result.body.modules[ item.id ] : null;

			if ( ! statusFits( entry, want ) ) {
				unknownStatus( item );
				return;
			}

			const shown   = stateOf( entry.reason );
			const message = format( text.switchSaved, shown[ 1 ] );
			const kind    = noteKinds[ shown[ 0 ] ] || '';

			paintBadge( item, shown[ 0 ], shown[ 1 ] );
			paintRuntime( item, shown[ 2 ] );
			paintNote( item, '' === kind ? '' : message, kind );
			announce( live, item.label + ': ' + message );
			lockSwitches( false );
		};
	}

	function makeStatusLost( item ) {
		return function () {
			unknownStatus( item );
		};
	}

	function makeUnexpected( item ) {
		return function () {
			failSwitch( item, text.errorUnconfirmed );
		};
	}

	function makeSaved( item, want ) {
		return function ( result ) {
			if ( 200 !== result.status ) {
				failSwitch( item, refusalText( result.status ) );
				return;
			}

			// An answer that is not the settings document with the value that was asked for does not say what was saved.
			if ( ! isObject( result.body ) || want !== result.body[ item.field ] ) {
				failSwitch( item, text.errorUnconfirmed );
				return;
			}

			commitSwitch( item, want );
			paintBadge( item, 'is-neutral', text.stateChecking );
			paintRuntime( item, text.switchSavedChecking );
			paintNote( item, text.switchSavedChecking, '' );
			send( 'GET', switches.config.diagnostics, null ).then( makeStatus( item, want ), makeStatusLost( item ) ).catch( makeUnexpected( item ) );
		};
	}

	function makeNotSaved( item ) {
		return function () {
			failSwitch( item, text.errorUnconfirmed );
		};
	}

	function startSwitch( item ) {
		if ( switches.busy || state.submitting ) {
			announce( live, text.switchBusy );
			return;
		}

		const want = 'true' !== item.button.getAttribute( 'aria-checked' );
		const body = {};

		body[ item.field ] = want;

		lockSwitches( true );
		item.button.setAttribute( 'aria-busy', 'true' );
		paintNote( item, text.switchSaving, '' );
		announce( live, item.label + ': ' + text.switchSaving );
		send( 'PATCH', switches.config.settings, body ).then( makeSaved( item, want ), makeNotSaved( item ) ).catch( makeUnexpected( item ) );
	}

	function makeSwitchClick( item ) {
		return function () {
			startSwitch( item );
		};
	}

	function onSubmitWhileSaving( event ) {
		if ( switches.busy ) {
			event.preventDefault();
			announce( alertRegion, text.submitWait );
		}
	}

	// Every switch is printed disabled and hidden. Only a page that gave this script everything it needs gets working switches;
	// on any other page the link to the settings of each card is all there is. While the settings are blocked the switches show,
	// stay disabled and say why.
	function bindSwitches() {
		const config = readSwitchConfig();

		if ( ! config || ! switchWords.every( isWord ) || 'function' !== typeof window.fetch ) {
			return;
		}

		switches.config = config;

		for ( const button of Array.from( root.querySelectorAll( '[data-magneroseo-switch]' ) ) ) {
			const item = makeSwitch( button );

			if ( ! item ) {
				continue;
			}

			switches.list.push( item );
			item.wrap.hidden = false;
			button.addEventListener( 'click', makeSwitchClick( item ) );

			if ( blocked ) {
				paintNote( item, text.switchBlocked, 'warning' );
			} else {
				button.disabled = false;
			}
		}

		if ( form && switches.list.length > 0 ) {
			form.addEventListener( 'submit', onSubmitWhileSaving );
		}
	}

	bindSwitches();

	// ---------------------------------------------------------------- switches of the cards whose module keeps its own flag

	// The cards of the technical module, the link checker and the news, video and podcast outputs have a module whose flag is saved in a row of its own: the settings route cannot save it, and
	// the settings form has no field for it, so these switches are bound by this separate adapter and never touch the five above, their route, their lock or the settings form. One click is
	// one PATCH of the adapter route of the plugin (one family, the boolean that is asked for and the revision the card was printed with); the server asks the very service of that module, and the
	// answer carries the state read again from the stored row. The switch is painted only from a state that was read after the call and agrees with what was asked: a refusal, a stale revision,
	// a damaged or newer stored row and a failed save show what is stored and say why in the words of the server, and an answer that cannot be read asks for the stored state (GET of the
	// same route) and otherwise says that it could not be confirmed. A stale change is never sent again with a newer revision: the person looks at the refreshed switch and clicks again.
	// The switch is the saved choice, and a card that has its switch shows no badge (the page prints the badge node hidden next to the switch, and a repaint changes its class and word only, so it stays hidden; a card without a usable switch keeps its badge visible). The
	// technical module and the link checker have a module of their own, so, as for the five cards, what the module does is said (in the note under the text, never as a second On/Off) only after the
	// diagnostics of a new request were read and fit what was saved; an output says what would stop it from serving in its note, and never that it runs.

	const families = {
		list: [],
		config: null,
		busy: false,
		limit: 20000
	};

	const familyWords = [ 'switchOn', 'switchOff', 'switchSaving', 'switchSavedChecking', 'switchSaved', 'switchSavedUnknown', 'switchBusy', 'errorAuth', 'errorFailed', 'errorUnconfirmed', 'stateRunning', 'stateOff', 'stateFailed', 'stateNotRunning', 'stateChecking', 'stateUnknown', 'familyRefreshed', 'familyBlocked' ];

	function isFamilyBadge( value ) {
		return null === value || ( isObject( value ) && 'string' === typeof value.class && stateClasses.indexOf( value.class ) >= 0 && 'string' === typeof value.word && '' !== value.word );
	}

	// A state is believed only when it is the state of this family and has every field with its type.
	function isFamilyState( value, id ) {
		return isObject( value ) && id === value.family && 'boolean' === typeof value.enabled && 'string' === typeof value.revision && 'string' === typeof value.status && 'string' === typeof value.note && isFamilyBadge( value.badge );
	}

	function readFamilyConfig() {
		const config = data.families;

		if ( ! isObject( config ) || 'string' !== typeof config.nonce || '' === config.nonce || ! isObject( config.modules ) ) {
			return null;
		}

		const address     = restAddress( config.url, '/magnero-seo/v1/module-switches' );
		const diagnostics = restAddress( config.diagnosticsUrl, '/magnero-seo/v1/diagnostics' );

		if ( '' === address || '' === diagnostics ) {
			return null;
		}

		return {
			url: address,
			diagnostics: diagnostics,
			nonce: config.nonce,
			modules: config.modules
		};
	}

	// What the script needs of one card, or null when the card cannot be saved safely: its family must be known to the page with a state that can be read, and every part of the card must be there.
	function makeFamily( button ) {
		const modules = families.config.modules;
		const id      = button.getAttribute( 'data-magneroseo-family-switch' ) || '';
		const card    = button.closest( '[data-magneroseo-module-view]' );

		if ( ! card || ! idPattern.test( id ) || ! Object.prototype.hasOwnProperty.call( modules, id ) || ! isFamilyState( modules[ id ], id ) ) {
			return null;
		}

		const spec  = modules[ id ];
		const badge = card.querySelector( '[data-magneroseo-family-badge]' );
		const item  = {
			id: id,
			label: 'string' === typeof spec.label && '' !== spec.label ? spec.label : id,
			registry: 'string' === typeof spec.registry ? spec.registry : '',
			revision: spec.revision,
			button: button,
			card: card,
			saved: card.querySelector( '[data-magneroseo-saved-state]' ),
			wrap: button.closest( '[data-magneroseo-family-toggle]' ),
			word: card.querySelector( '[data-magneroseo-family-word]' ),
			note: card.querySelector( '[data-magneroseo-family-note]' ),
			badges: [ badge ]
		};

		if ( ! item.wrap || ! item.word || ! item.note || ! badge || ( '' !== item.registry && ! idPattern.test( item.registry ) ) ) {
			return null;
		}

		return item;
	}

	// While a request is in flight every family switch ignores clicks, but none is disabled, so that the focus stays where it is.
	function lockFamilies( on ) {
		families.busy = on;

		for ( const item of families.list ) {
			if ( on ) {
				item.button.setAttribute( 'aria-disabled', 'true' );
			} else {
				item.button.removeAttribute( 'aria-disabled' );
				item.button.removeAttribute( 'aria-busy' );
			}
		}
	}

	// A state that was read from the stored row: the switch, the revision of the next change, the badge of an output and the fixed sentence of what stops it from serving or from being changed.
	function applyFamilyState( item, saved ) {
		item.revision        = saved.revision;
		item.button.disabled = 'ok' !== saved.status;

		paintSwitch( item, saved.enabled );
		paintNote( item, saved.note, '' === saved.note ? '' : ( 'blocked' === saved.status ? 'error' : 'warning' ) );

		if ( null !== saved.badge ) {
			paintBadge( item, saved.badge.class, saved.badge.word );
		}
	}

	function failFamily( item, message ) {
		paintNote( item, message, 'error' );
		announce( alertRegion, item.label + ': ' + message );
		lockFamilies( false );
	}

	function unknownFamily( item, message ) {
		paintBadge( item, 'is-warning', text.stateUnknown );
		paintNote( item, message, 'warning' );
		announce( alertRegion, item.label + ': ' + message );
		lockFamilies( false );
	}

	function makeFamilyFetch( method, address, body, guard ) {
		return function () {
			const headers = { 'Accept': 'application/json', 'X-WP-Nonce': families.config.nonce };
			const options = {
				method: method,
				credentials: 'same-origin',
				cache: 'no-store',
				redirect: 'error',
				headers: headers
			};

			if ( null !== body ) {
				headers[ 'Content-Type' ] = 'application/json';
				options.body              = JSON.stringify( body );
			}

			if ( 'function' === typeof window.AbortController ) {
				const controller = new window.AbortController();

				options.signal = controller.signal;
				guard.timer    = window.setTimeout( makeAbort( controller ), families.limit );
			}

			return window.fetch( address, options );
		};
	}

	// One request of the family switches: it resolves with the status and the parsed JSON body (null when there is none) of any answer, and rejects when there is no answer or the answer is a redirect.
	function familySend( method, address, body ) {
		const guard = { timer: 0 };

		return Promise.resolve().then( makeFamilyFetch( method, address, body, guard ) ).then( readResponse ).then( makeCleared( guard ), makeClearedFailure( guard ) );
	}

	function makeFamilyUnexpected( item ) {
		return function () {
			unknownFamily( item, text.errorUnconfirmed );
		};
	}

	// What the module does, for the technical module and the link checker: the diagnostics of a NEW request, believed only when they describe this module and fit what was saved.
	function makeFamilyStatus( item, saved ) {
		return function ( result ) {
			const entry = 200 === result.status && isObject( result.body ) && isObject( result.body.modules ) ? result.body.modules[ item.registry ] : null;

			if ( ! statusFits( entry, saved.enabled ) ) {
				unknownFamily( item, text.switchSavedUnknown );
				return;
			}

			const shown   = stateOf( entry.reason );
			const message = format( text.switchSaved, shown[ 1 ] );
			const kind    = noteKinds[ shown[ 0 ] ] || '';

			paintBadge( item, shown[ 0 ], shown[ 1 ] );
			paintNote( item, '' === saved.note ? ( '' === kind ? '' : message ) : saved.note, '' === saved.note ? kind : 'warning' );
			announce( live, item.label + ': ' + message );
			lockFamilies( false );
		};
	}

	function makeFamilyStatusLost( item ) {
		return function () {
			unknownFamily( item, text.switchSavedUnknown );
		};
	}

	// The saved state agrees with what was asked: the switch shows it. An output is finished here (its note says what stops it from serving); the other two ask what the module does.
	function confirmFamily( item, saved ) {
		applyFamilyState( item, saved );

		if ( '' === item.registry ) {
			announce( live, item.label + ': ' + ( saved.enabled ? text.switchOn : text.switchOff ) );
			lockFamilies( false );
			return;
		}

		paintBadge( item, 'is-neutral', text.stateChecking );
		paintNote( item, text.switchSavedChecking, '' );
		familySend( 'GET', families.config.diagnostics, null ).then( makeFamilyStatus( item, saved ), makeFamilyStatusLost( item ) ).catch( makeFamilyUnexpected( item ) );
	}

	// The sentence of a refusal comes from the server (fixed texts); a missing or odd one is replaced by the script's own.
	function familyMessage( body ) {
		const said = isObject( body ) && 'string' === typeof body.message ? body.message : '';

		return '' !== said && said.length <= 400 ? said : text.errorFailed;
	}

	// An answer that cannot be read does not say whether anything was saved: the stored state is asked for, and only a state that was read is shown.
	function makeFamilyRefreshed( item, message ) {
		return function ( result ) {
			const list = 200 === result.status && isObject( result.body ) && isObject( result.body.families ) ? result.body.families : null;

			if ( ! list || ! isFamilyState( list[ item.id ], item.id ) ) {
				unknownFamily( item, message );
				return;
			}

			applyFamilyState( item, list[ item.id ] );
			failFamily( item, message + ' ' + text.familyRefreshed );
		};
	}

	function makeFamilyRefreshLost( item, message ) {
		return function () {
			unknownFamily( item, message );
		};
	}

	function refreshFamily( item, message ) {
		familySend( 'GET', families.config.url, null ).then( makeFamilyRefreshed( item, message ), makeFamilyRefreshLost( item, message ) ).catch( makeFamilyUnexpected( item ) );
	}

	function makeFamilyAnswer( item, want ) {
		return function ( result ) {
			const body  = isObject( result.body ) ? result.body : null;
			const saved = body && isFamilyState( body.state, item.id ) ? body.state : null;
			const code  = body && 'string' === typeof body.code ? body.code : '';

			if ( 200 === result.status && saved && ( 'ok' === code || 'unchanged' === code ) && 'ok' === saved.status && want === saved.enabled ) {
				confirmFamily( item, saved );
				return;
			}

			// A refusal, a stale revision, a stored row that is newer or damaged, a failed or an unconfirmed change: the state that was read after the call is what is stored, and it is shown with the reason.
			if ( saved ) {
				applyFamilyState( item, saved );
				failFamily( item, 'ok' === saved.status ? familyMessage( body ) : ( '' === saved.note ? text.familyBlocked : saved.note ) );
				return;
			}

			if ( 401 === result.status || 403 === result.status ) {
				failFamily( item, text.errorAuth );
				return;
			}

			refreshFamily( item, text.errorUnconfirmed );
		};
	}

	function makeFamilyNotSent( item ) {
		return function () {
			refreshFamily( item, text.errorUnconfirmed );
		};
	}

	function startFamily( item ) {
		if ( families.busy || state.submitting ) {
			announce( live, text.switchBusy );
			return;
		}

		const want = 'true' !== item.button.getAttribute( 'aria-checked' );
		const body = {
			family: item.id,
			enabled: want,
			revision: item.revision
		};

		lockFamilies( true );
		item.button.setAttribute( 'aria-busy', 'true' );
		paintNote( item, text.switchSaving, '' );
		announce( live, item.label + ': ' + text.switchSaving );
		familySend( 'PATCH', families.config.url, body ).then( makeFamilyAnswer( item, want ), makeFamilyNotSent( item ) ).catch( makeFamilyUnexpected( item ) );
	}

	function makeFamilyClick( item ) {
		return function () {
			startFamily( item );
		};
	}

	// Every family switch is printed disabled and hidden, and only for a state that can be changed. Only a page that gave this script everything it needs gets working switches; on any other page
	// the link to the screen of each card is all there is.
	function bindFamilies() {
		const config = readFamilyConfig();

		if ( ! config || ! familyWords.every( isWord ) || 'function' !== typeof window.fetch ) {
			return;
		}

		families.config = config;

		for ( const button of Array.from( root.querySelectorAll( '[data-magneroseo-family-switch]' ) ) ) {
			const item = makeFamily( button );

			if ( ! item ) {
				continue;
			}

			families.list.push( item );
			item.wrap.hidden = false;
			button.addEventListener( 'click', makeFamilyClick( item ) );
			button.disabled = false;
		}
	}

	bindFamilies();

	// ---------------------------------------------------------------- the forms of other screens on the general settings

	// The sections of the general settings hold forms of other screens (the technical module, the diagnostics, the llms.txt guide), each posted by its own Save and never by the settings form. What
	// each one holds when the page is shown is kept; leaving the page while one of them holds something else asks first, as the settings form does. Submitting one of them is not leaving it.
	// Each Save posts only its own form and the page that comes back is a new one, so a Save that would throw away what another form holds (the settings form, with the fields that stand
	// outside it, or another one of these forms) asks first; if the answer is no, the submit is cancelled and the warning for leaving the page stays as it was.
	const owned = Array.from( root.querySelectorAll( '[data-magneroseo-owner] form' ) ).filter( ( item ) => 'post' === ( item.getAttribute( 'method' ) || '' ).toLowerCase() );
	const kept  = new Map();

	function ownedValues( item ) {
		return new URLSearchParams( new FormData( item ) ).toString();
	}

	function ownedFormDirty( item ) {
		return kept.get( item ) !== ownedValues( item );
	}

	function ownedDirty() {
		return owned.some( ownedFormDirty );
	}

	function onOwnedUnload( event ) {
		if ( state.submitting || ! ownedDirty() ) {
			return;
		}

		event.preventDefault();
		event.returnValue = '';
	}

	// Whether a form other than the one being submitted holds changes that this submit would lose.
	function othersDirty( submitted ) {
		if ( submitted !== form && form && isDirty() ) {
			return true;
		}

		return owned.some( ( item ) => item !== submitted && ownedFormDirty( item ) );
	}

	// The submits this page has accepted and whose event has not yet settled. Nothing here is a promise that the page leaves: a listener that runs after this one, in whatever order a plugin
	// registered it, can still cancel the event. The flag therefore only stays while no accepted submit has been cancelled.
	const accepted = new Set();

	function settleSubmit( event ) {
		return function () {
			// The event has been dispatched to every listener by now, so defaultPrevented is final. A submit that goes on is left to the navigation; one that was cancelled stops counting.
			if ( event.defaultPrevented ) {
				accepted.delete( event );
				state.submitting = accepted.size > 0;
			}
		};
	}

	// A submit that the form or an earlier listener has stopped (a module switch that is still saving, the browser's own validation) never gets here with its flag; one that a later listener stops
	// is given the flag back when the event settles.
	function onAnySubmit( event ) {
		if ( event.defaultPrevented ) {
			return;
		}

		const submitted = event.target;

		if ( submitted !== form && ! owned.includes( submitted ) ) {
			return;
		}

		// A download answers with a file and the page stays: nothing is saved or lost, so it neither asks nor takes the leave warning off. A download that fails shows an error page, which is a
		// real navigation, and the warning then fires as for any other leaving.
		if ( submitted.hasAttribute( 'data-magneroseo-download' ) ) {
			return;
		}

		if ( othersDirty( submitted ) && ! window.confirm( text.otherUnsaved ) ) {
			event.preventDefault();

			return;
		}

		if ( submitted === form ) {
			syncReferer();
		}

		accepted.add( event );
		state.submitting = true;
		window.setTimeout( settleSubmit( event ), 0 );
	}

	// A page that comes back from the history of the browser is the page as it was left, not one that is being submitted.
	function onOwnedPageShow( event ) {
		if ( event.persisted ) {
			accepted.clear();
			state.submitting = false;
		}
	}

	if ( owned.length > 0 ) {
		for ( const item of owned ) {
			kept.set( item, ownedValues( item ) );
		}

		window.addEventListener( 'beforeunload', onOwnedUnload );
	}

	if ( owned.length > 0 || form ) {
		window.addEventListener( 'submit', onAnySubmit );
		window.addEventListener( 'pageshow', onOwnedPageShow );
	}

	// ---------------------------------------------------------------- the form: unsaved changes, discard, invalid fields

	if ( ! form ) {
		return;
	}

	function isSkipped( element ) {
		const type = ( element.type || '' ).toLowerCase();

		return ! element.name || '_wp_http_referer' === element.name || element.disabled || 'submit' === type || 'button' === type || 'reset' === type || 'file' === type;
	}

	// What the form would post: the current values, or the values the page printed (defaults), as one string.
	function serialize( defaults ) {
		const pairs = [];

		for ( const element of Array.from( form.elements ) ) {
			const type = ( element.type || '' ).toLowerCase();

			if ( isSkipped( element ) ) {
				continue;
			}

			if ( 'SELECT' === element.tagName ) {
				const options = Array.from( element.options );
				const chosen  = options.filter( ( option ) => ( defaults ? option.defaultSelected : option.selected ) );

				if ( defaults && 0 === chosen.length && options.length > 0 ) {
					chosen.push( options[ 0 ] );
				}

				for ( const option of chosen ) {
					pairs.push( [ element.name, option.value ] );
				}
			} else if ( 'checkbox' === type || 'radio' === type ) {
				if ( defaults ? element.defaultChecked : element.checked ) {
					pairs.push( [ element.name, element.value ] );
				}
			} else {
				pairs.push( [ element.name, defaults ? element.defaultValue : element.value ] );
			}
		}

		return JSON.stringify( pairs );
	}

	function isDirty() {
		return ! blocked && serialize( false ) !== serialize( true );
	}

	const actions = root.querySelector( '[data-magneroseo-actions]' );
	const ui      = {
		discard: null,
		confirm: null,
		keep: null
	};

	function refresh() {
		const dirty = isDirty();

		root.classList.toggle( 'is-dirty', dirty );

		if ( status && ! blocked ) {
			status.textContent = dirty ? text.dirty : text.clean;
		}

		if ( ui.discard ) {
			ui.discard.hidden = ! dirty;

			if ( ! dirty ) {
				ui.confirm.hidden = true;
				ui.discard.setAttribute( 'aria-expanded', 'false' );
			}
		}
	}

	function closeConfirm( focusButton ) {
		ui.confirm.hidden = true;
		ui.discard.setAttribute( 'aria-expanded', 'false' );

		if ( focusButton && ! ui.discard.hidden ) {
			ui.discard.focus();
		}
	}

	function makeButton( className, label ) {
		const button = document.createElement( 'button' );

		button.type        = 'button';
		button.className   = className;
		button.textContent = label;

		return button;
	}

	// Discard is a two step action: the button opens a short question next to it; Escape closes the question again.
	function buildDiscard() {
		const question = document.createElement( 'span' );
		const yes      = makeButton( 'button button-secondary magneroseo-button-danger', text.discardYes );

		ui.keep    = makeButton( 'button button-secondary', text.discardNo );
		ui.discard = makeButton( 'button button-secondary magneroseo-discard', text.discard );
		ui.confirm = document.createElement( 'span' );

		ui.discard.hidden = true;
		ui.discard.setAttribute( 'aria-expanded', 'false' );
		ui.discard.setAttribute( 'aria-controls', 'magneroseo-discard-confirm' );

		ui.confirm.id        = 'magneroseo-discard-confirm';
		ui.confirm.className = 'magneroseo-confirm';
		ui.confirm.hidden    = true;
		ui.confirm.setAttribute( 'role', 'group' );
		ui.confirm.setAttribute( 'aria-label', text.discard );

		question.textContent = text.discardAsk;

		ui.confirm.appendChild( question );
		ui.confirm.appendChild( yes );
		ui.confirm.appendChild( ui.keep );
		actions.insertBefore( ui.confirm, actions.firstChild );
		actions.insertBefore( ui.discard, actions.firstChild );

		ui.discard.addEventListener( 'click', onDiscardToggle );
		ui.keep.addEventListener( 'click', onKeepEditing );
		yes.addEventListener( 'click', onDiscardConfirmed );
		ui.confirm.addEventListener( 'keydown', onConfirmKeydown );
	}

	function onDiscardToggle() {
		const open = ui.confirm.hidden;

		ui.confirm.hidden = ! open;
		ui.discard.setAttribute( 'aria-expanded', open ? 'true' : 'false' );

		if ( open ) {
			ui.keep.focus();
		}
	}

	function onKeepEditing() {
		closeConfirm( true );
	}

	function onDiscardConfirmed() {
		form.reset();
		closeConfirm( false );
		refresh();
		announce( live, text.discarded );

		if ( status ) {
			status.textContent = text.discarded;
		}

		screens[ state.current ].focus( { preventScroll: true } );
	}

	function onConfirmKeydown( event ) {
		if ( 'Escape' === event.key ) {
			event.preventDefault();
			event.stopPropagation();
			closeConfirm( true );
		}
	}

	if ( actions && ! blocked ) {
		buildDiscard();
	}

	function onInput( event ) {
		if ( event.target instanceof Element && event.target.getAttribute( 'aria-invalid' ) ) {
			event.target.removeAttribute( 'aria-invalid' );
		}

		refresh();
	}

	function onReset() {
		window.setTimeout( refresh, 0 );
	}

	function onBeforeUnload( event ) {
		if ( state.submitting || ! isDirty() ) {
			return;
		}

		event.preventDefault();
		event.returnValue = '';
	}

	function clearInvalidFlag() {
		state.invalidAnnounced = false;
	}

	function labelOf( field ) {
		if ( field.labels && field.labels.length > 0 ) {
			return field.labels[ 0 ].textContent.trim();
		}

		return field.getAttribute( 'aria-label' ) || '';
	}

	// A field that the browser refuses sits in a screen or a tab that may be hidden: show it, and say which field it is.
	function onInvalid( event ) {
		const field = event.target;

		if ( ! ( field instanceof Element ) ) {
			return;
		}

		field.setAttribute( 'aria-invalid', 'true' );
		reveal( field );

		if ( state.invalidAnnounced ) {
			return;
		}

		state.invalidAnnounced = true;
		window.setTimeout( clearInvalidFlag, 0 );

		const label = labelOf( field );

		announce( alertRegion, '' !== label ? format( text.invalidField, label ) : text.invalid );
	}

	// A field of the settings form that stands outside it (the general settings sit outside the form and point at it with the form attribute): its events do not pass through the form.
	function onOutsideField( event ) {
		if ( event.target instanceof Element && event.target.form === form && ! form.contains( event.target ) ) {
			onInput( event );
		}
	}

	form.addEventListener( 'input', onInput );
	form.addEventListener( 'change', refresh );
	form.addEventListener( 'reset', onReset );
	form.addEventListener( 'invalid', onInvalid, true );
	root.addEventListener( 'input', onOutsideField );
	root.addEventListener( 'change', onOutsideField );
	window.addEventListener( 'pageshow', refresh );
	window.addEventListener( 'beforeunload', onBeforeUnload );

	refresh();
}() );
